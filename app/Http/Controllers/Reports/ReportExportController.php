<?php

declare(strict_types=1);

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\Project;
use App\Models\WorkItem;
use App\Services\Export\XlsxWriter;
use App\Services\Security\AuditRecorder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * §9 / REQ-09.06 — «خروجی Excel تکمیلی»: real XLSX for the selected reports.
 *
 * «گزارش‌های منتخب در XLSX واقعی … نه جایگزین خروجی‌های الزامی.»
 *
 * WHAT "SELECTED REPORTS" MEANS HERE
 * ----------------------------------
 * The three that already exist as screens and are named in §9-4: work items
 * (due/done/overdue), contracts (active/expiring/expired) and projects. Each
 * export reads the SAME query the screen reads, so a total on paper and a total
 * on screen cannot disagree — the fastest way to make an export untrustworthy
 * is to give it its own copy of the filtering.
 *
 * IT IS NOT A REPLACEMENT
 * -----------------------
 * The requirement says the export is supplementary. Nothing here removes or
 * changes a screen; every one of them keeps working with the export unreachable.
 *
 * ACCESS AND AUDIT
 * ----------------
 * Each route sits behind the permission of the screen it exports (`reports.view`
 * here, plus `projects.view_financials` for the amount columns, because an
 * export is the easiest way to walk a number out of a system that would not show
 * it on screen). Every download writes an audit row naming the kind and the row
 * count — "who exported the payroll-adjacent amounts, and when" has to be
 * answerable.
 */
final class ReportExportController extends Controller
{
    /** Work items: due, done and overdue, with their amounts. */
    public function workItems(Request $request): StreamedResponse
    {
        $canSeeAmounts = $request->user()->hasPermission('projects.view_financials');

        $items = WorkItem::query()
            ->with(['project.customer'])
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();

        $headers = [
            'شناسه', 'نوع', 'پروژه', 'مشتری', 'دوره',
            'تاریخ سررسید', 'وضعیت', 'تاریخ انجام',
        ];

        if ($canSeeAmounts) {
            $headers[] = 'شماره فاکتور';
            $headers[] = 'مبلغ (ریال)';
        }

        $rows = [];

        foreach ($items as $item) {
            $row = [
                [(string) $item->id, 'text'],
                [$item->kind === 'invoice' ? 'فاکتور' : 'گزارش سئو', 'text'],
                [(string) ($item->project?->title ?? '—'), 'text'],
                [(string) ($item->project?->customer?->display_name ?? '—'), 'text'],
                // The period is stored as a Persian year/month string; exported
                // as text so `1405/09` is not read as a division.
                [(string) ($item->period ?? '—'), 'text'],
                [$this->jalali($item->due_date), 'text'],
                [$this->stateLabel($item), 'text'],
                [$this->jalali($item->done_at), 'text'],
            ];

            if ($canSeeAmounts) {
                // Invoice numbers are identifiers, not numbers: `00142` must
                // keep its zeros, which is the leading-zero clause of §9.
                $row[] = [(string) ($item->invoice_number ?? '—'), 'text'];
                $row[] = [$item->invoice_amount === null ? null : (int) $item->invoice_amount, 'money'];
            }

            $rows[] = $row;
        }

        return $this->download(
            $request,
            'work-items',
            new XlsxWriter($headers, $rows, 'فاکتورها و گزارش‌ها'),
            count($rows),
        );
    }

    /** Contracts: active, expiring within the warning window, expired. */
    public function contracts(Request $request): StreamedResponse
    {
        $warningDays = (int) (\App\Models\Setting::get('contracts.expiry_warning_days') ?? 30);

        $contracts = Contract::query()
            ->with('customer')
            ->orderBy('end_date')
            ->orderBy('id')
            ->get();

        $headers = [
            'شناسه', 'شماره قرارداد', 'عنوان', 'مشتری',
            'تاریخ شروع', 'تاریخ پایان', 'وضعیت', 'روز تا انقضا',
        ];

        $rows = [];

        foreach ($contracts as $contract) {
            $daysLeft = $contract->end_date === null
                ? null
                : (int) now()->startOfDay()->diffInDays($contract->end_date->startOfDay(), false);

            $state = match (true) {
                $contract->end_date === null => 'بدون تاریخ پایان',
                $daysLeft < 0 => 'منقضی‌شده',
                $daysLeft <= $warningDays => 'نزدیک انقضا',
                default => 'فعال',
            };

            $rows[] = [
                [(string) $contract->id, 'text'],
                [(string) ($contract->number ?? '—'), 'text'],
                [(string) $contract->title, 'text'],
                [(string) ($contract->customer?->display_name ?? '—'), 'text'],
                [$this->jalali($contract->start_date), 'text'],
                [$this->jalali($contract->end_date), 'text'],
                [$state, 'text'],
                [$daysLeft, $daysLeft === null ? 'text' : 'number'],
            ];
        }

        return $this->download(
            $request,
            'contracts',
            (new XlsxWriter($headers, $rows, 'قراردادها'))->width(2, 30)->width(3, 28),
            count($rows),
        );
    }

    /** Projects with their type, owner-visible status and amount. */
    public function projects(Request $request): StreamedResponse
    {
        $canSeeAmounts = $request->user()->hasPermission('projects.view_financials');

        $projects = Project::query()
            ->with('customer')
            ->orderBy('code')
            ->get();

        $headers = ['کد پروژه', 'عنوان', 'مشتری', 'نوع', 'وضعیت', 'تاریخ شروع'];

        if ($canSeeAmounts) {
            $headers[] = 'مبلغ (ریال)';
        }

        $rows = [];

        foreach ($projects as $project) {
            $row = [
                [(string) $project->code, 'text'],
                [(string) $project->title, 'text'],
                [(string) ($project->customer?->display_name ?? '—'), 'text'],
                [$project->type === 'seo' ? 'سئو' : 'طراحی', 'text'],
                [(string) $project->status, 'text'],
                [$this->jalali($project->start_date), 'text'],
            ];

            if ($canSeeAmounts) {
                $row[] = [$project->amount === null ? null : (int) $project->amount, 'money'];
            }

            $rows[] = $row;
        }

        return $this->download(
            $request,
            'projects',
            (new XlsxWriter($headers, $rows, 'پروژه‌ها'))->width(1, 30)->width(2, 28),
            count($rows),
        );
    }

    /**
     * Stream the workbook and record that it happened.
     *
     * The audit row is written BEFORE the bytes leave: if the response somehow
     * fails mid-stream, "nobody exported anything" is the wrong record, and an
     * export that exists on someone's laptop with no audit trail is exactly the
     * failure §10 is written to prevent.
     */
    private function download(Request $request, string $kind, XlsxWriter $writer, int $rowCount): StreamedResponse
    {
        AuditRecorder::record(
            event: 'report.exported',
            subject: null,
            description: sprintf(
                'خروجی اکسل گزارش %s (%d ردیف)',
                match ($kind) {
                    'work-items' => 'فاکتورها و گزارش‌ها',
                    'contracts' => 'قراردادها',
                    'projects' => 'پروژه‌ها',
                    default => $kind,
                },
                $rowCount,
            ),
            changes: ['kind' => $kind, 'rows' => $rowCount],
        );

        $bytes = $writer->build();
        $filename = sprintf('vira-%s-%s.xlsx', $kind, now()->format('Ymd-His'));

        return response()->streamDownload(
            static function () use ($bytes): void {
                echo $bytes;
            },
            $filename,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Content-Length' => (string) strlen($bytes),
                // An export carries financial and customer data; it must not be
                // cached by a shared browser or an intermediate proxy.
                'Cache-Control' => 'private, no-store, max-age=0',
            ],
        );
    }

    /** A Jalali date as text, or an em dash. Never a Gregorian ISO string. */
    private function jalali(mixed $date): string
    {
        if ($date === null) {
            return '—';
        }

        return \App\Support\JalaliDate::fromCarbon(
            \Carbon\CarbonImmutable::parse($date)
        )->formatPersian();
    }

    private function stateLabel(WorkItem $item): string
    {
        return match (true) {
            $item->state === 'done' => 'انجام‌شده',
            $item->state === 'cancelled' => 'لغو‌شده',
            $item->due_date === null => 'بدون سررسید',
            $item->due_date->lt(now()->startOfDay()) => 'عقب‌افتاده',
            $item->due_date->isSameDay(now()) => 'سررسید امروز',
            default => 'در انتظار',
        };
    }
}
