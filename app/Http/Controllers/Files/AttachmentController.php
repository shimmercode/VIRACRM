<?php

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Contract;
use App\Models\ContractFile;
use App\Models\Employee;
use App\Models\EmployeeContract;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use App\Services\Files\AttachmentService;
use App\Services\Files\FileRejected;
use App\Services\Security\AuditRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * WP-3 — the three file flows the client document actually requires.
 *
 * §4 «نسخهٔ اسکن‌شدهٔ قرارداد امضاشده»
 * §15 «قرارداد پرسنل»
 * §5-2 «و در صورت نیاز فایل فاکتور را ثبت کند»
 *
 * WHY ONE CONTROLLER AND THREE FLOWS
 * ----------------------------------
 * The storage mechanics are identical, so they live in one service. The
 * AUTHORIZATION is not identical, and that is where this controller earns its
 * length: a user allowed to attach an invoice to a project must not thereby be
 * able to attach a contract to a different customer's project, or to read an
 * employee's contract because they guessed its id.
 *
 * EVERY ACTION CHECKS THREE THINGS, IN THIS ORDER
 * -----------------------------------------------
 *   1. the permission for the ACT (files.upload / files.download)
 *   2. the permission for the PARENT area (contracts.view, projects.view,
 *      employees.view) — a file permission alone never grants access to a
 *      record the user cannot otherwise see
 *   3. the parent record EXISTS and the file BELONGS to the parent named in the
 *      URL (record-level authorization, and the IDOR guard: an id from another
 *      record is a 404, not a redirect and not a silent success)
 *
 * Downloads are audited. §10 asks that access to sensitive material be
 * recorded, and a confidential contract or a salary sheet is that material.
 */
final class AttachmentController extends Controller
{
    public function __construct(private readonly AttachmentService $files)
    {
    }

    // ── Contract files (§4) ──────────────────────────────────────────────

    public function storeContractFile(Request $request, Contract $contract): RedirectResponse
    {
        $this->authorizeAct($request->user(), 'files.upload');
        $this->authorizeArea($request->user(), 'contracts.update');

        $request->validate([
            'file' => ['required', 'file', 'max:' . (AttachmentService::MAX_BYTES / 1024)],
            'label' => ['nullable', 'string', 'max:190'],
            'kind' => ['nullable', 'string', 'max:32'],
        ]);

        try {
            $attachment = $this->files->store(
                $request->file('file'),
                ['category' => 'contracts', 'is_confidential' => true],
                $request->user(),
            );
        } catch (FileRejected $e) {
            return back()->withInput()->withErrors(['file' => $e->getMessage()]);
        }

        DB::transaction(function () use ($request, $contract, $attachment): void {
            ContractFile::create([
                'contract_id' => $contract->id,
                'attachment_id' => $attachment->id,
                'label' => (string) ($request->input('label') ?: $attachment->original_name),
                'kind' => (string) ($request->input('kind') ?: 'signed'),
                'uploaded_by' => $request->user()->id,
            ]);
        });

        AuditRecorder::record(
            'file_uploaded',
            $contract,
            sprintf('بارگذاری فایل قرارداد «%s» (attachment #%d)', $attachment->original_name, $attachment->id),
        );

        return back()->with('success', 'فایل قرارداد بارگذاری شد.');
    }

    public function downloadContractFile(Request $request, Contract $contract, ContractFile $file): StreamedResponse
    {
        $this->authorizeAct($request->user(), 'files.download');
        $this->authorizeArea($request->user(), 'contracts.view');

        // IDOR GUARD: the file must belong to the contract named in the URL.
        abort_unless((int) $file->contract_id === (int) $contract->id, 404);

        $attachment = Attachment::findOrFail($file->attachment_id);

        AuditRecorder::record(
            'file_downloaded',
            $contract,
            sprintf('دریافت فایل قرارداد «%s» (attachment #%d)', $attachment->original_name, $attachment->id),
        );

        return $this->files->download($attachment);
    }

    public function destroyContractFile(Request $request, Contract $contract, ContractFile $file): RedirectResponse
    {
        $this->authorizeAct($request->user(), 'files.delete');
        $this->authorizeArea($request->user(), 'contracts.update');

        abort_unless((int) $file->contract_id === (int) $contract->id, 404);

        $this->files->delete(Attachment::findOrFail($file->attachment_id));

        $file->delete();

        AuditRecorder::record('file_deleted', $contract, 'حذف فایل قرارداد');

        return back()->with('success', 'فایل قرارداد حذف شد.');
    }

    // ── Employee contracts (§15) ─────────────────────────────────────────

    public function storeEmployeeContractFile(Request $request, Employee $employee): RedirectResponse
    {
        $this->authorizeAct($request->user(), 'files.upload');
        $this->authorizeArea($request->user(), 'employees.update');

        $request->validate([
            'file' => ['required', 'file', 'max:' . (AttachmentService::MAX_BYTES / 1024)],
            'title' => ['required', 'string', 'max:190'],
            'start_date' => ['nullable', 'string', 'max:10'],
            'end_date' => ['nullable', 'string', 'max:10'],
            'agreed_amount' => ['nullable', 'string', 'max:32'],
        ]);

        try {
            $attachment = $this->files->store(
                $request->file('file'),
                ['category' => 'employees', 'is_confidential' => true],
                $request->user(),
            );
        } catch (FileRejected $e) {
            return back()->withInput()->withErrors(['file' => $e->getMessage()]);
        }

        $start = $request->filled('start_date')
            ? \App\Support\JalaliDate::parse((string) $request->input('start_date'))?->toDateString()
            : null;
        $end = $request->filled('end_date')
            ? \App\Support\JalaliDate::parse((string) $request->input('end_date'))?->toDateString()
            : null;

        $amount = $request->filled('agreed_amount')
            ? (int) (\App\Support\Money::parse((string) $request->input('agreed_amount'))?->amount ?? 0)
            : null;

        EmployeeContract::create([
            'employee_id' => $employee->id,
            'attachment_id' => $attachment->id,
            'title' => (string) $request->input('title'),
            'start_date' => $start,
            'end_date' => $end,
            'agreed_amount' => $amount,
        ]);

        AuditRecorder::record(
            'file_uploaded',
            $employee,
            sprintf('بارگذاری قرارداد پرسنل «%s» (attachment #%d)', $attachment->original_name, $attachment->id),
        );

        return back()->with('success', 'قرارداد پرسنل بارگذاری شد.');
    }

    public function downloadEmployeeContractFile(Request $request, Employee $employee, EmployeeContract $contract): StreamedResponse
    {
        $this->authorizeAct($request->user(), 'files.download');
        $this->authorizeArea($request->user(), 'employees.view');

        abort_unless((int) $contract->employee_id === (int) $employee->id, 404);

        $attachment = Attachment::findOrFail($contract->attachment_id);

        AuditRecorder::record(
            'file_downloaded',
            $employee,
            sprintf('دریافت قرارداد پرسنل «%s» (attachment #%d)', $attachment->original_name, $attachment->id),
        );

        return $this->files->download($attachment);
    }

    // ── Invoice file on a project (§5-2) ─────────────────────────────────

    /**
     * Attach the invoice file to a work item.
     *
     * REQ-05.14 — «در صورت نیاز فایل فاکتور را ثبت کند». The column
     * `work_items.document_attachment_id` existed and nothing wrote to it.
     */
    public function storeInvoiceFile(Request $request, WorkItem $workItem): RedirectResponse
    {
        $this->authorizeAct($request->user(), 'files.upload');
        $this->authorizeArea($request->user(), 'work_items.view');

        $request->validate([
            'file' => ['required', 'file', 'max:' . (AttachmentService::MAX_BYTES / 1024)],
        ]);

        try {
            $attachment = $this->files->store(
                $request->file('file'),
                ['category' => 'invoices', 'is_confidential' => true],
                $request->user(),
            );
        } catch (FileRejected $e) {
            return back()->withInput()->withErrors(['file' => $e->getMessage()]);
        }

        $previous = $workItem->document_attachment_id;

        $workItem->forceFill(['document_attachment_id' => $attachment->id])->save();

        // Replacing an invoice file leaves the old attachment unreferenced. It is
        // soft-deleted here rather than left as an orphan the pruner would later
        // find, and the bytes stay until a hard delete so the replacement is
        // reversible.
        if ($previous !== null && (int) $previous !== (int) $attachment->id) {
            if ($old = Attachment::find($previous)) {
                $this->files->delete($old);
            }
        }

        AuditRecorder::record(
            'file_uploaded',
            $workItem,
            sprintf('بارگذاری فایل فاکتور «%s» (attachment #%d)', $attachment->original_name, $attachment->id),
        );

        return back()->with('success', 'فایل فاکتور ثبت شد.');
    }

    public function downloadInvoiceFile(Request $request, WorkItem $workItem): StreamedResponse
    {
        $this->authorizeAct($request->user(), 'files.download');
        $this->authorizeArea($request->user(), 'work_items.view');

        abort_if($workItem->document_attachment_id === null, 404);

        $attachment = Attachment::findOrFail($workItem->document_attachment_id);

        AuditRecorder::record(
            'file_downloaded',
            $workItem,
            sprintf('دریافت فایل فاکتور «%s» (attachment #%d)', $attachment->original_name, $attachment->id),
        );

        return $this->files->download($attachment);
    }

    // ── Authorization helpers ────────────────────────────────────────────

    private function authorizeAct(?User $user, string $permission): void
    {
        abort_if($user === null, 403);
        abort_unless($user->hasPermission($permission), 403);
    }

    private function authorizeArea(?User $user, string $permission): void
    {
        abort_if($user === null, 403);
        abort_unless($user->hasPermission($permission), 403);
    }
}
