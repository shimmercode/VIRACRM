#!/usr/bin/env node
/**
 * LEDGER GATE — the requirement ledger must match the evidence it claims.
 *
 * ══ THE FAILURE THIS PREVENTS ════════════════════════════════════════════════
 *
 * A generated ledger is only honest while it is regenerated. The moment code
 * changes and nobody regenerates, `REQUIREMENT_LEDGER.yaml` becomes a document
 * that says TESTED_PASS about a test that no longer exists — which is precisely
 * the class of stale claim this whole exercise replaces.
 *
 * So the ledger records, in its own header, the fingerprint of the evidence run
 * it was built from. This gate rebuilds the ledger in memory from the current
 * evidence and fails if the committed file differs. Regenerating is one command;
 * forgetting to is a red gate.
 *
 * It also asserts the numbers are internally consistent, because a ledger whose
 * header says 18 TESTED_PASS while its body contains 31 is worse than no ledger:
 * it is a document nobody can trust twice.
 *
 * Usage:
 *   node tools/checks/ledger-gate.mjs            # verify committed ledger
 *   node tools/checks/ledger-gate.mjs --fix      # regenerate it
 */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const HERE = path.dirname(fileURLToPath(import.meta.url));
const ROOT = path.join(HERE, '..', '..');

const LEDGER = path.join(ROOT, 'docs/requirements/REQUIREMENT_LEDGER.yaml');
const EVIDENCE = path.join(ROOT, 'docs/requirements/evidence/latest-run.json');
const BUILDER = path.join(ROOT, 'tools/checks/build-requirement-ledger.mjs');

let failures = 0;
let checks = 0;

function check(ok, label, detail = '') {
  checks++;
  if (!ok) failures++;
  console.log(`  ${ok ? 'ok  ' : 'FAIL'}  ${label}${detail ? `  [${detail}]` : ''}`);
}

/* ── 1. both files exist ─────────────────────────────────────────────────── */
check(fs.existsSync(EVIDENCE), 'the evidence run is committed', path.relative(ROOT, EVIDENCE));
check(fs.existsSync(LEDGER), 'the ledger is committed', path.relative(ROOT, LEDGER));

if (!fs.existsSync(EVIDENCE) || !fs.existsSync(LEDGER)) {
  console.log(`\nassertions: ${checks} | failures: ${failures} | FAIL`);
  process.exit(1);
}

const evidence = JSON.parse(fs.readFileSync(EVIDENCE, 'utf8'));
const committed = fs.readFileSync(LEDGER, 'utf8');

/* ── 2. the evidence itself must be a passing run ────────────────────────── */
const results = evidence.results ?? [];
const failedClasses = results.filter((r) => !r.passed);

/* A failed flow suite is EXCLUDED from `results` by merge-flow-evidence.mjs, so
 * it cannot appear in failedClasses however red it was. Checking only `results`
 * therefore turned this gate into the thing it was written to prevent: the merge
 * dropped reminder-window (12/13), the merged file had no failing class, and the
 * gate reported PASS over evidence that no longer mentioned the failure.
 *
 * The exclusion is correct — a failing suite must not be counted as proof — but
 * it has to stay visible. merge now writes the reasons into provenance, and the
 * gate reads them. A red suite fails the gate whether it was excluded from the
 * ledger or carried into it. */
const failedSuites = evidence.provenance?.failed_flow_suites ?? [];

check(results.length > 0, 'the evidence run contains test classes', String(results.length));
check(
  failedSuites.length === 0,
  'no flow suite failed and was excluded from the evidence',
  failedSuites.length ? failedSuites.join(' | ') : 'none'
);
check(
  failedClasses.length === 0,
  'the evidence run has no failing class',
  failedClasses.length ? failedClasses.map((r) => r.short).join(', ') : 'clean'
);

if (failedClasses.length > 0 || failedSuites.length > 0) {
  /* A ledger built from a red run would mark requirements TESTED_FAIL, which is
   * correct — but committing that as the release ledger is not, so the gate
   * refuses rather than producing a plausible-looking document. */
  console.log('\n  refusing: regenerate the evidence from a green run first');
  console.log(`\nassertions: ${checks} | failures: ${failures} | FAIL`);
  process.exit(1);
}

/* ── 3. header must agree with body ─────────────────────────────────────── */
const bodyStatuses = {};
for (const m of committed.matchAll(/^    status: ([A-Z_]+)$/gm)) {
  bodyStatuses[m[1]] = (bodyStatuses[m[1]] ?? 0) + 1;
}

const headerMatch = committed.match(/^  by_status:\n((?:    [A-Z_]+: \d+\n)+)/m);
const headerStatuses = {};
if (headerMatch) {
  for (const m of headerMatch[1].matchAll(/^    ([A-Z_]+): (\d+)$/gm)) {
    headerStatuses[m[1]] = Number(m[2]);
  }
}

check(
  Object.keys(headerStatuses).length > 0,
  'the ledger header carries a status roll-up'
);

const statusKeys = new Set([...Object.keys(headerStatuses), ...Object.keys(bodyStatuses)]);
const mismatched = [...statusKeys].filter((k) => (headerStatuses[k] ?? 0) !== (bodyStatuses[k] ?? 0));

check(
  mismatched.length === 0,
  'the header counts match the body exactly',
  mismatched.length ? mismatched.map((k) => `${k}: header=${headerStatuses[k] ?? 0} body=${bodyStatuses[k] ?? 0}`).join('; ') : 'consistent'
);

/* ── 4. the ledger must be exactly what the builder produces now ─────────── */

/* The `generated_at` timestamp changes on every build and says nothing about the
 * product, so it is stripped before comparing -- otherwise this gate would fail
 * every time, and a gate that always fails is a gate people learn to skip. */
const strip = (s) => s.replace(/^  generated_at: .*$/m, '  generated_at: <stripped>');

const committedNormalised = strip(committed);
const scratch = path.join(os.tmpdir(), `ledger-rebuild-${process.pid}.yaml`);

let buildError = null;

try {
  execFileSync(process.execPath, [BUILDER, `--evidence=${EVIDENCE}`, `--out=${scratch}`], {
    stdio: 'pipe',
    env: { ...process.env },
  });
} catch (e) {
  buildError = String(e.stderr ?? e.message).slice(0, 400);
}

const rebuilt = fs.existsSync(scratch) ? strip(fs.readFileSync(scratch, 'utf8')) : null;

if (fs.existsSync(scratch)) fs.unlinkSync(scratch);

check(buildError === null, 'the builder runs cleanly', buildError ?? 'ok');
check(rebuilt !== null, 'the builder produced a ledger');

if (rebuilt !== null) {
  if (rebuilt === committedNormalised) {
    check(true, 'the committed ledger is exactly what the current evidence produces');
  } else {
    /* Say WHERE it differs, not just that it does — a diff of 97 records is
     * useless, the first differing requirement is not. */
    const a = committedNormalised.split('\n');
    const b = rebuilt.split('\n');
    let firstDiff = 0;
    while (firstDiff < Math.min(a.length, b.length) && a[firstDiff] === b[firstDiff]) firstDiff++;

    check(
      false,
      'the committed ledger is exactly what the current evidence produces',
      `first difference at line ${firstDiff + 1}: committed=${JSON.stringify((a[firstDiff] ?? '').trim())} rebuilt=${JSON.stringify((b[firstDiff] ?? '').trim())}`
    );

    console.log('        regenerate with: node tools/checks/build-requirement-ledger.mjs ' +
      '--evidence=docs/requirements/evidence/latest-run.json --write');
  }
}

/* ── 5. no requirement may be TESTED_PASS without a named test ───────────── */
const records = committed.split(/^  - id: /m).slice(1);
const badPass = [];

for (const rec of records) {
  const id = rec.split('\n')[0].trim();
  const status = rec.match(/^    status: ([A-Z_]+)$/m)?.[1];
  const tests = rec.match(/^    tests: \[(.*?)\]$/m)?.[1] ?? '';
  const why = rec.match(/^    evidence: (".*")$/m)?.[1] ?? '';

  if (status !== 'TESTED_PASS') continue;

  /* A TESTED_PASS must name what passed. An empty test list plus a TESTED_PASS
   * is the exact claim this ledger exists to make impossible. */
  if (tests.trim() === '' || !why.includes('passed:')) {
    badPass.push(id);
  }
}

check(
  badPass.length === 0,
  'every TESTED_PASS names the evidence that passed',
  badPass.length ? badPass.join(', ') : `${records.filter((r) => /^    status: TESTED_PASS$/m.test(r)).length} requirements`
);

/* ── 6. the traceability numbers are present and plausible ──────────────── */
const traceMap = committed.match(/^  catalogue_ids_with_test_source: (\d+)$/m);
const traceTotal = committed.match(/^  catalogue_ids_named: (\d+)$/m);

check(traceTotal !== null, 'the ledger reports how many test-ids the catalogue names');
check(traceMap !== null, 'and how many of them map to real test source');

if (traceMap && traceTotal) {
  check(
    Number(traceMap[1]) <= Number(traceTotal[1]),
    'the mapped count cannot exceed the named count',
    `${traceMap[1]}/${traceTotal[1]}`
  );
}

/* ── summary ─────────────────────────────────────────────────────────────── */
const pass = bodyStatuses.TESTED_PASS ?? 0;
const total = records.length;

console.log('');
console.log(`  ledger        : ${total} requirements`);
console.log(`  tested pass   : ${pass} (${((pass / total) * 100).toFixed(1)}% of requirements)`);
console.log(`  traceability  : ${traceMap?.[1] ?? '?'}/${traceTotal?.[1] ?? '?'} catalogue test-ids map to test source`);

console.log();
console.log(`assertions: ${checks} | failures: ${failures} | ${failures === 0 ? 'PASS' : 'FAIL'}`);
process.exit(failures === 0 ? 0 : 1);
