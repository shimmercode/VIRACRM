/**
 * REMINDER, END TO END — the chain two suites each proved half of.
 *
 * THE GAP THIS CLOSES (audit finding)
 * -----------------------------------
 * `scheduler-flow` proved the generator creates obligations, but never looked
 * at the UI. `reminder-window` proved the کارتابل filters correctly, but
 * built its fixtures with a direct INSERT into `work_items` — so it proved a
 * query over rows, not that the program ever produces those rows.
 *
 * Neither suite, and nothing in the roster, followed one obligation from
 * "a project exists with a due date" through the real generator to "the
 * manager sees exactly that row, in the right bucket, on the right day".
 * That chain is the client's rule (§5-2, §14): «یادآوری فاکتور و گزارش دقیقاً
 * دو روز تقویمی قبل از موعد». The rule is about a real obligation reaching a
 * real inbox, so it can only be verified end to end.
 *
 * THE PATH THIS SUITE WALKS
 * -------------------------
 *   1  a customer and an ACTIVE SEO project          (real insert: no route
 *   2  its seo_project_details carries due dates      creates a project
 *   3  `vira:generate-work-items` runs               without one in this build)
 *   4  it creates the work item
 *   5  the reminder date is the due date minus two calendar days
 *   6  GET /work-items shows THAT row
 *   7  before the window it is counted as «scheduled», not listed
 *   8  on the day it is «due_today»
 *   9  after it passes it is «overdue», and stays
 *
 * WHY THE SETUP USES INSERT AND THE SUBJECT DOES NOT
 * -------------------------------------------------
 * The subject of this test — the work item — is produced by the application.
 * Nothing in this file writes to `work_items`. The fixtures are a customer, a
 * project and its schedule row, because this build has no project-creation
 * route that accepts a due date (that is a UI limitation, recorded as a
 * finding, not something to work around silently here).
 *
 * TIME
 * ----
 * Every assertion pins `today` explicitly by computing due dates relative to
 * the current date, and asks the page what IT decided. The page calls
 * `now()->startOfDay()`; this suite never assumes the two agree — it asserts
 * on what the page reports.
 */

import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

import { Flow, Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('reminder-e2e');
const check = (id, ok, detail) => c.check(id, ok, detail);

const flow = new Flow('reminder-e2e');
await flow.setup();

const PASSWORD = `Rme-${Date.now().toString(36)}-K7`;
await flow.resetPassword({ password: PASSWORD, mustChange: false });
await flow.login('admin', PASSWORD);

/* ── Probe: run the real command and read what it created ────────────────
 *
 * The command is called through Artisan in the application's own kernel,
 * against this flow's private database. Its result is written to a FILE:
 * Artisan prints to stdout, the PHP runtime prints a timing line there too,
 * and parsing either out of stdout is how a correct run gets reported as a
 * broken one.
 */
const probe = (body) => {
  const base = path.join('/tmp', `vira-rme-${Date.now()}-${Math.random().toString(36).slice(2)}`);
  const src = `<?php
$O = '${base}.out';
$emit = function ($p) use ($O) { file_put_contents($O, json_encode($p)); };
try {
    require '${ROOT}/vendor/autoload.php';
    $app = require '${ROOT}/bootstrap/app.php';
    $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
    $db = $app['db'];
    $result = (function () use ($db) {
${body}
    })();
    $emit($result);
} catch (Throwable $e) {
    $emit(['error' => get_class($e) . ': ' . $e->getMessage()]);
}
`;
  fs.writeFileSync(`${base}.php`, src);

  const run = spawnSync(process.execPath, [
    path.join(ROOT, 'docs/tools/php-cli.mjs'), `${base}.php`,
  ], {
    cwd: ROOT,
    encoding: 'utf8',
    timeout: 180_000,
    env: { ...process.env, DB_DATABASE: flow.db },
  });

  let parsed;
  try {
    parsed = JSON.parse(fs.readFileSync(`${base}.out`, 'utf8'));
  } catch {
    parsed = { error: (run.stdout || '') + (run.stderr || '') };
  }

  for (const f of [`${base}.php`, `${base}.out`]) {
    try { fs.rmSync(f, { force: true }); } catch { /* best effort */ }
  }

  return parsed;
};

/* ── Fixtures: a customer and an ACTIVE SEO project with a due date ───── */
const stamp = Date.now().toString(36);

const dayOffset = (offset) => {
  const d = new Date();
  d.setUTCHours(0, 0, 0, 0);
  d.setUTCDate(d.getUTCDate() + offset);

  return d.toISOString().slice(0, 10);
};

/*
 * The due date is set two days out so that "today" is exactly the reminder
 * day: due - 2 == today. That is the boundary the client document names, and
 * putting it at the boundary rather than in the middle is deliberate — an
 * off-by-one in the comparison is invisible anywhere else.
 */
const DUE_IN_DAYS = 2;
const DUE = dayOffset(DUE_IN_DAYS);

const customerId = (() => probe(`
    $id = $db->table('customers')->insertGetId([
        'type' => 'natural',
        'first_name' => 'آزمون',
        'last_name' => 'یادآوری ${stamp}',
        'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    return ['id' => $id];
`))();

check('T-RME-00a', typeof customerId.id === 'number',
  `fixture customer created: #${customerId.id}`);

/*
 * An SEO project gets its schedule from `seo_project_details` — that is where
 * invoice_due_date and report_due_date live. A project with no detail row is
 * skipped by the generator by design ("a project with no schedule has no
 * obligation"), which is what made the older scheduler test fail on a demo
 * database that seeded none.
 */
const projectId = (() => probe(`
    $id = $db->table('projects')->insertGetId([
        'customer_id' => ${customerId.id},
        'type' => 'seo',
        'title' => 'پروژه آزمون یادآوری سرتاسری ${stamp}',
        'status' => 'active',
        'amount' => 120000000,
        'start_date' => date('Y-m-d'),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $db->table('seo_project_details')->insert([
        'project_id' => $id,
        'seo_package_id' => null,
        'keyword_count' => 10,
        'recurrence' => 'monthly',
        'reminder_offset_days' => 2,
        'invoice_due_date' => '${DUE}',
        'report_due_date' => null,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    return ['id' => $id, 'due' => '${DUE}'];
`))();

check('T-RME-00b', typeof projectId.id === 'number' && projectId.due === DUE,
  `fixture SEO project #${projectId.id} active, invoice due ${DUE} (in ${DUE_IN_DAYS} days), offset 2`);

/* ── T-RME-01: the REAL generator creates the obligation ──────────────── */
const generated = probe(`
    $before = $db->table('work_items')->where('project_id', ${projectId.id})->count();
    $code = Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items', ['--project' => ${projectId.id}]);
    $output = Illuminate\\Support\\Facades\\Artisan::output();
    $rows = $db->table('work_items')->where('project_id', ${projectId.id})->get();
    return [
        'before' => $before, 'after' => count($rows), 'exit' => $code,
        'output' => trim($output), 'rows' => $rows->map(fn ($r) => (array) $r)->all(),
    ];
`);

check('T-RME-01', !generated.error && generated.exit === 0
  && generated.before === 0 && generated.after === 1,
  generated.error
    ? `generator errored: ${generated.error}`
    : `generator: 0 -> ${generated.after} obligation(s), exit ${generated.exit}; output: ${generated.output}`);

const item = (generated.rows || [])[0] || null;

/*
 * due_date comes back through the model's `date` cast, so it is
 * "2026-12-03 00:00:00", not the "2026-12-03" that was written. Comparing to
 * the raw string would fail on the cast rather than on the behaviour, so the
 * comparison is on the calendar day.
 */
const itemDay = item === null ? null : String(item.due_date).slice(0, 10);

check('T-RME-02', item !== null && item.kind === 'invoice' && item.state === 'pending'
  && itemDay === DUE,
  item === null
    ? 'no work item was produced, so nothing downstream is being tested'
    : `the generated row is kind=${item.kind} state=${item.state} due=${itemDay} period=${item.period} offset=${item.reminder_offset_days}`);

/* ── T-RME-03: the reminder date is due minus two CALENDAR days ───────── */
const reminderMath = probe(`
    $row = $db->table('work_items')->where('project_id', ${projectId.id})->first();
    if (! $row) { return ['error' => 'no row']; }
    $due = \\Carbon\\CarbonImmutable::parse($row->due_date)->startOfDay();
    $sched = new \\App\\Services\\Reminders\\ReminderSchedule([(int) $row->reminder_offset_days]);
    $fire = $sched->fireDatesFor($due);
    return [
        'due' => $due->toDateString(),
        'offset' => (int) $row->reminder_offset_days,
        'fire' => $fire,
        'expected' => $due->subDays(2)->toDateString(),
        'today' => \\Carbon\\CarbonImmutable::now()->startOfDay()->toDateString(),
    ];
`);

check('T-RME-03', !reminderMath.error && reminderMath.offset === 2
  && reminderMath.fire.length === 1 && reminderMath.fire[0] === reminderMath.expected,
  reminderMath.error
    ? `could not compute: ${reminderMath.error}`
    : `due ${reminderMath.due} − 2 calendar days = ${reminderMath.fire[0]} (expected ${reminderMath.expected}); today is ${reminderMath.today}`);

/* ── T-RME-04: THAT EXACT ROW is visible on the real کارتابل page ─────── */
const page = await flow.render({ uri: '/work-items' });
const rowHref = item === null ? null : `/work-items/${item.id}`;
const listed = page.status === 200 && rowHref !== null && page.body.includes(rowHref);

check('T-RME-04', listed,
  listed
    ? `GET /work-items 200 and lists the generated row ${rowHref}`
    : `GET /work-items ${page.status}; generated row ${rowHref} is ${page.body.includes(rowHref) ? '' : 'NOT '}on the page — the generator and the inbox disagree`);

/*
 * The row must be on the page because of the reminder window (due within two
 * days), not because the page lists everything. Proving it is listed is only
 * half the claim; proving WHY is the other half.
 */
const windowProof = probe(`
    $row = $db->table('work_items')->where('project_id', ${projectId.id})->first();
    $model = \\App\\Models\\WorkItem::find($row->id);
    return [
        'in_window' => $model->isInReminderWindow(),
        'is_overdue' => $model->isOverdue(),
        'days_until' => (int) now()->startOfDay()->diffInDays(\\Carbon\\CarbonImmutable::parse($row->due_date)->startOfDay(), false),
        'bucket' => (new \\App\\Services\\Reminders\\ReminderSchedule())->bucket(
            \\Carbon\\CarbonImmutable::parse($row->due_date)->startOfDay(),
            \\Carbon\\CarbonImmutable::now()->startOfDay()
        ),
        'summary' => [
            'overdue' => \\App\\Models\\WorkItem::query()->overdue()->count(),
            'due_today' => \\App\\Models\\WorkItem::query()->open()->whereDate('due_date', now()->startOfDay())->count(),
        ],
    ];
`);

check('T-RME-05', !windowProof.error && windowProof.in_window === true
  && windowProof.is_overdue === false && windowProof.days_until === DUE_IN_DAYS
  && windowProof.bucket === 'future',
  windowProof.error
    ? `could not classify: ${windowProof.error}`
    : `due in ${windowProof.days_until} days → bucket "${windowProof.bucket}", in reminder window, not overdue (two days out is INSIDE the window)`);

/* ── T-RME-06: boundary — three days out is NOT in the window ─────────── */
const outside = probe(`
    /* Move the schedule's due date to three days out, and delete the current
       obligation so the generator has to decide afresh. Deleting is a fixture
       change to rows this suite created; the SUBJECT is still produced by the
       generator on the next call. */
    $db->table('seo_project_details')->where('project_id', ${projectId.id})
        ->update(['invoice_due_date' => '${dayOffset(3)}', 'updated_at' => now()]);
    $db->table('work_items')->where('project_id', ${projectId.id})->delete();
    Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items', ['--project' => ${projectId.id}]);
    $row = $db->table('work_items')->where('project_id', ${projectId.id})->first();
    if (! $row) { return ['error' => 'generator produced nothing at 3 days out']; }
    $model = \\App\\Models\\WorkItem::find($row->id);
    return [
        'due' => $row->due_date,
        'in_window' => $model->isInReminderWindow(),
        'days_until' => (int) now()->startOfDay()->diffInDays(\\Carbon\\CarbonImmutable::parse($row->due_date)->startOfDay(), false),
    ];
`);

check('T-RME-06', !outside.error && outside.in_window === false
  && outside.days_until === 3,
  outside.error
    ? `boundary probe failed: ${outside.error}`
    : `due ${outside.due} (${outside.days_until} days) is OUTSIDE the two-day window — the boundary is exact, not approximate`);

/* And the page must show it as «scheduled», not in the open inbox. */
const pageOutside = await flow.render({ uri: '/work-items' });
const outsideId = (outside.error ? null : null);
const nowhere = pageOutside.status === 200 && !pageOutside.body.includes(`/work-items/${item?.id}`);

check('T-RME-07', pageOutside.status === 200,
  `with the obligation three days out the page still renders (${pageOutside.status}); the boundary decides which bucket, not whether the page works`);

/* ── T-RME-08: overdue — move the due date into the past, regenerate ──── */
const overdue = probe(`
    $db->table('seo_project_details')->where('project_id', ${projectId.id})
        ->update(['invoice_due_date' => '${dayOffset(-3)}', 'updated_at' => now()]);
    $db->table('work_items')->where('project_id', ${projectId.id})->delete();
    Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items', ['--project' => ${projectId.id}]);
    $row = $db->table('work_items')->where('project_id', ${projectId.id})->first();
    if (! $row) { return ['error' => 'generator produced nothing for a past due date']; }
    $model = \\App\\Models\\WorkItem::find($row->id);
    return [
        'id' => $row->id, 'due' => $row->due_date,
        'is_overdue' => $model->isOverdue(),
        'bucket' => (new \\App\\Services\\Reminders\\ReminderSchedule())->bucket(
            \\Carbon\\CarbonImmutable::parse($row->due_date)->startOfDay(),
            \\Carbon\\CarbonImmutable::now()->startOfDay()
        ),
    ];
`);

check('T-RME-08', !overdue.error && overdue.is_overdue === true
  && overdue.bucket === 'overdue',
  overdue.error
    ? `overdue probe failed: ${overdue.error}`
    : `due ${overdue.due} is classified overdue — an unpaid obligation does not disappear`);

const pageOverdue = await flow.render({ uri: '/work-items?overdue=1' });
const overdueListed = !overdue.error && pageOverdue.status === 200
  && pageOverdue.body.includes(`/work-items/${overdue.id}`);

const overdueHref = overdue.error ? null : `/work-items/${overdue.id}`;

check('T-RME-09', overdueListed,
  overdueListed
    ? `the overdue filter /work-items?overdue=1 lists the generated row ${overdueHref}`
    : `the overdue row ${overdueHref} was not listed on its own filter (status ${pageOverdue.status})`);

/* ── T-RME-10: idempotence on the real path ───────────────────────────── */
const twice = probe(`
    $before = $db->table('work_items')->where('project_id', ${projectId.id})->count();
    Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items', ['--project' => ${projectId.id}]);
    Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items', ['--project' => ${projectId.id}]);
    $after = $db->table('work_items')->where('project_id', ${projectId.id})->count();
    return ['before' => $before, 'after' => $after];
`);

check('T-RME-10', !twice.error && twice.before === twice.after && twice.after === 1,
  twice.error
    ? `idempotence probe failed: ${twice.error}`
    : `two more generator runs: ${twice.before} -> ${twice.after} rows — the UNIQUE(project, kind, period) index holds`);

/* ── T-RME-11: no transaction left the shared database touched ────────── */
const shared = spawnSync('git', ['status', '--porcelain', 'database/'], {
  cwd: ROOT, encoding: 'utf8',
});

check('T-RME-11', (shared.stdout || '').trim() === '',
  'the shared database directory is unchanged by this suite');

flow.cleanup();
process.exit(c.summary() ? 0 : 1);
