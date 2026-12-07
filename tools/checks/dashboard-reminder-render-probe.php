<?php

/**
 * dashboard-reminder-render-probe.php — does the reminder actually reach the screen?
 *
 * WHY THIS PROBE EXISTS RATHER THAN AN ASSERTION IN THE SUITE
 * -----------------------------------------------------------
 * The suite has no HTTP harness: `tests/support/DatabaseHarness.php` boots enough of
 * the container to touch models, but there is no `Illuminate\Testing` request layer,
 * so no test in this repository can say "I loaded /dashboard and saw the reminder".
 *
 * That left the requirement in the worst possible state: the service computed the
 * right reminder, the command wrote the right row, the probe asserted the row, and
 * the DASHBOARD — the only place a manager ever looks — rendered nothing, because
 * `dashboard.blade.php` never referenced `$activeReminders`. Every green check was
 * true and the user saw an empty page.
 *
 * So this probe renders the real Blade template with real data and asserts on the
 * HTML. That is not a browser and it is not a full request; it is the view layer,
 * which is the layer where the defect was.
 *
 * A NOTE ON WHAT THIS DOES NOT PROVE
 * ----------------------------------
 * It does not prove the route, the middleware or the session. It proves the view
 * renders the panel and the reminder's title when given the data the controller
 * passes. The controller's own query is asserted in ReminderCycleTest and in
 * reminder-hook-safety-probe.php.
 *
 *   node docs/tools/php-cli.mjs tools/checks/dashboard-reminder-render-probe.php
 */
require __DIR__ . '/../../vendor/autoload.php';

$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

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

function chk(string $label, bool $ok, string $why = ''): void
{
    global $passed, $failed;

    if ($ok) {
        $passed += 1;
        echo "PASS  {$label}\n";
    } else {
        $failed += 1;
        echo "FAIL  {$label}" . ($why !== '' ? " — {$why}" : '') . "\n";
    }
}

/* ── schema ─────────────────────────────────────────────────────────────── */

/*
 * The probe is run against a database file chosen by the caller. It does not
 * migrate: `tests/run.php` owns the schema, and a probe that silently creates its
 * own tables can pass against a schema the application does not ship.
 */
if (! DB::getSchemaBuilder()->hasTable('work_item_reminders')) {
    echo "FAIL  work_item_reminders does not exist in this database — run the probe against a migrated file\n";
    exit(1);
}

$tag = substr((string) uniqid(), -6);

/* ── fixtures: a live reminder due in two days ───────────────────────────── */

$user = User::create([
    'name' => 'مدیر نمایش',
    'username' => 'render-' . $tag,
    'email' => 'render-' . $tag . '@example.test',
    'password' => bcrypt('not-a-real-secret'),
]);

$customer = Customer::create([
    'type' => 'legal',
    'company_name' => 'شرکت نمایش ' . $tag,
    'mobile' => '0216' . random_int(1000000, 9999999),
    'status' => 'active',
]);

$project = Project::create([
    'customer_id' => $customer->id,
    'type' => 'seo',
    'title' => 'پروژهٔ نمایش ' . $tag,
    'amount' => 0,
    'status' => 'active',
]);

$item = WorkItem::create([
    'project_id' => $project->id,
    'kind' => 'invoice',
    'due_date' => '2027-09-01',
    'period' => '1405-9',
    'state' => 'pending',
]);

$service = new ReminderService(new ReminderSchedule([2]));
$service->ensureFor($item, CarbonImmutable::parse('2027-08-01')->startOfDay());

$reminders = WorkItemReminder::query()->where('work_item_id', $item->id)->get();

/*
 * `WorkItem` has no `title` column — it derives one from `kind` and `period` through
 * an accessor. So the string to look for in the HTML is the derived label, and it is
 * computed here by calling the accessor rather than by reimplementing the rule. A
 * hand-written expectation would drift from the accessor and the probe would fail for
 * a reason unrelated to what it is checking.
 */
$title = $item->fresh()->title;

chk(
    'the derived label is not empty',
    is_string($title) && $title !== '',
    'an empty label would make every string assertion below meaningless',
);

chk(
    'a reminder exists for the item before rendering',
    $reminders->count() === 1,
    'got ' . $reminders->count(),
);

/* ── render the real dashboard template ─────────────────────────────────── */

Auth::login($user);

/*
 * `$errors` is normally shared by the session middleware, which a direct `view()`
 * call does not go through. Sharing it here reproduces what the middleware does;
 * without it the layout throws and the probe stops before reaching the panel.
 *
 * This is also the boundary of what this probe can prove: everything the middleware
 * layer contributes is stubbed. The probe's claim is limited to the view.
 */
$errors = new Illuminate\Support\ViewErrorBag();

view()->share('errors', $errors);

/*
 * The controller's data contract, reproduced. Every key here is read from
 * DashboardController::index() — if the view grows a dependency, rendering fails
 * loudly and the probe catches it. That is the point of using the real template
 * instead of a fixture string.
 */
/*
 * `$counts` needs its real keys, all null so the stat cards are skipped. The view
 * reads `$counts['customers']`, `$counts['active_contracts']`, … and an empty array
 * throws `Undefined array key`. Reproducing the controller's shape is the cost of
 * rendering the real template, and it is worth it: this is how the missing panel was
 * found in the first place.
 */
$counts = [
    'customers' => null,
    'active_contracts' => null,
    'expiring_contracts' => null,
    'active_projects' => null,
    'overdue_tasks' => null,
];

/*
 * The four cartable buckets, empty. `$buckets['overdue']`, `['today']`, `['reminder']`
 * and `['scheduled']` are each read directly, so an empty array throws. Empty is also
 * what this probe wants: it is asserting the reminder panel, and a populated cartable
 * would put unrelated rows in the HTML and make a `str_contains` pass for the wrong
 * reason.
 */
$buckets = [
    'overdue' => collect(),
    'today' => collect(),
    'reminder' => collect(),
    'scheduled' => collect(),
];

$html = view('dashboard', [
    'counts' => $counts,
    'buckets' => $buckets,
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

chk(
    'the dashboard renders without throwing',
    is_string($html) && strlen($html) > 500,
    'length ' . strlen($html),
);

chk(
    'the reminder panel is present in the HTML',
    str_contains($html, 'یادآوری‌های فعال'),
    'the title «یادآوری‌های فعال» was not found — the panel is missing again',
);

chk(
    'the reminder names the obligation the manager must act on',
    str_contains($html, $title),
    'the work item title did not reach the page',
);

chk(
    'the panel links to the work item itself',
    str_contains($html, '/work-items/' . $item->id),
    'no link to the obligation, so the reminder is a notice nobody can follow',
);

/* ── the empty case must not render an empty box ────────────────────────── */

$emptyHtml = view('dashboard', [
    'counts' => $counts,
    'buckets' => $buckets,
    'activeReminders' => collect(),
    'reminderCounts' => ['active' => 0, 'overdue' => 0],
    'openNotes' => collect(),
    'doneThisMonth' => 0,
    'expiring' => collect(),
    'warningDays' => 7,
    'todayJalali' => '۱۴۰۵/۰۵/۱۰',
    'greeting' => 'سلام',
])->render();

chk(
    'with no reminders the panel is omitted rather than shown empty',
    ! str_contains($emptyHtml, 'یادآوری‌های فعال'),
    'an empty panel takes space and teaches the reader to ignore the area',
);

/* ── an overdue reminder stays on the page ──────────────────────────────── */

$overdueItem = WorkItem::create([
    'project_id' => $project->id,
    'kind' => 'report',
    // no `title`: derived

    'due_date' => '2027-10-01',
    'period' => '1405-10',
    'state' => 'pending',
]);

$service->ensureFor($overdueItem, CarbonImmutable::parse('2027-09-01')->startOfDay());

$overdueRows = WorkItemReminder::query()->where('work_item_id', $overdueItem->id)->get();

$overdueHtml = view('dashboard', [
    'counts' => $counts,
    'buckets' => $buckets,
    'activeReminders' => $overdueRows,
    'reminderCounts' => ['active' => $overdueRows->count(), 'overdue' => 1],
    'openNotes' => collect(),
    'doneThisMonth' => 0,
    'expiring' => collect(),
    'warningDays' => 7,
    'todayJalali' => '۱۴۰۵/۰۹/۰۱',
    'greeting' => 'سلام',
])->render();

$overdueLabel = $overdueItem->fresh()->title;

chk(
    'an overdue reminder is displayed, not filtered away',
    str_contains($overdueHtml, $overdueLabel),
    '§12: an overdue obligation persists until it is dealt with — label: ' . $overdueLabel,
);

chk(
    'the overdue count is shown beside the panel title',
    str_contains($overdueHtml, 'گذشته از موعد'),
    'the manager should see how many are late without counting the rows',
);

/* ── summary ────────────────────────────────────────────────────────────── */

echo "\nVIRA_PROBE_SUMMARY {$passed}/" . ($passed + $failed) . "\n";
exit($failed === 0 ? 0 : 1);
