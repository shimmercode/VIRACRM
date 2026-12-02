<?php

/**
 * VIRA CRM — run migrations against SQLite (development / testing).
 *
 * Boots a minimal Laravel container with the Capsule manager so migrations run
 * through the real Schema builder, exactly as Laravel would run them. MySQL is
 * unavailable in this environment, so SQLite is used for tests; the migration
 * files themselves contain no SQLite-specific SQL and are portable.
 *
 * Usage:
 *   php tools/migrate.php --fresh           # drop and rebuild database/database.sqlite
 *   php tools/migrate.php                   # run pending migrations
 *   php tools/migrate.php --db=path/to.sqlite  # target another SQLite file
 */

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$dbPath = $root . '/database/database.sqlite';

// `--db=path` targets another SQLite file (the review database, a flow copy).
// Without it the tool would only ever migrate the default database, and every
// other environment would silently keep running on an old schema.
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--db=')) {
        $dbPath = substr($arg, 5);

        if (! str_starts_with($dbPath, '/')) {
            $dbPath = $root . '/' . $dbPath;
        }
    }
}

$fresh = in_array('--fresh', $argv, true);

if ($fresh && file_exists($dbPath)) {
    unlink($dbPath);
}

@mkdir(dirname($dbPath), 0777, true);
if (! file_exists($dbPath)) {
    touch($dbPath);
}

$capsule = new Illuminate\Database\Capsule\Manager();
$capsule->addConnection([
    'driver' => 'sqlite',
    'database' => $dbPath,
    'prefix' => '',
    'foreign_key_constraints' => true,
]);
$capsule->setAsGlobal();
$capsule->bootEloquent();

// Migrations use the Schema facade, and Illuminate\Support\Facades\Facade needs
// a container it can resolve 'db' and 'db.schema' from. Wire a real container
// rather than stubbing the facade, so the migrations run through Laravel's own
// code path (which is the whole point of running them here).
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

/*
 * OWNER DECISION C-4 — the customer_phones design is approved, but running its
 * migration requires separate, explicit owner authorization.
 *
 * This list is a hard guard, not a comment. On 2026-11-22 an unguarded run of
 * this tool applied it. No shared or production database was involved (the file
 * was created empty by this session), but the decision was violated all the same
 * and a rule that lives only in prose is a rule that gets broken again.
 *
 * To apply it: `php tools/migrate.php --authorize=customer_phones` and an owner
 * decision reference recorded in docs/OPEN_DECISIONS.md.
 */
const C4_GATED_MIGRATIONS = [
    'create_customer_phones_table' => 'customer_phones (owner decision C-4: design approved, migration requires separate authorization)',
];

$authorized = [];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--authorize=')) {
        $authorized[] = substr($arg, 12);
    }
}

$files = glob($root . '/database/migrations/*.php');
sort($files);

$skipped = [];

$files = array_values(array_filter($files, function (string $file) use (&$skipped, $authorized): bool {
    $name = basename($file, '.php');

    foreach (C4_GATED_MIGRATIONS as $token => $reason) {
        if (! str_contains($name, $token)) {
            continue;
        }

        foreach ($authorized as $grant) {
            if (str_contains($name, $grant)) {
                return true;
            }
        }

        $skipped[] = "{$name} — {$reason}";

        return false;
    }

    return true;
}));

$applied = 0;
$failed = 0;
$recorded = [];

/*
 * Write the ledger as we go.
 *
 * This tool used to build the schema and record nothing, so the database had no
 * `migrations` table at all. tools/checks/lib/flow-harness.mjs copies this
 * database into every flow, backfills the ledger from it, and then applies
 * whatever is NOT backfilled — with an empty ledger it re-applied all 17
 * migrations to an already-built schema and every flow died on
 * `table "cache" already exists`. One missing bookkeeping table turned into 40
 * suite failures that looked exactly like product defects.
 *
 * The ledger must be written BEFORE the migrations run, because the migrator in
 * the harness reads it from the copy, and after each file so a partial run is
 * still an accurate record of what exists.
 */
$ledger = $conn->select("SELECT name FROM sqlite_master WHERE type='table' AND name='migrations'");

if ($ledger === []) {
    $conn->statement('CREATE TABLE migrations (id integer primary key autoincrement, migration varchar not null, batch integer not null)');
}

/*
 * CONSULT THE LEDGER BEFORE RUNNING A FILE.
 *
 * The loop below used to call up() on every migration file every time, and insert
 * a ledger row for each one that returned without throwing. Most migrations are
 * written defensively (create-if-not-exists, add-column-if-missing) so they
 * "succeeded" against an already-built schema and appended a duplicate row.
 *
 * The damage was invisible for a long time because duplicates are harmless in
 * themselves - until database/database.sqlite carried 41 ledger rows for 17
 * migrations, and schema-dump, the docs and the acceptance report all disagreed
 * about how many migrations the product has. Nine copies of three rows.
 *
 * Laravel's own migrator checks the `migrations` table first; this tool now does
 * the same. A file that is already recorded is skipped rather than re-run.
 */
$alreadyApplied = [];

if ($ledger !== []) {
    foreach ($conn->select('SELECT migration FROM migrations') as $row) {
        $alreadyApplied[$row->migration] = true;
    }
}

$skippedApplied = 0;

foreach ($files as $file) {
    $name = basename($file, '.php');

    if (isset($alreadyApplied[$name])) {
        $skippedApplied++;
        continue;
    }

    try {
        $migration = require $file;
        $migration->up();
        $applied++;
        $recorded[] = $name;
        $conn->insert('INSERT INTO migrations (migration, batch) VALUES (?, 1)', [$name]);
        echo "  ok    {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "  FAIL  {$name}\n";
        echo '        ' . get_class($e) . ': ' . $e->getMessage() . "\n";
        echo '        at ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
}

$tables = array_map(
    fn ($row) => $row->name,
    $conn->select("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")
);
$indexes = $conn->select("SELECT name FROM sqlite_master WHERE type='index' AND name NOT LIKE 'sqlite_%'");

echo "\n" . str_repeat('─', 64) . "\n";
echo 'migrations: ' . count($files) . " ({$applied} ok, {$failed} failed, {$skippedApplied} already applied)\n";

if ($skipped !== []) {
    echo 'SKIPPED by owner decision (' . count($skipped) . "):\n";
    foreach ($skipped as $line) {
        echo "  --    {$line}\n";
    }
}
echo 'tables:     ' . count($tables) . "\n";
echo '  ' . implode(', ', $tables) . "\n";
echo 'indexes:    ' . count($indexes) . "\n";

exit($failed > 0 ? 1 : 0);
