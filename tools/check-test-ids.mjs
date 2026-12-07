#!/usr/bin/env node
/**
 * VIRA CRM — do the test ids the requirement catalogue names actually exist?
 *
 * WHY THIS EXISTS (§3 of the final directive)
 * -------------------------------------------
 * `docs/requirements/requirements.catalog.yaml` declares, for each requirement,
 * the test ids that are supposed to prove it. `docs/requirements/tests.catalog.yaml`
 * is the executable test plan. Nothing has ever compared the two.
 *
 * The consequence is the failure §3 names: a requirement can point at
 * `T-DAV-001` and read as tested, while no such test exists anywhere that can
 * run. `generate-traceability-map.mjs` already records the reverse direction
 * (`testIdsImplemented` is empty unless a suite declares the id), but the map
 * then presents the *declared* list as `testIds`, and a reader sees a named test
 * and concludes coverage.
 *
 * Two different failures are reported, because they call for different fixes:
 *
 *   PHANTOM   the id is declared, is absent from tests.catalog.yaml, AND no
 *             suite mentions it. Nothing anywhere can run it. This is the one
 *             §3 forbids: a fabricated test id.
 *
 * A third case is NOT a phantom and must not be reported as one: a declared
 * value that names a real test class on disk (`BackupRestoreTest` → 
 * tests/Feature/BackupRestoreTest.php). The catalogue field is a test PLAN, and
 * a class name in it is a naming inconsistency, not an invented test. It is
 * reported separately as CLASSNAME so nobody can say this tool overstates.
 *
 *   UNPLANNED the id is absent from tests.catalog.yaml but DOES appear in a
 *             suite's source. The test exists in code but was never written into
 *             the plan; the fix is to add a row to the plan, not to delete the
 *             reference.
 *
 * Exit codes: 0 = no phantoms and no collisions (an unplanned id is a warning,
 *                 not a failure — the suite is real, the plan is behind),
 *             1 = at least one phantom or at least one id collision.
 */

import fs from 'node:fs';
import path from 'node:path';

const ROOT = path.resolve(import.meta.dirname, '..');

const REQ_CAT = path.join(ROOT, 'docs/requirements/requirements.catalog.yaml');
const TEST_CAT = path.join(ROOT, 'docs/requirements/tests.catalog.yaml');
const CHECKS = path.join(ROOT, 'tools/checks');

const reqSrc = fs.readFileSync(REQ_CAT, 'utf8');
const testSrc = fs.readFileSync(TEST_CAT, 'utf8');

/* Declared test ids in the executable plan. */
/* Not every planned row is `T-` prefixed: BDM-01 and BK-11 were written that
 * way by their suites, and a plan row must be matchable by the id its suite
 * prints or the plan is decorative. */
const planned = new Set(
  [...testSrc.matchAll(/\{id:\s*([A-Za-z][A-Za-z0-9_.-]*)/g)].map((m) => m[1].replace(/,$/, '')),
);

/* Every id mentioned in any suite source — the "can something run it" question. */
const suiteSrc = fs.readdirSync(CHECKS)
  .filter((f) => /\.(mjs|php)$/.test(f))
  .map((f) => fs.readFileSync(path.join(CHECKS, f), 'utf8'))
  .join('\n');

/* Per-requirement declared ids, parsed the same way the map generator does. */
const declared = []; // { req, ids: string[] }
for (const m of reqSrc.matchAll(/- \{id:\s*(REQ-[0-9.]+)[\s\S]*?tests:\s*\[([^\]]*)\]/g)) {
  const ids = m[2].split(',').map((x) => x.trim().replace(/^['"]|['"]$/g, '')).filter(Boolean);
  declared.push({ req: m[1], ids });
}

/* Does `id` name an actual PHP test class shipped in tests/? */
const testFiles = [];
{
  const walk = (dir) => {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
      const p = path.join(dir, e.name);
      if (e.isDirectory()) walk(p);
      else if (/\.php$/.test(e.name)) testFiles.push(path.relative(ROOT, p));
    }
  };
  if (fs.existsSync(path.join(ROOT, 'tests'))) walk(path.join(ROOT, 'tests'));
}
const findTestClassFile = (id) =>
  testFiles.find((f) => path.basename(f, '.php') === id || path.basename(f, '.php').endsWith(id)) || null;

const phantom = [];
const unplanned = [];
const classNames = [];
let totalDeclared = 0;

for (const { req, ids } of declared) {
  for (const id of ids) {
    totalDeclared++;
    if (planned.has(id)) continue;
    if (suiteSrc.includes(id)) { unplanned.push({ req, id }); continue; }
    /* a real file on disk is a naming inconsistency, not a fabrication */
    const asFile = findTestClassFile(id);
    if (asFile) { classNames.push({ req, id, file: asFile }); continue; }
    phantom.push({ req, id });
  }
}

/* A phantom that is documented as a design-stage id is still a phantom: the
 * catalogue must not present it as a test of this product. The report explains
 * where such ids come from; this tool only refuses to let them pass silently. */
/*
 * Uniqueness, §3's other half. A test id is an identity: if two suites both
 * assert `T-RS-01` about different things, then "T-RS-01 passed" means nothing
 * and no traceability claim built on it can be trusted. This scan found 21 such
 * collisions (T-RS-* between route-smoke and reschedule, T-WI-* between
 * work-item-flow and work-item-report); they are fixed, and this keeps them
 * from coming back.
 */
const owners = new Map(); // id -> [files]
for (const f of fs.readdirSync(CHECKS).filter((x) => x.endsWith('.mjs'))) {
  const src = fs.readFileSync(path.join(CHECKS, f), 'utf8');
  for (const m of new Set([...src.matchAll(/check\(\s*['"]([A-Z][A-Z0-9_.-]*)['"]/g)].map((x) => x[1]))) {
    if (!owners.has(m)) owners.set(m, []);
    owners.get(m).push(f);
  }
}
const collisions = [...owners.entries()].filter(([, v]) => v.length > 1);

const lines = [];
if (collisions.length) {
  lines.push(`COLLISION — the same id is asserted by two suites (${collisions.length}):`);
  for (const [id, v] of collisions) lines.push(`  ✗ ${id}: ${v.join(', ')}`);
  lines.push('');
}
lines.push(`distinct test ids asserted by suites     : ${owners.size}`);
lines.push(`ids claimed by more than one suite      : ${collisions.length}`);
lines.push(`declared test ids across the requirement catalogue: ${totalDeclared}`);
lines.push(`present in the executable test plan     : ${totalDeclared - phantom.length - unplanned.length - classNames.length}`);
lines.push(`unplanned (in a suite, not in the plan) : ${unplanned.length}`);
lines.push(`class-name (a real file, not a T- id)   : ${classNames.length}`);
lines.push(`phantom   (nowhere at all)              : ${phantom.length}`);

if (unplanned.length) {
  lines.push('');
  lines.push('UNPLANNED — the code runs them, tests.catalog.yaml has no row:');
  for (const u of unplanned) lines.push(`  · ${u.req} → ${u.id}`);
}

if (classNames.length) {
  lines.push('');
  lines.push('CLASS-NAME — a real test file exists; the catalogue should carry its T- id:');
  for (const k of classNames) lines.push(`  · ${k.req} → ${k.id}  (${k.file})`);
}

if (phantom.length) {
  lines.push('');
  lines.push('PHANTOM — declared as proof, runnable nowhere:');
  for (const p of phantom) lines.push(`  ✗ ${p.req} → ${p.id}`);
}

const text = lines.join('\n');
console.log(text);

if (process.argv.includes('--json')) {
  const out = path.join(ROOT, 'tools/test-id-integrity.json');
  fs.writeFileSync(out, JSON.stringify({
    generatedAt: new Date().toISOString(),
    totalDeclared,
    distinctAssertedIds: owners.size,
    collisions,
    plannedCount: totalDeclared - phantom.length - unplanned.length - classNames.length,
    unplanned,
    classNames,
    phantom,
  }, null, 2) + '\n');
  console.log(`\nwrote ${path.relative(ROOT, out)}`);
}

/* A collision is as fatal as a phantom: both make a green id meaningless. */
process.exit(phantom.length || collisions.length ? 1 : 0);
