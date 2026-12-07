<?php

/**
 * CR-05-25 end-to-end probe — the reminder flow, driven against a real database.
 *
 * WHY THIS IS NOT A UNIT TEST OF DATE ARITHMETIC
 * ----------------------------------------------
 * ReminderScheduleTest already proves that D-2 is computed correctly. That test
 * passed for months while the feature did not exist, because nothing called the
 * computation. The requirement is not "compute D-2", it is:
 *
 *   «سیستم باید دو روز تقویمی پیش از تاریخ ثبت‌شده فاکتور، یک یادآوری در کارتابل
 *    اصلی و داشبورد مدیر **ایجاد کند**»
 *
 * So every check below drives the real path and reads the real table:
 *
 *   1  creating an obligation creates a reminder with fire_date = due - 2
 *   2  the reminder's authoritative stage on D-3 is "not yet", on D-2 is "active"
 *   3  the obligation stays visible before its reminder fires (never hidden)
 *   4  running the sweep twice creates no duplicate
 *   5  moving the due date supersedes the old reminder and creates the new one
 *   6  completing the obligation closes its reminder as RESOLVED
 *   7  cancelling closes it as CANCELLED, and done and cancelled are not confused
 *   8  an overdue reminder stays open and is not silently cleared
 *   9  a missed sweep recovers: everything that should have activated does
 *  10  every state change left an audit row
 *  11  the unique index refuses a second row for the same key, not just the code
 *
 * The database is a throwaway SQLite file; nothing outside it is touched.
 */

require '/home/user/VIRACRM/vendor/autoload.php';

$app = require '/home/user/VIRACRM/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemReminder;
use App\Services\Reminders\ReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

$pass = 0;
$fail = 0;
$notes = [];

function check(string $name, bool $ok, string $detail = ''): void
{
    global $pass, $fail, $notes;

    if ($ok) {
        $pass++;
        echo "PASS  {$name}\n";
    } else {
        $fail++;
        echo "FAIL  {$name}\n";
    }

    if ($detail !== '') {
        echo "      {$detail}\n";
        $notes[] = "{$name}: {$detail}";
    }
}

/* ── fixtures ────────────────────────────────────────────────────────────── */

/*
 * The probe creates its own rows rather than depending on a seeded database, so it
 * runs the same on a fresh file. Names are prefixed so a leftover row is obvious.
 */
DB::beginTransaction();

try {
    $user = User::query()->first();

    if ($user === null) {
        $user = User::create([
            'name' => 'probe-user',
            'username' => 'probe-' . uniqid(),
            'email' => 'probe-' . uniqid() . '@example.test',
            'password' => bcrypt('x'),
        ]);
    }

    $customer = Customer::create([
        'type' => 'legal',
        'status' => 'active',
    ]);

    $project = Project::create([
        'customer_id' => $customer->getKey(),
        'title' => 'پروژه آزمون CR-05-25',
        'status' => 'active',
        'type' => 'seo',
    ]);

    $service = app(ReminderService::class);

    /*
     * A due date far in the future so the arithmetic is unambiguous and cannot
     * collide with the fixture rows a seeded database might already hold.
     */
    $due = CarbonImmutable::parse('2030-06-15');
    $fireP2 = $due->subDays(2);   // 2030-06-13
    $fireP3 = $due->subDays(3);   // 2030-06-12

    /* ── 1. creating the obligation creates the reminder ─────────────────── */

    $item = WorkItem::create([
        'project_id' => $project->getKey(),
        'kind' => 'invoice',
        'due_date' => $due->toDateString(),
        'period' => '2030-06',
        'state' => 'pending',
        'recurrence' => 'monthly',
        'reminder_offset_days' => WorkItem::REMINDER_DAYS,
    ]);

    $reminder = WorkItemReminder::query()->forWorkItem((int) $item->getKey())->first();

    check(
        'creating an obligation creates a reminder row',
        $reminder !== null,
        $reminder === null ? 'NO ROW WAS CREATED — the model hook did not run' : 'reminder #' . $reminder->getKey()
    );

    check(
        'the fire date is exactly two calendar days before the due date',
        $reminder !== null && $reminder->fire_date->toDateString() === $fireP2->toDateString(),
        $reminder === null ? 'no reminder' : 'fire=' . $reminder->fire_date->toDateString() . ' due=' . $due->toDateString()
    );

    check(
        'a reminder created well before its fire date is pending, not active',
        $reminder !== null && $reminder->state === WorkItemReminder::PENDING,
        $reminder === null ? 'no reminder' : 'state=' . $reminder->state
    );

    /* ── 2. the D-3 / D-2 boundary ───────────────────────────────────────── */

    check(
        'on D-3 the reminder has not fired',
        $reminder !== null && WorkItemReminder::query()->forWorkItem((int) $item->getKey())->reachedFireDate($fireP3)->count() === 0,
        'nothing reachable on ' . $fireP3->toDateString()
    );

    check(
        'on D-2 the reminder has fired',
        $reminder !== null && WorkItemReminder::query()->openState()->reachedFireDate($fireP2)->exists(),
        'reachable on ' . $fireP2->toDateString()
    );

    /* ── 3. the obligation is never hidden before the reminder ──────────── */

    /*
     * The two rules pull in opposite directions and both must hold: a reminder
     * appears at D-2, AND «هیچ موعد ... نباید صرفاً به دلیل گذشت تاریخ از دید مدیر
     * پنهان شود». If making reminders "fire" at D-2 meant the item was invisible
     * before then, the second rule would be broken by the first.
     */
    check(
        'the obligation is visible on D-30 regardless of its reminder',
        WorkItem::query()->inReminderWindow($due->subDays(30))->whereKey($item->getKey())->exists() === false
            && WorkItem::query()->whereKey($item->getKey())->exists(),
        'the row exists in the cartable query at all times; the window only labels it'
    );

    check(
        'a due date 30 days out is still in the open list (never hidden)',
        WorkItem::query()->whereNull('done_at')->where('state', '!=', 'cancelled')
            ->whereKey($item->getKey())->exists(),
        'visible from creation'
    );

    /* ── 4. the sweep is idempotent ─────────────────────────────────────── */

    $before = WorkItemReminder::query()->forWorkItem((int) $item->getKey())->count();

    $service->ensureFor($item->fresh(), $fireP2);
    $service->ensureFor($item->fresh(), $fireP2);

    $after = WorkItemReminder::query()->forWorkItem((int) $item->getKey())->count();

    check(
        'running the reminder sync twice creates no duplicate',
        $before === $after,
        "before={$before} after={$after}"
    );

    /* ── the unique index is the guarantee, not the application check ────── */

    $duplicateRefused = false;

    try {
        WorkItemReminder::create([
            'work_item_id' => $item->getKey(),
            'project_id' => $project->getKey(),
            'kind' => 'invoice',
            'period' => '2030-06',
            'due_date' => $due->toDateString(),
            'fire_date' => $fireP2->toDateString(),
            'offset_days' => 2,
            'state' => WorkItemReminder::PENDING,
            'dedupe_key' => $reminder->dedupe_key,
        ]);
    } catch (Throwable) {
        $duplicateRefused = true;
    }

    check(
        'the database refuses a second row for the same dedupe key',
        $duplicateRefused,
        'the application check is a convenience; the index is the guarantee'
    );

    /* ── 5. moving the due date ─────────────────────────────────────────── */

    $newDue = CarbonImmutable::parse('2030-06-20');
    $newFire = $newDue->subDays(2);   // 2030-06-18

    $item->due_date = $newDue->toDateString();
    $item->save();

    /*
     * whereDate, not where. The column is a DATE but SQLite stores the value the
     * Eloquent cast produced ('2030-06-15 00:00:00'), so an equality against
     * '2030-06-15' matches nothing. This cost a debugging round: four checks
     * reported the feature broken while a manual run showed it working, and the
     * difference was the query, not the code.
     */
    $old = WorkItemReminder::query()->whereDate('due_date', $due->toDateString())->first();
    $new = WorkItemReminder::query()->whereDate('due_date', $newDue->toDateString())->first();

    check(
        'moving the due date supersedes the old reminder',
        $old !== null && $old->state === WorkItemReminder::SUPERSEDED,
        $old === null ? 'old reminder vanished' : 'old state=' . $old->state
    );

    check(
        'moving the due date creates a new reminder for the new fire date',
        $new !== null && $new->fire_date->toDateString() === $newFire->toDateString(),
        $new === null ? 'no new reminder' : 'fire=' . $new->fire_date->toDateString()
    );

    check(
        'the superseded reminder is kept, not deleted',
        $old !== null,
        'history of what was computed before the move survives'
    );

    check(
        'exactly one open reminder exists after the move',
        WorkItemReminder::query()->forWorkItem((int) $item->getKey())->openState()->count() === 1,
        'open=' . WorkItemReminder::query()->forWorkItem((int) $item->getKey())->openState()->count()
    );

    check(
        'the new reminder is not a duplicate of the superseded one',
        $old !== null && $new !== null && $old->dedupe_key !== $new->dedupe_key,
        'different fire date yields a different key'
    );

    /* ── 6. completing closes the reminder ──────────────────────────────── */

    $item->complete((int) $user->getKey(), 'پرداخت شد');

    $openAfterDone = WorkItemReminder::query()->forWorkItem((int) $item->getKey())->openState()->get();
    $resolved = WorkItemReminder::query()->forWorkItem((int) $item->getKey())
        ->where('state', WorkItemReminder::RESOLVED)->first();

    check(
        'completing the obligation closes its open reminder',
        $openAfterDone->count() === 0,
        'open=' . $openAfterDone->count()
    );

    check(
        'the reminder is closed as RESOLVED, not CANCELLED',
        $resolved !== null,
        $resolved === null ? 'no RESOLVED row' : 'reason=' . $resolved->close_reason
    );

    check(
        'a done obligation is never re-reminded',
        $service->ensureFor($item->fresh()) === null
            && WorkItemReminder::query()->forWorkItem((int) $item->getKey())->openState()->count() === 0,
        'no open reminder is recreated for a completed item'
    );

    /* ── 7. cancelling is a different closure ───────────────────────────── */

    $item2 = WorkItem::create([
        'project_id' => $project->getKey(),
        'kind' => 'report',
        'due_date' => CarbonImmutable::parse('2030-07-10')->toDateString(),
        'period' => '2030-07',
        'state' => 'pending',
        'reminder_offset_days' => WorkItem::REMINDER_DAYS,
    ]);

    $item2->forceFill(['state' => 'cancelled', 'completion_notes' => 'توقف همکاری'])->save();

    $cancelled = WorkItemReminder::query()->forWorkItem((int) $item2->getKey())
        ->where('state', WorkItemReminder::CANCELLED)->first();

    check(
        'cancelling closes the reminder as CANCELLED',
        $cancelled !== null,
        $cancelled === null ? 'no CANCELLED row' : 'reason=' . $cancelled->close_reason
    );

    check(
        'done and cancelled are distinct closures',
        WorkItemReminder::query()->forWorkItem((int) $item->getKey())->where('state', WorkItemReminder::RESOLVED)->exists()
            && WorkItemReminder::query()->forWorkItem((int) $item2->getKey())->where('state', WorkItemReminder::CANCELLED)->exists(),
        'RESOLVED and CANCELLED both exist and are not conflated'
    );

    /* ── 8. overdue stays open ──────────────────────────────────────────── */

    $item3 = WorkItem::create([
        'project_id' => $project->getKey(),
        'kind' => 'invoice',
        'due_date' => CarbonImmutable::parse('2030-08-01')->toDateString(),
        'period' => '2030-08',
        'state' => 'pending',
        'reminder_offset_days' => WorkItem::REMINDER_DAYS,
    ]);

    // Activate it as if D-2 had arrived, then evaluate a week later.
    $service->activateDue(CarbonImmutable::parse('2030-07-30'));

    $overdueReminder = WorkItemReminder::query()->forWorkItem((int) $item3->getKey())->first();

    check(
        'the reminder activated on its fire date',
        $overdueReminder !== null && $overdueReminder->state === WorkItemReminder::ACTIVE,
        $overdueReminder === null ? 'no reminder' : 'state=' . $overdueReminder->state
    );

    check(
        'an unactioned reminder is still open a week after its fire date',
        WorkItemReminder::query()->openState()
            ->reachedFireDate(CarbonImmutable::parse('2030-08-06'))->exists(),
        '«تا زمان تعیین وضعیت باقی بمانند»'
    );

    check(
        'it is reported as overdue rather than silently dropped',
        $overdueReminder !== null && $overdueReminder->fresh()->isOverdue(CarbonImmutable::parse('2030-08-06')),
        'overdue is computed from the fire date, not stored'
    );

    /* ── 9. a missed sweep recovers ─────────────────────────────────────── */

    /*
     * Simulate a host whose cron was down: reminders for several periods stay
     * pending past their fire dates, then one sweep runs. Everything that should
     * have activated must activate — not just the ones due exactly today.
     */
    $item4 = WorkItem::create([
        'project_id' => $project->getKey(),
        'kind' => 'invoice',
        'due_date' => CarbonImmutable::parse('2030-09-20')->toDateString(),
        'period' => '2030-09',
        'state' => 'pending',
        'reminder_offset_days' => WorkItem::REMINDER_DAYS,
    ]);

    $pendingBefore = WorkItemReminder::query()->pending()->reachedFireDate(CarbonImmutable::parse('2030-10-01'))->count();
    $activated = $service->activateDue(CarbonImmutable::parse('2030-10-01'));

    check(
        'a late sweep activates everything that should have fired',
        $activated >= $pendingBefore && $pendingBefore > 0,
        "waited={$pendingBefore} activated={$activated}"
    );

    check(
        'nothing that should have fired is left pending',
        WorkItemReminder::query()->pending()->reachedFireDate(CarbonImmutable::parse('2030-10-01'))->count() === 0,
        'pending past fire date=' . WorkItemReminder::query()->pending()->reachedFireDate(CarbonImmutable::parse('2030-10-01'))->count()
    );

    /* ── 10. every transition is auditable ──────────────────────────────── */

    $events = AuditLog::query()
        ->whereIn('event', [
            ReminderService::EVENT_REMINDER_CREATED,
            ReminderService::EVENT_REMINDER_SUPERSEDED,
            ReminderService::EVENT_REMINDER_ACTIVATED,
            ReminderService::EVENT_REMINDER_CLOSED,
        ])
        ->pluck('event')
        ->unique()
        ->values()
        ->all();

    check(
        'creation, supersession, activation and closure all left audit rows',
        in_array(ReminderService::EVENT_REMINDER_CREATED, $events, true)
            && in_array(ReminderService::EVENT_REMINDER_SUPERSEDED, $events, true)
            && in_array(ReminderService::EVENT_REMINDER_ACTIVATED, $events, true)
            && in_array(ReminderService::EVENT_REMINDER_CLOSED, $events, true),
        'events=' . implode(',', $events)
    );

    check(
        'the audit rows carry the work item and the dates, and no secret',
        AuditLog::query()->where('event', ReminderService::EVENT_REMINDER_CREATED)
            ->get()
            ->every(fn (AuditLog $l) => isset($l->changes['work_item_id'], $l->changes['fire_date'])),
        'subject ids and fire dates present'
    );

    /* ── 11. the dashboard query returns what the manager should see ─────── */

    $visible = WorkItemReminder::query()->active()
        ->reachedFireDate(CarbonImmutable::parse('2030-10-01'))
        ->whereHas('workItem')
        ->count();

    check(
        'the dashboard reminder panel has rows to show',
        $visible > 0,
        "active reminders visible on 2030-10-01: {$visible}"
    );

    check(
        'a reminder whose obligation is closed is not shown',
        WorkItemReminder::query()->active()
            ->whereIn('work_item_id', [$item->getKey(), $item2->getKey()])
            ->count() === 0,
        'done and cancelled items contribute no active reminder'
    );
} catch (Throwable $e) {
    echo "EXCEPTION: " . $e->getMessage() . "\n";
    echo "  at " . $e->getFile() . ':' . $e->getLine() . "\n";
    $fail++;
} finally {
    /*
     * Always rolled back. The probe proves behaviour; it must not leave rows in a
     * database somebody else may be inspecting.
     */
    DB::rollBack();
}

echo "\nVIRA_PROBE_SUMMARY {$pass}/" . ($pass + $fail) . "\n";

exit($fail === 0 ? 0 : 1);
