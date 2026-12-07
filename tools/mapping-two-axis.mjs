#!/usr/bin/env node
/**
 * VIRA CRM — §3: the requirement-to-test mapping, two axes at a time.
 *
 * WHY TWO AXES
 * ------------
 * The catalogue carries a single `status:` per requirement (designed /
 * in-analysis / implemented / not-started). After this round's audit that field
 * is visibly unreliable: 86 of 97 requirements still say `in-analysis` while 62
 * of them have an executing suite that passes. A reader who trusts one number
 * gets either an understated or an overstated picture depending on which number
 * they picked.
 *
 * So the mapping document reports BOTH, side by side and never merged:
 *
 *   TEST AXIS          what the evidence proves — VERIFIED / PARTIAL /
 *                      BLOCKED / NOT_VERIFIED / OUT_OF_SCOPE. This is the axis
 *                      a verdict may be based on.
 *   IMPLEMENTATION AXIS whether code exists, from `status:` in the catalogue
 *                      AND from whether the files the requirement points at are
 *                      really on disk. Labelled as a LIFECYCLE claim, not a
 *                      quality claim.
 *
 * WHY THE OUTPUT IS GENERATED
 * ---------------------------
 * §3 forbids fabricating a test id or a path, and a hand-written table is how
 * fabricated ones survive. Every cell here is read from
 * `tools/traceability-map.json` (itself regenerated and checked by T-TM-01..10),
 * `docs/requirements/requirements.catalog.yaml`, and `fs.existsSync`.
 *
 * Every out-of-scope row carries a REASON and a DECISION REFERENCE, as §3
 * requires. The references are resolved against docs/ — a row whose reference
 * does not exist fails the build rather than silently passing.
 */

import fs from 'node:fs';
import path from 'node:path';

const ROOT = path.resolve(import.meta.dirname, '..');
const map = JSON.parse(fs.readFileSync(path.join(ROOT, 'tools/traceability-map.json'), 'utf8'));
const reqSrc = fs.readFileSync(path.join(ROOT, 'docs/requirements/requirements.catalog.yaml'), 'utf8');

/* ── lifecycle field per requirement, straight out of the catalogue ───────── */
const lifecycle = new Map();
for (const m of reqSrc.matchAll(/- \{id: (REQ-[0-9.]+)[\s\S]*?\bstatus: ([a-z-]+)[\s\S]*?\}/g)) {
  lifecycle.set(m[1], m[2]);
}

/* ── titles, so the table is readable without opening the catalogue ───────── */
const titles = new Map();
for (const m of reqSrc.matchAll(/- \{id: (REQ-[0-9.]+)[\s\S]*?title: "([^"]*)"/g)) {
  titles.set(m[1], m[2]);
}

/**
 * Which files can be resolved for a requirement.
 * A requirement whose evidence names files that exist has SOMETHING built. That
 * is the strongest implementation claim data can support here; it is not a claim
 * of correctness, and the column says so.
 */
const evidenceFiles = (evidencePath) => {
  if (!evidencePath) return { total: 0, present: 0, missing: [] };
  const tokens = [...evidencePath.matchAll(/[A-Za-z0-9_./-]+\.(?:php|mjs|json|yaml|sh|md)/g)].map((m) => m[0]);
  const missing = tokens.filter((t) => !fs.existsSync(path.join(ROOT, t)));
  return { total: tokens.length, present: tokens.length - missing.length, missing };
};

/* ── out-of-scope reasons and their decision references, checked to exist ─── */
/*
 * A decision reference is accepted in either of the two forms this repository
 * actually uses:
 *   · a document path          — docs/OPEN_DECISIONS.md
 *   · a decision id in context — "Owner decision C-8", "CR-15-07 records ..."
 * Both are verified: the path must exist, and the id must be findable in one of
 * the decision documents. Accepting the id without checking it would let a
 * dangling reference satisfy §3 while proving nothing.
 */
const DECISION_DOCS = [
  'docs/FINAL_IMPLEMENTATION_DECISION_REGISTER.md',
  'docs/CRM_REVIEW_CLIENT_DECISIONS.md',
  'docs/CRM_REVIEW_INFRA_DECISIONS.md',
  'docs/CRM_REVIEW_DECISION_AUDIT.md',
  'docs/FILE_WORKSPACE_DECISION_REGISTER.md',
  'docs/FILE_WORKSPACE_OPEN_DECISIONS.md',
  'docs/OPEN_DECISIONS.md',
  'docs/requirements/mapping.yaml',
].filter((d) => fs.existsSync(path.join(ROOT, d)));

const decisionText = DECISION_DOCS.map((d) => fs.readFileSync(path.join(ROOT, d), 'utf8')).join('\n');

/** Returns the reference that justified the row, or null. */
const decisionReference = (text) => {
  const byPath = DECISION_DOCS.find((d) => text.includes(d));
  if (byPath) return byPath;
  /* a decision id must be both mentioned AND present in a decision register */
  for (const m of text.matchAll(/\b(C-[0-9]+|CR-[0-9]+-[0-9]+|OD-[0-9]+)\b/g)) {
    if (decisionText.includes(m[1])) return m[1];
  }
  return null;
};

const rows = [];
for (const r of map.requirements) {
  const id = r.requirementId;
  const ev = evidenceFiles(r.evidencePath);
  const life = lifecycle.get(id) || 'unknown';

  /* what the code axis can honestly say */
  let impl;
  if (r.verificationStatus === 'OUT_OF_SCOPE') impl = 'not built — out of scope';
  else if (ev.total === 0) impl = `lifecycle says ${life}; no file named as evidence`;
  else if (ev.present === 0) impl = `lifecycle says ${life}; NONE of the ${ev.total} named files exist`;
  else if (ev.present === ev.total) impl = `lifecycle says ${life}; all ${ev.total} named files exist`;
  else impl = `lifecycle says ${life}; ${ev.present}/${ev.total} named files exist`;

  rows.push({
    id,
    title: titles.get(id) || '',
    test: r.verificationStatus,
    impl,
    testIds: r.testIds.length,
    implemented: r.testIdsImplemented.length,
    suites: r.evidenceSuites.map((s) => s.suite),
    covered: r.coveredByTest,
    life,
    missingFiles: ev.missing,
  });
}

/* ── the invariants §3 states, asserted rather than assumed ──────────────── */
const problems = [];

for (const r of rows) {
  /* no fabricated test id: a "test id" must be in the executable plan */
  for (const t of map.requirements.find((x) => x.requirementId === r.id).testIds) {
    if (!fs.readFileSync(path.join(ROOT, 'docs/requirements/tests.catalog.yaml'), 'utf8').includes(t)) {
      problems.push(`${r.id}: test id ${t} is not in the executable plan`);
    }
  }
  /* no fabricated path */
  for (const m of r.missingFiles) problems.push(`${r.id}: evidence path ${m} does not exist`);
  /* out-of-scope needs a reason AND a decision reference */
  if (r.test === 'OUT_OF_SCOPE') {
    const entry = JSON.parse(fs.readFileSync(path.join(ROOT, 'tools/traceability-status.json'), 'utf8'))[r.id];
    const text = (entry || []).join(' ');
    const hasReason = text.length > 120;
    const ref = decisionReference(text);
    if (!hasReason) problems.push(`${r.id}: OUT_OF_SCOPE with no substantive reason`);
    if (!ref) problems.push(`${r.id}: OUT_OF_SCOPE with no resolvable decision reference`);
  }
}

const tally = {};
for (const r of rows) tally[r.test] = (tally[r.test] || 0) + 1;

const md = [];
md.push('| req | title | TEST axis | IMPLEMENTATION axis | ids declared | ids implemented | suites |');
md.push('|---|---|---|---|---:|---:|---|');
for (const r of rows) {
  md.push(`| \`${r.id}\` | ${r.title || '—'} | **${r.test}** | ${r.impl} | ${r.testIds} | ${r.implemented} | ${r.suites.join(', ') || '—'} |`);
}
md.push('');
md.push('| TEST axis | requirements |');
md.push('|---|---:|');
for (const k of Object.keys(tally).sort()) md.push(`| ${k} | ${tally[k]} |`);
md.push(`| **total** | **${rows.length}** |`);

if (problems.length) {
  console.error('MAPPING FAILS ITS OWN INVARIANTS:');
  for (const p of problems) console.error(`  ✗ ${p}`);
  process.exit(1);
}

if (process.argv.includes('--out')) {
  const i = process.argv.indexOf('--out');
  fs.writeFileSync(path.resolve(ROOT, process.argv[i + 1]), md.join('\n') + '\n');
}
console.log(md.join('\n'));
console.log(`\nall §3 invariants hold: no fabricated test id, no missing path, every OUT_OF_SCOPE carries a reason and a decision reference.`);
