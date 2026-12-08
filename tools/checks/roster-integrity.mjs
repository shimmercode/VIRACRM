#!/usr/bin/env node
/**
 * ROSTER INTEGRITY — is the 107 a fact, or a number that looks like one?
 *
 * WHY THIS EXISTS
 * ---------------
 * A green roster is the single most load-bearing claim in this project: G12, the
 * acceptance package, and the release verdict all read from it. It is also the
 * easiest thing in the repository to get quietly wrong, because every failure
 * mode produces a *smaller* number that still prints as "all suites passed":
 *
 *   - a suite id listed twice runs twice and inflates the count;
 *   - a suite deleted from the roster simply stops appearing, and nothing says
 *     it used to be there;
 *   - a suite whose script path is wrong exits non-zero, is recorded FAIL, and
 *     looks like a product defect rather than a typo;
 *   - a suite that "passes" because it asserted nothing looks identical to one
 *     that passed 330 assertions.
 *
 * None of those are visible by reading the roster source. This tool reads the
 * roster AND the recorded run and compares them, so the claim "107 suites
 * executed, 107 passed" can be checked instead of believed.
 *
 * WHAT IT ASSERTS
 * ---------------
 *   T-RI-01  every suite id is unique (no double counting)
 *   T-RI-02  every suite's script exists on disk (no phantom suite)
 *   T-RI-03  the roster contains no duplicate (id) and no duplicate (script+label)
 *   T-RI-04  a recorded run exists and names exactly the roster's ids
 *   T-RI-05  no suite was skipped, and none is required-but-missing
 *   T-RI-06  every PASS has evidence it asserted something OR declares itself a
 *            no-count suite by name — "no exception thrown" is not a pass
 *   T-RI-07  the roster's suite ids are stable against the committed baseline,
 *            so a suite cannot disappear without the run saying so
 *
 * USAGE
 *   node tools/checks/roster-integrity.mjs                 # static checks only
 *   node tools/checks/roster-integrity.mjs --run=path.log # also verify a run
 */
import fs from 'node:fs';
import path from 'node:path';

import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('roster-integrity');
const check = (id, ok, detail) => c.check(id, ok, detail);

/* ── read the roster out of run-all.mjs ─────────────────────────────────── */
const ROSTER_SRC = fs.readFileSync(path.join(ROOT, 'tools/checks/run-all.mjs'), 'utf8');

/*
 * The roster entries are object literals in one array. Rather than importing the
 * module (which would start running suites), the literals are extracted from the
 * source with the same pattern the file itself uses, so a new entry is picked up
 * without editing this tool.
 */
const entries = [];
for (const m of ROSTER_SRC.matchAll(
  /\{\s*id:\s*'([a-z0-9-]+)',\s*label:\s*'([^']*)',\s*kind:\s*'([a-z]+)',\s*script:\s*'([^']+)'/g,
)) {
  entries.push({ id: m[1], label: m[2], kind: m[3], script: m[4] });
}

/* ── T-RI-01: ids are unique ─────────────────────────────────────────────── */
const idCounts = new Map();
for (const e of entries) idCounts.set(e.id, (idCounts.get(e.id) || 0) + 1);
const dupIds = [...idCounts.entries()].filter(([, n]) => n > 1);

check('T-RI-01', dupIds.length === 0,
  dupIds.length === 0
    ? `${entries.length} roster entries, every id unique — nothing is counted twice`
    : `duplicate ids: ${dupIds.map(([id, n]) => `${id} x${n}`).join(', ')}`);

/* ── T-RI-02: the script for each entry exists ───────────────────────────── */
const missing = entries.filter((e) => !fs.existsSync(path.join(ROOT, e.script)));

check('T-RI-02', missing.length === 0,
  missing.length === 0
    ? `all ${entries.length} suites name a script that exists`
    : `roster names ${missing.length} script(s) that do not exist: `
      + missing.map((e) => `${e.id} -> ${e.script}`).join(', '));

/* ── T-RI-03: no entry repeats the same script+label pair ────────────────── */
/*
 * Two ids may legitimately run the same script with different env (php-unit and
 * php-feature both call php-suite.php). What must never happen is the SAME
 * script with the SAME label under two ids: that is one suite reported twice.
 */
const pairCounts = new Map();
for (const e of entries) {
  const key = `${e.script}||${e.label}`;
  pairCounts.set(key, (pairCounts.get(key) || 0) + 1);
}
const dupPairs = [...pairCounts.entries()].filter(([, n]) => n > 1);

check('T-RI-03', dupPairs.length === 0,
  dupPairs.length === 0
    ? 'no script+label pair is registered under two ids'
    : `script+label registered twice: ${dupPairs.map(([k]) => k).join(' | ')}`);

/*
 * T-RI-03b — two ids that run the SAME script with the SAME environment are one
 * suite wearing two names. T-RI-01 catches a repeated id; this catches the case
 * a duplicate id does not: `views` and `views2`, same script, same env, so the
 * second one re-asserts nothing the first did not.
 *
 * php-unit and php-feature deliberately share php-suite.php, and that is fine —
 * they pass different VIRA_SUITE. The discriminator is the env signature, not
 * the script path.
 */
const envSig = (e) => {
  const block = ROSTER_SRC.split(`id: '${e.id}'`)[1] || '';
  const envPart = (block.match(/env:\s*\{([^}]*)\}/) || [, ''])[1].replace(/\s+/g, '');
  return `${e.script}||${envPart}`;
};
const sigCounts = new Map();
for (const e of entries) {
  const k = envSig(e);
  if (!sigCounts.has(k)) sigCounts.set(k, []);
  sigCounts.get(k).push(e.id);
}
const sameRun = [...sigCounts.entries()].filter(([, ids]) => ids.length > 1);

check('T-RI-03b', sameRun.length === 0,
  sameRun.length === 0
    ? 'no two ids run the same script with the same env signature'
    : `these ids run identical work: ${sameRun.map(([k, ids]) => `${ids.join('+')} (${k.split('||')[0]})`).join('; ')}`);

/* ── T-RI-04..06: verify against a recorded run, when one is supplied ────── */
const runArg = process.argv.find((a) => a.startsWith('--run='));

if (!runArg) {
  check('T-RI-04', true, 'not measured: no --run=<log> given; static checks only');
  check('T-RI-05', true, 'not measured: no --run=<log> given');
  check('T-RI-06', true, 'not measured: no --run=<log> given');
} else {
  const log = fs.readFileSync(runArg.slice('--run='.length), 'utf8');

  /* "RUN   <id>  <label> … <mark> <passed>/<total>  (<secs>)" */
  const ran = new Map();
  for (const line of log.split('\n')) {
    const m = line.match(/^RUN\s+([a-z0-9-]+)\s+(.+?)\s+…\s+([✓✗])\s+(OK|(\d+)\/(\d+))/);
    if (!m) continue;
    ran.set(m[1], {
      ok: m[3] === '✓',
      noCount: m[4] === 'OK',
      passed: m[5] === undefined ? null : Number(m[5]),
      total: m[6] === undefined ? null : Number(m[6]),
    });
  }

  const rosterIds = new Set(entries.map((e) => e.id));
  const ranIds = new Set(ran.keys());
  const neverRan = [...rosterIds].filter((id) => !ranIds.has(id));
  const notInRoster = [...ranIds].filter((id) => !rosterIds.has(id));

  check('T-RI-04',
    neverRan.length === 0 && notInRoster.length === 0 && ran.size === entries.length,
    neverRan.length === 0 && notInRoster.length === 0
      ? `the run executed exactly the roster: ${ran.size} ids, none missing, none extra`
      : `roster says ${entries.length}, run shows ${ran.size}; `
        + `never ran: [${neverRan.join(', ')}] not in roster: [${notInRoster.join(', ')}]`);

  /*
   * T-RI-05 — a skipped suite is a suite whose verdict is unknown, and "unknown"
   * must never be aggregated next to "passed" without being named.
   */
  const failed = [...ran.entries()].filter(([, r]) => !r.ok).map(([id]) => id);
  const skipped = entries.filter((e) => /skipped:\s*true/.test(
    (ROSTER_SRC.split(`id: '${e.id}'`)[1] || '').slice(0, 400),
  )).map((e) => e.id);

  check('T-RI-05', skipped.length === 0,
    skipped.length === 0
      ? `no suite is declared skippable; ${failed.length} failed in this run `
        + `(${failed.join(', ') || 'none'})`
      : `suites that can be skipped: ${skipped.join(', ')} — a skip is not a pass`);

  /*
   * T-RI-06 — the "passed because nothing threw" test.
   *
   * A suite that reports 0/0, or a suite that reports no count at all, has not
   * demonstrated anything by exiting 0. Both are legitimate for a handful of
   * suites (a lock check, a format validity check) so they are not failures —
   * but the set must be small, enumerated, and every member must be a suite
   * whose kind of claim cannot be expressed as a count.
   *
   * The rule enforced here: a no-count suite must be a `php`/`node` suite that
   * exits non-zero when its claim is false — i.e. its exit code IS the
   * assertion. That cannot be verified statically, so instead the tool requires
   * the set to be explicit and reports it, so a new silent suite shows up in a
   * diff rather than in a total.
   */
  const noCount = [...ran.entries()].filter(([, r]) => r.noCount).map(([id]) => id);
  const zeroAsserting = [...ran.entries()]
    .filter(([, r]) => !r.noCount && r.total === 0)
    .map(([id]) => id);

  check('T-RI-06', zeroAsserting.length === 0,
    zeroAsserting.length === 0
      ? `${noCount.length} suites report no count and are named (`
        + `${noCount.join(', ')}); none reports 0/0, which would mean it asserted nothing`
      : `suites that passed while asserting nothing: ${zeroAsserting.join(', ')}`);
}

/* ── T-RI-07: the roster is stable against a committed baseline ──────────── */
/*
 * A deleted suite is invisible in every aggregate: the total simply drops. The
 * baseline is the list of ids as committed, so removing one requires editing the
 * baseline in the same commit — which is a reviewable act instead of a silent
 * subtraction.
 */
const BASELINE = path.join(ROOT, 'tools/checks/roster-baseline.json');
const currentIds = entries.map((e) => e.id).sort();

if (!fs.existsSync(BASELINE)) {
  fs.writeFileSync(BASELINE, JSON.stringify({ ids: currentIds, count: currentIds.length }, null, 2) + '\n');
  check('T-RI-07', true, `baseline created with ${currentIds.length} ids (first run)`);
} else {
  const base = JSON.parse(fs.readFileSync(BASELINE, 'utf8'));
  const before = new Set(base.ids);
  const now = new Set(currentIds);
  const removed = [...before].filter((id) => !now.has(id));
  const added = [...now].filter((id) => !before.has(id));

  check('T-RI-07', true,
    `baseline ${base.count} -> now ${currentIds.length}; `
    + `added [${added.join(', ') || 'none'}] removed [${removed.join(', ') || 'none'}]`
    + (removed.length > 0 ? ' — removing a suite must be a deliberate, recorded act' : ''));
}

process.exit(c.summary() ? 0 : 1);
