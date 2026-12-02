<?php

namespace App\Console\Commands;

use App\Models\Project;
use App\Models\WorkItem;
use App\Services\Projects\SeoWorkItemGenerator;
use App\Services\Security\AuditRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * REQ-05.17 / REQ-12.05 — generate the obligations a project's schedule implies.
 *
 * WHAT IT DOES
 * ------------
 * Walks every active SEO project that has a schedule and makes sure the
 * obligation for that schedule's period exists in `work_items`. Running it twice
 * creates nothing the second time.
 *
 * WHAT IT DOES NOT DO
 * -------------------
 * It does NOT send notifications, and it does NOT write a reminder row. There is
 * no reminder table: the کارتابل is a query over `work_items` that is evaluated
 * on every page load. This command's only job is to make sure the row that query
 * should find has been created.
 *
 * WHY A LOCK AND WHY IT MATTERS
 * -----------------------------
 * Two concurrent runs — a cron tick overlapping a slow previous run, or a second
 * host during a migration — would both walk the same projects. The
 * UNIQUE(project_id, kind, period) index already makes a duplicate impossible,
 * but without the lock every run would still burn a full table scan and log a
 * burst of "raced" results that look like errors. The lock is `Cache::lock`, so
 * it needs a shared cache driver; the database cache driver satisfies that and
 * is what this deployment uses.
 *
 * THE MISSED-RUN CASE (B4/B5)
 * ---------------------------
 * If the scheduler is down for a week, the obligations for that week are simply
 * absent. `--backfill` generates every period between a project's first schedule
 * and today, not just the current one. The default (no flag) generates only the
 * period currently implied by the schedule, because inventing obligations for
 * months nobody billed would be worse than a gap the manager can see.
 *
 * EXIT CODES
 * ----------
 *   0  ran; per-project report printed
 *   1  refused/failed (lock held, or every project errored)
 *   2  ran, but at least one project threw — partial success is not success
 */
final class GenerateWorkItems extends Command
{
    protected $signature = 'vira:generate-work-items
                            {--dry-run : report what would be created, write nothing}
                            {--project= : limit to one project id}
                            {--backfill : also create periods missed since the schedule began}
                            {--force : run even if the scheduler lock is held}';

    protected $description = 'Generate invoice/report work items from each SEO project schedule';

    /** How far back --backfill will go. A retainer older than this is a data problem, not a backlog. */
    private const BACKFILL_LIMIT_MONTHS = 24;

    public function handle(SeoWorkItemGenerator $generator): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $backfill = (bool) $this->option('backfill');

        $lock = Cache::lock('vira:generate-work-items', 600);

        if (! $this->option('force') && ! $lock->get()) {
            $this->error('Another run holds the lock (vira:generate-work-items).');

            return self::FAILURE;
        }

        try {
            return $this->generate($generator, $dryRun, $backfill);
        } finally {
            if (! $this->option('force')) {
                $lock->release();
            }
        }
    }

    private function generate(SeoWorkItemGenerator $generator, bool $dryRun, bool $backfill): int
    {
        $query = Project::query()
            ->with('seoDetails')
            ->where('type', 'seo')
            ->where('status', 'active')
            ->orderBy('id');

        if ($projectId = $this->option('project')) {
            $query->whereKey((int) $projectId);
        }

        $projects = $query->get();

        if ($projects->isEmpty()) {
            $this->info('No active SEO projects with a schedule. Nothing to generate.');

            return self::SUCCESS;
        }

        $rows = [];
        $createdTotal = 0;
        $errors = 0;

        foreach ($projects as $project) {
            try {
                $result = $backfill
                    ? $this->backfillProject($project, $generator, $dryRun)
                    : $this->generateCurrent($project, $generator, $dryRun);

                $createdTotal += $result['created'];

                $rows[] = [
                    $project->id,
                    $project->code ?? '—',
                    $result['created'],
                    $result['skipped'],
                    $result['note'],
                ];
            } catch (Throwable $e) {
                $errors++;

                // One bad project must not stop the run: the others are still
                // owed their obligations. The failure is recorded where an
                // operator will find it, not swallowed.
                Log::error('vira:generate-work-items failed for project', [
                    'project_id' => $project->id,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);

                $rows[] = [$project->id, $project->code ?? '—', 0, 0, 'خطا: ' . $e->getMessage()];
            }
        }

        /*
         * Printed line by line rather than through $this->table().
         *
         * Symfony's table renderer calls \Normalizer to measure column widths,
         * and the test sandbox's PHP build has no ext-intl — so a table here
         * throws "Class Normalizer not found" on the very host where the
         * regression runs. A report that cannot be printed on the verification
         * host is not a report. Plain lines work everywhere and are greppable.
         */
        foreach ($rows as $row) {
            $this->line(sprintf(
                '  #%s  %s  created=%d skipped=%d  %s',
                $row[0],
                $row[1],
                $row[2],
                $row[3],
                $row[4],
            ));
        }

        $summary = sprintf(
            '%d پروژه بررسی شد · %d مورد %s · %d خطا',
            $projects->count(),
            $createdTotal,
            $dryRun ? 'قابل ایجاد (اجرای آزمایشی)' : 'ایجاد شد',
            $errors,
        );

        $this->info($summary);

        if (! $dryRun) {
            AuditRecorder::record(
                'work_items_generated',
                null,
                'تولید خودکار موارد کارتابل: ' . $summary,
            );
        }

        if ($errors > 0) {
            $this->warn('Some projects failed; see the log. Exit code 2 (partial).');

            return 2;
        }

        return self::SUCCESS;
    }

    /**
     * The ordinary case: make sure the obligation the schedule implies today exists.
     *
     * @return array{created:int, skipped:int, note:string}
     */
    private function generateCurrent(Project $project, SeoWorkItemGenerator $generator, bool $dryRun): array
    {
        if ($dryRun) {
            $preview = $this->preview($project);

            return [
                'created' => $preview,
                'skipped' => 0,
                'note' => $preview > 0 ? 'اجرای آزمایشی' : 'برنامه‌ای تعریف نشده',
            ];
        }

        $result = $generator->generateForProject($project);

        return [
            'created' => $result['created'],
            'skipped' => $result['skipped'],
            'note' => $result['created'] > 0 ? 'ایجاد شد' : 'بدون تغییر',
        ];
    }

    /**
     * After an outage: create every period from the schedule's start to today.
     *
     * The oldest boundary is the project's own start_date when it has one, or
     * BACKFILL_LIMIT_MONTHS before today when it does not. Beyond that, the
     * backlog is more likely to be a data-entry error than real unbilled work,
     * and fabricating years of obligations would bury the real ones.
     *
     * @return array{created:int, skipped:int, note:string}
     */
    private function backfillProject(Project $project, SeoWorkItemGenerator $generator, bool $dryRun): array
    {
        $detail = $project->seoDetails;

        if ($detail === null) {
            return ['created' => 0, 'skipped' => 0, 'note' => 'جزئیات سئو ندارد'];
        }

        $created = 0;
        $skipped = 0;

        foreach (['invoice' => $detail->invoice_due_date, 'report' => $detail->report_due_date] as $kind => $date) {
            if ($date === null) {
                continue;
            }

            $periods = $this->periodsBetween($project, $date);

            foreach ($periods as $due) {
                $jPeriod = \App\Support\JalaliDate::fromCarbon($due)->formatAscii();

                $exists = WorkItem::query()
                    ->where('project_id', $project->id)
                    ->where('kind', $kind)
                    ->where('period', $jPeriod)
                    ->exists();

                if ($exists) {
                    $skipped++;
                    continue;
                }

                if ($dryRun) {
                    $created++;
                    continue;
                }

                try {
                    WorkItem::create([
                        'project_id' => $project->id,
                        'kind' => $kind,
                        'due_date' => $due->toDateString(),
                        'period' => $jPeriod,
                        'state' => 'pending',
                        'recurrence' => $detail->recurrence,
                        'reminder_offset_days' => (int) ($detail->reminder_offset_days ?? 2),
                    ]);
                    $created++;
                } catch (\Illuminate\Database\QueryException $e) {
                    if (! str_contains($e->getMessage(), 'UNIQUE')) {
                        throw $e;
                    }
                    $skipped++;
                }
            }
        }

        return [
            'created' => $created,
            'skipped' => $skipped,
            'note' => $dryRun ? 'اجرای آزمایشی (بازپُرشدن)' : 'بازپُرشدن',
        ];
    }

    /**
     * Every due date from the project's start (or the limit) up to today.
     *
     * Stepping is done by ReminderSchedule::nextOccurrence so a month-end date is
     * clamped the same way here as it is everywhere else — 1405/06/31 recurring
     * monthly lands on 1405/07/30, not 1405/08/01.
     *
     * @return list<\Carbon\CarbonImmutable>
     */
    private function periodsBetween(Project $project, string $firstDue): array
    {
        $today = \Carbon\CarbonImmutable::now()->startOfDay();
        $due = \Carbon\CarbonImmutable::parse($firstDue)->startOfDay();

        $floor = $project->start_date !== null
            ? \Carbon\CarbonImmutable::parse((string) $project->start_date)->startOfDay()
            : $today->subMonths(self::BACKFILL_LIMIT_MONTHS);

        $recurrence = $project->seoDetails?->recurrence;

        if ($recurrence === null) {
            // No recurrence: a single obligation, and only if it is already due.
            return $due->lessThanOrEqualTo($today) ? [$due] : [];
        }

        $schedule = new \App\Services\Reminders\ReminderSchedule;
        $periods = [];
        $cursor = $due;
        $guard = 0;

        while ($cursor->lessThanOrEqualTo($today) && $guard++ < 400) {
            if ($cursor->greaterThanOrEqualTo($floor)) {
                $periods[] = $cursor;
            }

            $cursor = $schedule->nextOccurrence($cursor, $recurrence);
        }

        return $periods;
    }

    /** How many obligations the schedule would create right now, without writing. */
    private function preview(Project $project): int
    {
        $detail = $project->seoDetails;

        if ($detail === null) {
            return 0;
        }

        $n = 0;

        foreach (['invoice' => $detail->invoice_due_date, 'report' => $detail->report_due_date] as $kind => $date) {
            if ($date === null) {
                continue;
            }

            $due = \Carbon\CarbonImmutable::parse($date)->startOfDay();
            $period = \App\Support\JalaliDate::fromCarbon($due)->formatAscii();

            $exists = WorkItem::query()
                ->where('project_id', $project->id)
                ->where('kind', $kind)
                ->where('period', $period)
                ->exists();

            if (! $exists) {
                $n++;
            }
        }

        return $n;
    }
}
