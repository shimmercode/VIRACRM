<?php

/**
 * DEVELOPMENT ONLY — run one artisan command against a throwaway database.
 *
 * Used to prove a migration's up, down and re-up without ever pointing at
 * database/database.sqlite. The database path is a required argument; there is
 * no default, so a missing argument cannot silently fall back to the shared
 * file.
 *
 *   php tools/checks/migration-probe.php <db-path> <artisan args...>
 *
 * It refuses to run against the shared development database, against any path
 * that already exists outside a scratch directory, and against anything that is
 * not a plain file path.
 */

if ($argc < 3) {
    fwrite(STDERR, "usage: migration-probe.php <db-path> <artisan args...>\n");
    exit(2);
}

$dbPath = $argv[1];
$artisan = array_slice($argv, 2);

$root = dirname(__DIR__, 2);
$shared = $root . '/database/database.sqlite';

/*
 * Resolve the path LEXICALLY, before touching the filesystem.
 *
 * This guard used to be built on realpath(). realpath() returns false for a path
 * that does not exist — and `database/database.sqlite` does not exist in this
 * checkout, by policy. So the guard read:
 *
 *     if ($real !== false && (...)) { refuse; }
 *
 * and with $real === false it never refused anything. Pointed at the shared
 * database it ran `migrate` instead, created the file, and printed
 * "Preparing database." The suite then failed T-MS-01 — intermittently, because
 * on the run before, the file had briefly existed and the guard had worked.
 *
 * A guard whose correctness depends on the absence of the thing it protects is
 * not a guard. Collapsing the path textually means the check holds whether or
 * not the file is there, which is the only way it can be relied on.
 */
function canonical_path(string $path): string
{
    if (! str_starts_with($path, '/')) {
        $path = getcwd() . '/' . $path;
    }

    $out = [];

    foreach (explode('/', $path) as $segment) {
        if ($segment === '' || $segment === '.') {
            continue;
        }

        if ($segment === '..') {
            // Never climb above the filesystem root.
            array_pop($out);

            continue;
        }

        $out[] = $segment;
    }

    return '/' . implode('/', $out);
}

$target = canonical_path($dbPath);
$protected = canonical_path($shared);

// Also compare by device+inode when both files happen to exist: a hard link or
// a bind mount reaches the same bytes under a different name, and lexical
// comparison alone cannot see that.
$sameFile = false;

if (file_exists($target) && file_exists($protected)) {
    $a = @stat($target);
    $b = @stat($protected);

    $sameFile = $a !== false && $b !== false
        && $a['dev'] === $b['dev'] && $a['ino'] === $b['ino'];
}

if ($target === $protected || $sameFile) {
    fwrite(STDERR, "refusing to run a migration against the shared database\n");
    exit(3);
}

/*
 * Scratch directories only. The target may not exist yet — a fresh migration
 * database is the whole point — so resolve the parent directory and compare that
 * instead of string-matching the raw argument, which fails on a relative path.
 */
$absolute = str_starts_with($dbPath, '/') ? $dbPath : getcwd() . '/' . $dbPath;

// Resolve . and .. segment by segment. A blanket str_replace on '/.' would eat
// the dot in '/.arena/' — which is exactly the directory this is meant to allow.
$segments = [];
foreach (explode('/', $absolute) as $segment) {
    if ($segment === '' || $segment === '.') {
        continue;
    }
    if ($segment === '..') {
        array_pop($segments);

        continue;
    }
    $segments[] = $segment;
}
$absolute = '/' . implode('/', $segments);

$scratch = false;
foreach ([$root . '/.arena/', '/tmp/'] as $prefix) {
    if (str_starts_with($absolute, $prefix)) {
        $scratch = true;

        break;
    }
}

if (! $scratch) {
    fwrite(STDERR, "refusing to run against {$dbPath} ({$absolute}): only .arena/ or /tmp/ paths are allowed\n");
    exit(3);
}

// Only migration-related commands. This is not a general artisan runner.
$allowed = ['migrate', 'migrate:rollback', 'migrate:status', 'migrate:fresh', 'migrate:reset'];
if (! in_array($artisan[0] ?? '', $allowed, true)) {
    fwrite(STDERR, "only these commands are allowed: " . implode(', ', $allowed) . "\n");
    exit(2);
}

putenv('DB_DATABASE=' . $dbPath);
$_ENV['DB_DATABASE'] = $dbPath;
$_SERVER['DB_DATABASE'] = $dbPath;
putenv('DB_CONNECTION=sqlite');
$_ENV['DB_CONNECTION'] = 'sqlite';
$_SERVER['DB_CONNECTION'] = 'sqlite';

require $root . '/vendor/autoload.php';

$app = require $root . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);

$kernel->bootstrap();

// Confirm the override actually took effect before anything can write.
$configured = (string) config('database.connections.sqlite.database');
if ($configured !== $dbPath) {
    fwrite(STDERR, "DB_DATABASE override did not take: config says {$configured}\n");
    exit(4);
}

$command = $artisan[0];
$params = ['--force' => true];

// Roll back exactly one step: this harness exists to exercise one migration's
// up and down, not to unwind the whole history.
if ($command === 'migrate:rollback') {
    $params['--step'] = 1;
}

/*
 * Catch it here rather than letting the console render it: php-wasm has no
 * ext-intl, and Symfony's console Helper::width() fatals on "Class Normalizer
 * not found" while formatting the message — which hides the actual SQL error
 * behind an environment crash.
 */
try {
    $exit = $kernel->call($command, $params);
    echo $kernel->output();
} catch (Throwable $e) {
    echo 'MIGRATION FAILED: ' . get_class($e) . ': ' . $e->getMessage() . "\n";
    $exit = 1;
}

exit($exit);
