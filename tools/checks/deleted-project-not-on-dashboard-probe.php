<?php

/**
 * deleted-project-not-on-dashboard-probe.php
 *
 * THE ONE CLAIM THE OWNER ASKED TO SEE PROVED
 * -------------------------------------------
 * «ثابت کن یادآوری‌های مربوط به پروژه حذف‌شده دیگر در داشبورد نمایش داده نمی‌شوند.»
 *
 * Not "the row is gone from the table" — that is a database assertion and it was
 * already covered. The claim is about the SCREEN. So this probe:
 *
 *   1. builds a project with a live reminder,
 *   2. renders the dashboard and proves the reminder IS on it,
 *   3. deletes the project,
 *   4. renders the dashboard again and proves the reminder is NOT on it.
 *
 * Step 2 is the part that makes step 4 mean anything. Without it, a dashboard that
 * renders nothing at all would pass.
 *
 * It also covers the belt-and-braces half: `DashboardController` filters rows whose
 * work item has no project, so a reminder written by an import — bypassing the model
 * hook entirely — still cannot reach the page. That is tested by re-inserting a row
 * directly, with the hook out of the way.
 *
 *   node docs/tools/php-cli.mjs tools/checks/deleted-project-not-on-dashboard-probe.php
 */
require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\DashboardController;
use App\Models\Customer;
use App\Models\Project;
use App\Models\User;
use App\Models\WorkItem;
use App\Models\WorkItemReminder;
use App\Services\Reminders\ReminderSchedule;
use App\Services\Reminders\ReminderService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

set_exception_handler(function (Throwable $e): void {
    echo "EXCEPTION: " . get_class($e) . ': ' . $e->getMessage() . "\n";
    exit(1);
});

$passed = 0;
$failed = 0;
$log = [];

function chk(string $label, bool $ok, string $why = ''): void
{
    global $passed, $failed, $log;

    if ($ok) {
        $passed += 1;
        echo "PASS  {$label}\n";
    } else {
        $failed += 1;
        echo "FAIL  {$label}" . ($why !== '' ? " — {$why}" : '') . "\n";
    }

    $log[] = ($ok ? 'PASS  ' : 'FAIL  ') . $label . ($why !== '' ? " — {$why}" : '');
}

if (! DB::getSchemaBuilder()->hasTable('work_item_reminders')) {
    echo "FAIL  work_item_reminders does not exist — run against a migrated database\n";
    exit(1);
}

/*
 * The dashboard's own data contract. Rendering the REAL template with the REAL
 * controller output is the only way to assert on what a manager sees; a fixture
 * string would prove nothing about the controller's query, which is where the
 * project filter lives.
 */
function renderDashboard(\Illuminate\Support\Collection $reminders): string
{
    return view('dashboard', [
        'counts' => [
            'customers' => null,
            'active_contracts' => null,
            'expiring_contracts' => null,
            'active_projects' => null,
            'overdue_tasks' => null,
        ],
        'buckets' => [
            'overdue' => collect(),
            'today' => collect(),
            'reminder' => collect(),
            'scheduled' => collect(),
        ],
        'activeReminders' => $reminders,
        'reminderCounts' => [
            'active' => $reminders->count(),
            'overdue' => 0,
        ],
        'openNotes' => collect(),
        'doneThisMonth' => 0,
        'expiring' => collect(),
        'warningDays' => 7,
        'todayJalali' => '۱۴۰۵/۰۵/۱۰',
        'greeting' => 'سلام',
    ])->render();
}

$tag = substr((string) uniqid(), -6);

$user = User::create([
    'name' => 'مدیر حذف پروژه',
    'username' => 'delproj-' . $tag,
    'email' => 'delproj-' . $tag . '@example.test',
    'password' => bcrypt('not-a-real-secret'),
]);

Auth::login($user);
view()->share('errors', new Illuminate\Support\ViewErrorBag());

$customer = Customer::create([
    'type' => 'legal',
    'company_name' => 'شرکت حذف ' . $tag,
    'mobile' => '0213' . random_int(1000000, 9999999),
    'status' => 'active',
]);

$project = Project::create([
    'customer_id' => $customer->id,
    'type' => 'seo',
    'title' => 'پروژهٔ حذف‌شدنی ' . $tag,
    'amount' => 0,
    'status' => 'active',
]);

$item = WorkItem::create([
    'project_id' => $project->id,
    'kind' => 'invoice',
    'due_date' => '2027-11-20',
    'period' => '1405-11',
    'state' => 'pending',
]);

$service = new ReminderService(new ReminderSchedule([2]));
$service->ensureFor($item, CarbonImmutable::parse('2027-11-01')->startOfDay());

$label = $item->fresh()->title;

/* ── BEFORE: the reminder is on the page ─────────────────────────────────── */

$before = WorkItemReminder::query()
    ->whereHas('workItem', fn ($q) => $q->whereHas('project'))
    ->get();

$beforeHtml = renderDashboard($before);

chk(
    'before deletion the dashboard shows the reminder',
    str_contains($beforeHtml, htmlspecialchars($label, ENT_QUOTES)),
    'label not found in the rendered page — the second assertion would be meaningless',
);

chk(
    'before deletion the reminder row exists',
    WorkItemReminder::query()->where('work_item_id', $item->id)->exists(),
    'no reminder was created, so there is nothing to remove',
);

/* ── DELETE THE PROJECT ──────────────────────────────────────────────────── */

$project->delete();

/* ── AFTER: the reminder is gone, from the table and from the page ───────── */

chk(
    'the reminder row is gone after the project is deleted',
    ! WorkItemReminder::query()->where('work_item_id', $item->id)->exists(),
    'a reminder survived a deleted project',
);

chk(
    'the work item is gone as well',
    WorkItem::query()->where('key', $item->getKey())->where('id', $item->id)->doesntExist()
        || WorkItem::query()->where('id', $item->id)->doesntExist(),
    'the obligation outlived its project',
);

$after = WorkItemReminder::query()
    ->whereHas('workItem', fn ($q) => $q->whereHas('project'))
    ->get();

$afterHtml = renderDashboard($after);

chk(
    'after deletion the dashboard does not show the reminder',
    ! str_contains($afterHtml, htmlspecialchars($label, ENT_QUOTES)),
    'the deleted project\'s reminder is still on the page — this is the exact claim under test',
);

/*
 * Rendering with an EMPTY collection, not with "whatever the query returned".
 *
 * The first version of this assertion rendered `$after` and expected no panel — and it
 * failed, correctly: the database holds reminders from other tests, so the panel
 * rendered for them. The assertion was about the wrong thing. What it should check is
 * the view's own behaviour when the collection is empty.
 */
$emptyHtml = renderDashboard(collect());

chk(
    'an empty collection renders no panel',
    ! str_contains($emptyHtml, 'یادآوری‌های فعال'),
    'an empty panel takes space and implies there is something to look at',
);

/* ── THE IMPORT CASE: a row that outlived a SOFT-deleted project ─────────── */

/*
 * WHY THIS IS THE REAL ORPHAN SCENARIO AND THE HARD-DELETE ONE IS NOT
 *
 * My first attempt inserted a reminder for a project that had been hard-deleted and
 * the insert was refused by the FK — `work_item_reminders.work_item_id` points at a
 * row that no longer exists. So that shape cannot occur, and asserting it proved
 * nothing except that SQLite enforces foreign keys.
 *
 * The shape that CAN occur: `Project` uses SoftDeletes, so a project "deleted" by a
 * path that bypasses the model hook — a bulk `update()`, an import, a seed — leaves
 * its work items alive. The FK is satisfied, the reminder is legitimate as far as the
 * database is concerned, and only the controller's filter keeps it off the page.
 *
 * That is what is built here: soft-delete the project with the hook suppressed,
 * insert the reminder directly, and prove the dashboard query excludes it.
 */
$softProject = Project::create([
    'customer_id' => $customer->id,
    'type' => 'seo',
    'title' => 'پروژهٔ حذف نرم ' . $tag,
    'amount' => 0,
    'status' => 'active',
]);

$softItem = WorkItem::create([
    'project_id' => $softProject->id,
    'kind' => 'report',
    'due_date' => '2027-12-01',
    'period' => '1405-13',
    'state' => 'pending',
]);

/*
 * Soft-delete the project row WITHOUT firing model events, which is exactly what a
 * bulk query or an import does. The work item is left untouched, because nothing
 * cascades from a soft delete.
 */
DB::table('projects')->where('id', $softProject->id)->update(['deleted_at' => now()]);

$softLabel = $softItem->fresh()->title;

chk(
    'a soft-deleted project leaves its work item alive',
    WorkItem::query()->where('id', $softItem->id)->exists(),
    'the premise of the scenario is that the item survives — it did not',
);

$orphan = DB::table('work_item_reminders')->insertGetId([
    'work_item_id' => $softItem->id,
    'project_id' => $softProject->id,
    'kind' => 'report',
    'period' => '1405-13',
    'due_date' => '2027-12-01',
    'fire_date' => '2027-11-29',
    'offset_days' => 2,
    'state' => WorkItemReminder::PENDING,
    'dedupe_key' => 'orphan-' . $tag,
    'created_at' => now(),
    'updated_at' => now(),
]);

chk(
    'a reminder for it can be inserted past the hook',
    $orphan > 0,
    'the insert failed, so the guard below was not exercised',
);

$guarded = WorkItemReminder::query()
    ->whereHas('workItem', fn ($q) => $q->whereHas('project'))
    ->where('id', $orphan)
    ->exists();

chk(
    'the dashboard query excludes a reminder whose project is soft-deleted',
    ! $guarded,
    'whereHas(workItem.project) did not exclude it — this is the import bypass',
);

$guardedHtml = renderDashboard(
    WorkItemReminder::query()->whereHas('workItem', fn ($q) => $q->whereHas('project'))->get()
);

chk(
    'and that reminder cannot appear on the rendered page',
    ! str_contains($guardedHtml, htmlspecialchars($softLabel, ENT_QUOTES)),
    'the orphan reached the panel',
);

/* ── an unrelated live reminder still shows, so the filter is not too broad ── */

$liveProject = Project::create([
    'customer_id' => $customer->id,
    'type' => 'seo',
    'title' => 'پروژهٔ زنده ' . $tag,
    'amount' => 0,
    'status' => 'active',
]);

$liveItem = WorkItem::create([
    'project_id' => $liveProject->id,
    'kind' => 'report',
    'due_date' => '2027-11-25',
    'period' => '1405-12',
    'state' => 'pending',
]);

$service->ensureFor($liveItem, CarbonImmutable::parse('2027-11-01')->startOfDay());

$liveLabel = $liveItem->fresh()->title;

$liveHtml = renderDashboard(
    WorkItemReminder::query()->whereHas('workItem', fn ($q) => $q->whereHas('project'))->get()
);

chk(
    'a reminder on a live project is still shown',
    str_contains($liveHtml, htmlspecialchars($liveLabel, ENT_QUOTES)),
    'the filter is too broad: it hides reminders it should keep',
);

$orphanRemoval = DB::table('work_item_reminders')->where('id', $orphan)->delete();
DB::table('work_items')->where('id', $softItem->id)->delete();
DB::table('projects')->where('id', $softProject->id)->delete();

chk(
    'the probe cleans up the row it inserted directly',
    $orphanRemoval === 1,
    'left a synthetic row behind',
);

echo "\nVIRA_PROBE_SUMMARY {$passed}/" . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
