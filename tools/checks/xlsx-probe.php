<?php
/**
 * Build a workbook from a fixed fixture and report what came out.
 *
 * Proves the two properties that need a controlled input rather than whatever
 * happens to be in the database: a leading zero is preserved, and money is
 * written as a number. Runs without the application container.
 */
$root = getenv('VIRA_ROOT') ?: dirname(__DIR__, 2);
require $root . '/app/Services/Export/XlsxWriter.php';

$writer = new App\Services\Export\XlsxWriter(
    ['شناسه', 'مبلغ (ریال)'],
    [
        [['0012345', 'text'], [4200000, 'money']],
        [['0000007', 'text'], [0, 'money']],
    ],
    'آزمون',
);

$bytes = $writer->build();
$tmp = tempnam(sys_get_temp_dir(), 'probe-') . '.xlsx';
file_put_contents($tmp, $bytes);

$zip = new ZipArchive();
if ($zip->open($tmp) !== true) {
    echo "PROBE_FAIL could not reopen the archive\n";
    exit(1);
}

$sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
$zip->close();
@unlink($tmp);

$zeroKept = str_contains($sheet, '0012345') && str_contains($sheet, '0000007');
$moneyNumeric = (bool) preg_match('/<c r="B2"[^>]*t="n"><v>4200000<\/v>/', $sheet);

echo 'leading zeros kept: ' . ($zeroKept ? 'yes' : 'NO') . "\n";
echo 'money numeric: ' . ($moneyNumeric ? 'yes' : 'NO') . "\n";

if ($zeroKept && $moneyNumeric) {
    echo "LEADING_ZERO_OK\n";
    exit(0);
}

echo "PROBE_FAIL\n";
exit(1);
