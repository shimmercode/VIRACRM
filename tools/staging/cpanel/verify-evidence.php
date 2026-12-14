<?php
/**
 * Vira CRM — staging evidence verifier, PHP only (no Node, no SSH).
 *
 * Takes the JSON written by collect-evidence.php and turns observations into
 * PG-1..PG-5 verdicts. Run it from Cron Jobs, or from File Manager's "Run PHP
 * script" if the host offers one; either way it prints a report and writes a
 * companion .verdict.json next to the evidence file.
 *
 * THE REFUSALS ARE THE PRODUCT
 * ----------------------------
 * A verifier that is generous is worse than no verifier: it launders an
 * unproven gate into a green one. So:
 *
 *   * A gate whose probes were all SKIPPED is UNKNOWN, never PASS.
 *   * A gate with a FAIL is FAIL.
 *   * A gate with a probe absent from the bundle is UNKNOWN.
 *   * A bundle that does not name the archive it describes is REFUSED.
 *
 * `--self-test` exercises all four against synthetic bundles, and exits non-zero
 * if any of them regresses.
 *
 * EXIT CODES
 *   0  every gate PASS
 *   1  at least one gate not PASS
 *   2  the bundle is unusable (bad JSON, wrong shape, unidentified archive)
 *   3  the verifier itself could not run (bad usage)
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    header('HTTP/1.1 403 Forbidden', true, 403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "This file runs from the command line only.\n";
    exit(1);
}

const VERIFIER_VERSION = '1.0.0';

/* ── the mapping ────────────────────────────────────────────────────────────
 *
 * Probe ids to gates, written down once. The alternative — letting the verdict
 * be read off a human's summary of the run — is how "looks fine" becomes PASS.
 */
function gateDefinitions(): array
{
    return [
        'PG-1' => [
            'title' => 'Composer reproducibility',
            'claim' => 'composer validate --strict passes, the lock resolves on this host, and the declared post-autoload-dump script runs',
            'probes' => [
                'PG1-composer-present',
                'PG1-composer-version',
                'PG1-composer-validate',
                'PG1-composer-install-dry-run',
                'PG1-composer-scripts',
                'PG1-post-autoload-dump',
                'PG1-package-discover',
            ],
        ],
        'PG-2' => [
            'title' => 'MySQL backup/restore',
            'claim' => 'the host runs a supported server, the driver resolves, the schema is migrated',
            'probes' => ['DB-config', 'DB-server-version', 'DB-server-supported', 'PG2-driver', 'DB-tables'],
        ],
        'PG-3' => [
            'title' => 'Scheduled backup + cron',
            'claim' => 'cron invokes PHP, the scheduler has run, and an unattended backup produced a fresh container',
            'probes' => ['CRON-collector-invoked-by-cron', 'PG3-backup-ran', 'PG3-backup-fresh', 'PG3-scheduler-ran'],
        ],
        'PG-4' => [
            'title' => 'TLS + trusted proxies',
            'claim' => 'a valid certificate is served, http redirects to https, HSTS is sent',
            'probes' => ['PG4-https-reachable', 'PG4-tls-certificate', 'PG4-http-redirect', 'PG4-hsts'],
        ],
        'PG-5' => [
            'title' => 'Private-file backup + SHA-256',
            'claim' => 'a backup container exists on the host and its digest verifies against its sidecar',
            'probes' => ['PG5-digest-matches'],
        ],
    ];
}

/**
 * Requirements from the brief, tracked beside the gates because they block
 * acceptance the same way and the owner asked for them by name.
 */
function requirementDefinitions(): array
{
    return [
        'REQ-12.07' => ['title' => 'Scheduler operation', 'probes' => ['PG3-scheduler-ran']],
        'REQ-12.08' => ['title' => 'Timezone decided by the operator', 'probes' => ['REQ-12.08-timezone']],
        'REQ-13.02' => [
            'title' => 'Private files not served over HTTP',
            'probes' => [
                'REQ-13.02-.env',
                'REQ-13.02-vendor/autoload.php',
                'REQ-13.02-storage/logs/laravel.log',
                'REQ-13.02-composer.json',
                'REQ-13.02-storage/installer.token',
            ],
        ],
        'REQ-10.09' => ['title' => 'Backup retention decided by the operator', 'probes' => ['REQ-10.09-retention']],
        'REQ-16.06' => [
            'title' => 'WebDAV destination',
            'probes' => [],
            'outOfScope' => 'needs a VPS as a WebDAV target; a cPanel host cannot satisfy it',
        ],
        'PLATFORM-php' => ['title' => 'PHP 8.2+', 'probes' => ['PLATFORM-php-version']],
        'PLATFORM-intl' => [
            'title' => 'ext-intl with a working fa_IR collator',
            'probes' => ['EXT-intl', 'EXT-intl-icu', 'EXT-intl-collation-fa'],
        ],
        'PLATFORM-ext' => [
            'title' => 'declared extensions',
            'probes' => ['EXT-pdo', 'EXT-pdo_mysql', 'EXT-mbstring', 'EXT-gd', 'EXT-zip',
                         'EXT-openssl', 'EXT-fileinfo', 'EXT-json', 'EXT-tokenizer', 'EXT-ctype', 'EXT-curl'],
        ],
        'SECURITY-env' => [
            'title' => 'production posture (APP_ENV, APP_DEBUG, APP_URL, distinct keys)',
            'probes' => ['ENV-app-env', 'ENV-app-debug', 'ENV-app-url', 'SECRET-independence',
                         'SECRET-APP_KEY', 'SECRET-VIRA_CREDENTIAL_KEY', 'SECRET-VIRA_BACKUP_KEY', 'SECRET-VIRA_PDF_KEY'],
        ],
        'SECURITY-headers' => ['title' => 'HSTS over TLS', 'probes' => ['PG4-hsts']],
        'INSTALLER-locked' => [
            'title' => 'installer locked, first-run token removed',
            'probes' => ['INSTALLER-locked', 'INSTALLER-token-removed'],
        ],
        'STORAGE-writable' => [
            'title' => 'every writable path the application needs',
            'probes' => ['WRITABLE-storage/app', 'WRITABLE-storage/framework/cache',
                         'WRITABLE-storage/framework/sessions', 'WRITABLE-storage/framework/views',
                         'WRITABLE-storage/logs', 'WRITABLE-bootstrap/cache'],
        ],
        'APP-boots' => ['title' => 'artisan runs and install-check reports READY', 'probes' => ['APP-artisan-runs', 'APP-install-check']],
        'PAGES-render' => ['title' => 'home, login and the built stylesheet load', 'probes' => ['PAGE-home', 'PAGE-login', 'PAGE-css']],
        'DEPLOY-shape' => ['title' => 'public/ is the Document Root material', 'probes' => ['DEPLOY-public-dir']],
    ];
}

/**
 * Evaluate one claim against the bundle.
 *
 * @param array<string,mixed> $spec
 * @param array<string,array{status:string,detail:string}> $byId
 * @return array{verdict:string,reason:string}
 */
function evaluate(array $spec, array $byId): array
{
    $probes = $spec['probes'] ?? [];

    if (count($probes) === 0) {
        return ['verdict' => 'UNKNOWN', 'reason' => $spec['outOfScope'] ?? 'no probes defined'];
    }

    $passed = 0;
    $failed = 0;
    $skipped = 0;
    $missing = [];
    $firstFail = null;
    $firstSkip = null;

    foreach ($probes as $id) {
        if (! isset($byId[$id])) {
            $missing[] = $id;
            continue;
        }
        $p = $byId[$id];
        switch ($p['status']) {
            case 'PASS':
                $passed++;
                break;
            case 'FAIL':
                $failed++;
                $firstFail ??= $id . ': ' . $p['detail'];
                break;
            default:
                $skipped++;
                $firstSkip ??= $id . ': ' . $p['detail'];
        }
    }

    /* No probe at all for this claim: the collector could not ask it. Never a
       pass — this is the branch that keeps a not-checked gate open. */
    if (count($missing) === count($probes)) {
        return ['verdict' => 'UNKNOWN',
                'reason' => 'no probe for this claim appears in the bundle (the collector could not ask it here)'];
    }

    if ($failed > 0) {
        return ['verdict' => 'FAIL', 'reason' => (string) $firstFail];
    }

    if ($skipped > 0) {
        return ['verdict' => 'UNKNOWN', 'reason' => (string) $firstSkip];
    }

    if (count($missing) > 0) {
        return ['verdict' => 'UNKNOWN', 'reason' => 'missing probe(s): ' . implode(', ', $missing)];
    }

    return ['verdict' => 'PASS', 'reason' => $spec['claim'] ?? (count($probes) . ' probe(s) passed')];
}

const ICON = ['PASS' => '[PASS]   ', 'FAIL' => '[FAIL]   ', 'UNKNOWN' => '[UNKNOWN]'];

/**
 * Produce the report text and the verdict structure.
 *
 * @return array{exit:int,lines:array<int,string>,verdict:?array}
 */
function verify(array $bundle): array
{
    $lines = [];
    $byId = [];

    /* A bundle whose "probes" is not a list is not a bundle. This used to be
       checked only in the CLI entry point, so the library call (and therefore
       the self-test) warned and then reported every gate UNKNOWN-fail; the CLI
       still refused correctly, which is why the gap went unnoticed. Move the
       refusal into the one function both paths use. */
    if (! isset($bundle['probes']) || ! is_array($bundle['probes'])) {
        $lines[] = '';
        $lines[] = '[REFUSED] not an evidence bundle: "probes" is missing or is not an array.';
        return ['exit' => 2, 'lines' => $lines, 'verdict' => null];
    }

    foreach ($bundle['probes'] as $p) {
        if (is_array($p) && isset($p['id'])) {
            $byId[$p['id']] = ['status' => (string) ($p['status'] ?? 'FAIL'),
                               'detail' => (string) ($p['detail'] ?? '')];
        }
    }

    $archive = $bundle['archive'] ?? [];
    $expected = $archive['expected_sha256'] ?? null;

    $lines[] = '';
    $lines[] = '======================================================================';
    $lines[] = ' Vira CRM — staging evidence verdict';
    $lines[] = '======================================================================';
    $lines[] = ' verifier      : ' . VERIFIER_VERSION;
    $lines[] = ' host          : ' . ($bundle['host'] ?? '?');
    $lines[] = ' collected     : ' . ($bundle['collected_at'] ?? '?');
    $lines[] = ' app root      : ' . ($bundle['app_root'] ?? '?');
    $lines[] = ' php           : ' . ($bundle['php_version'] ?? '?') . ' (' . ($bundle['php_sapi'] ?? '?') . ')';
    $lines[] = sprintf(' archive       : version %s, commit %s',
        (string) ($archive['version'] ?? '?'), (string) ($archive['head'] ?? '?'));
    $lines[] = '';

    /* The bundle must name the build it describes. Without that, the
       observations are about an unknown artefact and comparing them to the
       accepted release is guesswork dressed as evidence. */
    $identified = is_string($expected) && preg_match('/^[0-9a-f]{64}$/i', $expected) === 1;
    if (! $identified) {
        $lines[] = '[REFUSED] this bundle does not name the archive it was collected';
        $lines[] = '          against. VIRA-CRM-FINAL-SHA256.txt was not found beside the';
        $lines[] = '          application, so the collector could not record an expected hash.';
        $lines[] = '          Observations about an unidentified build say nothing about this one.';
        $lines[] = '';
        return ['exit' => 2, 'lines' => $lines, 'verdict' => null];
    }

    $gateResults = [];
    $allPass = true;

    $lines[] = '── Gates ─────────────────────────────────────────────────────────────';
    foreach (gateDefinitions() as $id => $spec) {
        $r = evaluate($spec, $byId);
        $gateResults[$id] = ['title' => $spec['title']] + $r;
        if ($r['verdict'] !== 'PASS') {
            $allPass = false;
        }
        $lines[] = sprintf(' %-6s %s %s', $id, ICON[$r['verdict']] ?? '[?]', $spec['title']);
        if ($r['verdict'] !== 'PASS') {
            $lines[] = '        ' . $r['reason'];
        }
    }

    $lines[] = '';
    $lines[] = '── Requirements ──────────────────────────────────────────────────────';
    $reqResults = [];
    foreach (requirementDefinitions() as $id => $spec) {
        $r = evaluate($spec, $byId);
        $reqResults[$id] = ['title' => $spec['title']] + $r;
        $marker = $r['verdict'] === 'PASS' ? '[PASS]'
            : (! empty($spec['outOfScope']) ? '[SCOPE]' : '[NOT PASS]');
        $lines[] = sprintf(' %-10s %-18s %s', $marker, $id, $spec['title']);
        if ($r['verdict'] !== 'PASS') {
            $lines[] = '             ' . $r['verdict'] . ': ' . $r['reason'];
        }
    }

    /* Requirements decide acceptance too.
     *
     * They used to be printed and then ignored: only the five gates fed the exit
     * code. So a bundle where .env was served over HTTP, ext-intl was missing
     * and the installer was still unlocked exited 0 and printed "every gate
     * passed". The five negative tests that caught this (T8..T12) were written
     * to attack exactly that — a green gate table over a host that leaks
     * secrets — and the verifier failed all five before this change.
     *
     * Out-of-scope requirements (REQ-16.06) are neither passed nor failed: they
     * are reported as SCOPE and excluded from the tally. */

    $reqTally = ['PASS' => 0, 'FAIL' => 0, 'UNKNOWN' => 0, 'SCOPE' => 0];
    $openRequirements = [];
    foreach ($reqResults as $id => $r) {
        if (! empty(requirementDefinitions()[$id]['outOfScope'])) {
            $reqTally['SCOPE']++;
            continue;
        }
        $reqTally[$r['verdict']]++;
        if ($r['verdict'] !== 'PASS') {
            $openRequirements[$id] = $r['verdict'];
        }
    }
    $accepted = $allPass && $openRequirements === [];

    $lines[] = '';
    $lines[] = '── Summary ───────────────────────────────────────────────────────────';
    $tally = ['PASS' => 0, 'FAIL' => 0, 'UNKNOWN' => 0];
    foreach ($gateResults as $r) {
        $tally[$r['verdict']]++;
    }
    $counts = $bundle['counts'] ?? [];
    $lines[] = sprintf(' gates        : %d PASS · %d FAIL · %d UNKNOWN', $tally['PASS'], $tally['FAIL'], $tally['UNKNOWN']);
    $lines[] = sprintf(' requirements : %d PASS · %d FAIL · %d UNKNOWN · %d out of scope',
        $reqTally['PASS'], $reqTally['FAIL'], $reqTally['UNKNOWN'], $reqTally['SCOPE']);
    $lines[] = sprintf(' probes       : %d recorded · %d PASS · %d FAIL · %d SKIPPED',
        count($bundle['probes'] ?? []),
        (int) ($counts['PASS'] ?? 0), (int) ($counts['FAIL'] ?? 0), (int) ($counts['SKIPPED'] ?? 0));
    $lines[] = '';

    if ($accepted) {
        $lines[] = ' VERDICT: ACCEPTED — every gate and every in-scope requirement passed on this host.';
        $lines[] = ' A human still confirms the bundle came from the staging host with the';
        $lines[] = ' accepted archive; this tool cannot tell a real host from an imitation.';
    } elseif ($allPass) {
        $lines[] = ' VERDICT: NOT ACCEPTED — all five gates pass, but requirements are open:';
        foreach ($openRequirements as $id => $v) {
            $lines[] = sprintf('          %-18s %s', $id, $v);
        }
        $lines[] = ' A passing gate does not cover these; acceptance needs both.';
    } else {
        $lines[] = ' VERDICT: NOT ACCEPTED — see the gate lines above.';
        $lines[] = ' Every FAIL and UNKNOWN names what is missing. UNKNOWN is not a pass:';
        $lines[] = ' it means the bundle did not answer the question.';
    }
    if ($openRequirements !== [] && ! $allPass) {
        $lines[] = sprintf(' %d requirement(s) are also open; see the requirements block.', count($openRequirements));
    }
    $lines[] = '';

    return [
        'exit' => $accepted ? 0 : 1,
        'lines' => $lines,
        'verdict' => [
            'schema' => 1,
            'verifier_version' => VERIFIER_VERSION,
            'verified_at' => gmdate('c'),
            'source_report' => null,
            'archive' => $archive,
            'gates' => $gateResults,
            'requirements' => $reqResults,
            'all_gates_pass' => $allPass,
            'all_requirements_pass' => $openRequirements === [],
            'open_requirements' => $openRequirements,
            'accepted' => $accepted,
        ],
    ];
}

/* ── self-test ────────────────────────────────────────────────────────────
 *
 * Four refusals and one acceptance. If any of them regresses, the tool exits
 * non-zero — because a verifier that has quietly become generous would report
 * success for a host it never checked.
 */
function selfTest(): int
{
    /* Every probe any gate or requirement names, marked PASS. */
    $all = [];
    foreach (array_merge(array_values(gateDefinitions()), array_values(requirementDefinitions())) as $spec) {
        foreach (($spec['probes'] ?? []) as $id) {
            $all[$id] = 'PASS';
        }
    }
    $mk = static function (array $statuses, ?string $sha = null): array {
        $probes = [];
        foreach ($statuses as $id => $status) {
            $probes[] = ['id' => $id, 'status' => $status, 'detail' => 'synthetic ' . $status, 'group' => 'test'];
        }
        return [
            'schema' => 2,
            'host' => 'selftest',
            'collected_at' => 'now',
            'app_root' => '/x',
            'php_version' => PHP_VERSION,
            'php_sapi' => 'cli',
            'archive' => ['version' => '1.0.0', 'head' => 'deadbeef',
                          'expected_sha256' => $sha ?? str_repeat('a', 64)],
            'counts' => [],
            'probes' => $probes,
        ];
    };

    $cases = [];
    $cases[] = ['every probe passes -> PASS', $mk($all), 0];

    $oneFail = $all;
    $oneFail['DB-server-version'] = 'FAIL';
    $cases[] = ['a PG-2 probe fails -> exit 1', $mk($oneFail), 1];

    $g4Skipped = $all;
    foreach (gateDefinitions()['PG-4']['probes'] as $id) {
        $g4Skipped[$id] = 'SKIPPED';
    }
    $cases[] = ['PG-4 entirely skipped -> UNKNOWN, exit 1', $mk($g4Skipped), 1];

    $g1Missing = $all;
    foreach (gateDefinitions()['PG-1']['probes'] as $id) {
        unset($g1Missing[$id]);
    }
    $cases[] = ['PG-1 probes absent -> UNKNOWN, exit 1', $mk($g1Missing), 1];

    $unidentified = $mk($all, '');
    $cases[] = ['unidentified archive -> REFUSED, exit 2', $unidentified, 2];

    $failures = 0;
    $out = ['', 'verifier self-test'];
    foreach ($cases as [$name, $bundle, $expect]) {
        $r = verify($bundle);
        $ok = $r['exit'] === $expect;
        if (! $ok) {
            $failures++;
        }
        $out[] = sprintf('  %s %s — exit %d, expected %d', $ok ? 'ok  ' : 'FAIL', $name, $r['exit'], $expect);
    }
    $out[] = '';
    $out[] = sprintf('%d/%d self-test cases passed', count($cases) - $failures, count($cases));
    $out[] = '';
    fwrite(STDOUT, implode("\n", $out));

    return $failures === 0 ? 0 : 1;
}

/* ── main ──────────────────────────────────────────────────────────────────
 *
 * Guarded by a constant so selftest.php can include this file for its functions
 * without the include turning into a second run of the CLI entry point.
 *
 * The first version had no such guard, and selftest.php shelled out to a fresh
 * `php verify-evidence.php` per case. That worked on a normal CLI but not in the
 * development sandbox (php-wasm has no proc_open) and not on cPanel hosts that
 * disable exec()/proc_open in disable_functions — i.e. exactly the hosts this
 * kit is for. In-process tests exercise the same decision logic with no
 * subprocess, and the CLI exit codes are checked separately when exec exists.
 */

if (! defined('VIRA_VERIFY_LIBRARY_ONLY')) {
    exit(viraVerifyMain($argv ?? []));
}

/**
 * CLI entry point: parse arguments, verify, optionally write the verdict file.
 *
 * @param array<int,string> $argv
 */
function viraVerifyMain(array $argv): int
{
    $arg = $argv[1] ?? null;

    if ($arg === '--self-test') {
        return selfTest();
    }

    if ($arg === null || $arg === '--help' || $arg === '-h') {
        fwrite(STDOUT, <<<TXT

  php tools/staging/cpanel/verify-evidence.php <evidence.json>
  php tools/staging/cpanel/verify-evidence.php --self-test

  Turns the JSON written by collect-evidence.php into PG-1..PG-5 verdicts.
  Writes <evidence>.verdict.json beside the input and prints the report.

  UNKNOWN is not PASS. An unidentified archive is REFUSED.

TXT);
        return $arg === null ? 3 : 0;
    }

    if (! is_file($arg)) {
        fwrite(STDERR, "no such file: {$arg}\n");
        return 2;
    }

    $bundle = json_decode((string) file_get_contents($arg), true);
    if (! is_array($bundle)) {
        fwrite(STDERR, "not valid JSON: " . json_last_error_msg() . "\n");
        return 2;
    }
    if (! isset($bundle['probes']) || ! is_array($bundle['probes'])) {
        fwrite(STDERR, "not an evidence bundle: expected an object with a \"probes\" array\n");
        return 2;
    }

    $result = verify($bundle);
    fwrite(STDOUT, implode("\n", $result['lines']));

    if ($result['verdict'] !== null) {
        $result['verdict']['source_report'] = basename($arg);
        $outPath = preg_replace('/\.json$/i', '', $arg) . '.verdict.json';
        $json = json_encode($result['verdict'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json !== false && @file_put_contents($outPath, $json . "\n", LOCK_EX) !== false) {
            @chmod($outPath, 0600);
            fwrite(STDOUT, "verdict written: {$outPath}\n\n");
        }
    }

    return $result['exit'];
}
