<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\User;
use App\Services\Files\AttachmentService;
use App\Services\Files\FileRejected;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * WP-3 — REQ-06.05, 04.07, 06.10, 05.14.
 *
 * WHAT THESE ASSERTIONS ARE FOR
 * -----------------------------
 * `attachments` had a table, a model, a `$fillable` list and a foreign key from
 * `contract_files`, and not one line of code wrote to any of it. Zero rows. A
 * test that only checked the model exists would have passed against that code
 * for a year.
 *
 * So every assertion here is about BYTES ON DISK and ROWS IN A TABLE, and about
 * the refusals — because a storage feature is defined by what it will not store.
 */
final class AttachmentStorageTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private string $diskRoot = '';

    private function boot(string $name): void
    {
        $this->harness = DatabaseHarness::boot('wp3-' . $name)->migrate();

        /*
         * A private temporary disk per test.
         *
         * NOT Storage::fake(): that helper calls storage_path(), which needs the
         * full application container, and this harness boots only Capsule +
         * Eloquent. Repointing the disk at a temp directory gives the same
         * isolation without dragging the framework in — and it is what the
         * service actually uses, so the test exercises the real code path
         * rather than a mock of it.
         */
        // The harness binds a temp-rooted `local` disk per test; keep its path
        // so assertions can talk about the same place the service wrote to.
        $this->diskRoot = $this->harness->storageRoot;
    }

    private function makeUser(string $username = 'uploader'): User
    {
        return User::create([
            'name' => $username,
            'username' => $username,
            'password' => Hash::make('Secret-Passw0rd-123'),
            'is_superadmin' => true,
            'is_active' => true,
        ]);
    }

    private function pdf(string $name = 'contract.pdf', string $body = '%PDF-1.4 test content'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $body);
    }

    private function png(string $name = 'scan.png'): UploadedFile
    {
        // A real 1x1 PNG: the service calls getimagesize(), which a fake string
        // would fail, and that failure would be indistinguishable from the
        // rejection under test.
        $bytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        );

        return UploadedFile::fake()->createWithContent($name, $bytes);
    }

    // ── The happy path: bytes land, row lands ────────────────────────────

    public function runA_pdfIsStoredPrivately(): void
    {
        $this->boot('a');
        $user = $this->makeUser();

        $service = new AttachmentService;
        $attachment = $service->store($this->pdf(), ['category' => 'contracts'], $user);

        $this->assertTrue($attachment->id > 0, 'a row was created');
        $this->assertSame('application/pdf', $attachment->mime, 'sniffed as PDF');
        $this->assertSame('local', $attachment->disk, 'stored on the private disk, not public');
        $this->assertSame('contracts', $attachment->category);

        $this->assertTrue(
            Storage::disk('local')->exists($attachment->path),
            'the bytes are on the private disk',
        );

        $stored = Storage::disk('local')->get($attachment->path);
        $this->assertSame(hash('sha256', $stored), $attachment->sha256, 'sha256 matches the stored bytes');
        $this->assertSame(strlen($stored), (int) $attachment->size, 'size matches the stored bytes');

        $this->assertTrue(
            str_ends_with($attachment->path, '.pdf'),
            'extension comes from the sniffed type: ' . $attachment->path,
        );

        /*
         * The client's filename must not appear in the path — that is the
         * path-traversal foothold this design refuses to have. The CATEGORY
         * may: "contracts/…" says which flow stored it, which is the one
         * meaningful thing a directory listing can tell an operator.
         */
        $this->assertFalse(
            str_contains($attachment->path, 'contract.pdf'),
            'the original filename is not part of the path: ' . $attachment->path,
        );
    }

    public function runB_pathIsUuidBasedAndDated(): void
    {
        $this->boot('b');

        $attachment = (new AttachmentService)->store($this->pdf());

        // category/year/month/uuid.ext
        $parts = explode('/', $attachment->path);
        $this->assertSame(4, count($parts), 'path is category/yyyy/mm/file');
        $this->assertSame('general', $parts[0], 'default category');
        $this->assertSame(4, strlen($parts[1]), 'year');
        $this->assertSame(2, strlen($parts[2]), 'month');
        $this->assertTrue(
            (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-/', $parts[3]),
            'filename is a UUID, not a user-supplied name: ' . $parts[3],
        );
    }

    // ── Refusals — the part that matters ─────────────────────────────────

    public function runC_executableIsRefused(): void
    {
        $this->boot('c');

        $refused = [];

        // Content is PHP but the name says PDF. The sniffer reads content.
        foreach ([
            'evil.pdf' => "<?php system(\$_GET['c']); ?>",
            'shell.php' => '<?php echo "pwned"; ?>',
            'page.html' => '<script>alert(1)</script>',
            'vector.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
        ] as $name => $content) {
            $caught = false;

            try {
                (new AttachmentService)->store(UploadedFile::fake()->createWithContent($name, $content));
            } catch (FileRejected $e) {
                $caught = true;
            }

            $refused[$name] = $caught;
            $this->assertTrue($caught, "{$name} must be refused");
        }

        $this->assertSame([], Attachment::query()->get()->all(), 'nothing was written for any refusal');
    }

    public function runD_oversizeIsRefused(): void
    {
        $this->boot('d');

        $caught = false;

        try {
            // One kilobyte over the cap. The service checks size BEFORE it
            // sniffs content, so this exercises the size gate specifically.
            (new AttachmentService)->store(
                UploadedFile::fake()->create('big.pdf', (AttachmentService::MAX_BYTES / 1024) + 1, 'application/pdf'),
            );
        } catch (FileRejected $e) {
            $caught = str_contains($e->getMessage(), 'حد مجاز');
        }

        $this->assertTrue($caught, 'a file over the size cap is refused');
        $this->assertSame(0, Attachment::query()->count());
    }

    public function runE_fakePdfWithRightExtensionIsRefused(): void
    {
        $this->boot('e');

        // Magic bytes are the claim; content is not a PDF. The sniffer may call
        // this application/pdf, so the second check must catch it.
        $caught = false;

        try {
            (new AttachmentService)->store(
                UploadedFile::fake()->createWithContent('report.pdf', 'not a pdf at all, just text'),
            );
        } catch (FileRejected $e) {
            $caught = true;
        }

        $this->assertTrue($caught, 'content that is not a PDF is refused even when it claims to be');
        $this->assertSame(0, Attachment::query()->count());
    }

    // ── Header safety ────────────────────────────────────────────────────

    public function runF_filenameCannotInjectHeaders(): void
    {
        $this->boot('f');

        $service = new AttachmentService;

        $nasty = "report\r\nX-Injected: yes\0.php";
        $clean = $service->safeOriginalName($nasty);

        $this->assertFalse(str_contains($clean, "\r"), 'CR removed');
        $this->assertFalse(str_contains($clean, "\n"), 'LF removed');
        $this->assertFalse(str_contains($clean, "\0"), 'NUL removed');
        $this->assertFalse(str_starts_with($clean, '.'), 'leading dot removed');

        // A Persian name must survive intact — it is only encoded at response
        // time, never mangled at rest.
        $persian = 'قرارداد-امضاشده.pdf';
        $this->assertSame($persian, $service->safeOriginalName($persian), 'Persian name preserved');
    }

    // ── Transactional behaviour ──────────────────────────────────────────

    public function runG_failedInsertLeavesNoFile(): void
    {
        $this->boot('g');

        $before = count(Storage::disk('local')->allFiles());
        $service = new AttachmentService;

        // Force the insert to fail: a category longer than the column after
        // normalisation is impossible, so instead drop a NOT NULL column the
        // model writes. Simulating a genuine database failure is the point —
        // the guarantee is about what disk state a failure leaves behind.
        $this->harness->connection->statement(
            'CREATE TRIGGER block_attach BEFORE INSERT ON attachments BEGIN SELECT RAISE(ABORT, "blocked"); END;'
        );

        $threw = false;

        try {
            $service->store($this->pdf());
        } catch (\Throwable $e) {
            $threw = true;
        }

        $after = count(Storage::disk('local')->allFiles());

        $this->assertTrue($threw, 'the insert failure propagates');
        $this->assertSame($before, $after, 'no orphaned file was left behind');
        $this->assertSame(0, Attachment::query()->count(), 'no row exists');
    }

    // ── Orphan / dangling detection ──────────────────────────────────────

    public function runH_orphansAndDanglingAreDetected(): void
    {
        $this->boot('h');

        $service = new AttachmentService;
        $kept = $service->store($this->pdf());

        // An orphan: bytes with no row. This is what a crash between the write
        // and the insert produces.
        Storage::disk('local')->put('general/2020/01/orphan.pdf', 'orphan bytes');

        $orphans = $service->orphanedFiles();

        $this->assertSame(1, count($orphans), 'exactly one orphan found');
        $this->assertSame('general/2020/01/orphan.pdf', $orphans[0]);

        // A dangling row: the row exists, the bytes are gone.
        Storage::disk('local')->delete($kept->path);

        $dangling = $service->danglingRows();

        $this->assertSame([(int) $kept->id], $dangling, 'the row whose file vanished is reported');
    }

    // ── Soft delete keeps the bytes, hard delete removes them ────────────

    public function runI_softDeleteKeepsBytesHardDeleteRemovesThem(): void
    {
        $this->boot('i');

        $service = new AttachmentService;
        $attachment = $service->store($this->pdf());

        $service->delete($attachment);
        $this->assertTrue(
            Storage::disk('local')->exists($attachment->path),
            'a soft delete is reversible, so the bytes stay',
        );
        $this->assertSame(1, Attachment::withTrashed()->count(), 'the row is kept for the audit trail');
        $this->assertSame(0, Attachment::query()->count(), 'but it is not visible to the app');

        $trashed = Attachment::withTrashed()->first();
        $service->delete($trashed, true);

        $this->assertFalse(
            Storage::disk('local')->exists($attachment->path),
            'a hard delete removes the bytes: a recoverable record with no file is a lie',
        );
        $this->assertSame(0, Attachment::withTrashed()->count());
    }

    public function run(): void
    {
        $this->runA_pdfIsStoredPrivately();
        $this->runB_pathIsUuidBasedAndDated();
        $this->runC_executableIsRefused();
        $this->runD_oversizeIsRefused();
        $this->runE_fakePdfWithRightExtensionIsRefused();
        $this->runF_filenameCannotInjectHeaders();
        $this->runG_failedInsertLeavesNoFile();
        $this->runH_orphansAndDanglingAreDetected();
        $this->runI_softDeleteKeepsBytesHardDeleteRemovesThem();
    }
}
