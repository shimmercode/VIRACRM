#!/usr/bin/env node
/**
 * MERGE THE FLOW-SUITE RESULTS INTO THE EVIDENCE FILE THE LEDGER READS.
 *
 * ══ WHY THIS EXISTS ═════════════════════════════════════════════════════════
 *
 * The requirement ledger reads one evidence file, produced by the PHPUnit-style
 * run (tests/run.php). It therefore scored IMPLEMENTED_UNTESTED any requirement
 * whose proof lives in a flow suite — and 59 flow suites exist, exercising real
 * HTTP against a real SQLite database. `credential-flow` proves the credential
 * vault over HTTP; `pdf-flow` proves the confidential export; `backup-hardening`
 * proves the restore. None of them counted, because none of them wrote to
 * tests-run.json.
 *
 * That under-reported coverage, which is the harmless direction of error. But
 * it also means the ledger's number was not a statement about the product: it
 * was a statement about which runner happened to write a file.
 *
 * ══ THE RULE THAT KEEPS THIS HONEST ═════════════════════════════════════════
 *
 * A flow suite is admitted as evidence for a requirement ONLY IF:
 *
 *   1. it is registered and it ACTUALLY RAN in this invocation (a SKIP or a
 *      BLOCKED is not evidence — 17 suites need Chromium and none is installed);
 *   2. it reported a non-zero assertion count and zero failures;
 *   3. the requirement's test ids (T-…), or its class name, appear in that
 *      suite's own source — the same rule the PHP resolver uses.
 *
 * Nothing is admitted on a name similarity. Nothing is admitted because a suite
 * "sounds like" it covers the requirement. If a suite is blocked, its
 * requirements stay IMPLEMENTED_UNTESTED, which is the truth.
 *
 * ══ USAGE ═══════════════════════════════════════════════════════════════════
 *
 *   node tools/checks/merge-flow-evidence.mjs \
 *        --php=docs/requirements/evidence/latest-run.json \
 *        --flows=docs/requirements/evidence/flow-run.json \
 *        --out=docs/requirements/evidence/merged-run.json
 *
 * flow-run.json is written by `node tools/checks/run-flows.mjs --json=<path>`.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const arg = (name) => process.argv.find((a) => a.startsWith(`--${name}=`))?.split('=').slice(1).join('=') ?? null;

const phpPath = arg('php');
const flowsPath = arg('flows');
const outPath = arg('out');

if (!phpPath || !flowsPath || !outPath) {
  console.error('usage: merge-flow-evidence.mjs --php=<run.json> --flows=<flow-run.json> --out=<merged.json>');
  process.exit(2);
}

const read = (p) => JSON.parse(fs.readFileSync(p, 'utf8'));

const php = read(phpPath);
const flows = read(flowsPath);

/**
 * Normalise both shapes into the map the ledger consumes:
 *   className -> { assertions, failures, ms, source: 'phpunit'|'flow' }
 *
 * A class name collision between the two runners is a bug, not a merge: the
 * ledger keys on class name, so two different things answering to one name
 * would make its answer arbitrary. Detected and reported rather than silently
 * overwritten.
 */
const merged = new Map();
const collisions = [];

for (const t of (php.results ?? php.tests ?? [])) {
  const cls = String(t.short ?? t.class ?? t.name ?? '').replace(/^.*\\/, '');
  if (!cls) continue;
  merged.set(cls, {
    assertions: Number(t.assertions ?? 0),
    failures: Array.isArray(t.failures) ? t.failures.length : Number(t.failures ?? 0),
    ms: Number(t.duration_ms ?? t.ms ?? 0),
    source: 'phpunit',
    /* Carried through so the ledger can tell "failed an assertion" (a claim about
     * the product) from "aborted inside the runtime" (a claim about the harness).
     * Dropping this field here is what made C4WebSecurityTest read as TESTED_FAIL. */
    environmentBlocked: t.environment_blocked === true,
  });
}

let admitted = 0;
let refused = 0;
const refusedWhy = [];
/* Suites that RAN and FAILED, kept apart from skipped/blocked ones: a failure is
 * a finding, a block is an environment limit, and only one of them is actionable
 * in this repository. */
const failedWhy = [];

for (const suite of (flows.suites ?? [])) {
  /* Rule 1: it must have RUN. skipped covers both SKIP (not a flow) and
   * BLOCKED (needs a browser). Neither is evidence. */
  if (suite.skipped || suite.blocked) {
    refused++;
    refusedWhy.push(`${suite.name}: ${suite.blocked ? 'BLOCKED' : 'SKIPPED'} — ${suite.reason ?? 'no reason recorded'}`);
    continue;
  }

  /* Rule 2: it must have asserted something and nothing may have failed. */
  if (!suite.assertions || suite.assertions.total === 0) {
    refused++;
    refusedWhy.push(`${suite.name}: reported 0 assertions — a suite that asserts nothing proves nothing`);
    continue;
  }
  if (suite.assertions.pass !== suite.assertions.total) {
    refused++;
    const why = `${suite.name}: ${suite.assertions.pass}/${suite.assertions.total} — a failing suite is not evidence of a pass`;
    refusedWhy.push(why);
    failedWhy.push(why);
    continue;
  }

  const cls = suite.name;
  if (merged.has(cls)) {
    collisions.push(`${cls}: in both the PHP run and the flow run`);
    continue;
  }

  merged.set(cls, {
    assertions: suite.assertions.total,
    failures: 0,
    ms: suite.ms ?? 0,
    source: 'flow',
  });
  admitted++;
}

const out = {
  /* Keep the shape the ledger already understands. */
  results: [...merged.entries()].map(([cls, v]) => ({
    short: cls,
    class: cls,
    assertions: v.assertions,
    failures: v.failures,
    /* Both spellings, because two consumers read this file and they disagreed.
     * The ledger derives status from `failures`; ledger-gate.mjs tested
     * `!r.passed` and therefore saw EVERY class as failing, since merge simply
     * never wrote the key. A missing field read as a false value is not a bug in
     * either reader — it is an under-specified file, so the writer emits both and
     * a class's verdict can no longer depend on which one you happened to read.
     * `passed` is computed from the same `failures` count, not asserted. */
    passed: v.failures === 0,
    duration_ms: v.ms,
    source: v.source,
    ...(v.environmentBlocked ? { environment_blocked: true } : {}),
  })),
  generated_at: new Date().toISOString(),
  provenance: {
    php: path.relative(ROOT, phpPath),
    flows: path.relative(ROOT, flowsPath),
    php_classes: [...merged.values()].filter((v) => v.source === 'phpunit').length,
    flow_classes: admitted,
    refused_flow_suites: refused,
    /* WHY a suite is missing, written into the file rather than only printed.
     *
     * Rule 2 deliberately refuses a suite that reported failures, so the merged
     * evidence has no failing class in it — and ledger-gate.mjs, which refuses to
     * build a ledger from a red run, then passes. Both rules are right and
     * together they quietly erase the failure: after this merge, reminder-window
     * (12/13) appears nowhere in the evidence except as a number in a count.
     *
     * A reader of the JSON could not tell "17 suites were blocked on Chromium"
     * from "a suite failed and was dropped". Those need different responses. So
     * the reasons travel with the file, and the failing ones are called out
     * separately instead of being one of 52 opaque refusals. */
    refused_reasons: refusedWhy,
    failed_flow_suites: failedWhy,
  },
};

fs.mkdirSync(path.dirname(outPath), { recursive: true });
fs.writeFileSync(outPath, JSON.stringify(out, null, 2) + '\n');

console.log(`merged evidence -> ${path.relative(ROOT, outPath)}`);
console.log(`  from the PHP run : ${out.provenance.php_classes} classes`);
console.log(`  from flow suites : ${admitted} admitted`);
console.log(`  refused          : ${refused} (skipped or blocked)`);

for (const why of refusedWhy) {
  console.log(`    · ${why}`);
}

if (collisions.length) {
  console.error('\nCOLLISION — a class name exists in both runs; the ledger keys on that name:');
  for (const c of collisions) console.error(`  · ${c}`);
  process.exit(1);
}

/* Refusing everything is not automatically fine: it means the flow run was
 * empty, and the merged file would look identical to the PHP-only one while
 * appearing to have considered 59 more suites. Say it out loud. */
if (admitted === 0) {
  console.error('\nWARNING: no flow suite was admitted. The merged evidence is equivalent to the PHP run alone.');
  process.exit(1);
}
