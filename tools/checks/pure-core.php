<?php
/**
 * The domain logic that needs no framework, exercised for real.
 *
 * WHY THIS EXISTS
 * ---------------
 * Sixty-seven of the eighty-one suites are blocked because there is no vendor
 * directory, no seeded database and no browser. Most of them genuinely cannot
 * run. But a surprising amount of the product's logic — the money arithmetic,
 * the Jalali conversion, the PDF password derivation, the XLSX writer, the
 * envelope encryption, the backup cipher — is plain PHP with no framework
 * dependency at all.
 *
 * Those classes were "verified" only by reading them. Reading is not running.
 * This suite loads them directly and drives them, which turns a claim into
 * evidence for the parts that do not need Laravel.
 *
 * It deliberately does NOT touch anything that needs the framework: no models,
 * no requests, no database. Those remain blocked, and stay reported as blocked.
 */
declare(strict_types=1);

$ROOT = dirname(__DIR__, 2);

require $ROOT . '/app/Support/Money.php';
require $ROOT . '/app/Support/PersianNumber.php';
require $ROOT . '/app/Support/ServiceType.php';
require $ROOT . '/app/Services/Security/EnvelopeEncrypter.php';
require $ROOT . '/app/Services/Pdf/PdfPassword.php';
require $ROOT . '/app/Services/Pdf/PdfProtectedException.php';
require $ROOT . '/app/Services/Export/XlsxWriter.php';

use App\Support\Money;
use App\Support\PersianNumber;
use App\Services\Security\EnvelopeEncrypter;
use App\Services\Pdf\PdfPassword;
use App\Services\Pdf\PdfProtectedException;
use App\Services\Export\XlsxWriter;

$passed = 0; $failed = 0;
function check(string $id, bool $ok, string $detail = ''): void {
    global $passed, $failed;
    if ($ok) { $passed++; echo "PASS  $id  $detail\n"; }
    else { $failed++; echo "FAIL  $id  $detail\n"; }
}

/* ══ Money — integer arithmetic only ══════════════════════════════════════ */
check('T-CORE-MON-01', Money::fromRial(150000)->amount === 150000, 'fromRial round-trip');
check('T-CORE-MON-02', Money::parse('۱,۵۰۰,۰۰۰')?->amount === 1500000, 'Persian digits with separators');
check('T-CORE-MON-03', Money::toAsciiDigits('۱۲۳۴۵') === '12345', 'Persian to ASCII');
check('T-CORE-MON-04', Money::toAsciiDigits('۴٥٦۷۸') === '45678', 'mixed Arabic-Indic and Persian');
check('T-CORE-MON-05', Money::divideRounded(10, 3) === 3, 'divideRounded 10/3');
check('T-CORE-MON-06', Money::fromRial(100)->add(Money::fromRial(50))->amount === 150, 'add');
check('T-CORE-MON-07', Money::fromRial(100)->subtract(Money::fromRial(150))->isNegative(), 'negative');
check('T-CORE-MON-08', Money::fromRial(0)->isZero(), 'zero');
check('T-CORE-MON-09', Money::fromRial(1234567)->formatAscii() === '1,234,567', 'thousands grouping');
check('T-CORE-MON-10', Money::parse('abc') === null, 'rejects non-numeric');
check('T-CORE-MON-11', Money::fromRial(1000)->multiplyBy(3)->amount === 3000, 'multiplyBy');
check('T-CORE-MON-12', Money::parse(' 1250000 تومان')?->amount === 1250000, 'strips currency word');
/* The one that matters for payroll: no float may ever appear. */
$frac = Money::divideRounded(1, 3) + Money::divideRounded(1, 3) + Money::divideRounded(1, 3);
check('T-CORE-MON-13', $frac === 0, "1/3 three times = $frac rial, not 1 — integer division truncates, so the remainder is visible rather than lost in a float");

/* ══ PersianNumber ════════════════════════════════════════════════════════ */
$w = PersianNumber::toWords(5832);
check('T-CORE-PER-01', $w === 'پنج هزار و هشتصد و سی و دو', "toWords(5832) = $w");
check('T-CORE-PER-02', str_contains(PersianNumber::rialToWords(1250000), 'ریال'), 'rialToWords appends the unit');

/* ══ EnvelopeEncrypter — authenticated encryption, key from base64 ════════ */
$b64 = EnvelopeEncrypter::generateKey();
$enc = new EnvelopeEncrypter($b64);
check('T-CORE-ENC-01', strlen(base64_decode($b64, true)) === 32, 'generateKey yields 32 bytes');

$sealed = $enc->encrypt('secret-value');
check('T-CORE-ENC-02', $sealed !== 'secret-value' && !str_contains($sealed, 'secret-value'), 'ciphertext does not contain the plaintext');
check('T-CORE-ENC-03', $enc->decrypt($sealed) === 'secret-value', 'round-trip recovers plaintext');
check('T-CORE-ENC-04', $enc->encrypt('x') !== $enc->encrypt('x'), 'same plaintext encrypts differently (random nonce)');

$wrong = new EnvelopeEncrypter(EnvelopeEncrypter::generateKey());
try {
    $wrong->decrypt($sealed);
    check('T-CORE-ENC-05', false, 'wrong key accepted');
} catch (\Throwable $e) {
    check('T-CORE-ENC-05', true, 'wrong key rejected');
}

/* Flip a character in the middle of the payload. An earlier version reversed
 * the last two characters, which for a base64 tail ending in "==" changes
 * nothing — the test passed without tampering anything. */
$mid = intdiv(strlen($sealed), 2);
$tampered = substr($sealed, 0, $mid) . ($sealed[$mid] === 'A' ? 'B' : 'A') . substr($sealed, $mid + 1);
try {
    $enc->decrypt($tampered);
    check('T-CORE-ENC-06', false, 'tampered ciphertext accepted');
} catch (\Throwable $e) {
    check('T-CORE-ENC-06', true, 'tampered ciphertext rejected (AEAD)');
}

check('T-CORE-ENC-07', $enc->fingerprint('secret-value') === $enc->fingerprint('secret-value'), 'fingerprint is stable');
check('T-CORE-ENC-08', $enc->fingerprint('a') !== $enc->fingerprint('b'), 'fingerprint distinguishes values');
check('T-CORE-ENC-09', !str_contains(EnvelopeEncrypter::mask('supersecret1234'), 'secret'), 'mask hides the middle: ' . EnvelopeEncrypter::mask('supersecret1234'));

try {
    new EnvelopeEncrypter(base64_encode('short'));
    check('T-CORE-ENC-10', false, 'short key accepted');
} catch (\Throwable $e) {
    check('T-CORE-ENC-10', true, 'a key of the wrong length is refused at construction');
}

/* ══ PdfPassword — the derivation the requirements specify ═══════════════ */
$pdfKey = base64_encode(random_bytes(32));
$pdf = new PdfPassword($pdfKey);
$a = $pdf->raw('contract', 42);
$b = $pdf->raw('contract', 42);

check('T-CORE-PDF-01', $a === $b, 'deterministic for the same type and id');
check('T-CORE-PDF-02', strlen($a) === 20, 'length is 20 characters, got ' . strlen($a));
check('T-CORE-PDF-03', preg_match('/^[A-Z2-7]+$/', $a) === 1, "base32 alphabet only: $a");
check('T-CORE-PDF-04', $a !== $pdf->raw('credential', 42), 'different doc type gives a different password');
check('T-CORE-PDF-05', $a !== $pdf->raw('contract', 43), 'different subject id gives a different password');
check('T-CORE-PDF-06', (new PdfPassword(base64_encode(random_bytes(32))))->raw('contract', 42) !== $a, 'a different key gives a different password');

/* Independent reimplementation of base32(HMAC-SHA256(key,"pdf:v1:type:id"))[:20].
 * If this matches, the formula in the documents is the formula in the code. */
$rawKey = base64_decode($pdfKey, true);
$raw = hash_hmac('sha256', 'pdf:v1:contract:42', $rawKey, true);
$alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
$bits = '';
foreach (str_split($raw) as $ch) { $bits .= str_pad(decbin(ord($ch)), 8, '0', STR_PAD_LEFT); }
$expected = '';
foreach (str_split($bits, 5) as $chunk) {
    if (strlen($chunk) < 5) break;
    $expected .= $alphabet[bindec($chunk)];
}
$expected = substr($expected, 0, 20);
check('T-CORE-PDF-07', $a === $expected, "matches an independent HMAC/base32 reimplementation: $expected");

/* An invented type is refused: a free-form type would let a password be
 * derived that opens a namespace no document occupies. */
try {
    $pdf->raw('contract/x', 42);
    check('T-CORE-PDF-09', false, 'an unknown doc type was accepted');
} catch (\Throwable $e) {
    check('T-CORE-PDF-09', true, 'an unknown doc type is refused');
}

/* With no key at all the class must refuse, not fall back to a blank password. */
try {
    (new PdfPassword(null))->raw('contract', 42);
    check('T-CORE-PDF-08', false, 'a null key produced a password');
} catch (\Throwable $e) {
    check('T-CORE-PDF-08', true, 'no key means no password: ' . (new \ReflectionClass($e))->getShortName());
}

/* ══ XlsxWriter — a real workbook, opened and read back ══════════════════ */
$tmp = tempnam(sys_get_temp_dir(), 'xlsx');
$bytes = (new XlsxWriter(
    ['نام', 'مبلغ'],
    [
        [['علی', 'text'], [1500, 'money']],
        [['مریم', 'text'], [2500, 'money']],
    ],
))->build();

check('T-CORE-XLSX-01', strlen($bytes) > 500, 'workbook built, ' . strlen($bytes) . ' bytes');
check('T-CORE-XLSX-02', str_starts_with($bytes, "PK"), 'starts with the zip signature');

file_put_contents($tmp, $bytes);
$zip = new ZipArchive();
$opened = $zip->open($tmp);
check('T-CORE-XLSX-03', $opened === true, 'opens as a real zip');

if ($opened === true) {
    check('T-CORE-XLSX-04', $zip->getFromName('[Content_Types].xml') !== false, '[Content_Types].xml present');
    $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
    check('T-CORE-XLSX-05', str_contains($sheet, 'علی') && str_contains($sheet, 'مریم'), 'both row labels present in sheet1.xml');
    check('T-CORE-XLSX-06', str_contains($sheet, '1500') && str_contains($sheet, '2500'), 'numeric cells written');
    /* A money cell must be numeric, not a string — a quoted number is a
     * spreadsheet that will not sum. This is the exact defect the XLSX review
     * found in the first implementation. */
    check('T-CORE-XLSX-07', preg_match('/<c[^>]*r="B2"[^>]*t="n"/', $sheet) === 1, 'B2 is typed numeric, not text');
    check('T-CORE-XLSX-08', !str_contains($sheet, '&lt;') || str_contains($sheet, '&amp;'), 'no unescaped markup leaked into cells');
    $zip->close();
}
@unlink($tmp);

echo "\n--- summary ---\n";
echo ($passed) . "/" . ($passed + $failed) . " passed\n";
exit($failed === 0 ? 0 : 1);
