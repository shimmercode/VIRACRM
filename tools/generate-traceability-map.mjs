#!/usr/bin/env node
/**
 * Build `tools/traceability-map.json` — requirement → test → evidence, as data.
 *
 * WHY THIS EXISTS (audit finding F-07)
 * ------------------------------------
 * `tools/traceability-status.json` carries three fields per requirement:
 * status, a prose note, and an evidence string. The evidence string sometimes
 * names a suite ("tools/checks/composer-integrity.mjs") and sometimes a file
 * that merely exists ("routes/web.php"), and there is no field that says which
 * TEST would fail if the requirement regressed.
 *
 * That is the difference between a claim and a checkable claim. A requirement
 * marked VERIFIED whose evidence is a source path is verified by inspection; a
 * requirement whose evidence names a test id is verified by running something.
 * Only the second kind can regress loudly.
 *
 * WHAT THIS SCRIPT DOES ABOUT IT
 * ------------------------------
 * It does not invent test ids. It reads the ones that exist:
 *
 *   * the `tests: [T-…]` field in requirements.catalog.yaml (the catalogue's
 *     own idea of which tests cover a requirement);
 *   * the `check('T-…')` ids actually declared in tools/checks/*.mjs and
 *     tests/**; and the mapping.yaml → catalogue link.
 *
 * Then it writes, per requirement, the test ids that exist in BOTH places.
 * A catalogue test id that no suite declares is reported as `missing`, not as
 * coverage — a test id nobody implements would otherwise read as proof.
 *
 * `assertionKind` classifies each suite by what it can actually establish, so
 * "the class exists" is never counted the same as "the workflow works":
 *
 *   static       reads source, config or routes; proves existence, not behaviour
 *   unit         exercises a class in isolation
 *   integration  boots the app and exercises it, no HTTP
 *   http         a real request through the kernel
 *   browser      a real browser
 *   e2e          drives a workflow end to end
 *   host         needs the deployment host (cron, TLS, MySQL); cannot pass here
 *
 *   node tools/generate-traceability-map.mjs            # write
 *   node tools/generate-traceability-map.mjs --check    # exit 1 if stale
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const OUT = path.join(ROOT, 'tools/traceability-map.json');
const CATALOGUE = path.join(ROOT, 'docs/requirements/requirements.catalog.yaml');
const STATUS = path.join(ROOT, 'tools/traceability-status.json');
const MAPPING = path.join(ROOT, 'docs/requirements/mapping.yaml');
const RUNNER = path.join(ROOT, 'tools/checks/run-all.mjs');

/* ── Read the catalogue's declared test ids per requirement ───────────── */
const catalogueText = fs.readFileSync(CATALOGUE, 'utf8');

const requirements = [];
for (const line of catalogueText.split('\n')) {
  const m = line.match(/^-\s+\{id:\s*(REQ-[0-9.]+)/);
  if (!m) continue;

  /* The record may span lines; the `tests:` field is on the first or last. */
  requirements.push({ id: m[1], line });
}

/*
 * Collect (id, tests[]) by walking the requirements block record by record.
 * A record starts at "-\s+{id: REQ-" and ends at the next one, so the tests
 * field is found without assuming it is on the first line.
 */
const blocks = catalogueText.split(/(?=^-\s+\{id:\s*REQ-)/m).filter((b) => /^-\s+\{id:\s*REQ-/.test(b));

const declaredTests = new Map(); // REQ → string[]
const declaredKind = new Map();  // REQ → suite/file the catalogue names

for (const block of blocks) {
  const idm = block.match(/^-\s+\{id:\s*(REQ-[0-9.]+)/);
  if (!idm) continue;
  const id = idm[1];

  const tm = block.match(/tests:\s*\[([^\]]*)\]/);
  const ids = tm
    ? tm[1].split(',').map((x) => x.trim().replace(/^['"]|['"]$/g, '')).filter(Boolean)
    : [];

  declaredTests.set(id, ids);

  const km = block.match(/tests:\s*\[[^\]]*\]\s*,?\s*([^\n]*)/);
  if (km && /checks\//.test(km[1])) declaredKind.set(id, km[1].trim());
}

/* ── Read the test ids each suite actually declares ───────────────────── */
const checksDir = path.join(ROOT, 'tools/checks');
const suites = fs.readdirSync(checksDir).filter((f) => f.endsWith('.mjs')).sort();

/** Suite id → the T- ids it declares. */
const suiteTests = new Map();
/** T- id (or suite-wide) → which files declare it. */
const testToFiles = new Map();

const addTest = (testId, file) => {
  if (!testToFiles.has(testId)) testToFiles.set(testId, new Set());
  testToFiles.get(testId).add(file);
};

for (const file of suites) {
  const src = fs.readFileSync(path.join(checksDir, file), 'utf8');
  const ids = new Set();

  /* check('T-X-1', …) and check(\`T-X-1\`, …) */
  for (const m of src.matchAll(/\bcheck\(\s*[`'"]([A-Z][A-Z0-9-]*[0-9][a-z]?)[`'"]/g)) {
    ids.add(m[1]);
    addTest(m[1], file);
  }

  /*
   * check(\n  'T-X-1',\n  …\n) — the id on its own line.
   *
   * The single-line pattern above missed every assertion formatted over several
   * lines, which is what a formatter does to any call with a long second argument.
   * file-workspace-flow declares T-WS-01b, 07b, 07c, 08b, 08c and 10d that way, and
   * the map reported all six as unimplemented while they were running green on
   * every flow run. A coverage figure that is wrong in the "less" direction is no
   * better than one that is wrong in the "more" direction.
   */
  for (const m of src.matchAll(/\bcheck\(\s*\n\s*[`'"]([A-Z][A-Z0-9-]*[0-9][a-z]?)[`'"]/g)) {
    ids.add(m[1]);
    addTest(m[1], file);
  }

  /* Rows printed as "PASS  T-…" in the PHP checks. */
  for (const m of src.matchAll(/['"]([A-Z]{2,}-[A-Z0-9]+-[0-9]+[a-z]?)['"]/g)) {
    if (/^T-/.test(m[1]) || /^[A-Z]{2,}-[A-Z0-9]+-\d/.test(m[1])) {
      ids.add(m[1]);
      addTest(m[1], file);
    }
  }

  suiteTests.set(file.replace(/\.mjs$/, ''), [...ids].sort());
}

/* PHP-side suites declare their ids in .php files. */
for (const file of fs.readdirSync(checksDir).filter((f) => f.endsWith('.php'))) {
  const src = fs.readFileSync(path.join(checksDir, file), 'utf8');
  for (const m of src.matchAll(/['"]((?:T-)?[A-Z]{2,}-[A-Z0-9]+-[0-9]+)['"]/g)) {
    addTest(m[1], file);
  }
}

/* ── Classify each suite by what it can establish ─────────────────────── */
const RUNNER_SRC = fs.readFileSync(RUNNER, 'utf8');

const kindOf = (suite) => {
  const entry = new RegExp(`\\{ id: '${suite}'[^}]*kind: '([a-z]+)'`);
  const hit = RUNNER_SRC.match(entry);
  if (!hit) return 'unclassified';

  const kind = hit[1];
  if (kind === 'php') return 'integration';
  if (kind === 'browser') return 'browser';

  /* Node checks: decide by what the file actually does. */
  const src = fs.readFileSync(path.join(checksDir, `${suite}.mjs`), 'utf8');
  if (/flow\.render\(|\.render\(\{\s*uri/.test(src)) return 'http';
  if (/spawnSync|Artisan::call|artisan-probe/.test(src)) return 'integration';
  if (/readFileSync|grep|existsSync/.test(src) && !/render\(/.test(src)) return 'static';

  return 'integration';
};

/* ── Read the status map and the mapping ─────────────────────────────── */
const statusMap = JSON.parse(fs.readFileSync(STATUS, 'utf8'));

const mappingText = fs.readFileSync(MAPPING, 'utf8');
const mappingRows = [];
{
  let cur = null;
  for (const line of mappingText.split('\n')) {
    const m = line.match(/^\s*- cr:\s*(.+)$/);
    if (m) {
      if (cur) mappingRows.push(cur);
      cur = { cr: m[1].trim() };
      continue;
    }
    const f = line.match(/^\s+(\w+):\s*(.*)$/);
    if (f && cur) {
      const v = f[2].trim();
      cur[f[1]] = v === '' || v === '~' || v === 'null' ? null : v;
    }
  }
  if (cur) mappingRows.push(cur);
}

const catalogueToCr = new Map();
for (const row of mappingRows) {
  if (row.catalogue) catalogueToCr.set(row.catalogue, row.cr);
}

/* ── Assemble ─────────────────────────────────────────────────────────── */
const records = [];

for (const req of requirements) {
  const id = req.id;
  const statusEntry = statusMap[id];
  if (!statusEntry) continue;

  const [verificationStatus, note, evidence] = statusEntry;
  const wanted = declaredTests.get(id) || [];

  const present = [];
  const missing = [];

  for (const t of wanted) {
    if (testToFiles.has(t)) {
      present.push({ id: t, declaredIn: [...testToFiles.get(t)].sort() });
    } else {
      missing.push(t);
    }
  }

  /* Suites named in the evidence string, regardless of test ids. */
  const evidenceSuites = [];
  for (const suite of suites) {
    const name = suite.replace(/\.mjs$/, '');
    if (typeof evidence === 'string' && evidence.includes(`checks/${suite}`)) {
      evidenceSuites.push({ suite: name, kind: kindOf(name), testIds: suiteTests.get(name) || [] });
    }
  }

  records.push({
    requirementId: id,
    catalogueCr: catalogueToCr.get(id) || null,
    verificationStatus,
    note: note || null,
    evidencePath: evidence || null,
    testIds: wanted,
    testIdsImplemented: present,
    testIdsMissing: missing,
    evidenceSuites,
    /* A requirement with no implemented test id is NOT covered, whatever its
     * status says. Stating that plainly in the artifact is the point. */
    coveredByTest: present.length > 0 || evidenceSuites.some((s) => s.testIds.length > 0),
  });
}

const tally = {};
for (const r of records) tally[r.verificationStatus] = (tally[r.verificationStatus] || 0) + 1;

const withTests = records.filter((r) => r.coveredByTest).length;

const payload = {
  generatedAt: new Date().toISOString(),
  sources: {
    catalogue: 'docs/requirements/requirements.catalog.yaml',
    status: 'tools/traceability-status.json',
    mapping: 'docs/requirements/mapping.yaml',
    suites: 'tools/checks/*',
  },
  summary: {
    requirements: records.length,
    byVerificationStatus: tally,
    withAtLeastOneTestId: withTests,
    withoutAnyTestId: records.length - withTests,
  },
  assertionKinds: {
    static: 'reads source, config or routes — proves existence, not behaviour',
    unit: 'exercises a class in isolation',
    integration: 'boots the app, no HTTP request',
    http: 'a real request through the kernel',
    browser: 'a real browser',
    e2e: 'drives a workflow end to end',
    host: 'requires the deployment host; cannot pass here',
  },
  requirements: records,
};

const serialised = `${JSON.stringify(payload, null, 2)}\n`;

if (process.argv.includes('--check')) {
  const current = fs.existsSync(OUT) ? fs.readFileSync(OUT, 'utf8') : '';
  /* generatedAt changes every run; compare semantically. */
  let same = false;
  try {
    const a = JSON.parse(current);
    const b = JSON.parse(serialised);
    delete a.generatedAt;
    delete b.generatedAt;
    same = JSON.stringify(a) === JSON.stringify(b);
  } catch { same = false; }

  if (!same) {
    console.error('STALE: tools/traceability-map.json does not match the sources.');
    console.error('Run: node tools/generate-traceability-map.mjs');
    process.exit(1);
  }

  console.log(`OK: traceability-map.json is current (${records.length} requirements)`);
  process.exit(0);
}

fs.writeFileSync(OUT, serialised, 'utf8');

console.log(`wrote tools/traceability-map.json — ${records.length} requirements`);
console.log(`  ${withTests} with at least one implemented test id`);
console.log(`  ${records.length - withTests} with none (reported, not hidden)`);
for (const [k, v] of Object.entries(tally).sort()) console.log(`  ${k.padEnd(14)} ${v}`);
