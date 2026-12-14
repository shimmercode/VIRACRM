<?php
/**
 * Negative tests for the cPanel collector/verifier pair.
 *
 * WHAT THIS PROVES, AND WHY IT NEEDS ITS OWN FILE
 * -----------------------------------------------
 * The brief asks for proof that an incomplete or UNKNOWN result is not reported
 * as PASS. That is not a property of the happy path, so it cannot be shown by
 * running the collector once and looking at the output. It has to be attacked:
 * each test builds a deliberately broken bundle and asserts that the verifier
 * refuses it in the specific way it should.
 *
 * These run on any PHP with no dependencies, which is the same constraint the
 * host has.
 *
 * USAGE
 *   php tools/staging/cpanel/selftest.php
 *   exit 0 = every guard held; exit 1 = a guard has regressed
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    header('HTTP/1.1 403 Forbidden', true, 403);
    echo "CLI only.\n";
    exit(1);
}

$VERIFIER = __DIR__ . '/verify-evidence.php';
if (! is_file($VERIFIER)) {
    fwrite(STDERR, "verify-evidence.php not found beside this file\n");
    exit(1);
}

/* The verifier is a script, not a library, so it carries a guard: including it
   with VIRA_VERIFY_LIBRARY_ONLY defined gives us the functions and skips its
   CLI entry point.

   The first version of this file shelled out to a fresh `php` for every case.
   That is the more end-to-end check, and it is kept below as an optional stage,
   but it cannot be the only one: php-wasm has no proc_open, and a cPanel host
   may disable exec()/proc_open in disable_functions. If those are off, the
   negative tests must still run — they test the decision logic, which is the
   part that decides whether a gate is green. */
define('VIRA_VERIFY_LIBRARY_ONLY', true);
require $VERIFIER;

$php = PHP_BINARY !== '' ? PHP_BINARY : 'php';

/* Stage 2 is OPT-IN, not auto-detected.
 *
 * Auto-detection was tried and is not reliable in either direction:
 *   - php-wasm defines exec()/proc_open() but throws an uncatchable runtime
 *     error the moment they are called, so "the function exists" is not "it
 *     works";
 *   - conversely, a host may disable them via disable_functions, where
 *     function_exists() does report the truth.
 * Since a wrong guess kills the whole run (it did: 300s hang, no output, no
 * results), stage 2 runs only when the operator asks for it with --with-cli.
 * Stage 1 is the part that proves the verdicts, and it always runs. */
$wantCli = in_array('--with-cli', $argv ?? [], true)
    && function_exists('exec')
    && ! in_array('exec', array_map('trim', explode(',', (string) ini_get('disable_functions'))), true);
$tmp = sys_get_temp_dir() . '/vira-selftest-' . bin2hex(random_bytes(4));
@mkdir($tmp, 0700, true);

$cases = [];

/** Evaluate a bundle in-process. Same function the CLI calls. */
$run = static function (array $bundle): array {
    $r = verify($bundle);
    return ['exit' => $r['exit'], 'output' => implode("\n", $r['lines'])];
};

/** Base bundle with every probe the verifier can name, all PASS. */
$allPass = static function (): array {
    $ids = [
        'PG1-composer-present', 'PG1-composer-version', 'PG1-composer-validate',
        'PG1-composer-install-dry-run', 'PG1-composer-scripts',
        'PG1-post-autoload-dump', 'PG1-package-discover',
        'DB-config', 'DB-server-version', 'DB-server-supported', 'PG2-driver', 'DB-tables',
        'CRON-collector-invoked-by-cron', 'PG3-backup-ran', 'PG3-backup-fresh', 'PG3-scheduler-ran',
        'PG4-https-reachable', 'PG4-tls-certificate', 'PG4-http-redirect', 'PG4-hsts',
        'PG5-digest-matches',
        'REQ-12.07', 'REQ-12.08-timezone', 'REQ-10.09-retention',
        'REQ-13.02-.env', 'REQ-13.02-vendor/autoload.php', 'REQ-13.02-storage/logs/laravel.log',
        'REQ-13.02-composer.json', 'REQ-13.02-storage/installer.token',
        'PLATFORM-php-version', 'EXT-intl', 'EXT-intl-icu', 'EXT-intl-collation-fa',
        'EXT-pdo', 'EXT-pdo_mysql', 'EXT-mbstring', 'EXT-gd', 'EXT-zip', 'EXT-openssl',
        'EXT-fileinfo', 'EXT-json', 'EXT-tokenizer', 'EXT-ctype', 'EXT-curl',
        'ENV-app-env', 'ENV-app-debug', 'ENV-app-url', 'SECRET-independence',
        'SECRET-APP_KEY', 'SECRET-VIRA_CREDENTIAL_KEY', 'SECRET-VIRA_BACKUP_KEY', 'SECRET-VIRA_PDF_KEY',
        'INSTALLER-locked', 'INSTALLER-token-removed',
        'WRITABLE-storage/app', 'WRITABLE-storage/framework/cache', 'WRITABLE-storage/framework/sessions',
        'WRITABLE-storage/framework/views', 'WRITABLE-storage/logs', 'WRITABLE-bootstrap/cache',
        'APP-artisan-runs', 'APP-install-check',
        'PAGE-home', 'PAGE-login', 'PAGE-css',
        'DEPLOY-public-dir',
    ];
    $probes = [];
    foreach ($ids as $id) {
        $probes[] = ['id' => $id, 'status' => 'PASS', 'detail' => 'synthetic pass', 'group' => 'test'];
    }
    return [
        'schema' => 2, 'kind' => 'vira-staging-evidence',
        'collector_version' => '1.0.0', 'collected_at' => '2026-01-01T00:00:00+00:00',
        'host' => 'selftest', 'app_root' => '/srv/app',
        'php_version' => PHP_VERSION, 'php_sapi' => 'cli', 'php_binary' => 'php',
        'archive' => ['version' => '1.0.0', 'head' => 'deadbeef', 'expected_sha256' => str_repeat('a', 64)],
        'counts' => ['PASS' => count($probes), 'FAIL' => 0, 'SKIPPED' => 0],
        'probes' => $probes,
    ];
};

$setStatus = static function (array $bundle, array $changes): array {
    foreach ($bundle['probes'] as &$p) {
        if (array_key_exists($p['id'], $changes)) {
            $p['status'] = $changes[$p['id']];
            $p['detail'] = 'synthetic ' . $changes[$p['id']];
        }
    }
    unset($p);
    return $bundle;
};

/* ── T1 · the positive path exists ───────────────────────────────────────────
 * A verifier that can never say PASS is as useless as one that always does.
 */
$cases[] = ['T1  every gate and requirement passes -> exit 0', $allPass(), 0, 'ACCEPTED'];

/* ── T2 · one FAIL inside a gate fails that gate ─────────────────────────── */
$b = $setStatus($allPass(), ['DB-server-version' => 'FAIL']);
$cases[] = ['T2  a PG-2 probe FAILs -> exit 1', $b, 1, 'NOT ACCEPTED'];

/* ── T3 · a gate whose probes are ALL SKIPPED is UNKNOWN, not PASS ─────────
 * This is the exact failure mode the brief asks to rule out: "not checked"
 * must never read as "checked and fine".
 */
$b = $setStatus($allPass(), [
    'PG4-https-reachable' => 'SKIPPED', 'PG4-tls-certificate' => 'SKIPPED',
    'PG4-http-redirect' => 'SKIPPED', 'PG4-hsts' => 'SKIPPED',
]);
$cases[] = ['T3  PG-4 entirely SKIPPED -> UNKNOWN, exit 1', $b, 1, 'PG-4'];

/* ── T4 · a gate with NO probes in the bundle is UNKNOWN ───────────────────
 * Simulates a collector that was cut short before it reached that section.
 */
$b = $allPass();
$b['probes'] = array_values(array_filter($b['probes'], static fn ($p) => ! str_starts_with($p['id'], 'PG1-')));
$cases[] = ['T4  PG-1 probes absent from bundle -> UNKNOWN, exit 1', $b, 1, 'PG-1'];

/* ── T5 · an unidentified archive is refused outright ──────────────────────
 * Observations about an unknown build say nothing about the accepted one.
 */
$b = $allPass();
$b['archive']['expected_sha256'] = null;
$cases[] = ['T5  no expected_sha256 -> REFUSED, exit 2', $b, 2, 'REFUSED'];

$b = $allPass();
$b['archive']['expected_sha256'] = 'not-a-hash';
$cases[] = ['T6  malformed expected_sha256 -> REFUSED, exit 2', $b, 2, 'REFUSED'];

/* ── T7 · truncated JSON is not a bundle ───────────────────────────────────*/
$cases[] = ['T7  probes is not an array -> exit 2', ['schema' => 2, 'probes' => 'nope'], 2, null];

/* ── T8..T12 · one requirement at a time ───────────────────────────────────
 * The per-requirement guards, because a gate can pass while a requirement it
 * does not cover fails (REQ-13.02 is the one that leaks secrets).
 */
$b = $setStatus($allPass(), ['REQ-13.02-.env' => 'FAIL']);
$cases[] = ['T8  .env served over HTTP -> exit 1', $b, 1, 'REQ-13.02'];

$b = $setStatus($allPass(), ['REQ-13.02-.env' => 'SKIPPED']);
$cases[] = ['T9  .env check skipped -> exit 1 (not a pass)', $b, 1, 'REQ-13.02'];

$b = $setStatus($allPass(), ['EXT-intl' => 'FAIL']);
$cases[] = ['T10 ext-intl missing -> exit 1', $b, 1, 'PLATFORM-intl'];

$b = $setStatus($allPass(), ['SECRET-VIRA_BACKUP_KEY' => 'FAIL']);
$cases[] = ['T11 backup key missing -> exit 1', $b, 1, 'SECURITY-env'];

$b = $setStatus($allPass(), ['INSTALLER-locked' => 'FAIL']);
$cases[] = ['T12 installer unlocked -> exit 1', $b, 1, 'INSTALLER-locked'];

/* ── T13 · a partial bundle cannot slip through by being large ────────────
 * Everything passes EXCEPT two probes that were never asked. A verifier that
 * counted "most passed" would pass this.
 */
$b = $allPass();
$b['probes'] = array_values(array_filter(
    $b['probes'],
    static fn ($p) => ! in_array($p['id'], ['PG3-backup-ran', 'PG3-backup-fresh'], true)
));
$cases[] = ['T13 two PG-3 probes missing -> exit 1', $b, 1, 'PG-3'];

/* ── T14 · an empty probe list is refused, not passed ─────────────────────*/
$b = $allPass();
$b['probes'] = [];
$cases[] = ['T14 bundle with zero probes -> exit 1', $b, 1, null];

/* ── stage 1 · decision logic, in-process ─────────────────────────────────── */

$failures = 0;        /* decision-stage failures */
$cliFailures = 0;     /* CLI-stage failures */
$lines = ['', 'collector/verifier negative tests', str_repeat('=', 78)];

foreach ($cases as [$name, $bundle, $expectExit, $expectInOutput]) {
    $r = $run($bundle);
    $okExit = $r['exit'] === $expectExit;
    $okText = true;
    if ($expectInOutput !== null) {
        $okText = str_contains($r['output'], $expectInOutput);
    }
    $ok = $okExit && $okText;
    if (! $ok) {
        $failures++;
    }
    $lines[] = sprintf('  %s %-56s exit %d (want %d)',
        $ok ? 'ok  ' : 'FAIL', $name, $r['exit'], $expectExit);
    if (! $ok && $expectInOutput !== null && ! $okText) {
        $lines[] = sprintf('        expected "%s" in the output; got: %s',
            $expectInOutput, substr(str_replace("\n", ' ', $r['output']), 0, 160));
    }
}

/* ── stage 2 · the CLI contract, when this PHP can spawn ─────────────────────
 *
 * Stage 1 proves the verdicts. It does not prove that `php verify-evidence.php
 * file.json` exits with them, and cron/the operator rely on the exit code. So
 * when subprocesses are available, a handful of cases are re-run through the
 * real CLI and their exit codes compared. When they are not, this stage is
 * SKIPPED — loudly, and counted, so a run on a locked-down host cannot look
 * like a full run.
 */

$cliCases = [
    ['CLI  every probe passes', $cases[0][1], 0],
    ['CLI  one PG-2 probe FAILs', $cases[1][1], 1],
    ['CLI  unidentified archive', $cases[4][1], 2],
    ['CLI  probes not an array', $cases[6][1], 2],
];

if (! $wantCli) {
    $lines[] = '  SKIP CLI contract stage — not requested (pass --with-cli where exec() works)';
    $lines[] = '       (stage 1 above already exercised the same decisions in-process)';
    $cliSkipped = count($cliCases);
} else {
    $cliSkipped = 0;
    foreach ($cliCases as [$name, $bundle, $expectExit]) {
        $path = $tmp . '/c-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($path, json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $cmd = escapeshellarg($php) . ' ' . escapeshellarg($VERIFIER) . ' ' . escapeshellarg($path) . ' 2>&1';
        $output = [];
        $exit = 0;
        exec($cmd, $output, $exit);
        $ok = $exit === $expectExit;
        if (! $ok) {
            $cliFailures++;
        }
        $lines[] = sprintf('  %s %-56s exit %d (want %d)',
            $ok ? 'ok  ' : 'FAIL', $name, $exit, $expectExit);
        if (! $ok) {
            $lines[] = '        ' . substr(str_replace("\n", ' ', implode(' ', $output)), 0, 160);
        }
        @unlink($path);
    }
}

$lines[] = str_repeat('-', 78);
$lines[] = sprintf('  decision stage: %d/%d passed', count($cases) - $failures, count($cases));
if ($cliSkipped > 0) {
    $lines[] = sprintf('  CLI stage     : SKIPPED (%d cases not run on this PHP)', $cliSkipped);
} else {
    $lines[] = sprintf('  CLI stage     : %d/%d passed', count($cliCases) - $cliFailures, count($cliCases));
}
$lines[] = '';

/* Clean up. The bundles contain no real data, but leaving them is untidy and
   a later run should not be able to read a stale one by accident. */
foreach (glob($tmp . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tmp);

fwrite(STDOUT, implode("\n", $lines));
exit(($failures + $cliFailures) === 0 ? 0 : 1);
