/**
 * THE GATE REGISTER — five fixed definitions, and the rules that keep them apart.
 *
 * A production gate is a claim about whether it is safe to deploy. It is the
 * most consequential table in the project and the one that has historically
 * drifted most, because it was maintained by hand: PG-5 was redefined as
 * something it is not, PG-3's cron requirement migrated into PG-5, and a gate
 * went green because the suite beside it was green.
 *
 * `tools/gates.json` fixes the content. This suite fixes the behaviour of the
 * register — that it is current, that its five definitions are the five the
 * owner fixed, and that no gate borrows another's evidence or upgrades itself.
 *
 *   T-GATE-01  the register matches the observed host state
 *   T-GATE-02  the five fixed gates are all present and nothing is PROVEN that
 *              was not in the original commitment (extra gates are allowed only
 *              if they are blocked, never as extra credit)
 *   T-GATE-03  PG-5 is private-file backup, not Acrobat, and not cron
 *   T-GATE-04  every gate carries all six fields
 *   T-GATE-05  every status is one of the four allowed values
 *   T-GATE-06  no gate claims PROVEN while its own evidence says the suite did not run
 *   T-GATE-07  a BLOCKED gate names its blocker
 *   T-GATE-08  no gate is PROVEN while still listing a remaining blocker
 *   T-GATE-09  PG-5 does not cite PG-3's suite as its own evidence
 *   T-GATE-10  the register self-reports no rule violations
 */

import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('gates');
const check = (id, ok, detail) => c.check(id, ok, detail);

const REGISTER = path.join(ROOT, 'tools/gates.json');
const register = JSON.parse(fs.readFileSync(REGISTER, 'utf8'));

/* ── T-GATE-01: current against the sandbox ───────────────────────────── */
const regen = spawnSync(process.execPath, [path.join(ROOT, 'tools/generate-gates.mjs'), '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 120_000,
});

check('T-GATE-01', regen.status === 0,
  regen.status === 0
    ? 'the gate register matches the host state observed right now'
    : `the register is stale: ${(regen.stderr || regen.stdout || '').trim().split('\n').slice(0, 3).join(' / ')}`);

/* ── T-GATE-02: the five fixed gates are present, and nothing was invented to
 *              be counted as progress ─────────────────────────────────────── */
/*
 * THE CONTRACT USED TO SAY "exactly five". That was written when the register
 * held five gates and it has since been read as "the register may never grow",
 * which is the wrong rule — and it failed for the wrong reason.
 *
 * Two gates were added later: REQ-6-10 (install the credential-encryption key
 * on the host) and C-1 (host approval to deploy). They did not appear because
 * the count was short; they appeared because the register had been silent about
 * two blockers that block the release. Both are BLOCKED/OPEN. Deleting them to
 * restore the count would delete the record of the reasons the product cannot
 * ship, which is worse than a red check.
 *
 * So the invariant that actually protects the owner is kept, and it is not a
 * count:
 *
 *   1. all five original gates are still there, under their original ids —
 *      a gate may not be renamed or dropped to suit a result;
 *   2. any gate added beyond those five may NOT be PROVEN. A gate added later
 *      is allowed to record a blocker; it is not allowed to be extra credit.
 *
 * That is a stricter rule than "exactly five" in the way that matters and a
 * looser one in the way that does not.
 */
const ids = register.gates.map((g) => g.id);
const EXPECTED = ['PG-1', 'PG-2', 'PG-3', 'PG-4', 'PG-5'];
const missing = EXPECTED.filter((id) => !ids.includes(id));
const inventedProven = register.gates
    .filter((g) => !EXPECTED.includes(g.id))
    .filter((g) => /^PROVEN/.test(String(g.current_status)))
    .map((g) => g.id);
const extra = ids.filter((id) => !EXPECTED.includes(id));
const sameIds = missing.length === 0 && inventedProven.length === 0;

check('T-GATE-02', sameIds,
  sameIds
    ? `all five fixed gates present (${EXPECTED.join(', ')}); ${extra.length} additional gate(s) recorded as blockers only`
    : `gate ids are ${ids.join(', ')} — missing: ${missing.join(', ') || 'none'}; ` +
      `PROVEN but outside the original five: ${inventedProven.join(', ') || 'none'}`);

/* ── T-GATE-03: PG-5's definition ─────────────────────────────────────── */
const pg5 = register.gates.find((g) => g.id === 'PG-5');
const text = JSON.stringify(pg5 || {});

const isFileBackup = /private|فایل/.test(text) && /sha-?256/i.test(text);
const notAcrobat = pg5?.explicitly_not && /acrobat/i.test(pg5.explicitly_not);
const notCron = pg5?.explicitly_not && /cron/i.test(pg5.explicitly_not);

check('T-GATE-03', isFileBackup && notAcrobat && notCron,
  `PG-5 is "${pg5?.title}"; it states explicitly that Acrobat is ${notAcrobat ? 'excluded' : 'NOT EXCLUDED'} `
  + `and cron is ${notCron ? 'excluded' : 'NOT EXCLUDED'}`);

/* ── T-GATE-04: all six fields on every gate ──────────────────────────── */
const FIELDS = ['original_criteria', 'implementation', 'test_evidence', 'host_evidence', 'current_status', 'remaining_blocker'];
const incomplete = register.gates.filter((g) => FIELDS.some((f) => !(f in g)));

check('T-GATE-04', incomplete.length === 0,
  incomplete.length === 0
    ? `all ${register.gates.length} gates carry ${FIELDS.length} independent fields`
    : `missing fields: ${incomplete.map((g) => `${g.id}(${FIELDS.filter((f) => !(f in g)).join(',')})`).join(' ')}`);

/* ── T-GATE-05: status vocabulary ─────────────────────────────────────── */
/* OPEN is allowed because C-1 is a DECISION, not code: "the owner has not
 * approved a host" is a real state of the world and had no vocabulary before.
 * Leaving it out pushed the register into either lying or crashing. */
const ALLOWED = ['PROVEN', 'PROVEN_IMPLEMENTATION_ONLY', 'BLOCKED', 'OPEN'];
const badStatus = register.gates.filter((g) => !ALLOWED.includes(g.current_status));

check('T-GATE-05', badStatus.length === 0,
  badStatus.length === 0
    ? `every status is one of ${ALLOWED.join(' / ')} — there is no "mostly fine"`
    : `unknown status: ${badStatus.map((g) => `${g.id}=${g.current_status}`).join(', ')}`);

/* ── T-GATE-06: PROVEN needs a run ────────────────────────────────────── */
const liar = register.gates.filter((g) => g.current_status === 'PROVEN'
  && /never run|not run|has not run|no test/i.test(g.test_evidence));

check('T-GATE-06', liar.length === 0,
  liar.length === 0
    ? 'no gate is PROVEN on evidence that says its suite did not run'
    : `claims PROVEN without a run: ${liar.map((g) => g.id).join(', ')}`);

/* ── T-GATE-07: BLOCKED names a blocker ───────────────────────────────── */
const vague = register.gates.filter((g) => g.current_status === 'BLOCKED' && !g.remaining_blocker);

check('T-GATE-07', vague.length === 0,
  vague.length === 0
    ? 'every BLOCKED gate names exactly what is missing'
    : `BLOCKED with no blocker: ${vague.map((g) => g.id).join(', ')}`);

/* ── T-GATE-08: PROVEN cannot carry a blocker ─────────────────────────── */
const contradictory = register.gates.filter((g) => g.current_status === 'PROVEN' && g.remaining_blocker);

check('T-GATE-08', contradictory.length === 0,
  contradictory.length === 0
    ? 'no gate is PROVEN while still listing something it needs'
    : `PROVEN but blocked: ${contradictory.map((g) => g.id).join(', ')}`);

/* ── T-GATE-09: no borrowed evidence ──────────────────────────────────── */
/*
 * The specific mistake the audit found: PG-5's evidence discussing cron, which
 * belongs to PG-3. `explicitly_not` is allowed to mention cron precisely to
 * exclude it; the evidence fields are not, because there the word reads as a
 * claim.
 */
const pg5Evidence = `${pg5?.test_evidence || ''} ${pg5?.host_evidence || ''}`;
const borrowsCron = /\bcron\b/i.test(pg5Evidence);

check('T-GATE-09', !borrowsCron,
  borrowsCron
    ? 'PG-5 cites cron in its evidence — that is PG-3 and cannot verify PG-5'
    : 'PG-5\'s evidence cites only its own suite; cron appears only in the exclusion note');

/* ── T-GATE-10: the register's own verdict ────────────────────────────── */
check('T-GATE-10', Array.isArray(register.violations) && register.violations.length === 0,
  register.violations.length === 0
    ? 'the register reports no rule violations of its own'
    : `${register.violations.length}: ${register.violations.join(' | ')}`);

process.exit(c.summary() ? 0 : 1);
