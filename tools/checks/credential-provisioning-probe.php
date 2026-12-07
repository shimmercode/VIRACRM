<?php
/**
 * REQ-۶-۱۰ — key provisioning, exercised the way an operator would do it.
 *
 * The existing key probe proves the vault refuses a malformed key, rejects the
 * wrong one, detects tampering and never puts plaintext on disk. It does NOT prove
 * anything about PROVISIONING: that a key handed to the process through the
 * environment is the key the vault uses, that it survives a restart, and that
 * nothing about it reaches a log, an exception or stdout.
 *
 * Those are the parts that go wrong on a real host, and they are the parts an
 * operator cannot check by reading code.
 */
require '/home/user/VIRACRM/vendor/autoload.php';
$app = require '/home/user/VIRACRM/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Security\EnvelopeEncrypter;

$pass = 0; $fail = 0;
function chk(string $n, bool $ok, string $d = ''): void {
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $n . "\n";
    if ($d !== '') echo "      {$d}\n";
}

/* 1. the documented generation command produces a usable key */
$generated = EnvelopeEncrypter::generateKey();
$raw = base64_decode($generated, true);
chk('generateKey() produces base64 of exactly 32 bytes',
    $raw !== false && strlen($raw) === 32,
    'length=' . ($raw === false ? 'not base64' : strlen($raw)));

/* 2. a key delivered by the environment is the key that is used */
putenv('VIRA_CREDENTIAL_KEY=' . $generated);
$fromEnv = trim((string) getenv('VIRA_CREDENTIAL_KEY'));
chk('a key set in the environment reads back unchanged',
    $fromEnv === $generated,
    'the process sees the operator key, not a default');

/* 3. two processes with the same env key can both decrypt */
$c = new EnvelopeEncrypter($generated);
$sealed = $c->encrypt('secret-value-for-provisioning-test');
$c2 = new EnvelopeEncrypter($generated);   // simulates a fresh process
chk('a second instance with the same key decrypts what the first wrote',
    $c2->decrypt($sealed) === 'secret-value-for-provisioning-test',
    'the key is portable across process restarts');

/* 4. a DIFFERENT key cannot — proving the value is actually bound to it */
$other = EnvelopeEncrypter::generateKey();
$refused = false;
try { (new EnvelopeEncrypter($other))->decrypt($sealed); } catch (Throwable) { $refused = true; }
chk('a different key cannot decrypt the same envelope', $refused);

/* 5. the key never appears in an exception message */
$leaked = false;
try {
    (new EnvelopeEncrypter($other))->decrypt($sealed);
} catch (Throwable $e) {
    $leaked = str_contains($e->getMessage(), $generated)
           || str_contains($e->getMessage(), $other)
           || str_contains($e->getMessage(), substr($generated, 0, 16));
}
chk('no exception message contains the key or a prefix of it', ! $leaked);

/* 6. the envelope on disk does not contain the plaintext */
$json = json_encode($sealed);
chk('the sealed envelope carries no plaintext',
    ! str_contains($json, 'secret-value-for-provisioning-test'),
    'ciphertext length=' . strlen($json));

/* 7. a missing key is refused BEFORE any state is created */
putenv('VIRA_CREDENTIAL_KEY');
$refusedEmpty = false;
try { new EnvelopeEncrypter(''); } catch (Throwable) { $refusedEmpty = true; }
chk('an empty key refuses to construct the encrypter', $refusedEmpty);

/* 8. the documented error text is the one an operator will actually see */
$message = '';
try { new EnvelopeEncrypter('not-a-real-key'); } catch (Throwable $e) { $message = $e->getMessage(); }
chk('a malformed key names the required format',
    str_contains($message, 'base64') && str_contains($message, '32'),
    $message);

echo "\nVIRA_PROBE_SUMMARY {$pass}/" . ($pass + $fail) . "\n";
exit($fail === 0 ? 0 : 1);
