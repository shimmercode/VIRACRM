#!/usr/bin/env node
/**
 * CR-05-10 / GAP-P1-08 — the two-day reminder rule, as a manager sees it.
 *
 * THE DEFECT
 * ----------
 * §5-2 says a reminder appears in the کارتابل «دو روز تقویمی پیش از تاریخ
 * ثبت‌شده». The application generated the obligation as soon as the period was
 * known — potentially a month early — and then listed every open item with no
 * reference to the reminder rule at all. So the rule was implemented nowhere: a
 * monthly invoice became a visible task the moment it was created, and the
 * `reminder_offset_days` field that was supposed to control the interval was
 * displayed in three places and read in zero.
 *
 * WHAT THIS SUITE PINS DOWN
 * -------------------------
 * Two requirements that pull against each other, and the only sane resolution:
 *
 *   1. «دو روز تقویمی پیش از موعد» — the item must appear two days out.
 *   2. «هیچ موعد فاکتور یا گزارش ثبت‌شده‌ای نباید صرفاً به دلیل گذشت تاریخ از
 *      دید مدیر پنهان شود» — a registered due date must never be hidden.
 *
 * Together they mean the inbox may *defer* an item but may never *lose* one.
 * So this suite asserts three things for a far-future item: it is absent from
 * the default open listing, it is still present under `state=all`, and it is
 * still on the dashboard in its own «زمان‌بندی‌شده» group. A future refactor
 * that implements the first rule by filtering rows out of existence fails the
 * other two — which is exactly the failure this check exists to catch.
 */
import { Flow, Checks } from './lib/flow-harness.mjs';

const c = new Checks('reminder-window');
const check = (id, ok, detail) => c.check(id, ok, detail);

const flow = new Flow('reminder-window');
await flow.setup();

const PASSWORD = `Rmn-${Date.now().toString(36)}-K2`;
await flow.resetPassword({ password: PASSWORD, mustChange: false });
await flow.login('admin', PASSWORD);

/*
 * The money assertions below are only meaningful against a project that actually
 * has a fee. Settling for whatever project the seed data happens to contain made
 * T-RM-11/12 pass vacuously — `projectAmount > 0 ? ... : true` is not an
 * assertion, it is an escape hatch. So a fee is planted if none exists, and the
 * suite fails loudly if it still cannot find one.
 */
let projectId = await flow.query('select id from projects where amount > 0 order by id limit 1');

if (!projectId) {
  const seedCustomer = await flow.query('select id from customers order by id limit 1');
  await flow.exec(
    `insert into projects (customer_id, type, title, status, amount, created_at, updated_at)
     values (${seedCustomer}, 'seo', 'پروژه آزمون یادآوری', 'active', 150000000, datetime('now'), datetime('now'))`,
  );
  projectId = await flow.query('select id from projects order by id desc limit 1');
}

const hasFeeProject = Number(await flow.query(`select amount from projects where id = ${projectId}`)) > 0;

/*
 * Fixtures are inserted with a unique period suffix rather than by clearing the
 * table. Flow.exec() only accepts INSERT, which is a useful restriction — a
 * suite that truncates a table can pass by destroying the evidence of whatever
 * it was supposed to find.
 */
const stamp = Date.now().toString(36);
const isoDay = (offset) => {
  const d = new Date();
  d.setUTCDate(d.getUTCDate() + offset);

  return d.toISOString().slice(0, 10);
};

const plant = async (kind, period, dueInDays) => {
  await flow.exec(
    `insert into work_items (project_id, kind, period, due_date, state, reminder_offset_days, created_at, updated_at)
     values (${projectId}, '${kind}', '${period}', '${isoDay(dueInDays)}', 'pending', 2, datetime('now'), datetime('now'))`,
  );

  return flow.query(`select id from work_items where period = '${period}'`);
};

// Five days out: outside the window. Two days out: the exact boundary.
// Minus three: overdue.
const farId = await plant('invoice', `2099/01-${stamp}`, 5);
const edgeId = await plant('report', `2099/02-${stamp}`, 2);
const overdueId = await plant('invoice', `2099/03-${stamp}`, -3);

/* ── T-RM-01: an item due in 5 days is NOT in the default inbox ───────── */
const inbox = await flow.render({ uri: '/work-items' });
check(
  'T-RM-01',
  inbox.status === 200 && !inbox.body.includes(`/work-items/${farId}`),
  `an invoice due in 5 days is not yet a کارتابل task (item #${farId} absent from the default open view)`,
);

/* ── T-RM-02: the exact boundary — due in 2 days — IS in the inbox ────── */
check(
  'T-RM-02',
  inbox.body.includes(`/work-items/${edgeId}`),
  `a report due in exactly 2 days IS listed (item #${edgeId}) — «دو روز تقویمی»`,
);

/* ── T-RM-03: overdue is never hidden ────────────────────────────────── */
check(
  'T-RM-03',
  inbox.body.includes(`/work-items/${overdueId}`),
  `an item 3 days overdue is still listed (item #${overdueId}) — never hidden`,
);

/* ── T-RM-04: `state=all` shows the deferred item ────────────────────── */
const all = await flow.render({ uri: '/work-items?state=all' });
check(
  'T-RM-04',
  all.status === 200 && all.body.includes(`/work-items/${farId}`),
  `the deferred item is retrievable under state=all (#${farId}) — deferred, not deleted`,
);

/* ── T-RM-05: the dashboard still shows the deferred item ─────────────── */
/*
 * The dashboard is the manager's landing page and §5-2 names it explicitly:
 * it must show future, due-today and overdue clearly. A far-future item is a
 * future item, so it belongs there even though it is not yet a reminder.
 */
const dash = await flow.render({ uri: '/' });
check(
  'T-RM-05',
  dash.status === 200 && dash.body.includes(`/work-items/${farId}`),
  `the dashboard lists the far-future item too (#${farId}) — the landing page hides nothing`,
);

/* ── T-RM-06: the dashboard names the two groups separately ───────────── */
check(
  'T-RM-06',
  dash.body.includes('یادآوری (دو روز پیش از موعد)') && dash.body.includes('زمان‌بندی‌شده'),
  'the dashboard separates «یادآوری (دو روز پیش از موعد)» from «زمان‌بندی‌شده»',
);

/* ── T-RM-07: the inbox reports how many items are deferred ───────────── */
/*
 * Without this count, an empty inbox is indistinguishable from a generator that
 * never ran. The number is what lets a manager tell a quiet week from a broken
 * one — the same reason §6.2 forbids an empty page with no explanation.
 */
const deferredCount = await flow.query(
  "select count(*) from work_items where done_at is null and state <> 'cancelled' "
  + `and due_date > date('now', '+2 days')`,
);
check(
  'T-RM-07',
  Number(deferredCount) > 0 && /زمان‌بندی‌شده/.test(inbox.body),
  `the inbox explains the deferred items rather than silently omitting them `
  + `(${deferredCount} beyond the window)`,
);

/* ── T-RM-08: the project form no longer offers the dead setting ──────── */
/*
 * The editable «یادآوری چند روز قبل» field was removed because §5-2 fixes the
 * interval. Leaving the input in place would keep advertising a setting that is
 * both unauthorised and inert.
 */
const projectForm = await flow.render({ uri: `/projects/${projectId}/edit` });
check(
  'T-RM-08',
  projectForm.status === 200
    && !projectForm.body.includes('name="reminder_offset_days"')
    && projectForm.body.includes('دو روز تقویمی'),
  'the project form states the fixed rule and no longer posts a reminder_offset_days value',
);

/* ── T-RM-09: the project page reports the rule, not a stored number ──── */
const projectShow = await flow.render({ uri: `/projects/${projectId}` });
check(
  'T-RM-09',
  projectShow.status === 200 && projectShow.body.includes('دو روز تقویمی'),
  'the project page shows the interval that is actually in force',
);

/* ── T-RM-10: an item page explains when it will be reminded ──────────── */
const itemPage = await flow.render({ uri: `/work-items/${farId}` });
check(
  'T-RM-10',
  itemPage.status === 200 && itemPage.body.includes('روز قبل از موعد'),
  'the work item page states the reminder interval',
);

/* ── T-RM-11: the notification states the amount, before the invoice ──── */
/*
 * §5-2: «در اعلان مشخص باشد فاکتور مربوط به کدام مشتری و کدام پروژه است، مبلغ یا
 * توضیح مالی آن چیست و موعد ارسال چه تاریخی است.» The invoice_amount column is
 * only written when the item is CLOSED, so before this the amount appeared at
 * exactly the moment the reminder stopped being one. The expected amount now
 * comes from projects.amount.
 */
const projectAmount = Number(await flow.query(`select amount from projects where id = ${projectId}`));
const dashMoney = /مبلغ مورد انتظار|مبلغ فاکتور|ریال/.test(dash.body);
check(
  'T-RM-11',
  hasFeeProject && dashMoney,
  `the dashboard reminder row states the money (project fee ${projectAmount}); `
  + `«مبلغ مورد انتظار» rendered: ${dashMoney}`,
);

/* ── T-RM-12: the inbox row states it too ─────────────────────────────── */
check(
  'T-RM-12',
  hasFeeProject && /مبلغ مورد انتظار|مبلغ فاکتور/.test(inbox.body),
  'the کارتابل row carries the amount as well — the manager reads the list, not only the dashboard',
);

/* ── T-RM-13: a project with no fee invents nothing ───────────────────── */
/*
 * projects.amount defaults to 0. Rendering «۰ ریال» would assert a billed zero.
 * The check plants an invoice item on a project with no fee and confirms no
 * money line is produced for it — the requirement's «یا توضیح مالی» escape.
 */
let zeroProject = await flow.query(
  'select id from projects where amount = 0 or amount is null order by id limit 1',
);

/*
 * PLANT ONE, THE SAME WAY T-RM-11/12 PLANTS ITS FEE.
 *
 * T-RM-13 used to search the fixture for a zero-fee project and, finding none,
 * report UNPROVEN. That was honest — but it made the id permanently red for a
 * reason this file can fix in four lines: the suite already knows how to insert a
 * project, and did so twenty lines above to guarantee the fee case.
 *
 * A gap that a fixture can close is not a finding about the product; leaving it
 * red trains everyone to ignore the one red line in the run. The check stays
 * exactly as strict — it still requires the item to render with no invented
 * amount — it just refuses to excuse itself from trying. */
if (!zeroProject) {
  const seedCustomer = await flow.query('select id from customers order by id limit 1');
  await flow.exec(
    `insert into projects (customer_id, type, title, status, amount, created_at, updated_at)
     values (${seedCustomer}, 'seo', 'پروژه بی‌مبلغ آزمون یادآوری', 'active', 0, datetime('now'), datetime('now'))`,
  );
  zeroProject = await flow.query('select id from projects order by id desc limit 1');
}

if (zeroProject) {
  const zeroPeriod = `2099/09-${stamp}`;
  await flow.exec(
    `insert into work_items (project_id, kind, period, due_date, state, reminder_offset_days, created_at, updated_at)
     values (${zeroProject}, 'invoice', '${zeroPeriod}', '${isoDay(1)}', 'pending', 2, datetime('now'), datetime('now'))`,
  );
  const zeroItem = await flow.query(`select id from work_items where period = '${zeroPeriod}'`);
  const zeroPage = await flow.render({ uri: `/work-items/${zeroItem}` });

  /*
   * THE ASSERTION HAS TO LOOK FOR THE THING IT DENIES.
   *
   * This check used to assert only that the page rendered and carried the
   * reminder label — and its message claimed "renders without inventing «۰ ریال»".
   * Nothing in the condition tested that. A page that printed «۰ ریال» would have
   * passed it, which is the exact defect §2.2 of the release report catalogues:
   * green without measuring.
   *
   * The page must render AND must not state an amount. Both halves are required;
   * either alone is satisfiable by a broken page (a 500 that still says the label,
   * or an empty amount that means the work item failed to load).
   */
  const body = zeroPage.body;
  const statesAmount = /۰\s*ریال|0\s*ریال|مبلغ مورد انتظار|مبلغ فاکتور/.test(body);

  check(
    'T-RM-13',
    zeroPage.status === 200 && body.includes('روز قبل از موعد') && !statesAmount,
    `a project with no fee (id ${zeroProject}) renders its item and states no amount ` +
      `[status ${zeroPage.status}, reminder label ${body.includes('روز قبل از موعد')}, ` +
      `amount printed ${statesAmount}]`,
  );
} else {
  /*
   * THIS USED TO PASS.
   *
   * The fixture had no zero-fee project, so the branch that exercises a
   * zero-amount reminder never ran — and the check was recorded as `true` with
   * the note "no zero-amount case to exercise". That is a pass awarded for not
   * testing, and it is the exact shape of green that makes a suite untrustworthy:
   * the id appears in the summary as PASS, so nobody looks again.
   *
   * A case that could not be built is UNPROVEN. Reporting it as a failure is
   * accurate — the behaviour was not observed — and it also says what to fix.
   * (Now that the fixture builder loads demo data, this branch should not be
   * reached at all; it is kept honest for the day a seed changes.)
   */
  check('T-RM-13', false,
    'every project in this fixture has a fee, so the zero-amount reminder was NOT exercised — UNPROVEN, not a pass');
}

const ok = c.summary();
process.exit(ok ? 0 : 1);
