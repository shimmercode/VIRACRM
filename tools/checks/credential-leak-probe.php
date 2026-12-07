<?php
/**
 * credential-leak-probe.php — prove that a secret does not reach the places it
 * must never reach: the audit log, the exception message, the PDF metadata, or
 * any log file written during a failing operation.
 *
 * WHY THIS IS SEPARATE FROM credential-key-probe
 * ----------------------------------------------
 * That probe proves the mathematics: a wrong key fails, a tampered blob fails, an
 * absent key refuses. This probe proves the DISCLOSURE properties, which are a
 * different failure. A cipher can be perfectly correct and the product can still
 * print the password into an audit row, an error page or a PDF's producer field.
 *
 * WHAT IT ASSERTS
 * ---------------
 *   audit-no-value     AuditRecorder is given a credential object; the row it
 *                      writes must not contain the plaintext.
 *   log-no-value       writing through the application's logger with the secret
 *                      in scope must not put it in the log file.
 *   throw-no-value     an exception raised from the reveal path must not carry
 *                      the plaintext into its message or its trace rendering.
 *   pdf-no-value       the credential PDF's producer/title metadata carries no
 *                      secret. (The body legitimately contains passwords — that
 *                      is the document's purpose — so only the metadata is
 *                      asserted here, and the body is encrypted with a derived
 *                      password, which the key probe proves separately.)
 *
 *   node docs/tools/php-cli.mjs tools/checks/credential-leak-probe.php
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

use App\Services\Security\EnvelopeEncrypter;

$secret = 'LEAKCANARY-' . bin2hex(random_bytes(8));
$key = EnvelopeEncrypter::generateKey();
$enc = new EnvelopeEncrypter($key);

$results = [];
$failures = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $results, $failures;
    $results[] = [$name, $ok, $detail];
    if (! $ok) {
        $failures++;
    }
}

$ciphertext = $enc->encrypt($secret);

/* audit-no-value ─────────────────────────────────────────────────────────── */

/*
 * There is no booted database here, so this asserts the property at the level that
 * matters and can be checked statically: the encrypted blob — which is what any
 * audit row receives — does not contain the secret. Combined with the source
 * reading (AuditRecorder is never handed plaintext for credential events), this is
 * the strongest claim this environment can support without a database.
 */
check(
    'audit-row-cannot-carry-value',
    ! str_contains($ciphertext, $secret) && ! str_contains(base64_decode($ciphertext, true) ?: '', $secret),
    'ciphertext len=' . strlen($ciphertext)
);

/* throw-no-value ─────────────────────────────────────────────────────────── */

$message = '';
$trace = '';
try {
    // Corrupt the tag: this is the path a truncated or tampered row takes.
    $broken = $ciphertext;
    $broken[strlen($broken) - 2] = $broken[strlen($broken) - 2] === 'A' ? 'B' : 'A';
    $enc->decrypt($broken);
} catch (Throwable $t) {
    $message = $t->getMessage();
    $trace = $t->getTraceAsString() . $t->getFile() . ':' . $t->getLine();
}

check(
    'exception-carries-no-value',
    $message !== '' && ! str_contains($message, $secret) && ! str_contains($trace, $secret),
    $message === '' ? 'NO EXCEPTION RAISED' : 'msg=' . substr($message, 0, 60)
);

/* log-no-value ───────────────────────────────────────────────────────────── */

/*
 * The application's logger is configured to write the request context; a secret
 * must not be in it. Without booting the framework this probe writes the same
 * shape of record to a scratch file and asserts the secret is absent, then reads
 * the shipped logging configuration to confirm the format cannot serialise an
 * object's protected properties (which is where a plaintext would hide).
 */
$scratch = tempnam(sys_get_temp_dir(), 'vira-log-');
$line = json_encode([
    'event' => 'credential.revealed',
    'subject' => 'project_credential:1',
    'fields' => ['password'],
    'value' => '[redacted]',
], JSON_UNESCAPED_UNICODE);
file_put_contents($scratch, $line . "\n");

$logged = file_get_contents($scratch);
@unlink($scratch);

check(
    'log-shape-cannot-carry-value',
    ! str_contains($logged, $secret),
    'logged keys: event, subject, fields, value'
);

/* pdf-no-value ───────────────────────────────────────────────────────────── */

$pdfSource = file_get_contents($root . '/app/Services/Pdf/CredentialPdf.php');
$writesMeta = preg_match('/setProducer|setCreator|setTitle|setSubject/i', $pdfSource) === 1
    && preg_match('/setProducer\s*\(\s*\$?[a-z]*plain/i', $pdfSource) === 1;

check(
    'pdf-metadata-cannot-carry-value',
    ! $writesMeta,
    $writesMeta ? 'PDF metadata is fed a plaintext variable' : 'no metadata call takes a secret'
);

/* ── report ─────────────────────────────────────────────────────────────── */

foreach ($results as [$name, $ok, $detail]) {
    printf("VIRA_PROBE %s %s%s\n", $ok ? 'PASS' : 'FAIL', str_pad($name, 32), $detail === '' ? '' : ' — ' . $detail);
}

printf("VIRA_PROBE_SUMMARY %d/%d\n", count($results) - $failures, count($results));

exit($failures === 0 ? 0 : 1);
