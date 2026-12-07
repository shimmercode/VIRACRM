<?php

namespace App\Http\Controllers\Documents;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\Payslip;
use App\Models\Project;
use App\Models\ProjectCredential;
use App\Services\Pdf\ContractPdf;
use App\Services\Pdf\CredentialPdf;
use App\Services\Pdf\PdfPassword;
use App\Services\Pdf\PdfProtectedException;
use App\Services\Pdf\PayslipPdf;
use App\Services\Pdf\ProjectPdf;
use App\Services\Security\AuditRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

/**
 * REQ-09.05 — the four PDF exports.
 *
 * ONE PLACE THAT KNOWS HOW TO HAND A PDF TO A BROWSER
 * ---------------------------------------------------
 * Every export below returns the same way: bytes in the body, `application/pdf`,
 * `Content-Disposition`, and `Cache-Control: no-store, private`. Doing that here
 * rather than in four controllers means a new export cannot quietly omit the
 * no-store header, which is the difference between a confidential document and
 * one sitting in a shared machine's disk cache.
 *
 * WHY THESE ARE POST FOR THE CONFIDENTIAL ONE
 * -------------------------------------------
 * The credentials PDF is POST. Every other export is GET because it is a view of
 * data the user may already see, and a GET lets a link work from a menu. The
 * credentials document is a different act: it concentrates every secret on a
 * project into one portable file, so it is POST (no URL in history), separately
 * permissioned (`credentials.export`), and audited.
 *
 * WHY NOTHING IS WRITTEN TO DISK
 * ------------------------------
 * A PDF in `public/` is the file nobody remembers to protect, and `storage/app`
 * needs a cleanup job nobody writes. The bytes go straight to the response.
 */
class ExportController extends Controller
{
    public function __construct(
        private readonly ContractPdf $contracts,
        private readonly PayslipPdf $payslips,
        private readonly ProjectPdf $projects,
        private readonly CredentialPdf $credentials,
        private readonly PdfPassword $passwords,
    ) {
    }

    /** T-PDF-01 — a finalised contract. */
    public function contract(Request $request, Contract $contract): Response
    {
        try {
            $bytes = $this->contracts->build($contract);
        } catch (PdfProtectedException $e) {
            /* Caught before the generic RuntimeException below, because
             * PdfProtectedException extends it. Both end in a refusal with a
             * reason; this branch is separate so the missing-key case is
             * unmistakable in the codebase. */
            return $this->refuseUnprotected($e);
        } catch (RuntimeException $e) {
            /* The builder refuses a draft. Sending the user back with the
             * reason is right: a 500 would lose the message and look like a
             * bug rather than a rule. */
            return $this->refuse($e->getMessage());
        }

        return $this->pdf($bytes, $this->contracts->filename($contract));
    }

    /** T-PDF-10 — one payslip. */
    public function payslip(Request $request, Payslip $payslip): Response
    {
        try {
            $bytes = $this->payslips->build($payslip);
        } catch (PdfProtectedException $e) {
            /* WP-6, policy §3.4: no key means no confidential PDF. Refusing with
             * a reason is the whole point — an operator who has not configured
             * VIRA_PDF_KEY gets a visible, explained failure instead of a
             * payslip that opens for anybody who receives it. */
            return $this->refuseUnprotected($e);
        }

        return $this->pdf($bytes, $this->payslips->filename($payslip));
    }

    /** T-PDF-08 — the PUBLIC project document; contains no credentials. */
    public function project(Request $request, Project $project): Response
    {
        return $this->pdf($this->projects->build($project), $this->projects->filename($project));
    }

    /** T-PDF-09 — the CONFIDENTIAL credentials document. */
    public function credentials(Request $request, Project $project): Response
    {
        $credentials = ProjectCredential::query()
            ->where('project_id', $project->id)
            ->with('type')
            ->orderBy('label')
            ->get();

        if (! CredentialPdf::hasContent($credentials)) {
            return $this->refuse('این پروژه هیچ دسترسی ثبت‌شده‌ای ندارد؛ سند محرمانه‌ای برای تولید وجود ندارد.');
        }

        try {
            $bytes = $this->credentials->build($project, $credentials, (string) $request->user()?->name);
        } catch (PdfProtectedException $e) {
            /* No audit row here on purpose: nothing was exported, and a row
             * saying otherwise would be a false record (§6). */
            return $this->refuseUnprotected($e);
        }

        /* §6 — exporting confidential material must be attributable. The audit
         * row is written AFTER the document is built: if rendering failed there
         * is nothing to attribute, and a row saying "exported" for a file that
         * was never produced would be a false record. */
        AuditRecorder::exported(
            $project,
            'credentials-pdf',
            'خروجی PDF محرمانهٔ دسترسی‌ها: ' . $project->title . ' (' . $credentials->count() . ' مورد)',
        );

        return $this->pdf($bytes, $this->credentials->filename($project));
    }

    /**
     * WP-6 / policy §4.2 — show the open password for a confidential document.
     *
     * WHY THIS IS A SEPARATE POST AND NOT TEXT ON THE DOWNLOAD
     * --------------------------------------------------------
     * The password must reach the user through a channel INDEPENDENT of the
     * file. Putting it in the same response as the PDF — a header, a trailing
     * page, a filename — means anyone who ends up with the file also has the
     * password, and the encryption protects nothing.
     *
     * WHY THE RESPONSE IS no-store AND THE PAGE SAYS "ONCE"
     * -----------------------------------------------------
     * A password in HTML is a password in whatever the browser or a proxy does
     * with that HTML. `no-store` stops the caches; the wording tells the human
     * not to screenshot it. Neither is a guarantee, and the policy does not
     * pretend they are.
     *
     * THE PASSWORD IS NOT LOGGED, NOT AUDITED, AND NOT IN THE URL.
     * The audit row records the act (which document type, which subject, who)
     * and never the secret — §6, and the `password` field is kept out of the
     * recorder's input by construction rather than by remembering to filter it.
     */
    public function credentialPassword(Request $request, Project $project): Response
    {
        return $this->showPassword('credential', (int) $project->id, $project);
    }

    /**
     * The password for one contract — policy §4.2.
     *
     * THE SUBJECT ID IS THE CONTRACT'S, NOT THE PROJECT'S. `ContractPdf` derives
     * its password from `$contract->id`; deriving anything else here would show a
     * well-formed password that opens nothing. The first version of this feature
     * had exactly that bug, and it survived a green test suite because every
     * assertion checked the password's shape rather than whether it opened the
     * file.
     */
    public function contractPassword(Request $request, Contract $contract): Response
    {
        /* The contract is the audit subject: it is the thing whose secret was
         * revealed, and it exists by the time this method is reached (the route
         * model binding guarantees it). Hanging the row on the customer instead
         * would lose which contract's password was shown. */
        return $this->showPassword('contract', (int) $contract->id, $contract);
    }

    /** The password for one payslip — keyed by `$payslip->id`, like `PayslipPdf`. */
    public function payslipPassword(Request $request, Payslip $payslip): Response
    {
        return $this->showPassword('payslip', (int) $payslip->id, $payslip);
    }

    /**
     * Show the open password for a confidential document.
     *
     * WHY THIS IS A SEPARATE POST AND NOT TEXT ON THE DOWNLOAD
     * --------------------------------------------------------
     * The password must reach the user through a channel INDEPENDENT of the
     * file. Putting it in the same response as the PDF — a header, a trailing
     * page, a filename — means anyone who ends up with the file also has the
     * password, and the encryption protects nothing.
     *
     * ONE SUBJECT PER CALL. `$subjectId` is passed by the route-bound method
     * above, so this helper cannot pick the wrong one: the only caller that knows
     * the contract id is the contract route.
     *
     * THE PASSWORD IS NOT LOGGED, NOT AUDITED, AND NOT IN THE URL.
     * The audit row records the act (which document type, which subject, who)
     * and never the secret — §6, and the `password` field is kept out of the
     * recorder's input by construction rather than by remembering to filter it.
     */
    private function showPassword(string $docType, int $subjectId, Model $auditSubject): Response
    {
        if (! PdfPassword::supports($docType)) {
            // Not user input: the docType is a literal in the caller above.
            abort(500, 'نوع سند نامعتبر.');
        }

        if (! $this->passwords->isConfigured()) {
            return $this->refuseUnprotected(new PdfProtectedException(
                'کلید رمزگذاری PDF تنظیم نشده است. صدور سند محرمانه بدون رمز مجاز نیست.',
            ));
        }

        /*
         * The password for documents ALREADY ISSUED must come from the key that
         * was active then, not from today's key. `forIssuedAt()` handles the
         * common case (never rotated) by returning the active password, and the
         * rotated case by picking the key that was live on the issue date.
         *
         * Here the caller is about to issue or has just issued a document, so
         * "now" is the right date — which selects the active key.
         */
        $display = $this->passwords->for($docType, $subjectId);

        /* §6: the record names WHICH document's password was revealed, never the
         * password. The audit subject is the document itself, not the customer —
         * two contracts for the same customer are different secrets. */
        AuditRecorder::exported(
            $auditSubject,
            'pdf-password-shown',
            'نمایش رمز PDF محرمانه (' . $docType . ') — شناسهٔ سند ' . $subjectId,
        );

        return response()->view('documents.pdf-password', [
            'display' => $display,
            'docType' => $docType,
        ], 200, [
            'Cache-Control' => 'no-store, private, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The one response shape for a PDF.
     *
     * `no-store` matters on every one of these — a payslip and a contract are
     * personal documents, and `private` keeps them out of shared caches too.
     */
    private function pdf(string $bytes, string $filename): Response
    {
        return response($bytes, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'no-store, private, max-age=0',
            'Pragma' => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * Refuse a confidential export because the server cannot protect it.
     *
     * 409 rather than 500: this is a configuration state, not a crash, and it
     * will keep happening until somebody sets VIRA_PDF_KEY. The message says so
     * in Persian, and the log line names the document type — never the password,
     * which does not exist yet in this branch.
     */
    private function refuseUnprotected(PdfProtectedException $e): Response
    {
        \Illuminate\Support\Facades\Log::warning('pdf.export.refused', [
            'reason' => 'no_pdf_key',
            'user_id' => request()->user()?->id,
            'route' => request()->route()?->getName(),
        ]);

        return $this->refuse($e->getMessage());
    }

    /** A refusal is a redirect with a reason, never an empty PDF. */
    private function refuse(string $message): Response
    {
        return response()->view('errors.pdf-unavailable', ['message' => $message], 409, [
            'Cache-Control' => 'no-store, private',
        ]);
    }
}
