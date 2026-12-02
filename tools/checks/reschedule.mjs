/**
 * RESCHEDULING — what happens to an obligation when the due date moves.
 *
 * THE DEFECT THIS FOUND
 * ---------------------
 * Before this suite existed, changing a project's invoice due date from
 * 2026-12-03 to 2026-12-10 — the same Jalali month, so the same `period` key —
 * left the work item sitting on 2026-12-03. The generator found the period
 * already present and skipped it, so the manager moved a deadline and the
 * کارتابل kept reminding on the old one indefinitely. Moving the date into a
 * different month was worse: the stale row stayed and a second obligation
 * appeared, so one retainer looked like two invoices.
 *
 * This was invisible to every existing suite. `scheduler-flow` proves creation
 * and idempotency; `reminder-window` proves filtering. Neither changes a date
 * and looks again.
 *
 * WHAT IS ASSERTED HERE
 * ---------------------
 *   T-RS-01  same period, new date        → the SAME row follows the date
 *   T-RS-02  same period, same date       → nothing written, no audit noise
 *   T-RS-03  new period                   → a new row, old one untouched
 *   T-RS-04  done item                    → date is history, never rewritten
 *   T-RS-05  cancelled item               → same, cancellation is a decision
 *   T-RS-06  reschedule is audited        → before/after recorded
 *   T-RS-07  offset change                 → reminder window follows too
 *   T-RS-08  repeated generation          → still one row (no duplicate)
 *   T-RS-09  unique collision handled     → no uncontrolled 500
 *   T-RS-10  the UI shows the NEW date    → the change is visible to a manager
 */

import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

import { Flow, Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('reschedule');
const check = (id, ok, detail) => c.check(id, ok, detail);

const flow = new Flow('reschedule');
await flow.setup();

const PASSWORD = `Rsc-${Date.now().toString(36)}-M4`;
await flow.resetPassword({ password: PASSWORD, mustChange: false });
await flow.login('admin', PASSWORD);

const probe = (body) => {
  const base = path.join('/tmp', `vira-rs-${Date.now()}-${Math.random().toString(36).slice(2)}`);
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

/* Every scenario gets its own project, so one scenario's row cannot be
 * mistaken for another's and a failure names which scenario broke. */
const stamp = Date.now().toString(36);

const makeProject = (label, dueDate, offset = 2) => probe(`
    $cid = $db->table('customers')->insertGetId([
        'type' => 'natural', 'first_name' => '${label}',
        'last_name' => '${stamp}', 'status' => 'active',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $pid = $db->table('projects')->insertGetId([
        'customer_id' => $cid, 'type' => 'seo', 'title' => '${label} ${stamp}',
        'status' => 'active', 'amount' => 90000000,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $db->table('seo_project_details')->insert([
        'project_id' => $pid, 'keyword_count' => 5, 'recurrence' => 'monthly',
        'reminder_offset_days' => ${offset}, 'invoice_due_date' => '${dueDate}',
        'report_due_date' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    return ['project' => $pid];
`);

const moveDate = (project, dueDate, offset = null) => probe(`
    $db->table('seo_project_details')->where('project_id', ${project})->update([
        'invoice_due_date' => '${dueDate}',
        ${offset === null ? '' : `'reminder_offset_days' => ${offset},`}
        'updated_at' => now(),
    ]);
    return ['ok' => true];
`);

const generate = (project) => probe(`
    $code = Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items', ['--project' => ${project}]);
    $rows = $db->table('work_items')->where('project_id', ${project})->get();
    return [
        'exit' => $code,
        'output' => trim(Illuminate\\Support\\Facades\\Artisan::output()),
        'rows' => $rows->map(fn ($r) => [
            'id' => $r->id, 'kind' => $r->kind, 'period' => $r->period,
            'due' => $r->due_date === null ? null : substr((string) $r->due_date, 0, 10),
            'state' => $r->state, 'offset' => (int) $r->reminder_offset_days,
        ])->all(),
    ];
`);

const one = (rows) => (rows && rows.length === 1 ? rows[0] : null);

/* ── T-RS-01: same period, new date → the row follows ─────────────────── */
const p1 = await makeProject('همان‌دوره', '2026-12-03');
await generate(p1.project);
const afterMove = await moveDate(p1.project, '2026-12-10');
const r1 = await generate(p1.project);
const i1 = one(r1.rows);

check('T-RS-01', !r1.error && r1.exit === 0 && i1 !== null && i1.due === '2026-12-10',
  r1.error
    ? `probe failed: ${r1.error}`
    : `due date moved 2026-12-03 → 2026-12-10 within 1405/09: row #${i1?.id} is now ${i1?.due} (was 2026-12-03 before the fix) — one row, not two`);

/* ── T-RS-02: same period, same date → no write, no audit ─────────────── */
const before2 = probe(`return ['audit' => $db->table('audit_logs')->where('event','work_item_rescheduled')->count()];`);
const r2 = await generate(p1.project);
const after2 = probe(`return ['audit' => $db->table('audit_logs')->where('event','work_item_rescheduled')->count()];`);
const i2 = one(r2.rows);

check('T-RS-02', !r2.error && i2 !== null && i2.due === '2026-12-10'
  && before2.audit === after2.audit && r2.rows.length === 1,
  `regenerating with no change writes nothing: audit ${before2.audit} → ${after2.audit}, still one row on ${i2?.due}`);

/* ── T-RS-03: new period → new row, old row untouched ─────────────────── */
await moveDate(p1.project, '2027-01-15');
const r3 = await generate(p1.project);
const sept = (r3.rows || []).find((r) => r.period === '1405/09');
const oct = (r3.rows || []).find((r) => r.period === '1405/10');

check('T-RS-03', !r3.error && r3.rows.length === 2 && sept?.due === '2026-12-10'
  && oct?.due === '2027-01-15',
  r3.error
    ? `probe failed: ${r3.error}`
    : `a different billing month is a different obligation: ${r3.rows.map((r) => `${r.period}@${r.due}`).join(', ')} — the old period kept its own date`);

/* ── T-RS-04: a DONE item's date is history ───────────────────────────── */
const p4 = await makeProject('تکمیل‌شده', '2026-12-03');
await generate(p4.project);
const doneMoved = probe(`
    $row = $db->table('work_items')->where('project_id', ${p4.project})->first();
    $m = \\App\\Models\\WorkItem::find($row->id);
    $m->forceFill(['state' => 'done', 'done_at' => now()])->save();
    $db->table('seo_project_details')->where('project_id', ${p4.project})
        ->update(['invoice_due_date' => '2026-12-20', 'updated_at' => now()]);
    Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items', ['--project' => ${p4.project}]);
    $after = $db->table('work_items')->where('project_id', ${p4.project})->get();
    return ['rows' => $after->map(fn ($r) => [
        'id' => $r->id, 'due' => substr((string) $r->due_date, 0, 10), 'state' => $r->state,
    ])->all()];
`);
const d4 = one(doneMoved.rows);

check('T-RS-04', !doneMoved.error && d4 !== null && d4.state === 'done'
  && d4.due === '2026-12-03',
  doneMoved.error
    ? `probe failed: ${doneMoved.error}`
    : `a completed item keeps the date it was completed against (${d4?.due}, not 2026-12-20) — closing it recorded money against that date`);

/* ── T-RS-05: a cancelled item is a decision, not a draft ─────────────── */
const p5 = await makeProject('لغو‌شده', '2026-12-03');
await generate(p5.project);
const cancelledMoved = probe(`
    $row = $db->table('work_items')->where('project_id', ${p5.project})->first();
    $m = \\App\\Models\\WorkItem::find($row->id);
    $m->forceFill(['state' => 'cancelled'])->save();
    $db->table('seo_project_details')->where('project_id', ${p5.project})
        ->update(['invoice_due_date' => '2026-12-20', 'updated_at' => now()]);
    Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items', ['--project' => ${p5.project}]);
    $after = $db->table('work_items')->where('project_id', ${p5.project})->get();
    return ['rows' => $after->map(fn ($r) => [
        'id' => $r->id, 'due' => substr((string) $r->due_date, 0, 10), 'state' => $r->state,
    ])->all()];
`);
const d5 = one(cancelledMoved.rows);

check('T-RS-05', !cancelledMoved.error && d5 !== null && d5.state === 'cancelled'
  && d5.due === '2026-12-03',
  cancelledMoved.error
    ? `probe failed: ${cancelledMoved.error}`
    : `a cancelled item is not revived or rewritten by a schedule change (${d5?.due}, state ${d5?.state})`);

/* ── T-RS-06: the reschedule is audited ───────────────────────────────── */
const auditRow = probe(`
    $row = $db->table('audit_logs')->where('event', 'work_item_rescheduled')->orderByDesc('id')->first();
    return [
        'found' => $row !== null,
        'description' => $row?->description,
        'changes' => $row?->changes,
    ];
`);

check('T-RS-06', !auditRow.error && auditRow.found === true
  && String(auditRow.description || '').includes('2026-12-10'),
  auditRow.error
    ? `probe failed: ${auditRow.error}`
    : `audit records the move: «${auditRow.description}» (a silent date change would be unauditable)`);

/* ── T-RS-07: the reminder offset follows the schedule too ────────────── */
const p7 = await makeProject('آستانه', '2026-12-10', 2);
await generate(p7.project);
await moveDate(p7.project, '2026-12-10', 5);
const r7 = await generate(p7.project);
const i7 = one(r7.rows);

check('T-RS-07', !r7.error && i7 !== null && i7.offset === 5,
  r7.error
    ? `probe failed: ${r7.error}`
    : `reminder offset changed 2 → 5 and the pending row followed (offset=${i7?.offset}); a stale offset would hide the item for the wrong number of days`);

/* ── T-RS-08: repeated generation after a move does not duplicate ─────── */
const r8 = await generate(p1.project);
const periodCount = (r8.rows || []).filter((r) => r.period === '1405/09').length;

check('T-RS-08', !r8.error && periodCount === 1,
  `the 1405/09 obligation exists exactly ${periodCount} time(s) after repeated generation — UNIQUE(project, kind, period) holds`);

/* ── T-RS-09: a collision is handled, not a 500 ───────────────────────── */
const collision = probe(`
    /* Create the row behind the generator's back, so its own check cannot see
       it first and the UNIQUE index is what has to answer. */
    $cid = $db->table('customers')->insertGetId([
        'type' => 'natural', 'first_name' => 'برخورد', 'last_name' => '${stamp}',
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $pid = $db->table('projects')->insertGetId([
        'customer_id' => $cid, 'type' => 'seo', 'title' => 'برخورد ${stamp}',
        'status' => 'active', 'amount' => 1000,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $db->table('seo_project_details')->insert([
        'project_id' => $pid, 'keyword_count' => 1, 'recurrence' => 'monthly',
        'reminder_offset_days' => 2, 'invoice_due_date' => '2026-12-05',
        'report_due_date' => null, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $db->table('work_items')->insert([
        'project_id' => $pid, 'kind' => 'invoice', 'period' => '1405/09',
        'due_date' => '2026-12-05', 'state' => 'pending',
        'reminder_offset_days' => 2, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $code = Illuminate\\Support\\Facades\\Artisan::call('vira:generate-work-items', ['--project' => $pid]);
    $out = trim(Illuminate\\Support\\Facades\\Artisan::output());
    $n = $db->table('work_items')->where('project_id', $pid)->count();
    return ['exit' => $code, 'output' => $out, 'rows' => $n];
`);

check('T-RS-09', !collision.error && collision.exit === 0 && collision.rows === 1,
  collision.error
    ? `collision produced an uncontrolled error: ${collision.error}`
    : `a pre-existing row for the period is reconciled, not duplicated and not a 500 (exit ${collision.exit}, ${collision.rows} row)`);

/* ── T-RS-10: the manager sees the new date in the real UI ──────────────
 *
 * The default «open» filter is windowed on purpose: an obligation becomes the
 * manager's problem two days before it is due, and not before. The 1405/10 row
 * is due 2027-01-15, which is months away, so its ABSENCE from the default
 * view is the rule working — not the row going missing.
 *
 * Both halves are therefore asserted: the far-out row is absent from the
 * windowed view, and present in «all» (which the requirement forbids hiding
 * a registered due date from). Asserting only the first would let a broken
 * query pass; asserting only the second would let the window break.
 */
const windowed = await flow.render({ uri: `/work-items?project_id=${p1.project}` });
const allState = await flow.render({ uri: `/work-items?project_id=${p1.project}&state=all` });

const target = (r3.rows || []).find((r) => r.period === '1405/10');
const targetHref = target === null ? null : `/work-items/${target.id}`;
const inAll = targetHref !== null && allState.status === 200 && allState.body.includes(targetHref);
const inWindow = targetHref !== null && windowed.status === 200 && windowed.body.includes(targetHref);

check('T-RS-10', inAll && inWindow === false,
  targetHref === null
    ? 'no 1405/10 obligation to look for'
    : `the 2027-01-15 obligation ${targetHref} is absent from the windowed view (correct: months away) and present in state=all (correct: a registered due date is never hidden)`);

flow.cleanup();
process.exit(c.summary() ? 0 : 1);
