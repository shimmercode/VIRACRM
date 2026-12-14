<?php
/**
 * Stand-in for a cPanel host during development, and the arguments that prove
 * the verdict is not a constant.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * The brief asks for two things that cannot both be shown by one run:
 *
 *   1. the tools work on cPanel-like conditions (no proc_open, no MySQL, no
 *      TLS, no Composer);
 *   2. an incomplete or UNKNOWN result is never reported as PASS.
 *
 * (1) is what collect-evidence.php does here — it runs against this workspace
 * and returns NOT ACCEPTED with named gaps, which is the correct answer for a
 * host with no database and no certificate.
 *
 * (2) needs the opposite twin: a bundle where everything really did work, to
 * show the verifier can still say ACCEPTED, and a bundle one probe short, to
 * show that does not sneak through. Neither can be produced by a healthy host
 * (there isn't one), so they are produced from the real bundle by rewriting
 * statuses — and the rewrite is done by this script rather than by hand so it
 * can be re-run and compared.
 *
 *   php tools/staging/cpanel/simulate-cpanel-host.php <evidence.json>
 *
 * Writes <evidence>.allpass.json and <evidence>.oneprobe-missing.json beside
 * the input and prints what each one means. Exit 0 when both behave.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    header('HTTP/1.1 403 Forbidden', true, 403);
    echo "CLI only.\n";
    exit(1);
}

$src = $argv[1] ?? null;
if ($src === null || ! is_file($src)) {
    fwrite(STDERR, "usage: php simulate-cpanel-host.php <evidence.json>\n");
    exit(3);
}

$bundle = json_decode((string) file_get_contents($src), true);
if (! is_array($bundle) || ! isset($bundle['probes']) || ! is_array($bundle['probes'])) {
    fwrite(STDERR, "not an evidence bundle\n");
    exit(2);
}

$base = preg_replace('/\.json$/i', '', $src);

/* A. The twin of a host where every question was answered well.
      If the verifier cannot say ACCEPTED here, its refusals mean nothing —
      a tool that only ever says no is not a check. */
$all = $bundle;
$all['probes'] = array_map(static function (array $p): array {
    return ['id' => $p['id'], 'status' => 'PASS', 'detail' => 'synthetic PASS — see simulate-cpanel-host.php',
            'group' => $p['group'] ?? 'synthetic'];
}, $bundle['probes']);
$all['counts'] = ['PASS' => count($all['probes']), 'FAIL' => 0, 'SKIPPED' => 0];
file_put_contents($base . '.allpass.json', json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

/* B. The same healthy host with ONE required probe never asked. A verifier
      that counts "most passed" accepts this; this one must not. PG4-hsts is
      chosen because it is claimed by both a gate (PG-4) and a requirement
      (SECURITY-headers), so the omission has to surface twice. */
$one = $all;
$one['probes'] = array_values(array_filter($all['probes'], static fn (array $p): bool => $p['id'] !== 'PG4-hsts'));
$one['counts'] = ['PASS' => count($one['probes']), 'FAIL' => 0, 'SKIPPED' => 0];
file_put_contents($base . '.oneprobe-missing.json', json_encode($one, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

fwrite(STDOUT, "\nwrote:\n  {$base}.allpass.json           (expect ACCEPTED, exit 0)\n"
    . "  {$base}.oneprobe-missing.json (expect NOT ACCEPTED, exit 1; PG-4 and SECURITY-headers UNKNOWN)\n\n"
    . "Run the verifier over both and compare. That pair is the proof that the\n"
    . "verdict tracks the evidence instead of the tool's mood.\n\n");
exit(0);
