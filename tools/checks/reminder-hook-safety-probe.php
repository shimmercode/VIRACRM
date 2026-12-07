<?php

/**
 * Reminder hook safety — bulk paths, imports, rollbacks and cascades.
 *
 * WHY THIS PROBE EXISTS
 * --------------------
 * CR-05-25 was fixed by putting the reminder sync on `WorkItem::saved()`. That hook
 * runs on every save, and the previous report never asked the question that matters
 * for a model-level hook: what else saves a WorkItem, and what happens when it does?
 *
 * Four paths are dangerous and none was examined:
 *
 *   1. BULK   `WorkItem::query()->update([...])` — an Eloquent mass update does NOT
 *             fire model events. If a bulk date change is used anywhere, the reminder
 *             would silently keep the old date.
 *   2. IMPORT a loop of creates (a seeder, an importer) fires `saved` once per row.
 *             Correct, but it must not produce duplicate reminders or N audit rows
 *             for one obligation.
 *   3. ROLLBACK  a transaction that rolls back must leave no reminder and no audit
 *             row behind. An audit entry for something that never happened is a lie
 *             in the audit trail.
 *   4. DELETE  deleting a project cascades to work items and their reminders. The
 *             cascade must not throw, and must not leave orphans.
 *
 * Each is driven here against a real migrated database.
 */

require '/home/user/VIRACRM/vendor/autoload.php';

$app = require '/home/user/VIRACRM/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemReminder;
use App\Services\Reminders\ReminderService;
use App\Services\Reminders\ReminderSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

$pass = 0;
$fail = 0;

function chk(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $name . "\n";
    if ($detail !== '') {
        echo "      {$detail}\n";
    }
}

/* ── fixtures ────────────────────────────────────────────────────────────── */

$user = User::query()->first() ?? User::create([
    'name' => 'hook-probe', 'username' => 'hook-' . uniqid(),
    'email' => 'hook-' . uniqid() . '@example.test', 'password' => bcrypt('x'),
]);

$customer = Customer::create(['type' => 'legal', 'status' => 'active']);

$mkProject = fn (string $title) => Project::create([
    'customer_id' => $customer->getKey(),
    'title' => $title,
    'status' => 'active',
    'type' => 'seo',
]);

$service = app(ReminderService::class);

/* ── 1. BULK UPDATE does not fire the hook ──────────────────────────────── */

$p1 = $mkProject('bulk-project');
$item1 = WorkItem::create([
    'project_id' => $p1->getKey(), 'kind' => 'invoice',
    'due_date' => '2031-01-15', 'period' => '2031-01', 'state' => 'pending',
    'reminder_offset_days' => WorkItem::REMINDER_DAYS,
]);

$before = WorkItemReminder::query()->forWorkItem((int) $item1->getKey())->first();

// A mass update: no model events, by Eloquent's design.
WorkItem::query()->whereKey($item1->getKey())->update(['due_date' => '2031-02-20']);

$after = WorkItemReminder::query()->forWorkItem((int) $item1->getKey())->first();

chk(
    'a bulk update does NOT update the reminder (documented gap)',
    $after !== null && $after->due_date->toDateString() === $before->due_date->toDateString(),
    'fire_date still ' . ($after?->fire_date?->toDateString() ?? 'null')
    . ' while the work item is now 2031-02-20 — the hook cannot see a mass update'
);

/*
 * The gap is real, so it needs a repair path rather than a comment. The sweep is
 * that path: ensureFor() reconciles a reminder against its current due date.
 */
$service->ensureFor($item1->fresh());
$repaired = WorkItemReminder::query()->forWorkItem((int) $item1->getKey())->openState()->first();

chk(
    'the sweep repairs what the bulk update left behind',
    $repaired !== null && $repaired->due_date->toDateString() === '2031-02-20',
    'open reminder now points at the current date after one sweep'
);

/* ── 2. an import loop creates one reminder per row, not N ──────────────── */

$p2 = $mkProject('import-project');

$ids = [];
for ($m = 1; $m <= 5; $m++) {
    $item = WorkItem::create([
        'project_id' => $p2->getKey(), 'kind' => 'report',
        'due_date' => sprintf('2031-%02d-10', $m), 'period' => sprintf('2031-%02d', $m),
        'state' => 'pending', 'reminder_offset_days' => WorkItem::REMINDER_DAYS,
    ]);
    $ids[] = $item->getKey();
}

$total = WorkItemReminder::query()->whereIn('work_item_id', $ids)->count();
$distinct = WorkItemReminder::query()->whereIn('work_item_id', $ids)
    ->distinct()->count('work_item_id');

chk(
    'an import loop of 5 obligations yields exactly 5 reminders',
    $total === 5 && $distinct === 5,
    "rows={$total} distinct_items={$distinct}"
);

// Re-saving every row (a second import pass) must add nothing.
foreach (WorkItem::query()->whereIn('id', $ids)->get() as $it) {
    $it->touch();
    $service->ensureFor($it);
}

$afterSecondPass = WorkItemReminder::query()->whereIn('work_item_id', $ids)->count();

chk(
    'a second import pass over the same rows adds no reminders',
    $afterSecondPass === 5,
    "rows after second pass={$afterSecondPass}"
);

/* ── 3. a rolled-back transaction leaves nothing behind ─────────────────── */

$p3 = $mkProject('rollback-project');

$auditBefore = AuditLog::query()->count();
$remBefore = WorkItemReminder::query()->count();

$rolledBack = false;
try {
    DB::beginTransaction();

    $ghost = WorkItem::create([
        'project_id' => $p3->getKey(), 'kind' => 'invoice',
        'due_date' => '2031-03-15', 'period' => '2031-03', 'state' => 'pending',
        'reminder_offset_days' => WorkItem::REMINDER_DAYS,
    ]);

    DB::rollBack();
    $rolledBack = true;
} catch (Throwable $e) {
    DB::rollBack();
    echo "      rollback path threw: " . $e->getMessage() . "\n";
}

$auditAfter = AuditLog::query()->count();
$remAfter = WorkItemReminder::query()->count();

chk(
    'a rolled-back create leaves no reminder',
    $rolledBack && $remAfter === $remBefore,
    "reminders before={$remBefore} after={$remAfter}"
);

chk(
    'a rolled-back create leaves no audit row',
    $auditAfter === $auditBefore,
    "audit before={$auditBefore} after={$auditAfter}"
);

/* ── 4. deleting a project cascades without error and leaves no orphan ──── */

$p4 = $mkProject('delete-project');
$item4 = WorkItem::create([
    'project_id' => $p4->getKey(), 'kind' => 'invoice',
    'due_date' => '2031-04-15', 'period' => '2031-04', 'state' => 'pending',
    'reminder_offset_days' => WorkItem::REMINDER_DAYS,
]);

$invoiceNumber = 'INV-DELETE-' . substr((string) uniqid(), -6);
$item4->forceFill(['invoice_number' => $invoiceNumber, 'invoice_amount' => 7_500_000])->save();

$hadReminder = WorkItemReminder::query()->forWorkItem((int) $item4->getKey())->exists();

$deleted = false;
try {
    $p4->delete();
    $deleted = true;
} catch (Throwable $e) {
    echo "      delete threw: " . get_class($e) . ': ' . substr($e->getMessage(), 0, 80) . "\n";
}

chk(
    'deleting a project does not throw',
    $deleted,
    $deleted ? 'cascade completed' : 'DELETE FAILED — the hook or the FK is blocking it'
);

/*
 * Project uses SoftDeletes, so the project ROW survives and the database cascade
 * never fires. Before this probe existed, the work item and its reminder both
 * stayed live — the reminder appeared in the dashboard with a link to a trashed
 * project that 404s. Project::deleting() now soft-deletes the items and closes
 * their reminders as CANCELLED.
 */
$orphanReminders = WorkItemReminder::query()->forWorkItem((int) $item4->getKey())
    ->whereIn('state', [WorkItemReminder::PENDING, WorkItemReminder::ACTIVE])
    ->count();

chk(
    'deleting a project closes the reminder instead of orphaning it',
    $hadReminder && $orphanReminders === 0,
    'open reminders after project delete=' . $orphanReminders
    . ($hadReminder ? ' (there was one before)' : ' (MISSING: no reminder was ever created)')
);

/*
 * The reminder does NOT survive — and that is correct.
 *
 * I asserted the opposite first, on the reasoning that an audit trail should keep
 * everything. The database disagrees for a good reason: `work_item_reminders` has
 * ON DELETE CASCADE on `work_item_id`, so when the work item is removed the
 * reminder goes with it. A reminder with no work item is a row that cannot be
 * acted on, cannot be opened and cannot be explained to a manager.
 *
 * What must survive is the FACT that an invoice existed, and that is written to
 * `audit_logs` before the row is deleted. So the assertion that matters is not
 * "the reminder is still here" but "the invoice is still traceable".
 */
chk(
    'the reminder is removed with its work item (FK cascade)',
    WorkItemReminder::query()->forWorkItem((int) $item4->getKey())->count() === 0,
    'no reminder can outlive the obligation it refers to'
);

chk(
    'the deleted invoice is still traceable in the audit trail',
    $invoiceNumber !== null && AuditLog::query()
        ->where('event', 'deleted')
        ->get()
        ->contains(fn (AuditLog $l) => str_contains((string) $l->description, (string) $invoiceNumber)),
    'invoice ' . ($invoiceNumber ?? '(none)') . ' appears in an audit description after the delete'
);

/*
 * WorkItem has no SoftDeletes, so the row is GONE rather than trashed. Asserting
 * `withTrashed()` here crashed the WASM runtime with no PHP message at all — the
 * method does not exist on a non-soft-deleting model, and the failure surfaced as a
 * bare `RuntimeError: unreachable` three layers down. Worth recording: a PHP-wasm
 * crash is not always a PHP error, and "no output" can mean "a method that is not
 * there".
 */
chk(
    'the work item row is removed with its project',
    WorkItem::query()->find($item4->getKey()) === null,
    'row gone (hard delete; the invoice identity was written to the audit first)'
);

/* ── 5. touching an unrelated column does not rewrite the reminder ──────── */

$p5 = $mkProject('touch-project');
$item5 = WorkItem::create([
    'project_id' => $p5->getKey(), 'kind' => 'invoice',
    'due_date' => '2031-05-15', 'period' => '2031-05', 'state' => 'pending',
    'reminder_offset_days' => WorkItem::REMINDER_DAYS,
]);

$r5 = WorkItemReminder::query()->forWorkItem((int) $item5->getKey())->first();
$updatedBefore = $r5->updated_at;

$item5->completion_notes = 'یادداشت بی‌ربط';
$item5->save();

$r5after = WorkItemReminder::query()->forWorkItem((int) $item5->getKey())->first();

chk(
    'editing an unrelated field does not rewrite the reminder',
    $r5after->id === $r5->id && $r5after->updated_at == $updatedBefore,
    'same row, same updated_at'
);

/* ── 6. running the whole lifecycle ten times is stable ─────────────────── */

$counts = [];
for ($i = 0; $i < 10; $i++) {
    $service->ensureFor($item5->fresh());
    $service->activateDue(CarbonImmutable::parse('2031-05-13'));
    $counts[] = WorkItemReminder::query()->forWorkItem((int) $item5->getKey())->count();
}

chk(
    'ten consecutive sync+activate cycles add nothing after the first',
    count(array_unique($counts)) === 1 && $counts[0] === 1,
    'row counts across 10 cycles: ' . implode(',', array_unique($counts))
);

echo "\nVIRA_PROBE_SUMMARY {$pass}/" . ($pass + $fail) . "\n";
exit($fail === 0 ? 0 : 1);
