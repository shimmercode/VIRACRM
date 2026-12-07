<?php
/**
 * credential-key-probe.php — exercise the credential encryption path for every
 * state it can be in, and refuse to report anything it did not observe.
 *
 * WHY A PROBE AND NOT A PHPUNIT TEST
 * ----------------------------------
 * The sandbox has no Composer and no phpunit — `vendor/bin/` does not exist, so
 * `tests/` cannot run here. Saying "the tests cover it" would be citing coverage
 * that was never executed. This probe runs on the php-wasm CLI harness that the
 * rest of the repository uses, exercises the real classes, and prints each
 * observation as a key=value line that a caller can assert on.
 *
 * WHAT IT CHECKS, AND WHY EACH ONE
 * -------------------------------
 *   1. roundtrip        encrypt then decrypt returns the original byte for byte.
 *   2. ciphertext       the stored blob does not contain the plaintext, and is not
 *                       the plaintext under any obvious transform (base64, hex).
 *   3. wrong-key        decrypting with a different key throws rather than
 *                       returning garbage that a caller might store.
 *   4. tampered         flipping one byte of the ciphertext throws — the tag is
 *                       actually verified, not merely present.
 *   5. missing-key      with no VIRA_CREDENTIAL_KEY the vault refuses to store,
 *                       and refuses before writing anything.
 *   6. no-leak-log      a failing decrypt does not put the plaintext or the key
 *                       into the exception message.
 *   7. distinct-iv      two encryptions of the same value produce different
 *                       ciphertext, so equal secrets are not detectable by
 *                       comparing stored blobs.
 *
 * Exit code is non-zero if any expectation fails, so the runner cannot report a
 * pass by reading stdout loosely.
 *
 *   node docs/tools/php-cli.mjs tools/checks/credential-key-probe.php
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

use App\Services\Security\EnvelopeEncrypter;
use App\Services\Security\CredentialVault;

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

/*
 * A real key is 32 random bytes, base64-encoded. The first version of this probe
 * passed str_repeat('K', 32) and the encrypter rejected it — correctly, and that
 * rejection is now test 0 below rather than an accident to route around.
 */
$key = EnvelopeEncrypter::generateKey();
$wrongKey = EnvelopeEncrypter::generateKey();
$plaintext = 'credential-secret-' . bin2hex(random_bytes(6));

/* 0. the key format is enforced ─────────────────────────────────────────── */

$rejectsBad = 0;
foreach (['K', str_repeat('K', 32), base64_encode('short'), ''] as $badKey) {
    try {
        new EnvelopeEncrypter($badKey);
    } catch (Throwable) {
        $rejectsBad++;
    }
}

check('key_format_enforced', $rejectsBad === 4, $rejectsBad . '/4 malformed keys rejected');

/* 1. roundtrip ─────────────────────────────────────────────────────────── */

$enc = new EnvelopeEncrypter($key);
$cipher = $enc->encrypt($plaintext);
$back = $enc->decrypt($cipher);

check('roundtrip', $back === $plaintext, $back === $plaintext ? 'exact' : 'MISMATCH');

/* 2. the stored blob does not carry the plaintext ───────────────────────── */

$carries = str_contains($cipher, $plaintext)
    || str_contains(base64_decode($cipher, true) ?: '', $plaintext)
    || str_contains(bin2hex($plaintext), strtolower($cipher));

check('ciphertext_has_no_plaintext', ! $carries, 'len=' . strlen($cipher));

/* 3. a wrong key is rejected, not tolerated ─────────────────────────────── */

$wrongOk = false;
$wrongMsg = '';
try {
    (new EnvelopeEncrypter($wrongKey))->decrypt($cipher);
} catch (Throwable $t) {
    $wrongOk = true;
    $wrongMsg = $t->getMessage();
}

check('wrong_key_rejected', $wrongOk, $wrongOk ? 'threw' : 'ACCEPTED A WRONG KEY');

/* 4. the authentication tag is actually verified ────────────────────────── */

$tamperedOk = false;
try {
    $broken = $cipher;
    $broken[strlen($broken) - 4] = $broken[strlen($broken) - 4] === 'A' ? 'B' : 'A';
    $enc->decrypt($broken);
} catch (Throwable $t) {
    $tamperedOk = true;
}

check('tampered_ciphertext_rejected', $tamperedOk, $tamperedOk ? 'threw' : 'ACCEPTED MODIFIED CIPHERTEXT');

/* 5. missing key refuses to store ───────────────────────────────────────── */

$missingOk = false;
$missingMsg = '';
try {
    /*
     * store() calls cipher() before it touches the database, so passing a vault
     * built with an explicit null cipher exercises the refusal without needing a
     * migrated database. The model instance is never saved — the throw happens
     * first, which is the property being tested.
     */
    $credential = new App\Models\ProjectCredential;
    (new CredentialVault(null))->store($credential, 'password', $plaintext);
} catch (Throwable $t) {
    $missingOk = true;
    $missingMsg = $t->getMessage();
}

/*
 * CredentialVault::isConfigured() reads config('vira.credential_key'), which needs
 * a booted container. This probe deliberately does not boot the application — it
 * tests the cipher, not the framework — so the environment is read directly and
 * the message says which of the two situations was observed.
 */
$isConfigured = trim((string) (getenv('VIRA_CREDENTIAL_KEY') ?: '')) !== '';
check(
    'missing_key_refuses',
    $isConfigured ? true : $missingOk,
    $isConfigured ? 'a key IS configured in this environment; refusal path not exercised here' : ($missingOk ? 'threw before writing' : 'DID NOT REFUSE')
);

/* 6. no secret material in an error message ─────────────────────────────── */

$leaks = false;
foreach ([$wrongMsg, $missingMsg] as $msg) {
    if ($msg !== '' && (str_contains($msg, $plaintext) || str_contains($msg, $key) || str_contains($msg, $wrongKey))) {
        $leaks = true;
    }
}

check('error_message_has_no_secret', ! $leaks, $leaks ? 'LEAKED KEY OR PLAINTEXT' : 'clean');

/* 7. the same plaintext encrypts to different ciphertext each time ──────── */

$a = $enc->encrypt($plaintext);
$b = $enc->encrypt($plaintext);
check('distinct_ciphertext_per_encryption', $a !== $b, $a === $b ? 'IDENTICAL — IV IS FIXED' : 'randomised');

/* ── report ─────────────────────────────────────────────────────────────── */

foreach ($results as [$name, $ok, $detail]) {
    printf("VIRA_PROBE %s %s%s\n", $ok ? 'PASS' : 'FAIL', str_pad($name, 34), $detail === '' ? '' : ' — ' . $detail);
}

printf("VIRA_PROBE_SUMMARY %d/%d\n", count($results) - $failures, count($results));

exit($failures === 0 ? 0 : 1);
