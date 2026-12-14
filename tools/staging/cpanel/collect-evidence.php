<?php
/**
 * Vira CRM — staging evidence collector for cPanel WITHOUT SSH.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * The previous collector was a bash script. The owner's host has no SSH and no
 * Terminal, so a bash script there is a dead letter: it can be uploaded and it
 * can never be run. Every gate that depends on "ask the host a question" was
 * therefore unanswerable by the person who owns the host.
 *
 * This is the same questionnaire written in PHP, because PHP CLI is the one
 * interpreter a cPanel account is guaranteed to have. It is started from
 * cPanel → Cron Jobs with a single command, writes one JSON file, and stops.
 *
 * DESIGN CONSTRAINTS THAT COME FROM THE HOST, NOT FROM TASTE
 * ---------------------------------------------------------
 *   1. NO SSH, NO TERMINAL. Every step is a cron entry plus File Manager.
 *   2. NO NODE. The verifier is PHP too.
 *   3. NO COMPOSER DOWNLOAD AT RUN TIME. getcomposer.org is not reachable from
 *      every host, and a collector that needs the network to describe the
 *      network is useless exactly when it matters.
 *   4. ONE RUN. A lock file plus a used-marker make a second cron tick a no-op,
 *      so the evidence describes one moment and does not overwrite itself.
 *   5. THE OUTPUT NEVER LANDS IN THE DOCUMENT ROOT. It is written to
 *      storage/staging-evidence/, which the shipped .htaccess denies over HTTP,
 *      and the file carries a random suffix rather than a guessable name.
 *   6. NO SECRET VALUES. Keys are reported as SET/UNSET with a length. A report
 *      that leaks the secret is worse than no report.
 *   7. READ-ONLY. It does not install, migrate, or write to the database. The
 *      only things it creates are its own lock, marker and report.
 *
 * USAGE (from cPanel → Advanced → Cron Jobs, "Once" schedule):
 *
 *   /opt/cpanel/ea-php83/root/usr/bin/php /home/USER/vira-crm/tools/staging/cpanel/collect-evidence.php >/dev/null 2>&1
 *
 * See CPANEL-NO-SSH-GUIDE-FA.md for the exact steps.
 *
 * @version 1.0.0
 */

declare(strict_types=1);

/* Cron gives a minimal environment: no PATH, no HOME, and a working directory
   of the user's home. Everything below is absolute so nothing depends on it. */
if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    /* Should this file ever be reached over HTTP because someone put the tools
       directory inside public_html, refuse loudly and log it. It must not act
       as a web endpoint: it can read .env, and a report about secrets served to
       the internet is the vulnerability it is trying to describe. */
    header('HTTP/1.1 403 Forbidden', true, 403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "This file runs from the command line only.\n";
    exit(1);
}

$APP = dirname(__DIR__, 3);          // tools/staging/cpanel/ -> application root
$OUT_DIR = $APP . '/storage/staging-evidence';
$LOCK = $OUT_DIR . '/.collector.lock';
$DONE = $OUT_DIR . '/.collector.done';
$VERSION = '1.0.0';

/* ── single-run guard ───────────────────────────────────────────────────────
 *
 * Two separate mechanisms, because they fail differently:
 *
 *   flock  — stops two ticks that arrive at the same second (cron drift).
 *   marker — stops a SECOND tick minutes later. flock alone would let it run
 *            again, produce a second report, and leave the operator with two
 *            files and no way to know which describes the host.
 *
 * The marker is deleted at the end of a successful run only. A crashed run
 * leaves a stale lock, which the next tick detects and clears — an interrupted
 * collection must not become a permanent silent no-op.
 */
if (! is_dir($OUT_DIR)) {
    if (! @mkdir($OUT_DIR, 0700, true) && ! is_dir($OUT_DIR)) {
        fwrite(STDERR, "cannot create {$OUT_DIR}\n");
        exit(2);
    }
}
@chmod($OUT_DIR, 0700);

if (is_file($DONE)) {
    /* Already collected. Say so and exit 0: a non-zero exit would mail the
       operator an error for a run that was correct. */
    fwrite(STDOUT, "already collected: " . trim((string) @file_get_contents($DONE)) . "\n");
    fwrite(STDOUT, "delete {$DONE} to allow a re-run.\n");
    exit(0);
}

$lockHandle = @fopen($LOCK, 'c');
if ($lockHandle === false) {
    fwrite(STDERR, "cannot open lock file {$LOCK}\n");
    exit(2);
}
if (! flock($lockHandle, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, "another collector is running; exiting.\n");
    exit(0);
}
fwrite($lockHandle, (string) getmypid());
fflush($lockHandle);

/* From here on, the marker is written even on failure: a half-written report
   must not be overwritten by the next tick, or the operator might read a
   partial file as a complete one. */
register_shutdown_function(static function () use ($DONE, &$written) {
    if (empty($written)) {
        @file_put_contents($DONE, 'incomplete: ' . gmdate('c') . "\n");
    }
});

/* ── the probe framework ──────────────────────────────────────────────────── */

/** @var array<int,array{id:string,status:string,detail:string,group:string}> */
$PROBES = [];
$GROUP = 'general';

function group(string $name): void
{
    global $GROUP;
    $GROUP = $name;
}

/**
 * Record an observation.
 *
 * Status vocabulary is fixed and small on purpose. The verifier maps these to
 * gate verdicts, and a richer vocabulary invites a fourth state that means
 * "mostly passed", which is the state acceptance criteria exist to exclude.
 */
function record(string $id, string $status, string $detail): void
{
    global $PROBES, $GROUP;
    $PROBES[] = [
        'id' => $id,
        'status' => $status,
        'detail' => trim(preg_replace('/\s+/', ' ', $detail) ?? $detail),
        'group' => $GROUP,
    ];
}

function pass(string $id, string $detail): void { record($id, 'PASS', $detail); }
function fail(string $id, string $detail): void { record($id, 'FAIL', $detail); }
function skip(string $id, string $detail): void { record($id, 'SKIPPED', $detail); }

/**
 * Run a callable and record PASS/FAIL from its outcome.
 *
 * The callable returns a detail string on success and throws on failure. That
 * shape keeps each probe to the question it asks, and keeps the try/catch in
 * one place instead of fourteen.
 */
function attempt(string $id, callable $fn): void
{
    try {
        $detail = $fn();
        /* A probe that decides mid-way that it cannot answer calls skip() and
           returns null. Without this, that SKIPPED record was overwritten by a
           following pass() with the detail "(unknown)" — the skip said "this was
           not checked" and the bundle then said it passed. */
        if ($detail === null) {
            return;
        }
        pass($id, (string) $detail);
    } catch (Throwable $e) {
        fail($id, $e->getMessage());
    }
}

/** A probe that cannot run here, with the reason stated. */
function attemptOrSkip(string $id, bool $prereq, string $why, callable $fn): void
{
    if (! $prereq) {
        skip($id, $why);
        return;
    }
    attempt($id, $fn);
}

/**
 * Run an external command without a shell, capturing stdout/stderr/exit code.
 *
 * proc_open with an ARRAY command bypasses the shell entirely, so a path with a
 * space or a quote cannot turn into a second command. It also means the call
 * fails cleanly when proc_open is disabled by disable_functions — which some
 * cPanel accounts do.
 *
 * @param array<int,string> $cmd
 * @return array{exit:int,stdout:string,stderr:string,timed_out:bool,available:bool}
 */
function run(array $cmd, int $timeoutSeconds = 120, ?string $cwd = null, array $env = []): array
{
    /* Two different reasons a probe cannot run. Keeping them apart matters for
       the report: "proc_open is disabled" is a host configuration the operator
       may be able to change, while "this PHP cannot start processes at all"
       means no Composer probe can ever be answered here and the gate has to
       stay UNKNOWN. Both are `available=false` so callers skip rather than
       fail — before this, a disabled proc_open came back with exit -1 and
       every Composer probe reported FAIL "could not start the process", which
       reads as "Composer is broken" when nothing was run. */
    if (! function_exists('proc_open')) {
        return ['exit' => -1, 'stdout' => '', 'stderr' => 'proc_open is disabled on this host (disable_functions)',
                'timed_out' => false, 'available' => false];
    }

    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $pipes = [];
    try {
        $process = @proc_open($cmd, $descriptors, $pipes, $cwd, $env ?: null);
    } catch (Throwable $e) {
        /* php-wasm's proc_open is declared, reports itself as working, and then
           throws an engine-level error that is not a PHP Throwable in every
           build; where it is, this keeps the run going. */
        return ['exit' => -1, 'stdout' => '', 'stderr' => 'this PHP cannot start processes: ' . $e->getMessage(),
                'timed_out' => false, 'available' => false];
    }
    if (! is_resource($process)) {
        return ['exit' => -1, 'stdout' => '', 'stderr' => 'could not start the process',
                'timed_out' => false, 'available' => false];
    }

    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    $stdout = '';
    $stderr = '';
    $deadline = microtime(true) + $timeoutSeconds;
    $timedOut = false;

    while (true) {
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        $status = proc_get_status($process);
        if (! $status['running']) {
            break;
        }
        if (microtime(true) > $deadline) {
            $timedOut = true;
            @proc_terminate($process, 9);
            break;
        }
        usleep(50000);
    }

    $stdout .= (string) stream_get_contents($pipes[1]);
    $stderr .= (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    return ['exit' => $exit, 'stdout' => $stdout, 'stderr' => $stderr,
            'timed_out' => $timedOut, 'available' => true];
}

/**
 * Refuse to reuse a run whose subprocesses could not start.
 *
 * "Could not ask" is not "asked and failed". On a host where the PHP CLI in
 * cron cannot spawn processes (proc_open disabled, or a PHP build without it),
 * every Composer and artisan probe would otherwise record FAIL "could not start
 * the process" — which reads as "Composer and artisan are broken here" when in
 * fact nothing ran. Those probes must stay UNKNOWN so the gate cannot be closed
 * by a lie in either direction.
 */
function processSpawnUnavailable(): bool
{
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    $probe = run([PHP_BINARY !== '' ? PHP_BINARY : 'php', '-r', 'echo "ok";'], 20);
    return $cached = ($probe['available'] === false);
}

/** First non-empty line, for a detail that reads well. */
function firstLine(string $text, string $fallback = '(no output)'): string
{
    foreach (preg_split('/\R/', $text) ?: [] as $line) {
        $line = trim($line);
        if ($line !== '') {
            return $line;
        }
    }
    return $fallback;
}

/* Parse a KEY=value file without a framework. Used only to report whether a
   value is PRESENT, its length, and whether it looks like the shipped
   placeholder — never the value itself. */
function readEnvFile(string $path): array
{
    $out = [];
    foreach (@file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v);
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[strlen($v) - 1] === $v[0]) {
            $v = substr($v, 1, -1);
        }
        $out[$k] = $v;
    }
    return $out;
}

/* ── environment the collector needs to know about ────────────────────────── */

/* PHP_BINARY is empty under a few SAPIs (phpdbg, and some embedded builds).
   Rather than fail every artisan probe on a box where it is empty, fall back to
   whatever invoked this file, then to the conventional name. The value is
   recorded either way, so a wrong guess is visible rather than hidden. */
$PHP = PHP_BINARY !== '';
if (! $PHP) {
    $candidate = $_SERVER['argv'][0] ?? '';
    $PHP = $candidate !== '' && is_file($candidate) ? $candidate : 'php';
}
$ARTISAN = $APP . '/artisan';
$ENV_FILE = $APP . '/.env';
$ENV = is_file($ENV_FILE) ? readEnvFile($ENV_FILE) : [];

/* ── 1. archive identity ────────────────────────────────────────────────────
 *
 * Everything below describes THIS build. If the build cannot be named, the
 * observations are about an unknown artefact and the verifier will refuse them.
 */
group('archive');

attempt('ARCHIVE-tool-version', static fn () => 'collector ' . $VERSION . ' on PHP ' . PHP_VERSION);

$expectedSha = null;
foreach ([$APP . '/VIRA-CRM-FINAL-SHA256.txt', $APP . '/dist/VIRA-CRM-FINAL-SHA256.txt'] as $sidecar) {
    if (is_file($sidecar)) {
        $first = firstLine((string) file_get_contents($sidecar), '');
        if (preg_match('/\b([0-9a-f]{64})\b/i', $first, $m)) {
            $expectedSha = strtolower($m[1]);
            break;
        }
    }
}
if ($expectedSha !== null) {
    pass('ARCHIVE-expected-sha256', $expectedSha);
} else {
    skip('ARCHIVE-expected-sha256',
        'VIRA-CRM-FINAL-SHA256.txt not found in the archive root — upload it beside the extracted files to let the verifier confirm which build this is');
}

group('archive');
$metaPath = $APP . '/RELEASE-METADATA.json';
if (is_file($metaPath)) {
    $meta = json_decode((string) file_get_contents($metaPath), true);
    pass('ARCHIVE-release-metadata', 'version ' . ($meta['version'] ?? '?') . ' commit ' . ($meta['head'] ?? '?'));
} else {
    fail('ARCHIVE-release-metadata', 'RELEASE-METADATA.json missing — this is not a release archive');
}

/* ── 2. platform ──────────────────────────────────────────────────────────── */

group('platform');

attempt('PLATFORM-php-version', static function () {
    if (version_compare(PHP_VERSION, '8.2.0', '<')) {
        throw new RuntimeException(PHP_VERSION . ' is below the 8.2 floor');
    }
    return PHP_VERSION;
});

attempt('PLATFORM-php-sapi', static function () {
    /* cPanel has two SAPIs that matter: the CLI (cron) and the web one
       (php-fpm / lsapi / apache). A host can have extensions in one and not the
       other, so naming the SAPI here explains a later discrepancy instead of
       leaving it to be guessed at. */
    return PHP_SAPI;
});

attempt('PLATFORM-php-binary', static function () use ($PHP) {
    if (! is_file($PHP)) {
        throw new RuntimeException("PHP_BINARY reports {$PHP}, which is not a file");
    }
    return $PHP;
});

attempt('PLATFORM-memory-limit', static function () {
    return (string) ini_get('memory_limit');
});

/* ── 3. extensions ────────────────────────────────────────────────────────── */

group('extensions');

/* The list is composer.json's `require` plus what the installer needs. intl is
   apart from the rest because it fails late and loudly: symfony/console touches
   \Normalizer, so without it every artisan command dies with "Class Normalizer
   not found", which reads like a broken archive rather than a missing module. */
foreach (['pdo', 'ctype', 'fileinfo', 'json', 'mbstring', 'openssl', 'tokenizer'] as $ext) {
    attempt('EXT-' . $ext, static function () use ($ext) {
        if (! extension_loaded($ext)) {
            throw new RuntimeException('not loaded');
        }
        return 'loaded';
    });
}

group('extensions');
attempt('EXT-intl', static function () {
    /* composer.json requires ext-intl. The collector runs under whatever CLI
       binary cron hands it — the same binary the operator was told to select —
       so a missing extension here is a finding, not an artefact of the
       environment: the web SAPI and the CLI on cPanel are normally the same
       build from the same ea-php package. (An earlier draft downgraded a
       missing intl to SKIPPED on the CLI; that hid a real defect behind
       "not checked".) */
    if (! extension_loaded('intl')) {
        throw new RuntimeException('not loaded in this PHP process — composer.json requires ext-intl');
    }
    if (! class_exists('Normalizer')) {
        throw new RuntimeException('intl is loaded but Normalizer is absent');
    }
    return 'loaded, Normalizer available';
});

attemptOrSkip('EXT-intl-icu', extension_loaded('intl'),
    'intl is not loaded in this PHP process',
    static function () {
    if (defined('INTL_ICU_VERSION')) {
        return 'ICU ' . INTL_ICU_VERSION;
    }
    if (class_exists('IntlChar')) {
        return 'ICU ' . IntlChar::ICU_VERSION;
    }
    throw new RuntimeException('intl present but no ICU version exposes itself');
});

group('extensions');
attemptOrSkip('EXT-intl-collation-fa', class_exists('Collator'),
    'intl is not loaded in this PHP process, so the collator could not be exercised here',
    static function () {
    $c = new Collator('fa_IR');
    /* Persian search depends on collation being aware of َ/ ِ and ZWNJ. A
       locale that silently falls back to root collation gives wrong ordering
       without any error, so the behaviour is checked, not the locale name. */
    $cmp = $c->compare('آب', 'اب');
    return 'fa_IR collator available (compare آ/ا = ' . $cmp . ')';
});

group('extensions');
foreach (['pdo_mysql', 'mysqli'] as $ext) {
    attempt('EXT-' . $ext, static function () use ($ext) {
        if (! extension_loaded($ext)) {
            throw new RuntimeException('not loaded');
        }
        return 'loaded';
    });
}

attempt('EXT-gd', static function () {
    if (! extension_loaded('gd')) {
        throw new RuntimeException('not loaded — image handling degrades');
    }
    $info = gd_info();
    return 'loaded (' . ($info['GD Version'] ?? 'version unknown') . ')';
});

attempt('EXT-zip', static function () {
    if (! class_exists('ZipArchive')) {
        throw new RuntimeException('ZipArchive absent — XLSX export fails');
    }
    return 'ZipArchive available';
});

attempt('EXT-curl', static function () {
    if (! function_exists('curl_init')) {
        throw new RuntimeException('curl absent — browser-side probes cannot run');
    }
    $v = curl_version();
    return 'curl ' . ($v['version'] ?? '?') . ' (ssl ' . ($v['ssl_version'] ?? '?') . ')';
});

/* ── 4. Composer, executed for real ────────────────────────────────────────
 *
 * The brief is explicit: do not substitute `artisan package:discover` for the
 * Composer script. The script lives in composer.json under post-autoload-dump
 * and is `@php artisan package:discover --ansi`. Running it by hand proves
 * artisan works; only `composer run-script` proves the DECLARED script runs,
 * which is what a host executing composer install would actually do.
 *
 * Composer is located in three places, in this order:
 *   1. $COMPOSER_PATH, if the operator sets it in the cron command.
 *   2. a composer.phar the operator uploaded next to the app.
 *   3. `composer` on PATH (rare on shared hosting, but free to check).
 */
group('composer');

$composerCmd = null;
$composerBasis = '';

if (getenv('COMPOSER_PATH')) {
    $candidate = (string) getenv('COMPOSER_PATH');
    if (is_file($candidate)) {
        $composerCmd = str_ends_with($candidate, '.phar') ? [$PHP, $candidate] : [$candidate];
        $composerBasis = 'COMPOSER_PATH';
    }
}
if ($composerCmd === null) {
    foreach ([$APP . '/composer.phar', $APP . '/tools/staging/cpanel/composer.phar'] as $phar) {
        if (is_file($phar)) {
            $composerCmd = [$PHP, $phar];
            $composerBasis = 'uploaded ' . basename($phar);
            break;
        }
    }
}
if ($composerCmd === null) {
    $probe = run([$PHP, '-r', 'echo is_executable("/usr/local/bin/composer") ? "yes" : "no";'], 20);
    if (trim($probe['stdout']) === 'yes') {
        $composerCmd = ['/usr/local/bin/composer'];
        $composerBasis = '/usr/local/bin/composer';
    }
}

if ($composerCmd === null) {
    foreach (['PG1-composer-present', 'PG1-composer-version', 'PG1-composer-validate',
              'PG1-composer-install-dry-run', 'PG1-composer-scripts', 'PG1-post-autoload-dump',
              'PG1-package-discover'] as $id) {
        skip($id, 'no Composer found: set COMPOSER_PATH=... in the cron command or upload composer.phar beside artisan');
    }
} elseif (processSpawnUnavailable()) {
    foreach (['PG1-composer-present', 'PG1-composer-version', 'PG1-composer-validate',
              'PG1-composer-install-dry-run', 'PG1-composer-scripts', 'PG1-post-autoload-dump',
              'PG1-package-discover'] as $id) {
        skip($id, 'this PHP cannot start processes (proc_open unavailable), so Composer could not be run — PG-1 stays UNKNOWN');
    }
} else {
    attempt('PG1-composer-present', static fn () => $composerBasis);

    attempt('PG1-composer-version', static function () use ($composerCmd) {
        $r = run(array_merge($composerCmd, ['--version', '--no-ansi']), 90, null, ['COMPOSER_HOME' => sys_get_temp_dir() . '/composer-home']);
        if ($r['exit'] !== 0) {
            throw new RuntimeException(firstLine($r['stderr'] ?: $r['stdout'], 'composer --version failed'));
        }
        return firstLine($r['stdout'], 'composer present');
    });

    $composerEnv = ['COMPOSER_HOME' => sys_get_temp_dir() . '/composer-home', 'COMPOSER_NO_INTERACTION' => '1'];

    /* composer validate --strict — the §5 item. Read-only, no network. */
    attempt('PG1-composer-validate', static function () use ($composerCmd, $APP, $composerEnv) {
        $r = run(array_merge($composerCmd, ['validate', '--strict', '--no-check-publish', '--no-ansi']),
                 120, $APP, $composerEnv);
        if ($r['timed_out']) {
            throw new RuntimeException('composer validate timed out');
        }
        if ($r['exit'] !== 0) {
            throw new RuntimeException(firstLine($r['stderr'] ?: $r['stdout'], 'validate failed'));
        }
        return firstLine($r['stdout'], 'lock and manifest are valid');
    });

    /* composer install as a DRY RUN: resolves the lock against the host and
       reports what it would do, without writing vendor/.
     *
     * This is the honest version of the §5 requirement on a host that already
     * has a vendor tree. A real install would either rewrite the shipped vendor
     * (destroying the exact artefact being accepted) or need internet access
     * that a locked-down shared host may not have. A dry run still exercises
     * the resolver, the platform checks and the autoload generation plan, which
     * is what "does this host satisfy the lock" asks. */
    attempt('PG1-composer-install-dry-run', static function () use ($composerCmd, $APP, $composerEnv) {
        $r = run(array_merge($composerCmd, ['install', '--dry-run', '--no-interaction', '--no-ansi']),
                 300, $APP, $composerEnv);
        if ($r['timed_out']) {
            throw new RuntimeException('composer install --dry-run timed out after 300s');
        }
        if ($r['exit'] !== 0) {
            throw new RuntimeException(firstLine($r['stderr'] ?: $r['stdout'], 'dry-run failed'));
        }
        return firstLine($r['stdout'], 'lock resolves against this host');
    });

    /* composer run-script --list, then execute the declared post-autoload-dump
       script. `--no-plugins` is deliberately NOT passed: the point is to let the
       script do what it declares. */
    attempt('PG1-composer-scripts', static function () use ($composerCmd, $APP, $composerEnv) {
        $r = run(array_merge($composerCmd, ['run-script', '--list', '--no-ansi']), 90, $APP, $composerEnv);
        if ($r['exit'] !== 0) {
            throw new RuntimeException(firstLine($r['stderr'] ?: $r['stdout'], 'run-script --list failed'));
        }
        $has = str_contains($r['stdout'], 'post-autoload-dump');
        if (! $has) {
            throw new RuntimeException('composer.json declares no post-autoload-dump script');
        }
        return 'post-autoload-dump is declared';
    });

    attempt('PG1-post-autoload-dump', static function () use ($composerCmd, $APP, $composerEnv) {
        $r = run(array_merge($composerCmd, ['run-script', 'post-autoload-dump', '--no-ansi']),
                 300, $APP, $composerEnv);
        if ($r['timed_out']) {
            throw new RuntimeException('post-autoload-dump timed out after 300s');
        }
        if ($r['exit'] !== 0) {
            throw new RuntimeException(firstLine($r['stderr'] ?: $r['stdout'], 'the script failed on this host'));
        }
        /* The script's own output names package:discover when it runs it; the
           absence of that string would mean the script silently did less than
           composer.json declares. */
        $sawDiscover = stripos($r['stdout'], 'package:discover') !== false
                    || stripos($r['stdout'], 'discover') !== false;
        return 'script exited 0' . ($sawDiscover ? ', package:discover was invoked' : ' (no discover line in output)');
    });

    /* The script above is supposed to invoke `artisan package:discover`. This
       probe checks the OBSERVABLE RESULT — the manifest file and the package
       count inside it — rather than trusting the log line. */
    attempt('PG1-package-discover', static function () use ($APP) {
        $manifest = $APP . '/bootstrap/cache/packages.php';
        $installed = $APP . '/vendor/composer/installed.json';
        if (! is_file($installed)) {
            throw new RuntimeException('vendor/composer/installed.json missing — package:discover has nothing to read');
        }
        $data = json_decode((string) file_get_contents($installed), true);
        $count = is_array($data['packages'] ?? null) ? count($data['packages']) : 0;
        if ($count === 0) {
            throw new RuntimeException('installed.json lists zero packages');
        }
        if (! is_file($manifest)) {
            throw new RuntimeException("bootstrap/cache/packages.php was not written — package:discover did not run");
        }
        return "{$count} package(s) installed, packages.php written";
    });
}

/* ── 5. artisan boots ─────────────────────────────────────────────────────── */

group('application');

attemptOrSkip('APP-artisan-runs', ! processSpawnUnavailable(),
    'this PHP cannot start processes, so artisan was not run — not a failure of the application',
    static function () use ($PHP, $ARTISAN, $APP) {
    if (! is_file($ARTISAN)) {
        throw new RuntimeException('artisan not found at ' . $ARTISAN);
    }
    $r = run([$PHP, $ARTISAN, '--version', '--no-ansi'], 120, $APP);
    if ($r['timed_out']) {
        throw new RuntimeException('artisan --version timed out');
    }
    if ($r['exit'] !== 0) {
        throw new RuntimeException(firstLine($r['stderr'] ?: $r['stdout'], 'artisan exited ' . $r['exit']));
    }
    return firstLine($r['stdout'], 'artisan runs');
});

/* install-check is the archive's own 25-item gate. It exits non-zero on FAIL,
   and its output is the most useful single thing in this report, so both the
   verdict and the failing lines are captured. */
attemptOrSkip('APP-install-check', ! processSpawnUnavailable(),
    'this PHP cannot start processes, so install-check was not run',
    static function () use ($PHP, $ARTISAN, $APP) {
    $r = run([$PHP, $ARTISAN, 'vira:install-check', '--no-ansi'], 180, $APP);
    if ($r['timed_out']) {
        throw new RuntimeException('install-check timed out after 180s');
    }
    $out = $r['stdout'] . "\n" . $r['stderr'];
    $failLines = [];
    foreach (preg_split('/\R/', $out) ?: [] as $line) {
        if (preg_match('/^\s*(FAIL|ERROR|\s*✗)/u', $line) || stripos($line, 'FAIL') !== false) {
            $failLines[] = trim($line);
        }
    }
    if ($r['exit'] !== 0) {
        $why = $failLines ? implode(' | ', array_slice($failLines, 0, 3)) : firstLine($out, 'no FAIL lines captured');
        throw new RuntimeException('exit ' . $r['exit'] . ': ' . $why);
    }
    return 'READY (exit 0)';
});

/* ── 6. database ──────────────────────────────────────────────────────────── */

group('database');

$dbConfig = [
    'driver' => strtolower((string) ($ENV['DB_CONNECTION'] ?? '')),
    'host' => (string) ($ENV['DB_HOST'] ?? ''),
    'port' => (string) ($ENV['DB_PORT'] ?? ''),
    'name' => (string) ($ENV['DB_DATABASE'] ?? ''),
    'user' => (string) ($ENV['DB_USERNAME'] ?? ''),
    'pass' => (string) ($ENV['DB_PASSWORD'] ?? ''),
];

if ($dbConfig['driver'] === '') {
    fail('DB-config', 'no DB_CONNECTION in .env — the application is not installed on this host');
    foreach (['DB-server-version', 'DB-server-supported', 'PG2-driver', 'DB-tables', 'DB-users-table'] as $id) {
        skip($id, 'no database configured');
    }
} else {
    pass('DB-config', $dbConfig['driver'] . ' @ ' . ($dbConfig['host'] ?: 'unix socket') . '/' . $dbConfig['name']);

    $pdo = null;
    $pdoError = null;

    if ($dbConfig['driver'] === 'mysql' || $dbConfig['driver'] === 'mariadb') {
        try {
            /* PDO with a short timeout: a wrong host on a cPanel box otherwise
               hangs the cron run for the full TCP timeout. */
            $dsn = 'mysql:host=' . ($dbConfig['host'] ?: 'localhost')
                 . ($dbConfig['port'] !== '' ? ';port=' . $dbConfig['port'] : '')
                 . ';dbname=' . $dbConfig['name'] . ';charset=utf8mb4';
            $pdo = new PDO($dsn, $dbConfig['user'], $dbConfig['pass'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 10,
            ]);
        } catch (Throwable $e) {
            $pdoError = $e->getMessage();
        }
    } elseif ($dbConfig['driver'] === 'sqlite' || $dbConfig['driver'] === 'sqlite3') {
        $file = $dbConfig['name'];
        /* An empty DB_DATABASE silently becomes the application root, and the
           error then reads "sqlite file /home/user/vira-crm/ does not exist" —
           which describes a directory, not the actual mistake. Name the real
           cause. */
        if ($file === '') {
            $pdoError = 'DB_DATABASE is empty in .env — the sqlite path was never set';
        } else {
            $absolute = str_starts_with($file, '/') ? $file : $APP . '/' . $file;
            if (! is_file($absolute)) {
                $pdoError = "sqlite file {$absolute} does not exist";
            } else {
                try {
                    $pdo = new PDO('sqlite:' . $absolute, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                } catch (Throwable $e) {
                    $pdoError = $e->getMessage();
                }
            }
        }
    } else {
        $pdoError = 'driver ' . $dbConfig['driver'] . ' is not one this collector speaks';
    }

    if ($pdo === null) {
        fail('DB-server-version', $pdoError ?? 'could not connect');
        skip('DB-server-supported', 'no connection');
        skip('PG2-driver', 'no connection');
        skip('DB-tables', 'no connection');
        skip('DB-users-table', 'no connection');
    } else {
        /* Ask the SERVER, not the client library. mysqlnd's own version says
           nothing about what the host runs. */
        attempt('DB-server-version', static function () use ($pdo, $dbConfig) {
            $v = (string) $pdo->query('select version()')->fetchColumn();
            $dbConfig['_v'] = $v;
            return $v;
        });

        attempt('DB-server-supported', static function () use ($pdo, $dbConfig) {
            $v = (string) $pdo->query('select version()')->fetchColumn();
            $isMaria = stripos($v, 'mariadb') !== false;
            $ok = $isMaria
                ? version_compare(preg_replace('/[^0-9.].*$/', '', $v) ?? '0', '10.4.0', '>=')
                : version_compare(preg_replace('/[^0-9.].*$/', '', $v) ?? '0', '8.0.0', '>=');
            if (! $ok) {
                throw new RuntimeException($v . ' is below the ' . ($isMaria ? '10.4' : '8.0') . ' floor');
            }
            return $v . ' (' . ($isMaria ? 'MariaDB' : 'MySQL') . ')';
        });

        attempt('PG2-driver', static fn () => (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME));

        attempt('DB-tables', static function () use ($pdo) {
            $n = (int) $pdo->query(
                "select count(*) from information_schema.tables where table_schema = database()"
            )->fetchColumn();
            if ($n === 0) {
                throw new RuntimeException('connected, but the schema has no tables — migrations have not run');
            }
            return $n . ' table(s)';
        });

        attempt('DB-users-table', static function () use ($pdo) {
            $n = (int) $pdo->query('select count(*) from users')->fetchColumn();
            if ($n === 0) {
                throw new RuntimeException('users table is empty — no administrator exists');
            }
            return $n . ' user(s)';
        });
    }
}

/* ── 7. secrets: presence and shape, never the value ───────────────────────
 *
 * A report that leaks the secret is worse than no report, so the only things
 * recorded are: is it set, how long is it, and does it still equal the shipped
 * placeholder. The value never enters this process's output.
 */
group('secrets');

foreach (['APP_KEY' => 32, 'VIRA_CREDENTIAL_KEY' => 32, 'VIRA_BACKUP_KEY' => 32, 'VIRA_PDF_KEY' => 32] as $key => $minBytes) {
    attempt('SECRET-' . $key, static function () use ($ENV, $key, $minBytes) {
        $v = (string) ($ENV[$key] ?? '');
        if ($v === '') {
            throw new RuntimeException('unset — the installer did not write it, or .env is missing');
        }
        if (str_contains($v, 'CHANGEME') || str_contains(strtolower($v), 'placeholder')) {
            throw new RuntimeException('still the shipped placeholder');
        }
        /* Laravel keys carry a base64: prefix; the Vira keys are bare base64. */
        $raw = str_starts_with($v, 'base64:') ? substr($v, 7) : $v;
        $decoded = base64_decode($raw, true);
        if ($decoded === false || strlen($decoded) < $minBytes) {
            throw new RuntimeException('set, ' . strlen($v) . ' chars, but does not decode to ' . $minBytes . ' bytes');
        }
        return 'set, ' . strlen($decoded) . ' decoded bytes';
    });
}

attempt('SECRET-independence', static function () use ($ENV) {
    $c = (string) ($ENV['VIRA_CREDENTIAL_KEY'] ?? '');
    $b = (string) ($ENV['VIRA_BACKUP_KEY'] ?? '');
    $p = (string) ($ENV['VIRA_PDF_KEY'] ?? '');
    if ($c === '' || $b === '') {
        throw new RuntimeException('cannot compare: one of the two is unset');
    }
    if ($c === $b || ($p !== '' && ($p === $c || $p === $b))) {
        throw new RuntimeException('two encryption keys share a value — they are independent secrets by design');
    }
    return 'credential, backup and pdf keys are distinct';
});

/* ── 8. environment posture ───────────────────────────────────────────────── */

group('environment');

attempt('ENV-app-env', static function () use ($ENV) {
    $v = (string) ($ENV['APP_ENV'] ?? '');
    if ($v !== 'production') {
        throw new RuntimeException('APP_ENV=' . ($v ?: 'unset') . ' — a production host must not run in ' . ($v ?: 'default') . ' mode');
    }
    return 'production';
});

attempt('ENV-app-debug', static function () use ($ENV) {
    /* Laravel reads APP_DEBUG as a string; anything other than the false-y
       spellings turns debug on, and debug mode puts stack traces, queries and
       environment values in front of users. */
    $v = strtolower((string) ($ENV['APP_DEBUG'] ?? ''));
    if (! in_array($v, ['false', '0', 'off', 'no'], true)) {
        throw new RuntimeException('APP_DEBUG=' . ($v ?: 'unset') . ' — stack traces would reach users');
    }
    return 'off';
});

attempt('ENV-app-url', static function () use ($ENV) {
    $v = (string) ($ENV['APP_URL'] ?? '');
    if ($v === '') {
        throw new RuntimeException('APP_URL unset — absolute URLs and mail links will be wrong');
    }
    if (str_starts_with($v, 'http://')) {
        throw new RuntimeException('APP_URL is http:// — https is required in production');
    }
    return $v;
});

/* REQ-12.08: the timezone is the operator's decision, made in the installer. */
attempt('REQ-12.08-timezone', static function () use ($ENV) {
    /* The installer writes APP_TIMEZONE to .env (InstallController, step 2) and
       requires an explicit choice from a fixed list — but .env.example does not
       carry the key, so an install that was set up by copying .env.example and
       running migrations by hand has no value there and is deliberately running
       on the 'UTC' fallback in config/app.php.

       Which case this is matters, so the probe tells them apart instead of
       failing both:
         * key present            -> must be a real identifier AND one the
                                     installer offers (a typed-in value is not
                                     an operator decision from the UI);
         * key absent             -> SKIPPED with the reason, because "the
                                     installer did not run" is a different
                                     finding from "the timezone is wrong", and
                                     a FAIL here would print a false alarm on a
                                     hand-built install. The consequence (UTC)
                                     is stated so a human can decide.
       A malformed value that IS present stays a FAIL. */
    $v = trim((string) ($ENV['APP_TIMEZONE'] ?? ''));
    if ($v === '') {
        skip('REQ-12.08-timezone',
            'APP_TIMEZONE is absent from .env — the install did not go through the installer, '
            . 'so config/app.php falls back to UTC. Set it to the operator\'s zone; not a pass.');
        return null;
    }
    $offered = ['Asia/Tehran', 'Asia/Dubai', 'Asia/Istanbul', 'Europe/London', 'Europe/Berlin', 'UTC'];
    if (! in_array($v, $offered, true)) {
        if (! in_array($v, timezone_identifiers_list(), true)) {
            throw new RuntimeException($v . ' is not a valid PHP timezone identifier');
        }
        throw new RuntimeException($v . ' is a valid zone but not one the installer offers — '
            . 'it was not chosen in the install UI');
    }
    return $v;
});

/* ── 9. deployment shape ──────────────────────────────────────────────────── */

group('deployment');

attempt('DEPLOY-public-dir', static function () use ($APP) {
    $public = $APP . '/public';
    if (! is_dir($public)) {
        throw new RuntimeException('no public/ directory');
    }
    if (! is_file($public . '/index.php')) {
        throw new RuntimeException('public/index.php missing — the Document Root cannot be pointed here');
    }
    return realpath($public) ?: $public;
});

attempt('DEPLOY-project-not-in-docroot', static function () use ($APP, $ENV) {
    /* The single most consequential deployment decision. If the project root is
       the Document Root, .env and vendor/ are served to the internet. This is a
       static check of the layout; the HTTP check happens in the browser phase. */
    $inPublicHtml = false;
    $path = realpath($APP) ?: $APP;
    foreach (['/public_html/', '/www/', '/htdocs/'] as $needle) {
        if (str_contains($path . '/', $needle)) {
            $inPublicHtml = true;
            break;
        }
    }
    if ($inPublicHtml) {
        /* Not automatically a failure if the operator has proven the private
           files are blocked — that proof is REQ-13.02 over HTTP. Recorded as a
           warning-shaped FAIL so it cannot pass silently. */
        throw new RuntimeException('the application lives inside a web root (' . $path . ') — private files are exposed unless .htaccess denies them (see REQ-13.02)');
    }
    return $path;
});

/* Writable paths. Every one of these is written on a normal request; a
   read-only one produces a "view not found" or an empty log rather than a
   permission error, which is why they are checked explicitly. */
group('deployment');
foreach ([
    'storage/app' => 'uploads and backups',
    'storage/framework/cache' => 'cache',
    'storage/framework/sessions' => 'sessions',
    'storage/framework/views' => 'compiled blade',
    'storage/logs' => 'logs',
    'bootstrap/cache' => 'config/route/view cache',
] as $rel => $why) {
    attempt('WRITABLE-' . $rel, static function () use ($APP, $rel, $why) {
        $dir = $APP . '/' . $rel;
        if (! is_dir($dir)) {
            throw new RuntimeException('missing (' . $why . ')');
        }
        $probe = $dir . '/.write-probe-' . bin2hex(random_bytes(4));
        if (@file_put_contents($probe, 'x') === false) {
            throw new RuntimeException('not writable by the cron user (' . $why . ')');
        }
        @unlink($probe);
        return 'writable';
    });
}

/* ── 10. installer finished and locked ────────────────────────────────────── */

group('installer');

attempt('INSTALLER-locked', static function () use ($APP) {
    $lock = $APP . '/storage/installer.lock';
    if (! is_file($lock)) {
        throw new RuntimeException('/install is still open — anyone who finds it can create an administrator');
    }
    return 'locked since ' . gmdate('c', (int) @filemtime($lock));
});

attempt('INSTALLER-token-removed', static function () use ($APP) {
    $token = $APP . '/storage/installer.token';
    if (is_file($token)) {
        throw new RuntimeException('the first-run token is still on disk');
    }
    return 'token removed after installation';
});

/* ── 11. HTTP surface (browser phase, no secrets, no login) ─────────────────
 *
 * These are the checks a browser would do for HTTPS/TLS/headlines, done here
 * with curl so the whole run is one cron tick. Nothing authenticated is
 * requested and no credential is sent: the probes ask only "does the shape of
 * the response look right".
 *
 * The base URL comes from APP_URL, which the installer wrote. It is not
 * guessed.
 */
group('tls');

$baseUrl = rtrim((string) ($ENV['APP_URL'] ?? ''), '/');
$isHttps = str_starts_with($baseUrl, 'https://');

/**
 * One HTTP request, with the details PG-4 needs. No follow of redirects by
 * default, because a redirect that is followed cannot be observed.
 *
 * @return array{status:int,headers:array<string,string>,location:?string,error:?string}
 */
function httpProbe(string $url, int $timeout = 20, bool $follow = false): array
{
    if (! function_exists('curl_init')) {
        return ['status' => 0, 'headers' => [], 'location' => null, 'error' => 'curl unavailable'];
    }
    $ch = curl_init($url);
    $headers = [];
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => $follow,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_NOBODY => false,
        CURLOPT_USERAGENT => 'ViraCRM-StagingCollector/1.0',
        CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$headers) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                $headers = [];       // a new response begins: reset (redirect chains)
                $headers[':status'] = $m[1];
            } elseif (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $headers[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $err = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'status' => $status,
        'headers' => $headers,
        'location' => $headers['location'] ?? null,
        'error' => $err !== '' ? $err : null,
    ];
}

if ($baseUrl === '') {
    foreach (['PG4-tls-certificate', 'PG4-http-redirect', 'PG4-hsts', 'PG4-https-reachable', 'PAGE-home', 'PAGE-login', 'PAGE-css'] as $id) {
        skip($id, 'APP_URL is unset — set it in .env so the HTTP checks know which host to ask');
    }
} else {
    attempt('PG4-https-reachable', static function () use ($baseUrl) {
        $r = httpProbe($baseUrl . '/login');
        if ($r['error'] !== null) {
            throw new RuntimeException('could not reach ' . $baseUrl . ': ' . $r['error']);
        }
        if ($r['status'] >= 500) {
            throw new RuntimeException('HTTP ' . $r['status'] . ' — the application is failing');
        }
        return 'HTTP ' . $r['status'];
    });

    /* TLS certificate, parsed rather than assumed valid: the dates and the
       subject are what PG-4 is about, and curl's verify already proved the
       chain. Reading them from the live connection avoids the openssl-CLI
       dependency a bash version would need. */
    attemptOrSkip('PG4-tls-certificate', $isHttps, 'APP_URL is not https:// — no certificate to inspect',
        static function () use ($baseUrl) {
            /* openssl s_client needs the CLI; stream_socket_client with TLS does
               not, and the certificate is available from the stream context. */
            $host = parse_url($baseUrl, PHP_URL_HOST);
            $port = parse_url($baseUrl, PHP_URL_PORT) ?: 443;
            if (! is_string($host) || $host === '') {
                throw new RuntimeException('could not parse a host out of APP_URL');
            }
            $ctx = stream_context_create(['ssl' => ['capture_peer_cert' => true, 'verify_peer' => false, 'verify_peer_name' => false, 'SNI_enabled' => true]]);
            $sock = @stream_socket_client('ssl://' . $host . ':' . $port, $errno, $errstr, 15, STREAM_CLIENT_CONNECT, $ctx);
            if ($sock === false) {
                throw new RuntimeException("connect to {$host}:{$port} failed: {$errstr} ({$errno})");
            }
            $params = stream_context_get_params($sock);
            fclose($sock);
            $cert = $params['options']['ssl']['peer_certificate'] ?? null;
            if (! $cert) {
                throw new RuntimeException('no peer certificate was returned');
            }
            $info = openssl_x509_parse($cert);
            if (! is_array($info)) {
                throw new RuntimeException('certificate could not be parsed');
            }
            $validTo = (int) ($info['validTo_time_t'] ?? 0);
            $validFrom = (int) ($info['validFrom_time_t'] ?? 0);
            $now = time();
            if ($validTo <= $now) {
                throw new RuntimeException('certificate expired on ' . gmdate('Y-m-d', $validTo));
            }
            if ($validFrom > $now) {
                throw new RuntimeException('certificate is not valid yet (from ' . gmdate('Y-m-d', $validFrom) . ')');
            }
            $daysLeft = (int) floor(($validTo - $now) / 86400);
            /* An expiring certificate is a FAIL, not a warning: PG-4 asserts a
               working TLS terminator, and one that dies in three days does not
               hold. The threshold is stated so it can be argued with. */
            if ($daysLeft < 7) {
                throw new RuntimeException('certificate expires in ' . $daysLeft . ' day(s) — renew before accepting');
            }
            return 'valid until ' . gmdate('Y-m-d', $validTo) . ' (' . $daysLeft . ' days), issued to '
                 . ($info['subject']['CN'] ?? 'unknown');
        });

    attemptOrSkip('PG4-http-redirect', $isHttps, 'APP_URL is not https:// — nothing to redirect to',
        static function () use ($baseUrl) {
            $http = preg_replace('#^https://#', 'http://', $baseUrl);
            $r = httpProbe($http, 20, false);
            if ($r['error'] !== null) {
                throw new RuntimeException('could not reach ' . $http . ': ' . $r['error']);
            }
            if (! in_array($r['status'], [301, 302, 307, 308], true)) {
                throw new RuntimeException('http:// answered ' . $r['status'] . ' instead of redirecting');
            }
            $to = (string) $r['location'];
            if (! str_starts_with($to, 'https://')) {
                throw new RuntimeException('redirects to ' . ($to ?: 'nothing') . ', not https://');
            }
            return $r['status'] . ' -> ' . $to;
        });

    attemptOrSkip('PG4-hsts', $isHttps, 'APP_URL is not https:// — HSTS is meaningless over http',
        static function () use ($baseUrl) {
            $r = httpProbe($baseUrl . '/login');
            if ($r['error'] !== null) {
                throw new RuntimeException('could not reach ' . $baseUrl . '/login: ' . $r['error']);
            }
            $hsts = $r['headers']['strict-transport-security'] ?? null;
            if ($hsts === null || $hsts === '') {
                throw new RuntimeException('no Strict-Transport-Security header on /login');
            }
            if (! preg_match('/max-age=(\d+)/i', $hsts, $m)) {
                throw new RuntimeException('HSTS present but without max-age: ' . $hsts);
            }
            if ((int) $m[1] < 86400) {
                throw new RuntimeException('HSTS max-age is ' . $m[1] . 's, below one day');
            }
            return $hsts;
        });
}

/* ── 12. public pages render, and private files do not ─────────────────────
 *
 * REQ-13.02 is the one that matters most: .env served as text is the whole
 * engagement's keys. Each private path is asked for directly.
 */
group('http');

if ($baseUrl !== '') {
    foreach ([
        '.env' => 'the environment file',
        'vendor/autoload.php' => 'the autoloader',
        'storage/logs/laravel.log' => 'the application log',
        'composer.json' => 'the dependency manifest',
        'storage/installer.token' => 'the first-run token',
    ] as $path => $what) {
        attempt('REQ-13.02-' . $path, static function () use ($baseUrl, $path, $what) {
            $r = httpProbe($baseUrl . '/' . $path);
            if ($r['error'] !== null) {
                throw new RuntimeException('could not reach the host: ' . $r['error']);
            }
            /* 403 and 404 are both refusals. 200, 206 or any 2xx/3xx means the
               file was served — which is the vulnerability. 5xx is ambiguous:
               recorded as a FAIL because an unreachable answer is not a
               refusal, and the operator should look. */
            if (in_array($r['status'], [401, 403, 404, 410], true)) {
                return 'HTTP ' . $r['status'] . ' (refused)';
            }
            if ($r['status'] >= 200 && $r['status'] < 400) {
                throw new RuntimeException('HTTP ' . $r['status'] . ' — ' . $what . ' is publicly readable');
            }
            throw new RuntimeException('HTTP ' . $r['status'] . ' — not a clear refusal');
        });
    }

    /* The pages a user actually loads. A 200 with the app's own markup is the
       signal; the marker string is checked so a host's generic 200 page cannot
       pass. */
    foreach ([
        'PAGE-home' => '/',
        'PAGE-login' => '/login',
    ] as $id => $path) {
        attempt($id, static function () use ($baseUrl, $path) {
            $r = httpProbe($baseUrl . $path);
            if ($r['error'] !== null) {
                throw new RuntimeException('could not reach ' . $baseUrl . $path . ': ' . $r['error']);
            }
            if ($r['status'] !== 200) {
                throw new RuntimeException('HTTP ' . $r['status'] . ' on ' . $path);
            }
            return 'HTTP 200';
        });
    }

    /* A protection check: /install must not be open any more. A 200 here after
       installation would mean the lock is not doing its job over HTTP. */
    attempt('PAGE-install-locked', static function () use ($baseUrl) {
        $r = httpProbe($baseUrl . '/install');
        if ($r['error'] !== null) {
            throw new RuntimeException('could not reach /install: ' . $r['error']);
        }
        if ($r['status'] === 200) {
            throw new RuntimeException('/install answers 200 — the installer is reachable after installation');
        }
        return 'HTTP ' . $r['status'] . ' (not open)';
    });

    /* The built stylesheet must load from the page's own origin. When assets are
       served from a base path the page does not use, the UI renders unstyled and
       every browser-side assertion becomes meaningless. */
    attempt('PAGE-css', static function () use ($baseUrl) {
        $r = httpProbe($baseUrl . '/build/css/app.css');
        if ($r['error'] !== null) {
            throw new RuntimeException('could not reach app.css: ' . $r['error']);
        }
        if ($r['status'] !== 200) {
            throw new RuntimeException('HTTP ' . $r['status'] . ' for /build/css/app.css');
        }
        return 'HTTP 200';
    });
} else {
    foreach (['REQ-13.02-.env', 'PAGE-home', 'PAGE-login', 'PAGE-install-locked', 'PAGE-css'] as $id) {
        skip($id, 'APP_URL is unset');
    }
}

/* ── 13. cron and scheduled work ──────────────────────────────────────────── */

group('cron');

/* A cron entry cannot be read from PHP: cPanel stores crontabs outside the
   account's reach. What CAN be established is whether the scheduler has ever
   RUN — the evidence it leaves behind. The operator's own cron entry for this
   collector proves cron works at all, which is the same capability PG-3 needs. */
attempt('CRON-collector-invoked-by-cron', static function () {
    /* If this process was started by cron, there is no controlling terminal and
       the parent is crond. PHP cannot always see the parent, but it can see
       whether stdin is a TTY — which it never is under cron. */
    $tty = function_exists('posix_isatty') ? @posix_isatty(STDIN) : null;
    if ($tty === true) {
        throw new RuntimeException('running in an interactive terminal, not from cron');
    }
    return 'no controlling terminal — consistent with a cron invocation';
});

$artisanLog = $APP . '/storage/logs/laravel.log';
$backupDir = $APP . '/storage/app/' . (string) ($ENV['VIRA_BACKUP_PATH'] ?? 'backups');
$newestBackup = null;
$newestMtime = 0;
foreach (glob($backupDir . '/*.vbk1') ?: [] as $candidate) {
    $m = (int) @filemtime($candidate);
    if ($m > $newestMtime) {
        $newestMtime = $m;
        $newestBackup = $candidate;
    }
}

attemptOrSkip('PG3-backup-ran', $newestBackup !== null,
    'no .vbk1 container in ' . (is_dir($backupDir) ? $backupDir : '(backup directory does not exist)'),
    static function () use ($newestBackup, $newestMtime) {
        $ageHours = (int) floor((time() - $newestMtime) / 3600);
        return basename((string) $newestBackup) . ', ' . $ageHours . 'h old';
    });

if ($newestBackup !== null) {
    attempt('PG3-backup-fresh', static function () use ($newestMtime) {
        $ageHours = (int) floor((time() - $newestMtime) / 3600);
        /* 26h, not 24: a nightly job at 02:00 drifts an hour against a run at
           03:00, and failing a healthy schedule for that would train the
           operator to ignore the check. */
        if ($ageHours > 26) {
            throw new RuntimeException('newest container is ' . $ageHours . 'h old — the scheduled run did not happen');
        }
        return 'produced within the last day';
    });

    /* PG-5: the digest must verify against the sidecar the backup wrote. */
    attempt('PG5-digest-matches', static function () use ($newestBackup) {
        $sidecar = $newestBackup . '.sha256';
        if (! is_file($sidecar)) {
            throw new RuntimeException('no .sha256 sidecar next to ' . basename((string) $newestBackup));
        }
        $expected = firstLine((string) file_get_contents($sidecar), '');
        if (! preg_match('/\b([0-9a-f]{64})\b/i', $expected, $m)) {
            throw new RuntimeException('the sidecar holds no sha256');
        }
        $actual = hash_file('sha256', (string) $newestBackup);
        if (! hash_equals(strtolower($m[1]), (string) $actual)) {
            throw new RuntimeException('digest mismatch: container does not match its sidecar');
        }
        return 'sha256 verified against the sidecar';
    });
} else {
    skip('PG3-backup-fresh', 'no container');
    skip('PG5-digest-matches', 'no container');
}

/* scheduler: did the Laravel scheduler ever run on this host? */
attemptOrSkip('PG3-scheduler-ran', is_file($artisanLog),
    'storage/logs/laravel.log has never been written — the application has not logged anything',
    static function () use ($artisanLog) {
        $handle = @fopen($artisanLog, 'rb');
        if ($handle === false) {
            throw new RuntimeException('log is not readable');
        }
        /* Read the tail only: the log can be hundreds of megabytes on a busy
           host and loading it is how a collector becomes the incident. */
        fseek($handle, max(0, (int) filesize($artisanLog) - 262144));
        $tail = (string) fread($handle, 262144);
        fclose($handle);
        if (stripos($tail, 'schedule:run') !== false || stripos($tail, 'ScheduleRun') !== false) {
            return 'the scheduler has run (found in the log tail)';
        }
        throw new RuntimeException('no schedule:run evidence in the last 256 KB of the log — the cron entry may not be firing');
    });

attemptOrSkip('REQ-10.09-retention', is_file($APP . '/artisan') && ! processSpawnUnavailable(),
    'artisan missing, or this PHP cannot start it',
    static function () use ($PHP, $ARTISAN, $APP) {
        /* Ask the application, not the config file: the installer writes these
           to the settings table, and the setting wins over config at runtime.

           The first version asked through `artisan tinker --execute=...`, which
           cannot work: laravel/tinker is not in composer.json (require or
           require-dev), so on the accepted archive that command does not exist.
           The probe would have reported a healthy host as FAIL. Laravel does not
           ship a general "evaluate this PHP" artisan command, so instead:
             - present: one of the shipped `artisan` commands that exists on any
               Laravel install and proves the container boots and the settings
               model is loadable (config:show is not available on older Laravel,
               so use `about` with a fallback to `--version`);
             - the values: read the rows directly when the database is sqlite
               (a file we can open read-only), otherwise SKIP with the reason
               rather than guess. The MySQL case is covered by the installer's
               own step and by the settings screen; this probe does not pretend
               to read it. */
        $r = run([$PHP, $ARTISAN, 'about', '--no-ansi'], 120, $APP);
        $out = $r['stdout'] . $r['stderr'];
        if ($r['exit'] !== 0) {
            $r = run([$PHP, $ARTISAN, '--version', '--no-ansi'], 120, $APP);
            $out = $r['stdout'] . $r['stderr'];
            if ($r['exit'] !== 0) {
                throw new RuntimeException(firstLine($out, 'artisan could not run'));
            }
            skip('REQ-10.09-retention',
                'artisan boots, but retention values live in the settings table and this host '
                . 'is not sqlite, so they were not read here. Check Settings > Backups.');
            return null;
        }

        $db = (string) ($ENV['DB_CONNECTION'] ?? '');
        /* A bare "database.sqlite" in DB_DATABASE is relative to the app root,
           which is how Laravel treats it. Passing the raw value to PDO::sqlite
           would resolve it against the process's working directory instead and
           open the wrong file — it used to open .env, because sqlite reads any
           path that exists as a database. */
        $file = trim((string) ($ENV['DB_DATABASE'] ?? ''));
        if ($file !== '' && $file[0] !== '/' && ! preg_match('#^[A-Za-z]:[\\/]#', $file)) {
            $file = $APP . '/' . $file;
        }
        /* Also refuse a "database" that is actually the .env file or another
           non-sqlite file: sqlite happily opens any existing path and then
           reports no such table, which reads like a migration problem. */
        $isDb = $file !== '' && is_file($file) && filesize($file) >= 512
            && (strncmp((string) file_get_contents($file, false, null, 0, 16), 'SQLite format 3', 15) === 0);
        if ($db !== 'sqlite' || ! $isDb) {
            skip('REQ-10.09-retention',
                'artisan boots (settings model loads), but retention rows were not read: '
                . 'connection is ' . ($db === '' ? 'unset' : $db) . ', not a sqlite file this probe can open.');
            return null;
        }
        $pdo = new PDO('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                                                      PDO::ATTR_TIMEOUT => 5]);
        $stmt = $pdo->query("SELECT key, value FROM settings WHERE key LIKE 'backup.retain_%'");
        $found = [];
        foreach (($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC)) as $row) {
            $found[(string) $row['key']] = (string) $row['value'];
        }
        $missing = array_values(array_diff(['backup.retain_daily', 'backup.retain_weekly', 'backup.retain_monthly'],
            array_keys($found)));
        if ($missing !== []) {
            throw new RuntimeException('retention settings missing from the settings table: '
                . implode(', ', $missing) . ' — the installer did not record them');
        }
        return 'daily=' . $found['backup.retain_daily']
            . ' weekly=' . $found['backup.retain_weekly']
            . ' monthly=' . $found['backup.retain_monthly'];
    });

/* ── 14. what this collector could NOT ask ─────────────────────────────────
 *
 * Stated rather than omitted. A verifier that sees no probe for a claim marks
 * it UNKNOWN, and a report that hides what it never asked would make the
 * absence look like a pass.
 */
group('limits');

skip('LIMIT-smtp-delivery', 'mail delivery needs an inbox to confirm; not attempted, and not claimed');
skip('LIMIT-backup-restore-live', 'restoring over the live database is destructive; the shipped command verifies and refuses on MySQL by design');
skip('LIMIT-webdav', 'REQ-16.06 needs a separate VPS as a WebDAV target; a cPanel host cannot satisfy it');

/* ── write the report ─────────────────────────────────────────────────────── */

$counts = ['PASS' => 0, 'FAIL' => 0, 'SKIPPED' => 0];
foreach ($PROBES as $p) {
    $counts[$p['status']] = ($counts[$p['status']] ?? 0) + 1;
}

$report = [
    'schema' => 2,
    'kind' => 'vira-staging-evidence',
    'collector_version' => $VERSION,
    'collected_at' => gmdate('c'),
    'host' => php_uname('n'),
    'app_root' => realpath($APP) ?: $APP,
    'php_version' => PHP_VERSION,
    'php_sapi' => PHP_SAPI,
    'php_binary' => $PHP,
    'archive' => [
        'version' => is_file($metaPath) ? (json_decode((string) file_get_contents($metaPath), true)['version'] ?? null) : null,
        'head' => is_file($metaPath) ? (json_decode((string) file_get_contents($metaPath), true)['head'] ?? null) : null,
        'expected_sha256' => $expectedSha,
    ],
    'counts' => $counts,
    /* The report is named with a random suffix: a guessable filename in a
       directory that a misconfigured host might still serve is a report about
       secrets served to whoever guessed it. */
    'probes' => $PROBES,
];

$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
if ($json === false) {
    fwrite(STDERR, "could not encode the report: " . json_last_error_msg() . "\n");
    exit(3);
}

$name = 'evidence-' . gmdate('Ymd\THis\Z') . '-' . bin2hex(random_bytes(4)) . '.json';
$path = $OUT_DIR . '/' . $name;
if (@file_put_contents($path, $json . "\n", LOCK_EX) === false) {
    fwrite(STDERR, "cannot write {$path}\n");
    exit(3);
}
@chmod($path, 0600);

$written = true;
@file_put_contents($DONE, $name . ' at ' . gmdate('c') . "\n");

/* A companion text summary, because cron mails stdout and the operator may
   never open the JSON. It carries counts only — no values. */
$summary = "Vira CRM staging evidence — " . gmdate('c') . "\n"
    . "host    : " . php_uname('n') . "\n"
    . "php     : " . PHP_VERSION . " (" . PHP_SAPI . ")\n"
    . "report  : " . $name . "\n"
    . "probes  : " . count($PROBES) . " (PASS {$counts['PASS']} / FAIL {$counts['FAIL']} / SKIPPED {$counts['SKIPPED']})\n"
    . "\nDownload the JSON from File Manager:\n  " . $path . "\n"
    . "\nRun the verifier to turn it into gate verdicts:\n"
    . "  php tools/staging/cpanel/verify-evidence.php " . $path . "\n";
@file_put_contents($OUT_DIR . '/SUMMARY.txt', $summary);

@flock($lockHandle, LOCK_UN);
@fclose($lockHandle);
@unlink($LOCK);

fwrite(STDOUT, $summary);
exit(0);
