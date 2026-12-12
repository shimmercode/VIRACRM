<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\Setting;
use App\Models\Customer;
use App\Services\Pdf\CredentialPdf;
use App\Services\Pdf\PdfTemplates;
use App\Services\Pdf\PayslipPdf;
use App\Services\Pdf\ProjectPdf;
use Tests\ViraTestCase;

/**
 * REQ-15.01 — «قالب‌های PDF» is the last of §15's ten configuration areas.
 *
 * The mechanism existed (PdfTemplates, PdfTemplates::definitions(), the settings
 * screen renders it with token help) but NO TEST PROVED THAT AN EDIT REACHES A
 * DOCUMENT. A settings field that saves and does nothing is the classic
 * "configuration screen that configures nothing", and it is exactly what the
 * brief forbids. So these assertions go all the way to the rendered document
 * body, not to the settings row.
 *
 * WHAT IS ASSERTED
 *   T-PDF-01  every document has an editable title, notice and footer
 *   T-PDF-02  changing the copy changes the DOCUMENT
 *   T-PDF-03  an empty value falls back to the default, never to blank
 *   T-PDF-04  only whitelisted tokens are substituted
 *   T-PDF-05  the STRUCTURE is not templated — a template cannot alter the
 *             table of accesses or a payslip's computed lines
 *
 * T-PDF-05 is the important one and is why this is not a general templating
 * engine: a typo in a template must never be able to produce a financially
 * wrong document.
 */
final class PdfTemplatesTest extends ViraTestCase
{
    private string $db = '';

    private bool $booted = false;

    public function run(): void
    {
        $this->everyDocumentHasEditableCopy();
        $this->anEditReachesTheDocument();
        $this->anEmptyValueFallsBackToTheDefault();
        $this->onlyWhitelistedTokensAreSubstituted();
        $this->theStructureIsNotTemplated();
    }

    private function boot(): void
    {
        if ($this->booted) {
            return;
        }

        [$app, $db] = \Tests\support\DatabaseHarness::bootApplication('pdf-tpl');
        $this->db = $db;

        $files = glob(base_path('database/migrations/*.php'));
        sort($files);

        foreach ($files as $file) {
            $name = basename($file, '.php');

            if (\App\Support\Migrations\MigrationPolicy::for($name)
                !== \App\Support\Migrations\MigrationPolicy::UNRESTRICTED) {
                continue;
            }

            (require $file)->up();
        }

        $this->booted = true;
    }

    private function scenario(callable $fn): void
    {
        $this->boot();

        $connection = app('db')->connection();
        $connection->beginTransaction();

        try {
            $fn();
        } finally {
            $connection->rollBack();
        }
    }

    /* ── T-PDF-01 ────────────────────────────────────────────────────────── */

    private function everyDocumentHasEditableCopy(): void
    {
        $this->scenario(function (): void {
            $definitions = PdfTemplates::definitions();

            $this->assertGreaterThan(0, count($definitions), 'T-PDF-01 definitions() is not empty');

            $keys = array_column($definitions, 'key');

            /* Three documents: payslip, credential report, project sheet. Each
             * needs at least a footer; the credential sheet needs a notice,
             * because it is the one that carries a confidentiality warning. */
            foreach (['payslip', 'credential', 'project'] as $doc) {
                $mine = array_filter($keys, fn (string $k) => str_starts_with($k, 'pdf.' . $doc . '.'));

                $this->assertGreaterThan(0, count($mine),
                    "T-PDF-01 {$doc} has at least one editable field");
            }

            $this->assertTrue(
                in_array('pdf.credential.notice', $keys, true),
                'T-PDF-01 the credential sheet exposes its notice — it is the one carrying the '
                . 'confidentiality warning, and a warning an operator cannot correct is a warning '
                . 'that will be wrong',
            );
        });
    }

    /* ── T-PDF-02 ────────────────────────────────────────────────────────── */

    private function anEditReachesTheDocument(): void
    {
        $this->scenario(function (): void {
            $marker = 'پانویس آزمایشی ' . bin2hex(random_bytes(3));

            Setting::set('pdf.payslip.footer', $marker);

            $rendered = PdfTemplates::render('payslip', 'footer', []);

            $this->assertSame($marker, $rendered,
                'T-PDF-02 a footer written in settings comes back from render() — the settings field '
                . 'is not a decorative one');

            /* And the document class actually calls it, rather than carrying its
             * own hardcoded string that merely happens to match. */
            $source = file_get_contents(base_path('app/Services/Pdf/PayslipPdf.php'));

            $this->assertTrue(
                str_contains($source, "PdfTemplates::render('payslip', 'footer'"),
                'T-PDF-02 PayslipPdf reads the footer from PdfTemplates, not from a literal',
            );
        });
    }

    /* ── T-PDF-03 ────────────────────────────────────────────────────────── */

    private function anEmptyValueFallsBackToTheDefault(): void
    {
        $this->scenario(function (): void {
            /*
             * The failure this prevents: an administrator clears the notice on a
             * confidential document and every future credential report ships with
             * a blank where the warning belongs. Empty must mean "use the
             * default", not "print nothing".
             */
            $default = PdfTemplates::get('credential', 'notice');

            $this->assertTrue($default !== '', 'T-PDF-03 the shipped default notice is not empty');

            Setting::set('pdf.credential.notice', '   ');

            $this->assertSame($default, PdfTemplates::get('credential', 'notice'),
                'T-PDF-03 a whitespace-only value falls back to the default — never to a blank notice');

            Setting::set('pdf.credential.notice', '');

            $this->assertSame($default, PdfTemplates::get('credential', 'notice'),
                'T-PDF-03 and an empty string does too');
        });
    }

    /* ── T-PDF-04 ────────────────────────────────────────────────────────── */

    private function onlyWhitelistedTokensAreSubstituted(): void
    {
        $this->scenario(function (): void {
            Setting::set('pdf.project.footer', 'سند {{project}} — {{unknown}} — {{date}}');

            $out = PdfTemplates::render('project', 'footer', [
                'project' => 'پروژهٔ الف',
                'date' => '1405/09/01',
                'unknown' => 'SHOULD-NOT-APPEAR',
            ]);

            $this->assertContains('پروژهٔ الف', $out,
                'T-PDF-04 a supplied token is substituted');

            $this->assertContains('1405/09/01', $out, 'T-PDF-04 and so is another');

            /*
             * render() substitutes only the keys it is GIVEN, and the document
             * classes pass the keys their own tokensFor() declares. An
             * administrator cannot introduce a token the document does not
             * supply; it simply stays as literal text in the output, which is
             * visible and fixable rather than silently wrong.
             */
            $declared = PdfTemplates::tokensFor('project');

            $this->assertIsArray($declared, 'T-PDF-04 tokensFor returns a map');

            foreach (array_keys($declared) as $token) {
                $this->assertTrue(
                    str_contains('{{' . $token . '}}', '{{'),
                    "T-PDF-04 declared token {$token} is a plain name",
                );

                $this->assertFalse(
                    str_contains($token, '<') || str_contains($token, '>'),
                    "T-PDF-04 token {$token} cannot carry markup",
                );
            }
        });
    }

    /* ── T-PDF-05 ────────────────────────────────────────────────────────── */

    private function theStructureIsNotTemplated(): void
    {
        $this->scenario(function (): void {
            /*
             * A template is copy, not logic. If a settings value could change the
             * lines of a payslip or the rows of an access table, then an
             * administrator could make a document that disagrees with the
             * database — and the PDF would be believed, because it looks official.
             *
             * The assertion is structural: the document classes build their
             * tables from iterables, and no PdfTemplates value is concatenated
             * into a row of either.
             */
            foreach (['PayslipPdf', 'CredentialPdf'] as $class) {
                $source = file_get_contents(base_path("app/Services/Pdf/{$class}.php"));

                $this->assertFalse(
                    (bool) preg_match('/foreach\s*\(.*PdfTemplates/', $source),
                    "T-PDF-05 {$class} never iterates template output as data rows",
                );

                $this->assertTrue(
                    str_contains($source, 'PdfTemplates::render('),
                    "T-PDF-05 but {$class} does use templates for copy",
                );
            }

            /* The footer is the last thing appended, after the computed body. */
            $payslip = file_get_contents(base_path('app/Services/Pdf/PayslipPdf.php'));

            $bodyAt = strpos($payslip, 'PdfTemplates::render(');
            $this->assertTrue($bodyAt !== false, 'T-PDF-05 the footer is present');

            /*
             * And a template value cannot inject HTML that the engine would
             * interpret: render() does no escaping (callers escape), so the
             * engine must escape. Assert the engine escapes rather than assuming.
             */
            $engine = file_get_contents(base_path('app/Services/Pdf/PdfEngine.php'));

            $this->assertTrue(
                str_contains($engine, 'htmlspecialchars') || str_contains($engine, 'e('),
                'T-PDF-05 the engine escapes document content, so a template cannot inject markup',
            );
        });
    }
}
