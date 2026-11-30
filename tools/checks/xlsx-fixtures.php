<?php
/**
 * Build the workbooks that xlsx-format-validation hands to openpyxl.
 *
 * One fixture per property worth checking, deliberately separate so that a
 * failure names the property rather than "the export is broken". Runs without
 * the application container — the format is decided by the writer alone.
 *
 * Usage: xlsx-fixtures.php <output-dir>
 */
$root = getenv('VIRA_ROOT') ?: dirname(__DIR__, 2);
require $root . '/app/Services/Export/XlsxWriter.php';

use App\Services\Export\XlsxWriter;

$outDir = $argv[1] ?? '';

if ($outDir === '' || ! is_dir($outDir)) {
    fwrite(STDERR, "usage: xlsx-fixtures.php <output-dir>\n");
    exit(2);
}

$emit = static function (XlsxWriter $writer, string $name) use ($outDir): void {
    file_put_contents(rtrim($outDir, '/') . '/' . $name, $writer->build());
};

/* ── the two properties that need a controlled input ───────────────────── */
$emit(new XlsxWriter(
    ['شناسه', 'مبلغ (ریال)'],
    [
        [['0012345', 'text'], [4200000, 'money']],
        [['0000007', 'text'], [0, 'money']],
    ],
    'آزمون',
), 'basic.xlsx');

/* ── headers only: what a month with no invoice produces ────────────────── */
$emit(new XlsxWriter(['شناسه', 'عنوان', 'مبلغ (ریال)'], [], 'خالی'), 'empty.xlsx');

/* ── volume AND width: column 27 crosses Z into AA ──────────────────────── */
$rows = [];
for ($i = 1; $i <= 500; $i++) {
    $row = [];
    for ($c = 0; $c < 30; $c++) {
        $row[] = $c % 3 === 0
            ? [sprintf('%05d', $i), 'text']
            : ($c % 3 === 1 ? ["ردیف {$i} ستون {$c}", 'text'] : [$i * 1000, 'money']);
    }
    $rows[] = $row;
}
$emit(new XlsxWriter(array_map(static fn ($i) => "ستون {$i}", range(1, 30)), $rows, 'حجیم'), 'large.xlsx');

/* ── text that corrupts the XML if it is not escaped ────────────────────── */
$emit(new XlsxWriter(
    ['نام', 'یادداشت'],
    [[['شرکت A&B', 'text'], ['<script>alert(1)</script> & "quoted"', 'text']]],
    'escape',
), 'escape.xlsx');

/* ── a non-numeric value in a money column must become 0, not a 500 ─────── */
$emit(new XlsxWriter(
    ['برچسب', 'مبلغ (ریال)'],
    [[['ردیف', 'text'], ['not-a-number', 'money']]],
    'badnum',
), 'badnum.xlsx');

echo "GEN_OK\n";
exit(0);
