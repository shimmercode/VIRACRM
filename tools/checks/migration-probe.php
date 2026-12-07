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

/*
 * A SYMLINK MUST NOT BE A WAY AROUND THE GUARD.
 *
 * The dev/ino comparison above resolves symlinks because stat() follows them,
 * so a link to the shared file is already refused. This adds the case the
 * comparison cannot cover: a symlink pointing somewhere that does not exist
 * yet, or a path whose final component is a link to a scratch file. Both are
 * refused outright rather than reasoned about.
 */
if (is_link($dbPath)) {
    fwrite(STDERR, "refusing to run against a symlink: {$dbPath}\n");
    exit(3);
}

$parentDir = dirname($absolute);
if (is_link($parentDir)) {
    fwrite(STDERR, "refusing to run inside a symlinked directory: {$parentDir}\n");
    exit(3);
}

/*
 * Only migration-related commands. This is not a general artisan runner.
 *
 * `db:wipe` and `migrate:refresh` were missing, which meant the two commands
 * most capable of destroying a database could not be exercised by any test —
 * the guard for them existed but was never proven. They are here now, and the
 * C-4 preflight above them is what decides whether they are allowed to run.
 */
$allowed = [
    'migrate',
    'migrate:rollback',
    'migrate:status',
    'migrate:fresh',
    'migrate:refresh',
    'migrate:reset',
    'db:wipe',
    'vira:migration-status',
];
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

/*
 * `--force` only suppresses the interactive confirmation, and only the
 * destructive commands define it. Passing it to `migrate:status` is an
 * InvalidOptionException — which the old code reported as a MIGRATION FAILED
 * line, indistinguishable from a real refusal if a caller only greps for the
 * exit code.
 */
$params = in_array($command, ['migrate:status', 'vira:migration-status'], true) ? [] : ['--force' => true];

/*
 * EVERY OPTION THE CALLER PASSED IS FORWARDED.
 *
 * This used to forward only `--allow-migration` and `--allow-nonce`, and to
 * inject `--step=1` into every rollback. Together those two decisions made the
 * probe unable to test what it was built to test:
 *
 *   - `--step=19` was dropped on the floor, so a rollback the guard should have
 *     refused ran as a one-step rollback of the only unrestricted migration in
 *     the batch, and the probe reported exit 0.
 *   - the injected `--step=1` meant no rollback through the probe ever reached
 *     the blocked migration, so five rounds of "rollback is gated" evidence were
 *     evidence about a one-step rollback only.
 *
 * A harness that rewrites the command it is given is not testing the command.
 * Nothing is injected now except `--force`, which only suppresses the
 * interactive confirmation and cannot change which migrations are targets.
 */
foreach (array_slice($artisan, 1) as $arg) {
    if (! str_starts_with($arg, '--')) {
        continue;
    }

    $body = substr($arg, 2);

    if (! str_contains($body, '=')) {
        // A bare flag such as --pretend.
        $params['--' . $body] = true;

        continue;
    }

    [$key, $value] = explode('=', $body, 2);
    $params['--' . $key] = $value;
}

/*
 * Catch it here rather than letting the console render it: php-wasm has no
 * ext-intl, and Symfony's console Helper::width() fatals on "Class Normalizer
 * not found" while formatting the message — which hides the actual SQL error
 * behind an environment crash.
 */
$exit = 1;

try {
    $exit = $kernel->call($command, $params);
    echo $kernel->output();

    /*
     * A security exception thrown by the guard must never be swallowed into a
     * "successful" exit code. The migrator catches nothing, so a throw leaves
     * $kernel->call() via the exception below. What it does NOT do is stop a
     * command that returned 0 while printing a refusal — so the output is
     * checked too, and a refusal forces a non-zero exit.
     */
    if (str_contains((string) $kernel->output(), 'BlockedMigrationException')) {
        fwrite(STDERR, "guard refused the operation — forcing a non-zero exit\n");
        $exit = 1;
    }
} catch (Throwable $e) {
    $name = (new ReflectionClass($e))->getShortName();

    echo "MIGRATION FAILED: {$name}: {$e->getMessage()}\n";

    /* A refusal is exit 1, not 0. Nothing here may look like success. */
    $exit = $e instanceof \App\Support\Migrations\BlockedMigrationException ? 1 : 1;
}

exit($exit);
