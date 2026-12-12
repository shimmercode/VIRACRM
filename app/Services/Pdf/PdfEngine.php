<?php

namespace App\Services\Pdf;

use App\Support\Money;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use RuntimeException;

/**
 * REQ-09.05 / REQ-07.03 — the product's one PDF engine.
 *
 * WHY mPDF
 * --------
 * The output has to be Persian, right-to-left, with correct letter joining. That
 * is not a font problem alone: Arabic script needs contextual shaping (initial,
 * medial, final, isolated forms) and a bidi pass for the Latin codes and digits
 * that sit inside Persian sentences. mPDF does both internally against the font's
 * real GSUB/GPOS tables, so Vazirmatn renders as Vazirmatn rather than as a run
 * of disconnected letters.
 *
 * THE FOUR THINGS THIS CLASS GUARANTEES
 * -------------------------------------
 *  1. Vazirmatn, embedded, from the same file the web UI uses.
 *  2. Right alignment. `directionality => 'rtl'` sets the bidi BASE direction but
 *     NOT the horizontal alignment — a paragraph still starts at the left margin
 *     unless told otherwise. That combination (correct letter joining over
 *     left-aligned text) looks close enough to pass a glance and is wrong on
 *     paper, so alignment is set explicitly in the stylesheet below.
 *  3. No filesystem writes outside one temp directory, and that directory is
 *     removed afterwards. mPDF needs a writable tempDir for its font cache; a
 *     web request that leaks temp files fills the disk one payslip at a time.
 *  4. The bytes are returned, never written to a public path. Every export is
 *     behind a permission check and a no-store response; a PDF in public/ is the
 *     one file nobody remembers to protect.
 *
 * NOT A TEMPLATE ENGINE
 * ---------------------
 * The HTML handed to render() is built by the calling service from typed values.
 * It is not user-authored HTML, and nothing here accepts a template body. See
 * ContractRenderer for the reasoning about administrator-typed contract text.
 */
final class PdfEngine
{
    /** A4 in points, used for the header/footer margins. */
    private const FONT = 'vazirmatn';

    /**
     * Render a complete HTML document to PDF bytes.
     *
     * @param  array{title?: string, subject?: string, keywords?: string}  $meta
     * @param  string  $css  per-document overrides, appended after the base
     *                       stylesheet. Documents have different densities: a
     *                       contract is prose and wants air, a payslip has eight
     *                       tables and has to stay on one page.
     */
    public function render(string $html, array $meta = [], string $css = ''): string
    {
        return $this->renderDocument($html, $meta, $css, null);
    }

    /**
     * Render a CONFIDENTIAL document, protected with an open password.
     *
     * Separate method rather than an optional argument on render(): a boolean
     * `$confidential` parameter invites a caller to forget it or pass the wrong
     * thing, and the failure mode of forgetting is a confidential document going
     * out unencrypted. Two named entry points make that mistake a compile-time
     * error instead of a silent leak.
     *
     * `$password` comes from PdfPassword, which refuses to produce one when no
     * key is configured — so this method cannot be reached with an empty
     * password unless a caller constructs the string itself, which is not how
     * any document in this application does it.
     *
     * WHY SetProtection AND WHAT IT IS WORTH
     * --------------------------------------
     * mPDF's SetProtection writes a standard PDF security handler with a USER
     * password (needed to open) and permission flags. The user password is the
     * control that matters: the file cannot be opened at all without it. The
     * permission flags (copy off, modify off) ride on an owner password that
     * free tools can ignore — they are a deterrent, not a security boundary, and
     * docs/PDF_SECURITY_POLICY.md says so in as many words rather than
     * overstating what this protects against.
     */
    public function renderProtected(
        string $html,
        string $password,
        array $meta = [],
        string $css = '',
        string $pageNotice = '',
    ): string {
        if (trim($password) === '') {
            throw new PdfProtectedException('رمز سند محرمانه خالی است؛ خروجی محافظت‌نشده مجاز نیست.');
        }

        return $this->renderDocument($html, $meta, $css, $password, $pageNotice);
    }

    private function renderDocument(string $html, array $meta, string $css, ?string $password, string $pageNotice = ''): string
    {
        $tempDir = $this->tempDir();

        try {
            $mpdf = new Mpdf([
                'mode' => 'utf-8',
                'format' => 'A4',
                'tempDir' => $tempDir,
                'fontDir' => [$this->fontDir()],
                'fontdata' => [
                    self::FONT => [
                        'R' => 'Vazirmatn-Regular.ttf',
                        'B' => 'Vazirmatn-Bold.ttf',
                        // useOTL applies the OpenType layout features that turn
                        // isolated Arabic letters into joined words. Without it
                        // the text is still "correct" and completely unreadable.
                        'useOTL' => 0xFF,
                        'useKashida' => 75,
                    ],
                ],
                'default_font' => self::FONT,
                'default_font_size' => 11,
                'directionality' => 'rtl',
                'autoScriptToLang' => true,
                'autoLangToFont' => true,
                'margin_left' => 18,
                'margin_right' => 18,
                'margin_top' => 20,
                'margin_bottom' => 20,
                'margin_footer' => 12,
            ]);

            $mpdf->SetTitle($meta['title'] ?? 'VIRA CRM');
            $mpdf->SetAuthor('VIRA CRM');
            if (isset($meta['subject'])) {
                $mpdf->SetSubject($meta['subject']);
            }

            /*
             * THE CONFIDENTIALITY BAND GOES ON EVERY PAGE, NOT ONCE AT THE TOP.
             *
             * A `notice` div inside the body is printed on page one and lost the
             * moment the document runs to a second page — and these are exactly
             * the documents people print, staple and forward: the page that
             * travels alone is the one with no warning on it. On paper, an
             * unlabelled sheet of project passwords looks like any other sheet.
             *
             * REQ-06.07 asks for a warning on the file, and the document class
             * docblock has said since it was written that the warning is "on
             * every page (SetHTMLHeader) and in the footer" — but nothing ever
             * called SetHTMLHeader, so that sentence was describing an intention
             * rather than the behaviour. This is the call that makes it true.
             *
             * Set per document rather than globally: the public project PDF has
             * no business carrying a "CONFIDENTIAL" band, and a header that every
             * document inherits would soon be ignored by the people reading it.
             */
            if ($pageNotice !== '') {
                $mpdf->SetHTMLHeader(
                    '<div style="border-bottom:1px solid #b02020;color:#8a1c1c;'
                    . 'font-size:9px;padding-bottom:3px;">'
                    . htmlspecialchars($pageNotice, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
                    . '</div>',
                );
            }

            $mpdf->WriteHTML($this->stylesheet() . $css . $html);
            $mpdf->SetDisplayMode('fullwidth');

            if ($password !== null) {
                /*
                 * $mpdf->SetProtection($permissions, $userPassword, $ownerPassword)
                 *
                 * The user password is the one that opens the document. The owner
                 * password is derived from it so an operator needs exactly one
                 * secret per document, and so knowing the open password is enough
                 * to lift the restrictions — which is honest: the restrictions
                 * are advisory and the open password is not.
                 *
                 * Permissions: print (+4) and annotate/fill forms (+512) allowed;
                 * copy (+16) and modify (+8) withheld.
                 */
                /*
                 * THE FOURTH ARGUMENT IS NOT OPTIONAL IN PRACTICE.
                 *
                 * SetProtection() defaults `$length` to 40, which selects RC4-40.
                 * Forty bits is breakable in minutes on a laptop — a password
                 * that anyone can recover is not a control, it is the appearance
                 * of one. mPDF accepts only 40 or 128 here, so 128 is both the
                 * maximum available and the only defensible choice.
                 *
                 * This was found by reading vendor/mpdf--mpdf/src/Pdf/Protection.php
                 * rather than by a test: every assertion in PdfProtectionTest
                 * passes on a 40-bit document too, because the /Encrypt dictionary
                 * looks the same from outside. The check that would catch it is
                 * T-PDF-12c in tools/checks/pdf-flow.mjs, which requires /R 3 or
                 * higher (below).
                 */
                $mpdf->SetProtection(
                    ['print', 'annot-forms'],
                    $password,
                    hash('sha256', 'owner:' . $password),
                    128,
                );
            }

            return $mpdf->Output('', Destination::STRING_RETURN);
        } finally {
            $this->cleanup($tempDir);
        }
    }

    /**
     * The base stylesheet every document shares.
     *
     * Persians text is right-aligned here, in one place, rather than in each
     * document template — a template that forgets `text-align` produces
     * left-aligned Persian that nobody notices until it is printed.
     */
    public function stylesheet(): string
    {
        return <<<'CSS'
        <style>
            html, body { direction: rtl; }
            body {
                font-family: vazirmatn;
                font-size: 10.5pt;
                line-height: 1.9;
                /* directionality sets the bidi base; alignment is a separate
                   property and defaults to left. */
                text-align: right;
                color: #1a1a1a;
            }
            h1 { font-size: 16pt; margin: 0 0 4mm; }
            h2 { font-size: 12pt; margin: 6mm 0 2mm; }
            p  { margin: 0 0 2.5mm; }
            .doc-meta { font-size: 9pt; color: #555; }
            .doc-head { border-bottom: 1px solid #ccc; padding-bottom: 3mm; margin-bottom: 5mm; }
            .doc-foot { border-top: 1px solid #ccc; margin-top: 8mm; padding-top: 3mm; font-size: 8.5pt; color: #666; page-break-inside: avoid; }
            table { width: 100%; border-collapse: collapse; margin: 2mm 0 4mm; }
            th, td { border: 1px solid #bbb; padding: 1.6mm 2mm; text-align: right; vertical-align: top; }
            th { background: #f2f2f2; font-weight: bold; }
            /* Figures are read right-to-left in Persian accounting but each
               number itself is LTR, so numeric cells are aligned to the start
               of the cell in bidi terms without reversing their digits. */
            td.num, th.num { text-align: left; font-variant-numeric: tabular-nums; }
            tfoot td { font-weight: bold; background: #fafafa; }
            .ltr { direction: ltr; unicode-bidi: isolate; text-align: left; }
            .sign { margin-top: 12mm; width: 100%; page-break-inside: avoid; }
            .sign td { border: 0; border-top: 1px solid #999; padding-top: 2mm; text-align: center; font-size: 9pt; }
            .muted { color: #666; }
            .notice { border: 1px solid #c00; background: #fff5f5; padding: 2.5mm; margin: 3mm 0; font-size: 9.5pt; }
            .total { font-size: 11.5pt; font-weight: bold; }
        </style>
        CSS;
    }

    /**
     * Absolute path to the bundled Vazirmatn TTFs.
     *
     * `base_path()` resolves through `app()->basePath()`, which the bare test
     * Container does not implement. Deriving the path from this file's own
     * location is equivalent and works in both environments: the class lives at
     * app/Services/Pdf/, so three levels up is the repository root.
     */
    private function fontDir(): string
    {
        $dir = method_exists(app(), 'basePath')
            ? base_path('docs/assets/fonts')
            : dirname(__DIR__, 3) . '/docs/assets/fonts';

        if (! is_file($dir . '/Vazirmatn-Regular.ttf')) {
            // Silently falling back to a core font would produce a PDF full of
            // empty boxes, which is worse than an error the deploy notices.
            throw new RuntimeException('Vazirmatn fonts are missing from docs/assets/fonts.');
        }

        return $dir;
    }

    /**
     * A private temp directory for this render.
     *
     * Deliberately NOT the shared system temp dir: mPDF writes a font cache and
     * intermediate files there, and on a shared host that is a place another
     * tenant can read. It is created per call and removed in finally{}.
     */
    private function tempDir(): string
    {
        /*
         * `storage_path()` calls `app()->storagePath()`, which exists on the
         * framework Application but not on the bare Container the test harness
         * builds. Rather than force every caller through a container binding,
         * fall back to a private directory under the system temp root when the
         * method is absent — with the same permissions and the same cleanup.
         *
         * This is what makes the rendering path testable at all: before this,
         * PdfDocumentTest exercised only the escaping helpers and never called
         * render(), so no PDF had ever been generated in a test and the
         * encryption added in WP-6 could have been asserted only by reading the
         * code.
         */
        $base = method_exists(app(), 'storagePath')
            ? storage_path('app/pdf-tmp')
            : rtrim(sys_get_temp_dir(), '/') . '/vira-pdf-tmp';
        $dir = $base . '/run-' . bin2hex(random_bytes(8));

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new RuntimeException('Cannot create PDF temp directory: ' . $dir);
        }

        return $dir;
    }

    private function cleanup(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }

    /* ── Small helpers the document builders share ─────────────────────── */

    /** A Persian-formatted amount, or an em dash when the user may not see money. */
    public static function money(?int $rial): string
    {
        if ($rial === null) {
            return '—';
        }

        return Money::fromRial($rial)->formatPersian();
    }

    /** Persian digits for identifiers, counts and dates. */
    public static function digits(string|int $value): string
    {
        return Money::toPersianDigits((string) $value);
    }

    /** Escape for HTML with ENT_QUOTES; every dynamic value goes through this. */
    public static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
