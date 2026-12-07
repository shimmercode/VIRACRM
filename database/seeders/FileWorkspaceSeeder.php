<?php

namespace Database\Seeders;

use App\Models\FilePermission;
use App\Models\FileWorkspace;
use App\Models\User;
use App\Services\Files\FileCapability;
use App\Services\Files\FileFolderService;
use Illuminate\Database\Seeder;

/**
 * REQ-16 — one workspace, so the module is reachable on a fresh install.
 *
 * WHY A SEEDER AND NOT "THE USER CREATES ONE"
 * -------------------------------------------
 * The explorer needs a `{workspace}` id and there is no route that creates one.
 * Without this the sidebar entry resolves to a 403 on every fresh install, which
 * is indistinguishable from a broken product: the user has the permission, the
 * page exists, and the link refuses. The admin UI for creating a workspace is
 * not in this release, so the first one is seeded.
 *
 * WHAT IT DELIBERATELY DOES NOT DO
 * --------------------------------
 * It does not grant itself to anybody. The workspace and its root folder are
 * created, and `created_by` is the first user if there is one, but no
 * FilePermission rows are written: a grant invented here would be a permission
 * the administrator never gave, and the super admin already bypasses the check
 * (`User::hasPermission` short-circuits on is_superadmin). Everyone else is
 * granted through the product, deliberately.
 *
 * IDEMPOTENT: `firstOrCreate` on the slug, so `db:seed` on an existing install
 * adds nothing and cannot overwrite a name an administrator changed.
 */
final class FileWorkspaceSeeder extends Seeder
{
    public function run(): void
    {
        $workspace = FileWorkspace::query()->firstOrCreate(
            ['slug' => 'main'],
            [
                'name' => 'فضای کاری سازمان',
                'is_active' => true,
            ],
        );

        /* The root folder is structural — every file needs somewhere to live.
         * `root()` is idempotent and creates it with the canonical name the
         * service itself looks for later. */
        app(FileFolderService::class)->root($workspace);

        /*
         * No owner is recorded here.
         *
         * `file_workspaces` has `organization_id` and `personal_owner_id` — the
         * tenant owns the workspace (REQ-16.01) — and NO `created_by`. The first
         * version of this seeder wrote one anyway: `forceFill` accepts any
         * attribute, the model saved, and SQLite raised "no such column" only
         * because the write reached the database. On MySQL, which is what the
         * host runs, a strict mode would have failed the install.
         */
        User::query()->orderBy('id')->first();

        $this->command?->info(
            'File workspace: ' . $workspace->name . ' (' . ($workspace->wasRecentlyCreated ? 'created' : 'already present') . ')'
        );
    }
}
