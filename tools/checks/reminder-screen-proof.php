<?php

/**
 * reminder-screen-proof.php — the before/after transcript the owner asked for.
 *
 * Produces, in one run, the exact output that answers «ثابت کن یادآوری‌های مربوط به
 * پروژه حذف‌شده دیگر در داشبورد نمایش داده نمی‌شوند»:
 *
 *   BEFORE delete  → the panel is in the HTML and names the obligation
 *   AFTER  delete  → the panel is gone and the name is gone
 *
 * It prints the rendered excerpt rather than only a PASS line, because a summary of
 * the evidence is not the evidence. Everything below uses the CONTROLLER'S OWN query
 * — `active()`, `reachedFireDate()`, `whereHas('workItem.project')` in that order —
 * so the transcript describes what the dashboard actually does, not what a
 * reimplementation of it would do.
 *
 * A MISTAKE THIS FILE RECORDS
 * ---------------------------
 * The first version rendered with `whereHas('workItem.project')` alone and showed a
 * `superseded` reminder, which made it look like the panel leaks closed rows. It did
 * not: `->active()` excludes them, and leaving it out was my error. A proof that
 * reimplements the query is a proof of the reimplementation.
 *
 *   node docs/tools/php-cli.mjs tools/checks/reminder-screen-proof.php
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

if (! DB::getSchemaBuilder()->hasTable('work_item_reminders')) {
    echo "FAIL  run this against a migrated database\n";
    exit(1);
}

$tag = substr((string) uniqid(), -5);

$user = User::create([
    'name' => 'مدیر اثبات',
    'username' => 'proof-' . $tag,
    'email' => 'proof-' . $tag . '@example.test',
    'password' => bcrypt('not-a-real-secret'),
]);

Auth::login($user);
view()->share('errors', new Illuminate\Support\ViewErrorBag());

$customer = Customer::create([
    'type' => 'legal',
    'company_name' => 'شرکت اثبات ' . $tag,
    'mobile' => '0210' . random_int(1000000, 9999999),
    'status' => 'active',
]);

$project = Project::create([
    'customer_id' => $customer->id,
    'type' => 'seo',
    'title' => 'پروژهٔ اثبات ' . $tag,
    'amount' => 0,
    'status' => 'active',
]);

$item = WorkItem::create([
    'project_id' => $project->id,
    'kind' => 'invoice',
    'due_date' => '2027-11-20',
    'period' => '1405-6',
    'state' => 'pending',
]);

$service = new ReminderService(new ReminderSchedule([2]));
$service->ensureFor($item, CarbonImmutable::parse('2027-11-01')->startOfDay());

/* the cron run on the fire date — without this the reminder is still pending */
$activated = $service->activateDue(CarbonImmutable::parse('2027-11-18'));

$label = $item->fresh()->title;

/**
 * The controller's query, copied from DashboardController::index() with today fixed
 * so the transcript is reproducible. Any drift between this and the controller is a
 * defect in this file, not a hidden one in the application.
 */
$panelQuery = fn () => WorkItemReminder::query()
    ->active()
    ->reachedFireDate(CarbonImmutable::parse('2027-11-30')->startOfDay())
    ->whereHas('workItem', fn ($q) => $q->whereHas('project'))
    ->with(['workItem.project.customer'])
    ->orderBy('fire_date')
    ->limit(20)
    ->get();

$render = function ($reminders): string {
    return view('dashboard', [
        'counts' => array_fill_keys(
            ['customers', 'active_contracts', 'expiring_contracts', 'active_projects', 'overdue_tasks'],
            null,
        ),
        'buckets' => [
            'overdue' => collect(),
            'today' => collect(),
            'reminder' => collect(),
            'scheduled' => collect(),
        ],
        'activeReminders' => $reminders,
        'reminderCounts' => ['active' => $reminders->count(), 'overdue' => 0],
        'openNotes' => collect(),
        'doneThisMonth' => 0,
        'expiring' => collect(),
        'warningDays' => 7,
        'todayJalali' => '۱۴۰۵/۰۹/۰۹',
        'greeting' => 'سلام',
    ])->render();
};

echo "═══ BEFORE the project is deleted ═══\n";
echo 'reminder state after the cron run : ' . WorkItemReminder::query()->where('work_item_id', $item->id)->value('state') . "\n";
echo 'rows the dashboard query returns  : ' . $panelQuery()->count() . "\n";
echo 'activateDue() promoted            : ' . $activated . "\n";

$beforeHtml = $render($panelQuery());

preg_match('~<ul class="v-list">(.*?)</ul>~su', $beforeHtml, $m);

echo 'panel in the HTML                 : ' . (str_contains($beforeHtml, 'یادآوری‌های فعال') ? 'YES' : 'NO') . "\n";
echo 'the obligation is named           : ' . (str_contains($beforeHtml, e($label)) ? 'YES' : 'NO') . "\n";
echo 'rendered row                      : ' . trim(preg_replace('/\s+/u', ' ', strip_tags($m[1] ?? ''))) . "\n";
echo 'label the panel must contain      : ' . $label . "\n";

echo "\n═══ DELETING THE PROJECT ═══\n";

$project->delete();

echo 'reminder rows for that item       : ' . WorkItemReminder::query()->where('work_item_id', $item->id)->count() . "\n";
echo 'work item still exists            : ' . (WorkItem::query()->where('id', $item->id)->exists() ? 'YES' : 'NO') . "\n";
echo 'rows the dashboard query returns  : ' . $panelQuery()->count() . "\n";

$afterHtml = $render($panelQuery());

echo "\n═══ AFTER the project is deleted ═══\n";
echo 'panel in the HTML                 : ' . (str_contains($afterHtml, 'یادآوری‌های فعال') ? 'YES' : 'NO') . "\n";
echo 'the obligation is named           : ' . (str_contains($afterHtml, e($label)) ? 'YES' : 'NO') . "\n";

$ok = ! str_contains($afterHtml, 'یادآوری‌های فعال')
    && ! str_contains($afterHtml, e($label))
    && WorkItemReminder::query()->where('work_item_id', $item->id)->count() === 0;

echo "\nVIRA_PROBE_SUMMARY " . ($ok ? '1/1' : '0/1') . "\n";
echo $ok
    ? "The reminder is gone from the table AND from the page.\n"
    : "FAILED — a deleted project's reminder is still visible.\n";

exit($ok ? 0 : 1);
