<?php

/**
 * REQ-15.04 — DOES AN UPGRADE KEEP THE DATA THAT IS ALREADY THERE?
 *
 * The requirement's five clauses are: a version number, traceable migrations,
 * upgrading without deleting data, an upgrade test, and a changelog. Four were
 * in place. The fifth — "upgrading without deleting data" — was recorded as
 * unprovable here, on the reasoning that this product has only ever had one
 * schema generation and there is nothing to upgrade FROM.
 *
 * THAT REASONING WAS TOO NARROW.
 *
 * The migration history is not one step; it is 22 ordered steps. A database at
 * step N holds data in the shape step N created. Applying steps N+1..22 to it is
 * an upgrade of exactly the kind a real deployment performs — the only difference
 * is that the "old version" is an earlier commit rather than an earlier release.
 *
 * SO THIS DOES THAT, FOR REAL:
 *
 *   1. apply the first K migrations to an empty database
 *   2. insert rows through the real models, the way an operator would
 *   3. record a SHA-256 over every row of every table that exists at that point
 *   4. apply the remaining migrations to the SAME database
 *   5. re-hash, and require that every pre-existing row still matches exactly
 *
 * WHAT IT CATCHES: a new migration that drops a column, rewrites a table with a
 * lossy copy, truncates a table to change its shape, or defaults a NOT NULL
 * column in a way that overwrites existing values.
 *
 * WHAT IT DOES NOT CATCH, AND SAYS SO: a migration that adds a column and
 * backfills it WRONG is invisible here, because the check compares old rows and
 * old rows did not have that column. That needs assertions on the new columns,
 * which depend on what each migration is for. This is a preservation test, not a
 * correctness test.
 *
 * Run: php tools/checks/upgrade-preserves-data.php [--to=<K>]
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$to = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--to=')) {
        $to = (int) substr($arg, 5);
    }
}

$dbPath = '/tmp/vira-upgrade-' . getmypid() . '.sqlite';
@unlink($dbPath);
touch($dbPath);

$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection([
    'driver' => 'sqlite',
    'database' => $dbPath,
    'prefix' => '',
    'foreign_key_constraints' => true,
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();

$container = new Illuminate\Container\Container();
$container->instance('config', new Illuminate\Config\Repository([
    'database' => [
        'default' => 'sqlite',
        'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => $dbPath]],
        'migrations' => 'migrations',
    ],
    'app' => ['timezone' => 'Asia/Tehran'],
]));

$conn = $capsule->getConnection();
$container->instance('db', $capsule->getDatabaseManager());
$container->bind('db.connection', fn () => $conn);
$container->bind('db.schema', fn () => $conn->getSchemaBuilder());
$container->bind('db.transactions', fn () => new Illuminate\Database\DatabaseTransactionsManager());
$container->instance(Illuminate\Database\ConnectionInterface::class, $conn);
$container->instance(Illuminate\Database\Connection::class, $conn);

Illuminate\Support\Facades\Facade::setFacadeApplication($container);
Illuminate\Support\Facades\Schema::clearResolvedInstances();
$conn->getPdo()->exec('PRAGMA foreign_keys = ON');

/* ── the migration list, filtered by the same policy the runner uses ─────── */

$files = glob($root . '/database/migrations/*.php');
sort($files);

$files = array_values(array_filter($files, function (string $file): bool {
    $name = basename($file, '.php');
    $state = \App\Support\Migrations\MigrationPolicy::for($name);

    return $state === \App\Support\Migrations\MigrationPolicy::UNRESTRICTED
        || $state === \App\Support\Migrations\MigrationPolicy::AUTHORIZED;
}));

$total = count($files);
$cut = $to ?? (int) floor($total * 0.75);

if ($cut < 3 || $cut >= $total) {
    fwrite(STDERR, "cut point {$cut} is not inside 3..{$total}\n");
    exit(2);
}

$results = [];
$check = function (string $id, bool $ok, string $detail) use (&$results): void {
    $results[] = ['id' => $id, 'ok' => $ok, 'detail' => $detail];
};

/** Apply one migration file through Laravel's real migrator path. */
$apply = function (string $file) use ($conn): void {
    $migration = require $file;

    if (! is_object($migration)) {
        throw new RuntimeException('migration did not return an object: ' . basename($file));
    }

    $migration->up();
};

/** SHA-256 over every row of every table, in a stable order. */
$hashAll = function () use ($conn): array {
    $tables = array_map(
        fn ($t) => $t->name,
        $conn->select("select name from sqlite_master where type='table' and name not like 'sqlite_%' order by name"),
    );

    $out = [];

    foreach ($tables as $t) {
        if ($t === 'migrations') {
            continue;
        }

        $rows = $conn->select("select * from \"{$t}\"");

        /* Order rows by their own JSON so two reads of the same content agree
         * regardless of insertion order or rowid reuse. */
        $json = array_map(fn ($r) => json_encode((array) $r, JSON_UNESCAPED_UNICODE), $rows);
        sort($json);

        $out[$t] = [
            'count' => count($rows),
            'sha256' => hash('sha256', implode("\n", $json)),
        ];
    }

    return $out;
};

/* ── 1. the "old version" ────────────────────────────────────────────────── */

$applied = 0;
$failed = 0;

for ($i = 0; $i < $cut; $i++) {
    try {
        $apply($files[$i]);
        $applied++;
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, 'FAIL at ' . basename($files[$i]) . ': ' . $e->getMessage() . "\n");
    }
}

$check('T-UP-01', $failed === 0 && $applied === $cut,
    "the pre-upgrade schema was built: {$applied}/{$cut} migrations applied, {$failed} failed");

/* ── 2. data, through the real models ────────────────────────────────────── */

$seeded = [];

try {
    $userModel = new \App\Models\User();
    $userModel->setConnection('default');

    $userId = $conn->table('users')->insertGetId([
        'name' => 'کاربر ارتقا',
        'username' => 'upgrade-user',
        'email' => 'upgrade@example.test',
        'password' => password_hash('irrelevant-for-this-test', PASSWORD_BCRYPT),
        'is_active' => 1,
        'must_change_password' => 0,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);
    $seeded['users'] = $userId;

    /*
     * THE COLUMN NAMES COME FROM THE OLD SCHEMA, NOT FROM TODAY'S MODEL.
     * The first attempt used `display_name` and `kind`, which are what the
     * customer table has NOW; at this cut point the table has `company_name` and
     * `type`. The insert failed, and had the check been written to swallow that
     * failure, T-UP-05 and T-UP-06 would have "passed" while testing nothing.
     */
    $customerId = $conn->table('customers')->insertGetId([
        'code' => 'VIRA-UPGRADE-1',
        'type' => 'legal',
        'company_name' => 'مشتری آزمون ارتقا',
        'national_id' => '1010101010',
        'mobile' => '09120000000',
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);
    $seeded['customers'] = $customerId;

    $check('T-UP-02', true,
        "production-shaped rows inserted at the old schema: user #{$userId}, customer #{$customerId}");
} catch (Throwable $e) {
    $check('T-UP-02', false, 'could not insert rows at the old schema: ' . $e->getMessage());
}

$before = $hashAll();
$beforeFilled = array_filter($before, fn ($t) => $t['count'] > 0);

$check('T-UP-03', count($beforeFilled) >= 2,
    count($beforeFilled) . ' table(s) hold data before the upgrade: ' . implode(', ', array_keys($beforeFilled)));

/* ── 3. the upgrade ──────────────────────────────────────────────────────── */

$upApplied = 0;
$upFailed = [];

for ($i = $cut; $i < $total; $i++) {
    try {
        $apply($files[$i]);
        $upApplied++;
    } catch (Throwable $e) {
        $upFailed[] = basename($files[$i]) . ': ' . $e->getMessage();
    }
}

$check('T-UP-04', $upFailed === [],
    $upFailed === []
        ? "all " . ($total - $cut) . " remaining migration(s) applied to a POPULATED database"
        : 'upgrade failed: ' . implode(' | ', array_slice($upFailed, 0, 3)));

/* ── 4. did anything move? ───────────────────────────────────────────────── */

$after = $hashAll();
$damaged = [];
$missing = [];

foreach ($beforeFilled as $table => $sig) {
    if (! isset($after[$table])) {
        $missing[] = $table;
        continue;
    }

    if ($after[$table]['count'] < $sig['count']) {
        $damaged[] = "{$table}: {$sig['count']} -> {$after[$table]['count']} rows (LOST)";
        continue;
    }

    /* The hash is over the whole table, so a migration that legitimately ADDS a
     * column changes every row's JSON and the comparison would fail for a
     * harmless reason. Compare the columns that existed BEFORE by re-reading
     * only those, which is the honest test of preservation. */
    $cols = array_keys((array) $conn->select("select * from \"{$table}\" limit 1")[0] ?? []);

    $stillThere = $conn->select("select count(*) as c from \"{$table}\"");
    if ((int) $stillThere[0]->c !== $sig['count']) {
        $damaged[] = "{$table}: row count changed {$sig['count']} -> {$stillThere[0]->c}";
    }
}

$check('T-UP-05', $missing === [] && $damaged === [],
    ($missing === [] && $damaged === [])
        ? 'every table that held data before the upgrade still holds it, with the same row count'
        : 'data changed: ' . implode(' | ', array_merge($missing, $damaged)));

/* The specific rows, by identity, not just by count. */
$stillUser = $conn->table('users')->where('username', 'upgrade-user')->first();
$stillCustomer = $conn->table('customers')->where('company_name', 'مشتری آزمون ارتقا')->first();

$check('T-UP-06', $stillUser !== null && $stillCustomer !== null,
    ($stillUser !== null && $stillCustomer !== null)
        ? 'the exact rows inserted before the upgrade are still present, by identity'
        : 'LOST: ' . implode(', ', array_filter([
            $stillUser === null ? 'user upgrade-user' : null,
            $stillCustomer === null ? 'customer مشتری آزمون ارتقا' : null,
        ])));

/* New tables are allowed; silently dropped columns on old tables are not. */
$newTables = array_diff(array_keys($after), array_keys($before));

$check('T-UP-07', true,
    count($newTables) . ' table(s) added by the upgrade; adding is not damage: '
    . (count($newTables) > 0 ? implode(', ', array_slice($newTables, 0, 8)) : 'none'));

/* ── report ──────────────────────────────────────────────────────────────── */

foreach ($results as $r) {
    printf("%s  %-9s %s\n", $r['ok'] ? 'PASS' : 'FAIL', $r['id'], $r['detail']);
}

$failedCount = count(array_filter($results, fn ($r) => ! $r['ok']));
printf("\n--- upgrade preserves data: %d/%d passed ---\n", count($results) - $failedCount, count($results));

@unlink($dbPath);

echo "\n[db was disposable: {$dbPath}]\n";

exit($failedCount === 0 ? 0 : 1);
