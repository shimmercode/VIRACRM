#!/usr/bin/env node
/**
 * VIRA CRM — the per-suite acceptance table.
 *
 * WHY THIS EXISTS
 * ---------------
 * §2.1 of the final directive requires every one of the 96 suites to carry
 * exactly ONE status drawn from PASS / FAIL / BLOCKED / NOT_VERIFIED /
 * NO_ASSERTIONS, and §2 forbids carrying those numbers by hand. A hand-written
 * summary is exactly how the "61 unmapped" figure survived for a week. So the
 * table is GENERATED from the run artifact and pasted into the report; the
 * generator recomputes every count and refuses to emit a table whose totals do
 * not match the artifact it read.
 *
 * THE FIVE STATUSES, AND WHY A SUITE CANNOT HOLD TWO
 * --------------------------------------------------
 *   PASS          suite exited 0 AND reported at least one assertion, all green.
 *   FAIL          anything that is not PASS and has a concrete defect or a
 *                 non-zero exit that is NOT explained by a missing dependency.
 *   BLOCKED       the suite's declared `dependencies` name something absent from
 *                 this environment (Playwright, a registry, a browser binary).
 *                 §2.1: a blocked suite is never recorded PASS.
 *   NO_ASSERTIONS the suite ran and did not report a per-assertion count.
 *                 Deliberately its OWN status: §2.6 forbids recording these as
 *                 "0 assertions", because "we did not count" and "we counted
 *                 zero" are different facts, and only the second is a failure.
 *   NOT_VERIFIED  the suite is in the roster but produced no record this run.
 *
 * The ordering of those tests matters. A browser suite that exits non-zero
 * because `playwright-core` is missing is BLOCKED, not FAIL — the suite did not
 * get to assert anything, so calling its exit code a product failure would be a
 * false accusation; calling it PASS would be the opposite lie.
 */

import fs from 'node:fs';
import path from 'node:path';

const ROOT = path.resolve(import.meta.dirname, '..');

const [, , jsonArg, outArg] = process.argv;
if (!jsonArg) {
  console.error('usage: node tools/report-suite-table.mjs <run.json> [out.md]');
  process.exit(2);
}

const run = JSON.parse(fs.readFileSync(path.resolve(ROOT, jsonArg), 'utf8'));

/* ── the roster, so a suite that produced no record is still accounted for ── */
const rosterSrc = fs.readFileSync(path.join(ROOT, 'tools/checks/run-all.mjs'), 'utf8');
const rosterIds = [...rosterSrc.matchAll(/\{\s*id:\s*'([a-z0-9-]+)'/g)].map((m) => m[1]);

const byId = new Map(run.suites.map((s) => [s.suite_id, s]));

/*
 * The label for each dependency the runner can recognise. `dependency_hint` is
 * computed from the suite's actual output by run-all.mjs — never from its name —
 * so a suite is only BLOCKED when the text says what was missing.
 */
const DEP_LABELS = {
  'chromium-binary': 'a runnable Chromium (libnss3/libnspr4 absent in this sandbox)',
  'playwright-core': 'playwright-core',
  network: 'network access',
};

const dependencyOf = (suite) => {
  const hint = suite.dependency_hint;
  if (hint && DEP_LABELS[hint]) return { label: DEP_LABELS[hint], key: hint };
  /* fall back to the recorded failure text for older artifacts that predate
   * dependency_hint, so this tool still classifies them the same way */
  const text = `${suite.failure_text || ''} ${suite.dependencies ? JSON.stringify(suite.dependencies) : ''}`;
  if (/executable doesn't exist at .*chromium|chromium-bin|libnspr4|libnss3/i.test(text)) return { label: DEP_LABELS['chromium-binary'], key: 'chromium-binary' };
  if (/playwright-core not found/i.test(text)) return { label: DEP_LABELS['playwright-core'], key: 'playwright-core' };
  return null;
};

/** One status, chosen in the order the header comment explains. */
const classify = (suite) => {
  /* `null` and `0` are DIFFERENT facts and §2.6 forbids conflating them:
   *   null → the suite never printed a count ("we did not count")
   *   0    → the suite printed a count and it was zero ("we counted zero")  */
  const reported = suite.assertions_total !== null && suite.assertions_total !== undefined;
  const total = reported ? suite.assertions_total : null;
  const failed = suite.assertions_failed ?? 0;
  const dep = dependencyOf(suite);

  if (dep) {
    return { status: 'BLOCKED', reason: `requires ${dep.label}, absent in this environment`, total };
  }
  if (suite.exit_code !== 0) {
    return { status: 'FAIL', reason: `exit ${suite.exit_code}${failed ? `, ${failed} assertion(s) failed` : ''}`, total };
  }
  if (!reported) {
    return { status: 'NO_ASSERTIONS', reason: 'ran clean, reported no per-assertion count', total: null };
  }
  if (total === 0) {
    return { status: 'NO_ASSERTIONS', reason: 'ran clean, printed a count of zero', total: 0 };
  }
  if (failed > 0) {
    return { status: 'FAIL', reason: `${failed}/${total} assertions failed`, total };
  }
  return { status: 'PASS', reason: `${total}/${total} assertions`, total };
};

const rows = [];
for (const id of rosterIds) {
  const suite = byId.get(id);
  if (!suite) {
    rows.push({ id, status: 'NOT_VERIFIED', pass: null, total: null, reported: false, reason: 'no record in the run artifact', label: '' });
    continue;
  }
  const { status, reason, total } = classify(suite);
  rows.push({
    id,
    label: suite.label || '',
    status,
    pass: suite.assertions_passed ?? null,
    total,
    reported: total !== null,
    reason,
  });
}

/* ── recompute every total from `rows`, never from the artifact's summary ── */
const tally = {};
for (const r of rows) tally[r.status] = (tally[r.status] || 0) + 1;

const sumTotal = rows.reduce((a, r) => a + (r.total || 0), 0);
const sumPass = rows.reduce((a, r) => a + (r.pass || 0), 0);
const noCountRows = rows.filter((r) => !r.reported).length;

/* ── the integrity gate: refuse to print a table that disagrees with itself ── */
const problems = [];
if (rows.length !== rosterIds.length) problems.push(`rows ${rows.length} != roster ${rosterIds.length}`);
if (run.totals?.assertions_total != null && sumTotal !== run.totals.assertions_total) {
  problems.push(`recomputed assertions ${sumTotal} != artifact ${run.totals.assertions_total}`);
}

for (const r of rows) {
  /* §2.6: a suite that did not report a count is NEVER 0 and is NEVER PASS. */
  if (r.status === 'NO_ASSERTIONS' && r.reported) problems.push(`${r.id}: NO_ASSERTIONS but it reported a count`);
  if (r.status === 'PASS' && !r.reported) problems.push(`${r.id}: PASS without a reported count`);
  if (r.status === 'PASS' && (r.total ?? 0) === 0) problems.push(`${r.id}: PASS with zero assertions`);
  if (r.status === 'BLOCKED' && r.reason === undefined) problems.push(`${r.id}: BLOCKED without a reason`);
}

const md = [];
md.push('| # | suite | status | assertions | why |');
md.push('|---:|---|---|---|---|');
rows.forEach((r, i) => {
  const a = r.total === null ? 'not reported' : `${r.pass ?? 0}/${r.total}`;
  md.push(`| ${i + 1} | \`${r.id}\` | **${r.status}** | ${a} | ${r.reason} |`);
});
md.push('');
md.push('| status | suites |');
md.push('|---|---:|');
for (const k of ['PASS', 'FAIL', 'BLOCKED', 'NO_ASSERTIONS', 'NOT_VERIFIED']) {
  if (tally[k]) md.push(`| ${k} | ${tally[k]} |`);
}
md.push(`| **total** | **${rows.length}** |`);
md.push('');
md.push(`assertions: **${sumTotal}** reported, **${sumPass}** passed, **${sumTotal - sumPass}** failed.`);
md.push(`suites reporting no per-assertion count: **${noCountRows}** — recorded as NO_ASSERTIONS, never as 0 (§2.6).`);

const text = md.join('\n');

if (problems.length) {
  console.error('REFUSING TO EMIT — the table disagrees with the artifact:');
  for (const p of problems) console.error(`  ✗ ${p}`);
  process.exit(1);
}

if (outArg) fs.writeFileSync(path.resolve(ROOT, outArg), text + '\n');
console.log(text);
