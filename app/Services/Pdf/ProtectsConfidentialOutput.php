<?php

namespace App\Services\Pdf;

/**
 * Shared behaviour for the three PDFs that must be password protected.
 *
 * WHY A TRAIT AND NOT THREE COPIES
 * --------------------------------
 * The decision of WHICH documents are confidential lives in
 * docs/PDF_SECURITY_POLICY.md §2, and the failure mode of getting it wrong is
 * silent: a document goes out without a password and nobody notices until it is
 * on someone's laptop. Three separate `if ($confidential)` blocks would drift —
 * one document gets the treatment, another is forgotten in a refactor, and the
 * diff looks harmless.
 *
 * So the rule is expressed once here, and each document declares only its own
 * type id. `ProjectPdf` deliberately does NOT use this trait: it is the public
 * document, and using the trait would suggest it is one flag away from being
 * confidential.
 */
trait ProtectsConfidentialOutput
{
    /**
     * Render the HTML, encrypted when a key is configured.
     *
     * When NO key is configured this throws PdfProtectedException. It does not
     * fall back to an unencrypted document: policy §3.4 requires an explicit
     * refusal, because a confidential PDF with no password is a leak that has
     * been reported as a success.
     */
    private function renderConfidential(
        PdfEngine $engine,
        string $docType,
        int|string $subjectId,
        string $html,
        array $meta = [],
        string $css = '',
    ): string {
        $password = $this->pdfPassword->raw($docType, $subjectId);

        /*
         * The notice is pulled here rather than passed by each document, so a
         * new confidential document cannot be added without one. It is the same
         * template the body uses (admin-editable, §15), and the same reason:
         * three copies would drift and the one that drifted would be the one
         * nobody read on paper.
         */
        $notice = PdfTemplates::render($docType, 'notice', []);

        return $engine->renderProtected(
            $html,
            $password,
            $meta,
            $css,
            $notice,
        );
    }
}
