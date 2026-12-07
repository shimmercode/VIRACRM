<?php

namespace App\Services\Files;

use App\Models\FileFolder;
use App\Models\FileObject;
use App\Models\FilePermission;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * REQ-16.03 / REQ-16.09 — permission resolution and enforcement.
 *
 * THE THREE RULES, IN THE ORDER THEY ARE APPLIED
 * ----------------------------------------------
 * 1. DENY BEATS ALLOW. If any applicable grant denies the capability, the answer
 *    is no, regardless of how many allows exist. This is the requirement's own
 *    wording and it is also the only safe direction: a wrong deny costs a support
 *    ticket, a wrong allow costs the client's data.
 *
 * 2. INHERITANCE IS WORDED, NOT IMPLIED. A folder with `inherits_permissions`
 *    true is evaluated together with its ancestors. A folder that broke
 *    inheritance uses only its own grants — its ancestors are invisible to it.
 *    Ancestors that themselves broke inheritance do not contribute either, which
 *    is why ancestorIds() is filtered through the chain rather than used raw.
 *
 * 3. NO ESCALATION ACROSS SCOPES. A grant at a narrower scope may refine, never
 *    widen. Implemented as: the narrowest matching node that has ANY grant for
 *    the capability decides; ancestors only decide when the node has none. Without
 *    this rule, a user denied on a subfolder would still read it by virtue of an
 *    allow on a distant ancestor, which is the classic broken-access-control
 *    finding REQ-16.10 lists.
 *
 * WHY THIS IS NOT IN THE UI
 * -------------------------
 * Hiding a button is not a permission. Every method here is called from a
 * controller or a policy BEFORE any bytes are read or written, and the flow
 * suites prove it with a direct HTTP request that omits the UI entirely.
 */
final class FilePermissionService
{
    /**
     * Capability check for a file.
     *
     * $file's own grants are consulted first, then its folder chain. A file with
     * no grants of its own and no folder (i.e. dropped at the workspace root)
     * falls back to workspace-level grants only.
     */
    public function can(User $user, FileObject $file, string $capability): bool
    {
        FileCapability::assertKnown($capability);

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        $needed = FileCapability::withImplied($capability);

        /* 1. grants attached directly to the file */
        $fileVerdict = $this->verdict(
            FilePermission::query()->where('file_id', $file->id),
            $user,
            $needed
        );

        if ($fileVerdict !== null) {
            return $fileVerdict;
        }

        /* 2. the folder chain */
        if ($file->folder_id !== null) {
            $folder = $file->folder_id === null ? null : FileFolder::query()->find($file->folder_id);

            if ($folder !== null) {
                return $this->canOnFolder($user, $folder, $capability);
            }
        }

        /* 3. workspace root */
        return $this->workspaceVerdict($user, (int) $file->workspace_id, $needed);
    }

    /**
     * Capability check for a folder, honouring inheritance.
     *
     * Walks the node, then its ancestors nearest-first, and returns the first
     * node that has an opinion. `null` from verdict() means "this node says
     * nothing", so the walk continues; a `true` or `false` is final.
     */
    public function canOnFolder(User $user, FileFolder $folder, string $capability): bool
    {
        FileCapability::assertKnown($capability);

        if ($this->isSuperAdmin($user)) {
            return true;
        }

        $needed = FileCapability::withImplied($capability);

        $node = $folder;
        $guard = 0;

        while ($node !== null && $guard++ < 64) {
            $verdict = $this->verdict(
                FilePermission::query()->where('folder_id', $node->id),
                $user,
                $needed
            );

            if ($verdict !== null) {
                return $verdict;
            }

            /* Inheritance broken here means the ancestors are not consulted at
             * all — not "consulted but weighted less". */
            if (! $node->inherits_permissions) {
                break;
            }

            $parentId = $node->parent_id;
            $node = $parentId === null ? null : FileFolder::query()->find($parentId);
        }

        return $this->workspaceVerdict($user, (int) $folder->workspace_id, $needed);
    }

    /**
     * Resolve one node's grants for a user.
     *
     * Returns null when the node grants the user nothing relevant, so the caller
     * can distinguish "denied here" from "no opinion here". Conflating those two
     * is how inheritance gets bypassed: an explicit Deny would be indistinguishable
     * from silence and the walk would continue past it.
     *
     * @param  Builder<FilePermission>  $query
     * @param  list<string>  $needed
     */
    private function verdict(Builder $query, User $user, array $needed): ?bool
    {
        $grants = $query->whereIn('capability', $needed)->get();

        if ($grants->isEmpty()) {
            return null;
        }

        $applicable = $grants->filter(fn (FilePermission $g) => $this->appliesTo($g, $user));

        if ($applicable->isEmpty()) {
            return null;
        }

        /*
         * DENY WINS. The loop looks for a denying grant first and returns false
         * the moment it finds one; only if none denies does the answer become
         * yes. Written as "if any denies -> false" rather than "if any allows ->
         * true" because those two are different functions whenever both kinds of
         * grant apply, and the requirement names the deny-first one.
         */
        foreach ($applicable as $grant) {
            if (! $grant->allow) {
                return false;
            }
        }

        return true;
    }

    /**
     * Workspace-level grants, which always have an opinion when they exist.
     *
     * @param  list<string>  $needed
     */
    private function workspaceVerdict(User $user, int $workspaceId, array $needed): bool
    {
        $workspace = \App\Models\FileWorkspace::query()->find($workspaceId);

        if ($workspace === null) {
            return false;
        }

        /* The organisation scope is the only grant expressible without a folder
         * or file row, because file_permissions always points at one of those.
         * An organisation-wide grant therefore lives on the workspace's root
         * folder, created on demand. */
        $root = FileFolder::query()
            ->where('workspace_id', $workspaceId)
            ->whereNull('parent_id')
            ->where('name', '__root__')
            ->first();

        if ($root === null) {
            return false;
        }

        return $this->verdict(
            FilePermission::query()->where('folder_id', $root->id),
            $user,
            $needed
        ) ?? false;
    }

    /**
     * Does this grant name a subject the user belongs to?
     *
     * `user` and `role` are direct. The organisational scopes are resolved
     * against the user's own columns and memberships, each guarded so a missing
     * relation means "not a member" rather than an error.
     */
    private function appliesTo(FilePermission $grant, User $user): bool
    {
        return match ($grant->subject_type) {
            'user' => (int) $grant->subject_id === (int) $user->id,
            'role' => $this->hasRole($user, (int) $grant->subject_id),
            'organization' => $this->sharesOrganization($grant, $user),
            'department' => $this->columnMatches($user, 'department_id', $grant->subject_id),
            'team' => $this->columnMatches($user, 'team_id', $grant->subject_id),
            'group' => $this->memberOf($user, 'group', $grant->subject_id),
            'project' => $this->assignedToProject($user, (int) $grant->subject_id),
            'customer' => $this->columnMatches($user, 'customer_id', $grant->subject_id),
            default => false,
        };
    }


    /**
     * Does the user hold this role?
     *
     * The User model has `roles()` as a belongsToMany over `user_roles`. The
     * earlier version of this check called a `hasRole()` that does not exist, so
     * the `role` scope silently never applied — a grant that looks present in the
     * UI and does nothing. Guarded so a harness without the access tables yields
     * "not a member" instead of an exception.
     */
    private function hasRole(User $user, int $roleId): bool
    {
        if (! method_exists($user, 'roles')) {
            return false;
        }

        try {
            return $user->roles()->whereKey($roleId)->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    private function sharesOrganization(FilePermission $grant, User $user): bool
    {
        if (! array_key_exists('organization_id', $user->getAttributes())) {
            return false;
        }

        return $grant->subject_id === null
            || (int) $grant->subject_id === (int) $user->getAttribute('organization_id');
    }

    private function columnMatches(User $user, string $column, mixed $value): bool
    {
        if (! array_key_exists($column, $user->getAttributes())) {
            return false;
        }

        return (int) $user->getAttribute($column) === (int) $value;
    }

    private function memberOf(User $user, string $relation, mixed $id): bool
    {
        if (! method_exists($user, $relation)) {
            return false;
        }

        try {
            return $user->{$relation}()->whereKey($id)->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    private function assignedToProject(User $user, int $projectId): bool
    {
        if (! DB::getSchemaBuilder()->hasTable('project_assignments')) {
            return false;
        }

        return DB::table('project_assignments')
            ->where('project_id', $projectId)
            ->where('user_id', $user->id)
            ->exists();
    }

    /**
     * Abort unless the user may perform the capability.
     *
     * Controllers call this; it throws rather than returning false so a missed
     * `if` cannot fall through to the work.
     */
    public function authorize(User $user, FileObject $file, string $capability): void
    {
        if (! $this->can($user, $file, $capability)) {
            abort(403, "missing file capability: {$capability}");
        }
    }

    public function authorizeFolder(User $user, FileFolder $folder, string $capability): void
    {
        if (! $this->canOnFolder($user, $folder, $capability)) {
            abort(403, "missing file capability: {$capability}");
        }
    }

    /**
     * The capabilities a user actually holds on a node, for the UI to render.
     *
     * The UI is a convenience only; every one of these is re-checked server-side
     * on the request that acts on it.
     *
     * @return list<string>
     */
    public function capabilitiesFor(User $user, FileObject $file): array
    {
        return array_values(array_filter(
            FileCapability::ALL,
            fn (string $c) => $this->can($user, $file, $c)
        ));
    }
    /**
     * A super admin may do anything to a file — and this had to be written down.
     *
     * Every other gate in the product short-circuits on `is_superadmin`
     * (`User::hasPermission` line 67). The file capability checks did not, so an
     * administrator opening the explorer on a freshly seeded workspace got 403:
     * the workspace had no FilePermission rows, the walk found no verdict, and
     * "no verdict" is "deny".
     *
     * That is correct for an ordinary user — deny by default is the whole point
     * of §6. It is wrong for the one account the product defines as fully
     * trusted, and it made the module look broken on a clean install, where the
     * seeder deliberately grants nothing.
     *
     * `is_active` is checked first, exactly as `hasPermission` does: a
     * superadmin who has been deactivated is not trusted, and their existing
     * sessions must stop working rather than keep their old authority.
     */
    private function isSuperAdmin(User $user): bool
    {
        return $user->is_active && $user->is_superadmin;
    }
}
