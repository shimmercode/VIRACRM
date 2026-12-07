<?php

namespace App\Console\Commands;

use App\Models\WorkItem;
use App\Models\WorkItemReminder;
use App\Services\Reminders\ReminderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * CR-05-25 — the sweep that makes reminders exist and become active.
 *
 * TWO JOBS, AND WHY THEY ARE ONE COMMAND
 * --------------------------------------
 *   ensure    every open work item with a due date has a reminder matching that
 *             date. Covers items created before this feature existed, and any row
 *             whose write-time hook failed.
 *   activate  every pending reminder whose fire date has arrived becomes active.
 *
 * They run together because they are the same reconciliation seen from two sides:
 * one fixes the set, the other advances its state. Splitting them would allow a
 * schedule where one runs and the other does not, and the failure mode of that is
 * a reminder that exists and never surfaces.
 *
 * WHY ACTIVATION IS NOT "TODAY == FIRE DATE"
 * ------------------------------------------
 * A pending reminder is activated when its fire date is **on or before** today. If
 * the sweep missed a day — the host was down, the cron entry was added late, the
 * deploy happened at noon — everything that should have activated in the gap
 * activates on the next run. Matching on equality would silently drop those, and a
 * dropped reminder is invisible by definition.
 *
 * This is also what keeps PG-3 (cron) a deployment concern rather than a data one:
 * if the schedule is missing, reminders accumulate as pending and activate in a
 * burst when it starts, instead of being lost.
 *
 * --dry-run EXISTS SO THE OPERATOR CAN SEE THE WORK BEFORE DOING IT
 * -----------------------------------------------------------------
 * A first run on a database with months of history will create a reminder per open
 * obligation. That is correct, and it should not be a surprise.
 */
class SyncReminders extends Command
{
    protected $signature = 'vira:sync-reminders
                            {--dry-run : Report what would change without writing anything}
                            {--date= : Evaluate as if today were this date (Y-m-d), for verification}';

    protected $description = 'Create and activate work-item reminders (CR-05-25)';

    public function handle(ReminderService $service): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $today = $this->option('date') !== null
            ? \Carbon\CarbonImmutable::parse((string) $this->option('date'))->startOfDay()
            : \Carbon\CarbonImmutable::now()->startOfDay();

        /*
         * The lock is not about correctness — every write here is idempotent and the
         * unique index makes duplicates impossible — it is about not doing the same
         * full scan twice when a slow run overlaps the next tick.
         */
        $lock = Cache::lock('vira:sync-reminders', 600);

        if (! $lock->get()) {
            $this->warn('Another sync is already running; nothing done.');

            return self::SUCCESS;
        }

        try {
            $created = 0;
            $changed = 0;

            $items = WorkItem::query()
                ->whereNotNull('due_date')
                ->whereNull('done_at')
                ->where('state', '!=', 'cancelled')
                ->orderBy('id')
                ->cursor();

            foreach ($items as $item) {
                $before = WorkItemReminder::query()->forWorkItem((int) $item->getKey())->count();

                if ($dryRun) {
                    /*
                     * In dry-run the service is not called at all: it writes audit
                     * rows as well as reminders, and a "dry" run that fills the audit
                     * log is not dry. The count is predicted from the schedule
                     * instead.
                     */
                    $open = WorkItemReminder::query()
                        ->forWorkItem((int) $item->getKey())
                        ->openState()
                        ->count();

                    if ($open === 0) {
                        $created++;
                    }

                    continue;
                }

                $service->ensureFor($item, $today);

                $after = WorkItemReminder::query()->forWorkItem((int) $item->getKey())->count();

                if ($after > $before) {
                    $created += $after - $before;
                }
            }

            if (! $dryRun) {
                $changed = $service->activateDue($today);
            }

            $this->info(sprintf(
                '%s reminders created, %d activated%s',
                $dryRun ? sprintf('~%d would be', $created) : (string) $created,
                $changed,
                $dryRun ? ' (dry run — nothing written)' : '',
            ));

            /*
             * Reporting zero is a normal outcome and is stated plainly. A command
             * that prints nothing on success is indistinguishable from one that did
             * not run, which is precisely the ambiguity PG-3 exists to remove.
             */
            if ($created === 0 && $changed === 0 && ! $dryRun) {
                $this->line('Nothing to do: every open obligation already has an up-to-date reminder.');
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Reminder sync failed: ' . $e->getMessage());

            try {
                report($e);
            } catch (Throwable) {
                // Nothing further to do; the command already reported the failure
                // on stderr and returned non-zero so cron/alerting sees it.
            }

            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
