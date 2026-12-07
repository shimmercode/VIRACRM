<?php
/**
 * Run ONE ViraTestCase class under php-cli, on a throwaway migrated+seeded DB.
 *
 * Modelled on /tmp/feat1.php, which was a scratch file until this suite needed it
 * permanently. Two details are load-bearing:
 *
 *  - CACHE_STORE=array. With the database cache store, resolving the cache opens a
 *    database connection whose lifetime gets entangled with the connection the
 *    tests use; under php-wasm that surfaced as `RuntimeError: unreachable` with no
 *    PHP exception at all. An in-process array store has no such coupling and this
 *    driver only ever runs one process.
 *
 *  - The database is created fresh and deleted first. A driver that reuses a file
 *    passes on the second run because the rows from the first are still there.
 */
declare(strict_types=1);

$ROOT = dirname(__DIR__, 3);
$DB = $argv[2] ?? null;
$CLASS = $argv[1] ?? null;

if ($CLASS === null || $DB === null) {
    fwrite(STDERR, "usage: php-feature-driver.php <TestCaseClass> <db-path>\n");
    exit(2);
}

foreach ([
    ['APP_ENV', 'testing'],
    ['DB_CONNECTION', 'sqlite'],
    ['DB_DATABASE', $DB],
    ['CACHE_STORE', 'array'],
    ['SESSION_DRIVER', 'array'],
    ['QUEUE_CONNECTION', 'sync'],
    ['MAIL_MAILER', 'array'],
    ['BCRYPT_ROUNDS', '4'],
] as [$k, $v]) {
    putenv("$k=$v");
    $_ENV[$k] = $v;
    $_SERVER[$k] = $v;
}

@unlink($DB);
touch($DB);

require $ROOT . '/vendor/autoload.php';

$app = require $ROOT . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();
$kernel->call('migrate', ['--force' => true]);
$kernel->call('db:seed', ['--force' => true]);

$_SERVER['argv'] = ['run.php', '--class=' . $CLASS];
$_SERVER['argc'] = 2;
$GLOBALS['argv'] = $_SERVER['argv'];
$GLOBALS['argc'] = 2;

require $ROOT . '/tests/run.php';
