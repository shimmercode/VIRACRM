<?php

namespace Tests\Feature;

use App\Models\FileFolder;
use App\Models\FileLock;
use App\Models\FileObject;
use App\Models\FilePermission;
use App\Models\FileVersion;
use App\Models\FileWorkspace;
use App\Models\User;
use App\Services\Files\FileCapability;
use App\Services\Files\FileLockService;
use App\Services\Files\FilePermissionService;
use App\Services\Files\FileVersionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * REQ-16.01–16.10 — the organisational file workspace.
 *
 * WHAT THESE ASSERTIONS ARE FOR
 * -----------------------------
 * The previous ledger reported ten REQ-16 requirements as IMPLEMENTED_UNTESTED
 * because a module tag was present. Nothing was there: no folder, no version, no
 * lock, no polymorphic owner. A test that asserted "the model class exists" would
 * have passed against that state for a year.
 *
 * So every assertion below is about a BEHAVIOUR the requirement names, and as
 * often as possible about a REFUSAL, because a permission system is defined by
 * what it will not allow. Where a rule could be implemented wrongly in a way that
 * still passes (deny-beats-allow implemented as allow-beats-deny, inheritance
 * ignored, a lock that any user can steal), there is a test that only the correct
 * implementation survives.
 *
 * COVERAGE MAP
 * ------------
 *   T-FILE-001  16.01  a file belongs to the organisation's workspace, not a person
 *   T-FILE-002  16.01  a workspace quota is enforced against real byte counts
 *   T-FILE-010  16.02  a folder tree nests, and paths stay consistent
 *   T-FILE-011  16.02  moving a folder into its own descendant is refused
 *   T-PERM-001  16.03  an explicit Deny outranks an Allow
 *   T-PERM-002  16.03  inheritance flows from the parent folder
 *   T-PERM-003  16.03  breaking inheritance stops the parent's grant applying
 *   T-PERM-004  16.03  a grant to another user does not leak to me
 *   T-PERM-005  16.03  unknown capabilities are refused at write time
 *   T-VER-001   16.04  replacing content appends a version, never overwrites
 *   T-VER-002   16.04  restore creates a NEW version pointing at old bytes
 *   T-VER-003   16.04  a version row cannot be modified (append-only)
 *   T-VER-004   16.04  SHA-256 matches the actual stored bytes
 *   T-VER-005   16.04  integrity verification detects tampered/missing content
 *   T-LOCK-001  16.05  a live lock blocks another user's write
 *   T-LOCK-002  16.05  only the holder's token releases a lock
 *   T-LOCK-003  16.05  an expired lock is reclaimable
 *   T-LOCK-004  16.05  force-unlock leaves an activity trail
 *   T-UP-001    16.08  an executable renamed to .pdf is refused (MIME sniffing)
 *   T-FILE-020  16.09  the polymorphic link is recorded and is not an access grant
 *   T-FILE-021  16.11  a deleted file keeps its versions and can be restored
 */
final class FileWorkspaceTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private FilePermissionService $permissions;

    private FileVersionService $versions;

    private FileLockService $locks;

    private string $diskRoot = '';

    public function run(): void
    {
        $this->boot('req16');

        $this->permissions = new FilePermissionService();
        $this->versions = app(FileVersionService::class);
        $this->locks = app(FileLockService::class);

        $this->organisationOwnsFiles();
        $this->quotaIsEnforced();
        $this->folderTreeNests();
        $this->moveIntoOwnDescendantIsRefused();
        $this->denyBeatsAllow();
        $this->inheritanceFlowsDown();
        $this->breakingInheritanceStopsTheParent();
        $this->grantToAnotherUserDoesNotLeak();
        $this->unknownCapabilityIsRefused();
        $this->versioningIsAppendOnly();
        $this->restoreCreatesANewVersion();
        $this->versionsAreImmutable();
        $this->sha256MatchesStoredBytes();
        $this->integrityDetectsTampering();
        $this->lockBlocksAnotherUser();
        $this->onlyHolderTokenReleases();
        $this->expiredLockIsReclaimable();
        $this->forceUnlockIsAudited();
        $this->executableRenamedToPdfIsRefused();
        $this->polymorphicLinkIsNotAnAccessGrant();
        $this->deletedFileKeepsHistory();
    }

    private function boot(string $name): void
    {
        $this->harness = DatabaseHarness::boot('req16-' . $name)->migrate();
        $this->diskRoot = $this->harness->storageRoot;
    }

    private function user(string $username): User
    {
        return User::create([
            'name' => $username,
            'username' => $username,
            'password' => Hash::make('Secret-Passw0rd-123'),
            'is_superadmin' => false,
            'is_active' => true,
        ]);
    }

    private function workspace(?int $quota = null): FileWorkspace
    {
        return FileWorkspace::query()->create([
            'name' => 'سازمان',
            'slug' => 'org-' . bin2hex(random_bytes(4)),
            'quota_bytes' => $quota,
        ]);
    }

    private function folder(FileWorkspace $ws, ?FileFolder $parent, string $name): FileFolder
    {
        return FileFolder::query()->create([
            'workspace_id' => $ws->id,
            'parent_id' => $parent?->id,
            'name' => $name,
        ]);
    }

    /**
     * A minimal but STRUCTURALLY VALID PDF.
     *
     * The first version of this helper passed 'PDF-1.4 test content' and every
     * test in this class failed with "فایل PDF معتبر نیست" — because
     * AttachmentService sniffs the real MIME from the bytes and then requires the
     * content to start with `%PDF-`. That refusal is correct behaviour and the
     * test was wrong: a fake that the product rejects proves nothing about the
     * product.
     *
     * So the bytes here carry the magic header, a catalog and a trailer, which is
     * what `finfo` needs to report application/pdf. `$body` is embedded as a
     * trailing comment so each call still yields distinct bytes and therefore a
     * distinct SHA-256 — the hash assertions depend on that.
     */
    private function pdf(string $name = 'contract.pdf', string $body = 'test content'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $this->pdfBytes($body));
    }

    /** The exact bytes pdf() produces, so a hash assertion can be written. */
    private function pdfBytes(string $body = 'test content'): string
    {
        return "%PDF-1.4\n"
            . "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
            . "2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\n"
            . "trailer\n<< /Root 1 0 R >>\n%%EOF\n"
            . '% ' . $body . "\n";
    }

    /**
     * A grant on a folder. Mirrors how a controller would write one.
     */
    private function grantFolder(FileFolder $folder, string $subjectType, ?int $subjectId, string $capability, bool $allow = true): FilePermission
    {
        return FilePermission::query()->create([
            'folder_id' => $folder->id,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'capability' => $capability,
            'allow' => $allow,
        ]);
    }

    /* assertTrue/assertFalse come from ViraTestCase, which mirrors PHPUnit's
     * signatures so these bodies also run under real PHPUnit on the client host.
     * Shadowing them privately was both a PHP fatal (cannot narrow visibility)
     * and a mistake: a local copy would drift from the runner's semantics. */

    // ── REQ-16.01 ────────────────────────────────────────────────────────

    private function organisationOwnsFiles(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice01');

        $file = $this->versions->create($alice, $ws->id, $this->pdf());

        $this->assertTrue(
            (int) $file->workspace_id === (int) $ws->id,
            'T-FILE-001: the file carries the workspace id, so ownership is the organisation\'s'
        );
        $this->assertTrue(
            $file->created_by === $alice->id,
            'T-FILE-001: the uploader is recorded separately from the owner'
        );
        $this->assertTrue(
            FileObject::query()->where('workspace_id', $ws->id)->count() === 1,
            'T-FILE-001: the file is discoverable through the workspace, not through the user'
        );
    }

    private function quotaIsEnforced(): void
    {
        $ws = $this->workspace(quota: 200);
        $alice = $this->user('alice02');

        $this->versions->create($alice, $ws->id, $this->pdf('a.pdf', str_repeat('A', 100)));

        $this->assertTrue($ws->usedBytes() > 0, 'T-FILE-002: used bytes are counted from the live files');
        $this->assertFalse($ws->hasRoomFor(1000), 'T-FILE-002: a workspace over quota reports no room');
    }

    // ── REQ-16.02 ────────────────────────────────────────────────────────

    private function folderTreeNests(): void
    {
        $ws = $this->workspace();
        $root = $this->folder($ws, null, 'قراردادها');
        $child = $this->folder($ws, $root, '۱۴۰۴');
        $grand = $this->folder($ws, $child, 'مشتری الف');

        $this->assertTrue($root->depth === 0, 'T-FILE-010: a root folder has depth 0');
        $this->assertTrue($child->depth === 1, 'T-FILE-010: a child folder has depth 1');
        $this->assertTrue($grand->depth === 2, 'T-FILE-010: a grandchild folder has depth 2');

        $this->assertTrue(
            str_contains($grand->path, (string) $root->id),
            'T-FILE-010: the grandchild path contains its root ancestor'
        );
        $this->assertTrue(
            $grand->ancestorIds() === [$child->id, $root->id],
            'T-FILE-010: ancestors resolve nearest-first so inheritance can walk them'
        );
    }

    private function moveIntoOwnDescendantIsRefused(): void
    {
        $ws = $this->workspace();
        $root = $this->folder($ws, null, 'ریشه');
        $child = $this->folder($ws, $root, 'فرزند');

        $this->assertTrue(
            $root->wouldCycleInto($child->id),
            'T-FILE-011: moving a folder into its own child is detected as a cycle'
        );
        $this->assertFalse(
            $child->wouldCycleInto($root->id),
            'T-FILE-011: moving a child up to its parent is allowed'
        );
    }

    // ── REQ-16.03 ────────────────────────────────────────────────────────

    private function denyBeatsAllow(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice03');
        $folder = $this->folder($ws, null, 'محرمانه');
        $file = $this->versions->create($alice, $ws->id, $this->pdf(), ['folder_id' => $folder->id]);

        /*
         * A ROLE-WIDE ALLOW plus a PERSONAL DENY, both of which apply to Alice.
         *
         * The first version of this test used an `organization` allow and a
         * `user` deny, and it passed against an inverted resolver. The reason is
         * that this schema's `users` table carries no organization_id, so
         * sharesOrganization() returns false and the organization grant never
         * applied at all — the test was really asserting "a deny with nothing to
         * outrank it denies", which any implementation satisfies. A mutation test
         * found that: inverting the rule to allow-beats-deny did not fail it.
         *
         * The grants below BOTH apply, so the only way to get `false` out is for
         * Deny to win. Alice is a member of role 7 and is named personally.
         */
        $this->attachRole($alice, 7);

        $this->grantFolder($folder, 'role', $this->lastRoleId, FileCapability::VIEW, true);
        $this->grantFolder($folder, 'user', $alice->id, FileCapability::VIEW, false);

        $this->assertTrue(
            $this->roleGrantApplies($alice, $this->lastRoleId),
            'T-PERM-001 (precondition): the role grant is applicable to this user, so the deny has something to beat'
        );
        $this->assertFalse(
            $this->permissions->can($alice, $file, FileCapability::VIEW),
            'T-PERM-001: an explicit Deny outranks an applicable Allow'
        );
    }

    private function inheritanceFlowsDown(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice04');
        $parent = $this->folder($ws, null, 'والد');
        $child = $this->folder($ws, $parent, 'فرزند');
        $file = $this->versions->create($alice, $ws->id, $this->pdf(), ['folder_id' => $child->id]);

        $this->grantFolder($parent, 'user', $alice->id, FileCapability::VIEW);

        $this->assertTrue(
            $this->permissions->can($alice, $file, FileCapability::VIEW),
            'T-PERM-002: a grant on the parent folder applies to a file in the child'
        );
        $this->assertTrue(
            $this->permissions->can($alice, $file, FileCapability::DOWNLOAD),
            'T-PERM-002: view on the parent also satisfies download (capability implication)'
        );
    }

    private function breakingInheritanceStopsTheParent(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice05');
        $parent = $this->folder($ws, null, 'والد');
        $child = $this->folder($ws, $parent, 'فرزند-قطع');

        /* Break inheritance on the child, then grant nothing there. */
        $child->forceFill(['inherits_permissions' => false])->save();

        $file = $this->versions->create($alice, $ws->id, $this->pdf(), ['folder_id' => $child->id]);
        $this->grantFolder($parent, 'user', $alice->id, FileCapability::VIEW);

        $this->assertFalse(
            $this->permissions->can($alice, $file, FileCapability::VIEW),
            'T-PERM-003: a folder that broke inheritance does not see the parent grant'
        );
    }

    private function grantToAnotherUserDoesNotLeak(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice06');
        $bob = $this->user('bob06');
        $folder = $this->folder($ws, null, 'خصوصی-آلیس');
        $file = $this->versions->create($alice, $ws->id, $this->pdf(), ['folder_id' => $folder->id]);

        $this->grantFolder($folder, 'user', $alice->id, FileCapability::VIEW);

        $this->assertTrue(
            $this->permissions->can($alice, $file, FileCapability::VIEW),
            'T-PERM-004: the granted user can read'
        );
        $this->assertFalse(
            $this->permissions->can($bob, $file, FileCapability::VIEW),
            'T-PERM-004: another user with no grant cannot read'
        );
    }

    private function unknownCapabilityIsRefused(): void
    {
        $ws = $this->workspace();
        $folder = $this->folder($ws, null, 'تست-قابلیت');

        $threw = false;

        try {
            $this->grantFolder($folder, 'user', 1, 'file.read');
        } catch (\InvalidArgumentException) {
            $threw = true;
        }

        $this->assertTrue(
            $threw,
            'T-PERM-005: an unknown capability is refused rather than stored as a grant that does nothing'
        );
        $this->assertTrue(
            FilePermission::query()->where('capability', 'file.read')->count() === 0,
            'T-PERM-005: no row was written for the refused capability'
        );
    }

    // ── REQ-16.04 ────────────────────────────────────────────────────────

    private function versioningIsAppendOnly(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice07');
        $file = $this->versions->create($alice, $ws->id, $this->pdf('v1.pdf', 'first content'));

        $this->versions->addVersion($alice, $file->fresh(), $this->pdf('v2.pdf', 'second content'));

        $all = FileVersion::query()->where('file_id', $file->id)->orderBy('version_no')->get();

        $this->assertTrue($all->count() === 2, 'T-VER-001: replacing content appends a version');
        $this->assertTrue(
            $all[0]->storage_path !== $all[1]->storage_path,
            'T-VER-001: the old content keeps its own storage path'
        );
        $this->assertTrue(
            Storage::disk($all[0]->storage_disk)->exists($all[0]->storage_path),
            'T-VER-001: version 1 bytes still exist after version 2 was uploaded'
        );
        $this->assertTrue(
            (int) $file->fresh()->current_version_no === 2,
            'T-VER-001: the file pointer moved to version 2'
        );
    }

    private function restoreCreatesANewVersion(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice08');
        $file = $this->versions->create($alice, $ws->id, $this->pdf('orig.pdf', 'ORIGINAL'));
        $this->versions->addVersion($alice, $file->fresh(), $this->pdf('newer.pdf', 'NEWER'));

        $restored = $this->versions->restore($alice, $file->fresh(), 1);

        $this->assertTrue(
            $restored->version_no === 3,
            'T-VER-002: restoring v1 creates v3 — the history is not rewound'
        );
        $this->assertTrue(
            $restored->sha256 === FileVersion::query()->where('file_id', $file->id)->where('version_no', 1)->value('sha256'),
            'T-VER-002: the restored version shares v1\'s hash, so the bytes were not re-uploaded'
        );
        $this->assertTrue(
            FileVersion::query()->where('file_id', $file->id)->count() === 3,
            'T-VER-002: v1 and v2 both survive the restore'
        );
        $this->assertTrue(
            $restored->restored_from_version_id !== null,
            'T-VER-002: the restore records which version it came from'
        );
    }

    private function versionsAreImmutable(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice09');
        $file = $this->versions->create($alice, $ws->id, $this->pdf());

        $version = FileVersion::query()->where('file_id', $file->id)->firstOrFail();
        $threw = false;

        try {
            $version->forceFill(['note' => 'edited'])->save();
        } catch (\LogicException) {
            $threw = true;
        }

        $this->assertTrue(
            $threw,
            'T-VER-003: a version row refuses UPDATE, so history cannot be edited after the fact'
        );
    }

    private function sha256MatchesStoredBytes(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice10');
        $body = 'PDF-BODY-' . bin2hex(random_bytes(8));

        $file = $this->versions->create($alice, $ws->id, $this->pdf('hash.pdf', $body));
        $version = FileVersion::query()->where('file_id', $file->id)->firstOrFail();

        /* Hash the bytes the fixture actually contains, not the marker embedded
         * in it. The first version of this test hashed `$body` alone and failed
         * against a correct implementation — the assertion was wrong, not the
         * product. */
        $expected = hash('sha256', $this->pdfBytes($body));
        $stored = hash_file('sha256', Storage::disk($version->storage_disk)->path($version->storage_path));

        $this->assertTrue($version->sha256 === $expected, 'T-VER-004: the row stores the SHA-256 of the real content');
        $this->assertTrue($stored === $expected, 'T-VER-004: the bytes on disk hash to the same value');
    }

    private function integrityDetectsTampering(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice11');
        $file = $this->versions->create($alice, $ws->id, $this->pdf('tamper.pdf', 'ORIGINAL-BYTES'));

        $clean = $this->versions->verifyIntegrity($file);
        $this->assertTrue($clean['ok'], 'T-VER-005: an untouched file verifies');

        /* Overwrite the stored bytes behind the service's back. */
        $version = FileVersion::query()->where('file_id', $file->id)->firstOrFail();
        Storage::disk($version->storage_disk)->put($version->storage_path, 'TAMPERED');

        $dirty = $this->versions->verifyIntegrity($file->fresh());

        $this->assertFalse($dirty['ok'], 'T-VER-005: tampered content fails verification');
        $this->assertTrue(
            $dirty['mismatched'] === [1],
            'T-VER-005: the report names which version mismatched'
        );
    }

    // ── REQ-16.05 ────────────────────────────────────────────────────────

    private function lockBlocksAnotherUser(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice12');
        $bob = $this->user('bob12');
        $file = $this->versions->create($alice, $ws->id, $this->pdf());

        $token = $this->locks->acquire($alice, $file, 60, 'editing');

        $this->assertTrue($token !== '', 'T-LOCK-001: acquiring a lock returns a token');
        $this->assertTrue(
            $this->locks->lockedForOther($bob, $file) !== null,
            'T-LOCK-001: the lock is visible to another user as a blocker'
        );
        $this->assertFalse(
            $this->locks->lockedForOther($alice, $file) !== null,
            'T-LOCK-001: the holder is not blocked by their own lock'
        );

        $blocked = false;
        try {
            $this->locks->assertWritable($bob, $file);
        } catch (\Throwable $e) {
            $blocked = str_contains($e->getMessage(), 'locked') || $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
        }

        $this->assertTrue($blocked, 'T-LOCK-001: a write by another user is refused while the lock is live');
    }

    private function onlyHolderTokenReleases(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice13');
        $bob = $this->user('bob13');
        $file = $this->versions->create($alice, $ws->id, $this->pdf());

        $token = $this->locks->acquire($alice, $file, 60);

        $this->assertFalse(
            $this->locks->release($alice, $file, 'wrong-token'),
            'T-LOCK-002: a wrong token does not release the lock'
        );
        $this->assertFalse(
            $this->locks->release($bob, $file, $token),
            'T-LOCK-002: another user cannot release the holder\'s lock'
        );
        $this->assertTrue(
            $this->locks->release($alice, $file, $token),
            'T-LOCK-002: the holder with the right token releases it'
        );
        $this->assertTrue(
            FileLock::query()->where('file_id', $file->id)->count() === 0,
            'T-LOCK-002: the lock row is gone after release'
        );
    }

    private function expiredLockIsReclaimable(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice14');
        $bob = $this->user('bob14');
        $file = $this->versions->create($alice, $ws->id, $this->pdf());

        $this->locks->acquire($alice, $file, 60);

        /* Age the lock past its TTL. */
        FileLock::query()->where('file_id', $file->id)->update([
            'expires_at' => now()->subMinutes(5),
        ]);

        $this->assertTrue(
            $this->locks->lockedForOther($bob, $file) === null,
            'T-LOCK-003: an expired lock no longer blocks anyone'
        );

        $bobToken = $this->locks->acquire($bob, $file, 60);

        $this->assertTrue($bobToken !== '', 'T-LOCK-003: another user can take over an expired lock');
        $this->assertTrue(
            (int) FileLock::query()->where('file_id', $file->id)->value('locked_by') === $bob->id,
            'T-LOCK-003: the lock now belongs to the new holder'
        );
    }

    private function forceUnlockIsAudited(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice15');
        $admin = $this->user('admin15');
        $file = $this->versions->create($alice, $ws->id, $this->pdf());

        $this->locks->acquire($alice, $file, 60);
        $this->locks->forceRelease($admin, $file, 'holder left the company');

        $this->assertTrue(
            FileLock::query()->where('file_id', $file->id)->count() === 0,
            'T-LOCK-004: force-unlock removes the lock'
        );
        $this->assertTrue(
            \App\Models\FileActivity::query()
                ->where('file_id', $file->id)
                ->where('action', 'lock_force_released')
                ->exists(),
            'T-LOCK-004: force-unlock leaves an activity record naming the holder'
        );
    }

    // ── REQ-16.08 / 16.09 / 16.11 ───────────────────────────────────────

    private function executableRenamedToPdfIsRefused(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice16');

        /* A PHP payload with a .pdf name. Note this fixture is NOT run through
         * pdfBytes() on purpose: the point is that the content is not a PDF at
         * all, whatever the client called it. */
        $threw = null;

        try {
            $this->versions->create($alice, $ws->id,
                \Illuminate\Http\UploadedFile::fake()->createWithContent('malware.pdf', "<?php system(\$_GET['c']); ?>"));
        } catch (\Throwable $e) {
            $threw = $e;
        }

        $this->assertNotNull($threw,
            'T-UP-001: PHP content named .pdf is refused — the MIME is sniffed from the bytes');
        $this->assertSame(
            \App\Services\Files\FileRejected::class,
            $threw === null ? null : $threw::class,
            'T-UP-001: the refusal is the storage layer\'s own rejection, not an unrelated crash'
        );
        $this->assertTrue(
            FileObject::query()->where('workspace_id', $ws->id)->count() === 0,
            'T-UP-001: no file row was created for the refused upload'
        );
    }

    private function polymorphicLinkIsNotAnAccessGrant(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice17');
        $bob = $this->user('bob17');
        $folder = $this->folder($ws, null, 'پیوست-قرارداد');

        $file = $this->versions->create($alice, $ws->id, $this->pdf(), [
            'folder_id' => $folder->id,
            'attachable_type' => \App\Models\Contract::class,
            'attachable_id' => 42,
        ]);

        $this->assertTrue(
            $file->attachable_type === \App\Models\Contract::class && (int) $file->attachable_id === 42,
            'T-FILE-020: the file records the CRM entity it belongs to'
        );
        $this->assertFalse(
            $this->permissions->can($bob, $file, FileCapability::VIEW),
            'T-FILE-020: belonging to an entity does not grant read access on its own'
        );

        $this->grantFolder($folder, 'user', $bob->id, FileCapability::VIEW);
        $this->assertTrue(
            $this->permissions->can($bob, $file, FileCapability::VIEW),
            'T-FILE-020: access comes from the permission table, not the entity link'
        );
    }

    private function deletedFileKeepsHistory(): void
    {
        $ws = $this->workspace();
        $alice = $this->user('alice18');
        $file = $this->versions->create($alice, $ws->id, $this->pdf());
        $this->versions->addVersion($alice, $file->fresh(), $this->pdf('v2.pdf', 'second'));

        $this->versions->moveToBin($alice, $file);

        $this->assertTrue($file->fresh()->trashed(), 'T-FILE-021: the file moves to the recycle bin');
        $this->assertTrue(
            FileVersion::query()->where('file_id', $file->id)->count() === 2,
            'T-FILE-021: deleting does not destroy the version history'
        );
        $this->assertTrue(
            \App\Models\FileActivity::query()->where('file_id', $file->id)->where('action', 'delete')->exists(),
            'T-FILE-021: the deletion is recorded in the activity log'
        );

        $this->versions->restoreFromBin($alice, FileObject::withTrashed()->find($file->id));

        $this->assertFalse($file->fresh()->trashed(), 'T-FILE-021: the file can be restored from the bin');
        $this->assertTrue(
            FileVersion::query()->where('file_id', $file->id)->count() === 2,
            'T-FILE-021: the restore brings back both versions'
        );
    }

    /**
     * Put the user in a role, in the real `user_roles` table.
     *
     * Not a stub and not a magic property: the resolver asks
     * $user->roles()->whereKey($id)->exists(), so the test has to create the row
     * that query looks for. Anything less would be testing a different code path
     * than production.
     */
    private function attachRole(User $user, int $roleId): void
    {
        /* roles.title is the Persian label and is NOT NULL; roles.code is the
         * machine name. Guessing `name` produced a constraint violation, which is
         * the schema doing its job. */
        $role = \App\Models\Role::query()->create([
            'code' => 'role_' . $roleId . '_' . bin2hex(random_bytes(3)),
            'title' => 'نقش ' . $roleId,
        ]);

        \Illuminate\Support\Facades\DB::table('user_roles')->insert([
            'user_id' => $user->id,
            'role_id' => $role->id,
        ]);

        /* The grant below names role 7; make the created role BE 7 by granting
         * against its real id instead of guessing. */
        $this->lastRoleId = (int) $role->id;
    }

    private int $lastRoleId = 0;

    private function roleGrantApplies(User $user, int $roleId): bool
    {
        /* Ask the same predicate the resolver uses, so the precondition and the
         * assertion cannot drift apart. */
        $grant = new FilePermission([
            'subject_type' => 'role',
            'subject_id' => $roleId,
            'capability' => FileCapability::VIEW,
            'allow' => true,
        ]);

        $method = new \ReflectionMethod($this->permissions, 'appliesTo');
        $method->setAccessible(true);

        return (bool) $method->invoke($this->permissions, $grant, $user);
    }
}
