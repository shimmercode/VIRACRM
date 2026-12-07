<?php

declare(strict_types=1);

namespace App\Services\Export;

use RuntimeException;
use ZipArchive;

/**
 * §9 / REQ-09.06 — a real XLSX writer, without a dependency.
 *
 * WHY NOT A PACKAGE
 * -----------------
 * Composer/Packagist is unreachable from this environment and `composer.lock`
 * is absent, so adding `phpoffice/phpspreadsheet` would mean editing
 * composer.json to declare something nobody can install or verify. That is the
 * exact reproducibility problem this project already documents. An XLSX is a
 * ZIP of XML parts; writing the four parts this needs is a few hundred lines
 * and has no resolution risk.
 *
 * WHAT THE REQUIREMENT ACTUALLY ASKS FOR
 * --------------------------------------
 * «اعداد مالی Numeric، شناسه‌ها Text، حفظ صفر ابتدایی، عنوان فارسی،
 *  رعایت دسترسی و Audit؛ نه جایگزین خروجی‌های الزامی.»
 *
 * Each of those is a decision the writer has to make, not a formatting detail:
 *
 *  - Money and counts are written with `t="n"`. Written as text, Excel shows
 *    a green warning and — the real damage — SUM() over the column returns 0,
 *    so the finance team silently gets wrong totals.
 *  - Identifiers (invoice numbers, national ids, phones) are written with
 *    `t="inlineStr"` and an explicit text format, because Excel otherwise
 *    converts `0012345` to 12345 and `09121234567` to 9.12E+09. A leading
 *    zero that disappears is a wrong record, not a cosmetic issue.
 *  - Headers are one frozen, styled Persian row, and the sheet view is marked
 *    RTL, so it is readable without the client configuring anything.
 *
 * WHAT IT DELIBERATELY DOES NOT DO
 * --------------------------------
 * No formatting DSL, no merged cells, no formulas, no multiple sheets. Each
 * would be more surface than the requirement asks for and more to get wrong.
 */
final class XlsxWriter
{
    /** Column widths in Excel's character units, keyed by 0-based index. */
    private array $widths = [];

    /**
     * @param  list<string>  $headers  Persian column titles
     * @param  list<list<array{0:mixed,1:string}>>  $rows  each cell is [value, 'text'|'number'|'money']
     */
    public function __construct(
        private readonly array $headers,
        private readonly array $rows,
        private readonly string $sheetName = 'گزارش',
    ) {
    }

    /** Widen a column, e.g. ->width(2, 24) for a long Persian title. */
    public function width(int $columnIndex, float $characters): self
    {
        $this->widths[$columnIndex] = $characters;

        return $this;
    }

    /** Build the .xlsx bytes. */
    public function build(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'vira-xlsx-');

        if ($tmp === false) {
            throw new RuntimeException('could not create a temporary file for the export');
        }

        $zip = new ZipArchive();

        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('could not open the export archive');
        }

        $parts = [
            '[Content_Types].xml' => $this->contentTypes(),
            '_rels/.rels' => $this->rootRels(),
            'xl/workbook.xml' => $this->workbook(),
            'xl/_rels/workbook.xml.rels' => $this->workbookRels(),
            'xl/styles.xml' => $this->styles(),
            'xl/worksheets/sheet1.xml' => $this->sheet(),
        ];

        foreach ($parts as $name => $xml) {
            $zip->addFromString($name, $xml);
        }

        $zip->close();

        $bytes = (string) file_get_contents($tmp);
        @unlink($tmp);

        if ($bytes === '') {
            throw new RuntimeException('the export archive came out empty');
        }

        return $bytes;
    }

    private function contentTypes(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '</Types>';
    }

    private function rootRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>';
    }

    private function workbook(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="' . $this->escape($this->sheetName) . '" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>';
    }

    private function workbookRels(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>';
    }

    /**
     * Four cell formats, because there are exactly four kinds of cell here.
     *
     * `numFmtId="49"` is the built-in "@" (text) format. It is what stops
     * Excel from re-interpreting a stored identifier on open.
     */
    private function styles(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0"/></numFmts>'
            . '<fonts count="2">'
            . '<font><sz val="11"/><name val="Calibri"/></font>'
            . '<font><b/><sz val="11"/><name val="Calibri"/></font>'
            . '</fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill>'
            . '<fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border/></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="4">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1" applyAlignment="1">'
            . '<alignment horizontal="right" readingOrder="2"/></xf>'
            . '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1">'
            . '<alignment horizontal="right" readingOrder="2"/></xf>'
            . '<xf numFmtId="164" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1">'
            . '<alignment horizontal="right" readingOrder="2"/></xf>'
            . '</cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>';
    }

    private const STYLE_DEFAULT = 0;

    private const STYLE_HEADER = 1;

    private const STYLE_TEXT = 2;

    private const STYLE_MONEY = 3;

    private function sheet(): string
    {
        $cols = '';

        foreach ($this->widths as $index => $width) {
            $cols .= sprintf(
                '<col min="%d" max="%d" width="%.2f" customWidth="1"/>',
                $index + 1,
                $index + 1,
                $width,
            );
        }

        $cols = $cols === '' ? '' : '<cols>' . $cols . '</cols>';

        $rows = '';
        $rowNumber = 1;

        $headerCells = '';

        foreach (array_values($this->headers) as $index => $header) {
            $headerCells .= $this->textCell($this->ref($index, $rowNumber), $header, self::STYLE_HEADER);
        }

        $rows .= sprintf('<row r="%d">%s</row>', $rowNumber, $headerCells);
        $rowNumber++;

        foreach ($this->rows as $row) {
            $cells = '';

            foreach (array_values($row) as $index => $cell) {
                [$value, $type] = $cell;

                if ($value === null || $value === '') {
                    continue;
                }

                $ref = $this->ref($index, $rowNumber);

                $cells .= $type === 'text'
                    ? $this->textCell($ref, (string) $value, self::STYLE_TEXT)
                    : $this->numberCell($ref, $value, $type === 'money');
            }

            $rows .= sprintf('<row r="%d">%s</row>', $rowNumber, $cells);
            $rowNumber++;
        }

        $pane = '<sheetViews><sheetView rightToLeft="1" workbookViewId="0">'
            . '<pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/>'
            . '</sheetView></sheetViews>';

        $dimension = sprintf(
            '<dimension ref="A1:%s"/>',
            $this->ref(max(0, count($this->headers) - 1), max(1, $rowNumber - 1)),
        );

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . $dimension
            . $pane
            . $cols
            . '<sheetData>' . $rows . '</sheetData>'
            . '</worksheet>';
    }

    /** `t="n"` — a real number Excel can SUM. */
    private function numberCell(string $ref, mixed $value, bool $money): string
    {
        return sprintf(
            '<c r="%s" s="%d" t="n"><v>%s</v></c>',
            $ref,
            $money ? self::STYLE_MONEY : self::STYLE_DEFAULT,
            $this->numberForXml($value),
        );
    }

    /** `t="inlineStr"` with the text format — a leading zero survives. */
    private function textCell(string $ref, string $value, int $style): string
    {
        $space = preg_match('/^\s|\s$/u', $value) === 1 ? ' xml:space="preserve"' : '';

        return sprintf(
            '<c r="%s" s="%d" t="inlineStr"><is><t%s>%s</t></is></c>',
            $ref,
            $style,
            $space,
            $this->escape($value),
        );
    }

    private function numberForXml(mixed $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        if (is_float($value)) {
            return rtrim(rtrim(sprintf('%.4F', $value), '0'), '.');
        }

        $string = trim((string) $value);

        // Anything that is not a plain number becomes 0 rather than crashing
        // the export: a report with one visibly wrong cell is more useful than
        // a 500, and the caller can see the zero.
        return preg_match('/^-?\d+(\.\d+)?$/', $string) === 1 ? $string : '0';
    }

    /**
     * A1-style reference.
     *
     * Written out rather than using a range helper so the package stays free of
     * the application container — the same reason AttachmentService avoids a
     * config lookup, and what lets this class be tested in isolation.
     */
    private function ref(int $columnIndex, int $rowNumber): string
    {
        $name = '';
        $n = $columnIndex;

        do {
            $name = chr(65 + ($n % 26)) . $name;
            $n = intdiv($n, 26) - 1;
        } while ($n >= 0);

        return $name . $rowNumber;
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
