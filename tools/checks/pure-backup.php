<?php
/**
 * Backup encryption and retention, exercised for real.
 *
 * The backup path is the one where a silent defect costs the most: an
 * encrypted archive that cannot be opened is a backup that does not exist, and
 * a retention policy that deletes the wrong file loses history while appearing
 * to work. Both are plain PHP, so both can be tested here rather than read.
 *
 * What this does NOT test — and must not be mistaken for testing — is a real
 * backup of a real database restored onto a real host. That needs mysqld or a
 * seeded sqlite file and a working storage disk, and it remains blocked.
 */
declare(strict_types=1);

$ROOT = dirname(__DIR__, 2);
require $ROOT . '/app/Services/Backup/BackupCipher.php';
require $ROOT . '/app/Services/Backup/RetentionPolicy.php';

use App\Services\Backup\BackupCipher;
use App\Services\Backup\RetentionPolicy;

$passed = 0; $failed = 0;
function check(string $id, bool $ok, string $detail = ''): void {
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $id  $detail\n"; }
    else { $failed++; echo "FAIL  $id  $detail\n"; }
}

/* ══ The cipher refuses to exist without AES-256-GCM ═════════════════════ */
check('T-BK-01', BackupCipher::supports(), 'aes-256-gcm is available in this build');
if (!BackupCipher::supports()) {
    echo "\n--- summary ---\n0/1 passed, remaining checks skipped\n";
    exit(1);
}

/* generateKey() returns the value that goes in VIRA_BACKUP_KEY — base64. The
 * constructor takes the DECODED bytes, which is how BackupDatabase builds it. */
$key = BackupCipher::generateKey();
check('T-BK-02', strlen(base64_decode($key, true)) === 32, 'generateKey yields 32 bytes of base64');

$cipher = new BackupCipher(base64_decode($key, true));
$plaintext = "CREATE TABLE customers (id INTEGER PRIMARY KEY, name TEXT);\nINSERT INTO customers VALUES (1, 'شرکت الف');";

$envelope = $cipher->encrypt($plaintext);
check('T-BK-03', $envelope['cipher'] === 'aes-256-gcm', 'envelope names its cipher: ' . $envelope['cipher']);
check('T-BK-04', $envelope['kdf'] === 'hkdf-sha256', 'envelope names its KDF: ' . $envelope['kdf']);
check('T-BK-05', !str_contains($envelope['ciphertext'], 'شرکت'), 'plaintext is not present in the ciphertext');
check('T-BK-06', base64_decode($envelope['salt'], true) !== false && strlen(base64_decode($envelope['salt'], true)) === 16, '16-byte salt');
check('T-BK-07', strlen(base64_decode($envelope['iv'], true)) === 12, '12-byte IV');
check('T-BK-08', strlen(base64_decode($envelope['tag'], true)) === 16, '16-byte GCM tag');

/* Round-trip, including a multi-byte payload — Persian text is the case that
 * a naive byte-length check would corrupt. */
$decrypted = $cipher->decrypt($envelope, $envelope['ciphertext']);
check('T-BK-09', $decrypted === $plaintext, 'round-trip recovers the exact plaintext, UTF-8 intact');

/* Two encrypts of the same input must not produce the same salt or IV; if they
 * did, two backups of the same schema would leak that fact. */
$second = $cipher->encrypt($plaintext);
check('T-BK-10', $second['salt'] !== $envelope['salt'], 'a second backup gets a fresh salt');
check('T-BK-11', $second['iv'] !== $envelope['iv'], 'a second backup gets a fresh IV');
check('T-BK-12', $second['ciphertext'] !== $envelope['ciphertext'], 'and therefore different ciphertext');

/* Wrong key must fail, not return garbage. */
$other = new BackupCipher(base64_decode(BackupCipher::generateKey(), true));
check('T-BK-13', $other->decrypt($envelope, $envelope['ciphertext']) === false, 'a wrong key returns false, not a mangled plaintext');

/* Tampered tag must fail. */
$badTag = $envelope;
$badTag['tag'] = base64_encode(str_repeat("\x00", 16));
check('T-BK-14', $cipher->decrypt($badTag, $envelope['ciphertext']) === false, 'a forged tag is rejected');

/* Tampered ciphertext must fail. */
$tampered = $envelope['ciphertext'];
$mid = intdiv(strlen($tampered), 2);
$tampered[$mid] = chr((ord($tampered[$mid]) + 1) % 256);
check('T-BK-15', $cipher->decrypt($envelope, $tampered) === false, 'tampered ciphertext is rejected');

/* An envelope claiming a different cipher must be refused rather than
 * interpreted under the current one. */
$badCipher = $envelope;
$badCipher['cipher'] = 'aes-128-cbc';
check('T-BK-16', $cipher->decrypt($badCipher, $envelope['ciphertext']) === false, 'a downgraded cipher field is refused');

/* A key of the wrong length must be refused at construction, not silently
 * stretched — a short key would weaken every archive it writes. */
try {
    new BackupCipher('too-short');
    check('T-BK-23', false, 'a short key was accepted');
} catch (\Throwable $e) {
    check('T-BK-23', true, 'a key that is not 32 bytes is refused at construction');
}

/* ══ RetentionPolicy — which files survive ═══════════════════════════════ */
$day = 86400;
$now = strtotime('2026-11-22 12:00:00');

/* Forty daily backups: five days a week apart for eight weeks. */
$files = [];
for ($i = 0; $i < 40; $i++) {
    $files[] = [
        'path' => sprintf('backup-%03d.tar.gz.enc', $i),
        'mtime' => $now - ($i * $day),
    ];
}

/* select() returns ['keep' => [...], 'remove' => [...]] — every input file is
 * classified, never dropped silently. */
$r = RetentionPolicy::select($files, ['daily' => 7, 'weekly' => 4, 'monthly' => 6]);
$kept = $r['keep'];
$removed = $r['remove'];

check('T-BK-17', count($kept) > 0, count($kept) . ' files kept');
check('T-BK-18', count($kept) <= 7 + 4 + 6, 'never keeps more than the sum of the limits, got ' . count($kept));

/* The critical property: every input file is accounted for exactly once. A
 * policy that loses a path from both lists deletes something and never says so. */
$all = array_merge($kept, $removed);
sort($all);
$expected = array_map(fn ($f) => $f['path'], $files);
sort($expected);
check('T-BK-19a', $all === $expected, 'every input file appears exactly once across keep and remove');
check('T-BK-19b', count(array_intersect($kept, $removed)) === 0, 'no file is both kept and removed');

check('T-BK-20', in_array('backup-000.tar.gz.enc', $kept, true), 'the newest backup is always kept');
check('T-BK-21', !in_array('backup-039.tar.gz.enc', $kept, true), 'the oldest of forty daily files is dropped');

/* A zero limit means "do not keep any of this class", not "unlimited". */
$dailyOnly = RetentionPolicy::select($files, ['daily' => 3, 'weekly' => 0, 'monthly' => 0]);
check('T-BK-22', count($dailyOnly['keep']) === 3, "daily=3 keeps exactly 3, got " . count($dailyOnly['keep']));

/* An empty input must not throw and must return two empty lists. */
$empty = RetentionPolicy::select([], ['daily' => 7]);
check('T-BK-24', $empty['keep'] === [] && $empty['remove'] === [], 'an empty backup directory yields two empty lists');

/* One file, generous limits: it must be kept, not removed. */
$single = RetentionPolicy::select([['path' => 'only.tar.gz.enc', 'mtime' => $now]], ['daily' => 7]);
check('T-BK-25', $single['keep'] === ['only.tar.gz.enc'], 'a single backup is kept when the limits allow it');

echo "\n--- summary ---\n";
echo ($passed) . "/" . ($passed + $failed) . " passed\n";
exit($failed === 0 ? 0 : 1);
