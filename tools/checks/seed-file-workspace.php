<?php
/**
 * Seed one workspace with a root and a destination folder using the REAL models,
 * so the stored paths match what production writes.
 */
$root = '/home/user/VIRACRM';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $argv[1]]);

$ws = App\Models\FileWorkspace::query()->create([
    'name' => 'فضای آزمون', 'slug' => 'ws-'.bin2hex(random_bytes(4)), 'is_active' => true,
]);
$admin = App\Models\User::query()->where('username', 'admin')->firstOrFail();

$svc = app(App\Services\Files\FileFolderService::class);
$rootFolder = $svc->root($ws);
$dest = $svc->create($ws, $rootFolder->id, 'مقصد', $admin);

$allCaps = ['view','upload','download','delete','rename','move','restore','version_view','version_restore','lock','lock_force','permission_manage','share','copy','preview','edit_content','activity_view','retention_manage'];

foreach ($allCaps as $cap) {
    App\Models\FilePermission::query()->create([
        'folder_id' => $rootFolder->id, 'subject_type' => 'user', 'subject_id' => $admin->id,
        'capability' => $cap, 'allow' => true,
    ]);
}

/*
 * A SECOND OPERATOR, WITH THE SAME GRANTS.
 *
 * Lock contention is only real if two different people hold the same capability.
 * The first version of the flow faked this with an UPDATE against `file_locks`,
 * which the harness refuses — and it was right to: an assertion that rewrites the
 * row it is about to observe proves nothing about the lock, only about SQL.
 *
 * This user logs in over HTTP and holds a lock through the product's own route.
 */
$second = App\Models\User::query()->firstOrCreate(
    ['username' => App\Services\Files\SecondOperatorFixture::USERNAME],
    [
        'name' => 'اپراتور دوم',
        'email' => 'operator2@example.test',
        'password' => Illuminate\Support\Facades\Hash::make(App\Services\Files\SecondOperatorFixture::PASSWORD),
        'is_active' => true,
        'must_change_password' => false,
    ],
);

/*
 * The module gate is a ROLE permission, and the folder gate is a FilePermission.
 * Both have to be present: the role decides whether the request is allowed to
 * reach the controller at all, and the folder grant decides whether this
 * particular file is the user's to act on. A second operator seeded with only
 * one of the two would fail for the wrong reason.
 */
$managerRole = App\Models\Role::query()->where('code', 'manager')->first();
if ($managerRole !== null) {
    $second->roles()->syncWithoutDetaching([$managerRole->id]);
}

foreach ($allCaps as $cap) {
    App\Models\FilePermission::query()->create([
        'folder_id' => $rootFolder->id, 'subject_type' => 'user', 'subject_id' => $second->id,
        'capability' => $cap, 'allow' => true,
    ]);
}

/*
 * A THIRD USER, WITH NOTHING.
 *
 * `operator2` exists to prove contention; this one exists to prove denial. It
 * holds no FilePermission row and no role, so every capability walk must end in
 * "no verdict" and therefore in deny. Without an account like this, a listing
 * that filtered by nothing at all would still pass every test above — the only
 * user in the flow had every grant.
 */
$outsider = App\Models\User::query()->firstOrCreate(
    ['username' => 'outsider'],
    [
        'name' => 'کاربر بدون دسترسی',
        'email' => 'outsider@example.test',
        'password' => Illuminate\Support\Facades\Hash::make(App\Services\Files\SecondOperatorFixture::OUTSIDER_PASSWORD),
        'is_active' => true,
        'must_change_password' => false,
    ],
);

echo json_encode([
  'outsider' => $outsider->id,
  'outsider_user' => $outsider->username,
  'outsider_password' => App\Services\Files\SecondOperatorFixture::OUTSIDER_PASSWORD,
  'ws' => $ws->id,
  'root' => $rootFolder->id,
  'root_path' => $rootFolder->fresh()->path,
  'dest' => $dest->id,
  'dest_path' => $dest->fresh()->path,
  'second' => $second->id,
  'second_user' => $second->username,
  'second_password' => App\Services\Files\SecondOperatorFixture::PASSWORD,
]), "\n";
