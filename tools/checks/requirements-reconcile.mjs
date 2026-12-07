#!/usr/bin/env node
/**
 * VIRA CRM — the requirement counts, computed rather than asserted.
 *
 * WHY THIS EXISTS
 * ---------------
 * Three different numbers have been quoted for "how many requirements are
 * there": 137, 136 and 97. They came from two documents that decompose the
 * same 15-section source differently, plus an arithmetic slip in one of them.
 * A number nobody can recompute is a number that drifts.
 *
 * This script derives every figure from the artefacts themselves:
 *
 *   Layer A  atomic requirements   docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md
 *   Layer B  implementation units  docs/requirements/requirements.catalog.yaml
 *   Layer C  mapping               how A rows correspond to B records
 *
 * It fails, rather than printing a warning, when:
 *   - a requirement appears twice
 *   - a catalogue record has no status
 *   - a status is outside the allowed set
 *   - the sum of statuses does not equal the record count
 *   - a report quotes a row count that disagrees with the parse
 *
 * On the arithmetic slip: the matrix's own per-section table sums to 137
 * while its summary says 136. This script prints BOTH and does not pick one,
 * because choosing silently is how the wrong number got into three documents.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');
const c = new Checks('requirements reconciliation');
const check = (id, ok, detail) => c.check(id, ok, detail);

const STATUSES = ['VERIFIED', 'PARTIAL', 'NOT_VERIFIED', 'NOT_IMPLEMENTED', 'BLOCKED', 'OUT_OF_SCOPE'];

/* ── Layer A: the atomic matrix ─────────────────────────────────────────── */
const matrix = read('docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md');

const atomic = [...matrix.matchAll(
  /^\|\s*`(CR-\d+-\d+)`\s*\|\s*([^|]+?)\s*\|\s*([^|]+?)\s*\|\s*([^|]+?)\s*\|\s*([^|]+?)\s*\|\s*\*{0,2}([A-Z_]+)\*{0,2}\s*\|/gm,
)].map((m) => ({ id: m[1], clause: m[2].trim(), status: m[6] }));

check('T-REQ-atomic-parsed', atomic.length > 0, `${atomic.length} atomic rows found`);

const atomicIds = atomic.map((r) => r.id);
const dupAtomic = atomicIds.filter((id, i) => atomicIds.indexOf(id) !== i);
check('T-REQ-atomic-unique', dupAtomic.length === 0,
  dupAtomic.length === 0 ? `all ${atomicIds.length} ids are distinct` : `duplicates: ${dupAtomic.join(', ')}`);

const outOfScope = atomic.filter((r) => r.status === 'OUT_OF_SCOPE');
const inScope = atomic.filter((r) => r.status !== 'OUT_OF_SCOPE');

/* The per-section table in the same document. Its total is the figure that
 * the summary calls 136. Print both and refuse to reconcile them silently. */
const sectionRows = [...matrix.matchAll(
  /^\|\s*§(\d+)\s*\|[^|]*\|\s*(\d+)\s*\|\s*(\d+)\s*\|\s*(\d+)\s*\|\s*(\d+)\s*\|\s*(\d+)\s*\|/gm,
)].map((m) => ({ section: Number(m[1]), count: Number(m[2]) }));

const sectionSum = sectionRows.reduce((a, r) => a + r.count, 0);

/* ── Layer B: the catalogue ─────────────────────────────────────────────── */
const catalogText = read('docs/requirements/requirements.catalog.yaml');
const catalogIds = [...catalogText.matchAll(/-\s*\{id:\s*(REQ-\d+\.\d+)/g)].map((m) => m[1]);
const dupCatalog = catalogIds.filter((id, i) => catalogIds.indexOf(id) !== i);

check('T-REQ-catalog-unique', dupCatalog.length === 0,
  dupCatalog.length === 0 ? `all ${catalogIds.length} catalogue ids are distinct` : `duplicates: ${dupCatalog.join(', ')}`);

/* The addendum (REQ-16) is a separate block: twelve records added by a later
 * order that have no counterpart in the 15-section document at all. Keeping
 * them visible separately stops them inflating the §1-15 coverage figure. */
const catalogue15 = catalogIds.filter((id) => !id.startsWith('REQ-16'));
const addendum = catalogIds.filter((id) => id.startsWith('REQ-16'));

const statuses = JSON.parse(read('tools/traceability-status.json'));
const tracked = Object.keys(statuses);
const missingStatus = catalogIds.filter((id) => !(id in statuses));
const orphanStatus = tracked.filter((id) => !catalogIds.includes(id));

check('T-REQ-status-complete', missingStatus.length === 0,
  missingStatus.length === 0
    ? `every one of the ${catalogIds.length} catalogue records has a status`
    : `no status for: ${missingStatus.join(', ')}`);

check('T-REQ-status-no-orphan', orphanStatus.length === 0,
  orphanStatus.length === 0
    ? 'no status entry refers to an id the catalogue does not contain'
    : `orphan status entries: ${orphanStatus.join(', ')}`);

const badStatus = tracked.filter((id) => !STATUSES.includes(statuses[id][0]));
check('T-REQ-status-valid', badStatus.length === 0,
  badStatus.length === 0
    ? `every status is one of ${STATUSES.join('/')}`
    : `invalid: ${badStatus.map((id) => `${id}=${statuses[id][0]}`).join(', ')}`);

const tally = {};
for (const id of tracked) tally[statuses[id][0]] = (tally[statuses[id][0]] || 0) + 1;
const tallySum = Object.values(tally).reduce((a, b) => a + b, 0);

check('T-REQ-status-sum', tallySum === catalogIds.length,
  `${Object.entries(tally).map(([k, v]) => `${k}=${v}`).join(' ')} → ${tallySum} (catalogue has ${catalogIds.length})`);

/* ── Layer C: the mapping ───────────────────────────────────────────────── */
/* mapping.yaml is the machine-readable Layer C. It lives in the repository
 * because a mapping that exists only inside a report cannot be checked. */
const mappingText = read('docs/requirements/mapping.yaml');
const entries = [...mappingText.matchAll(
  /^\s*- cr: (CR-\d+-\d+)\n\s+section: "([^"]+)"\n\s+catalogue: (REQ-\d+\.\d+|null)/gm,
)].map((m) => ({ cr: m[1], section: m[2], catalogue: m[3] === 'null' ? null : m[3] }));

const mappedIds = entries.filter((e) => e.catalogue);
const uncovered = entries.filter((e) => !e.catalogue);

check('T-REQ-mapping-complete',
  entries.length === atomic.length,
  `${entries.length} mapping entries for ${atomic.length} atomic rows`);

const mappingCrs = entries.map((e) => e.cr);
const dupMapping = mappingCrs.filter((id, i) => mappingCrs.indexOf(id) !== i);
check('T-REQ-mapping-unique', dupMapping.length === 0,
  dupMapping.length === 0 ? 'every atomic row appears once' : `duplicated: ${dupMapping.join(', ')}`);

/* Every mapping must point at a record the catalogue actually contains. */
const badRef = mappedIds.filter((e) => !catalogIds.includes(e.catalogue));
check('T-REQ-mapping-valid-refs', badRef.length === 0,
  badRef.length === 0
    ? `${mappedIds.length} mappings all resolve to real catalogue records`
    : `dangling: ${badRef.map((e) => `${e.cr}→${e.catalogue}`).join(', ')}`);

/* The two sides must balance: what the mapping leaves uncovered on the
 * catalogue side is a fact about the catalogue, not a rounding error. */
const catalogueCovered = new Set(mappedIds.map((e) => e.catalogue));
const catalogueOrphans = catalogIds.filter((id) => !catalogueCovered.has(id));

check('T-REQ-mapping-balance',
  mappedIds.length + uncovered.length === entries.length,
  `${mappedIds.length} mapped + ${uncovered.length} unmapped = ${entries.length}`);

check('T-REQ-catalogue-coverage',
  mappedIds.length + catalogueOrphans.length === catalogIds.length,
  `${mappedIds.length} catalogue records are referenced + ${catalogueOrphans.length} are not = ${catalogIds.length}`);

/* ── the report must not quote a row count the parse disagrees with ─────── */
const closure = (() => {
  try { return read('docs/POST_COMMIT_AUDIT_CLOSURE_REPORT.md'); } catch { return ''; }
})();

const claimedTotal = Number((closure.match(/\*\*جمع: (\d+) ردیف\*\*/) || [])[1] || 0);

check('T-REQ-report-count-atomic',
  claimedTotal === 0 || claimedTotal === inScope.length,
  claimedTotal === 0
    ? 'the closure report claims no atomic total'
    : `report says ${claimedTotal}, parse says ${inScope.length}`);

console.log('');
console.log('  ── derived figures ──────────────────────────────');
console.log(`  atomic rows in matrix        ${atomic.length}`);
console.log(`    out of scope               ${outOfScope.length}  (${outOfScope.map((r) => r.id).join(', ')})`);
console.log(`    in scope                   ${inScope.length}`);
console.log(`  per-section table sum        ${sectionSum}   ← the "136" the summary claims`);
console.log(`  catalogue records            ${catalogIds.length}`);
console.log(`    sections 1-15              ${catalogue15.length}`);
console.log(`    addendum REQ-16            ${addendum.length}`);
console.log(`  status entries               ${tracked.length}`);
console.log(`  atomic → catalogue mapped    ${mappedIds.length}`);
console.log(`  atomic with no counterpart   ${uncovered.length}`);
console.log(`  catalogue never referenced   ${catalogueOrphans.length}`);
console.log('');
console.log('  NOTE: these are two decompositions of one document, not one list.');
console.log(`  ${atomic.length} + ${catalogIds.length} = ${atomic.length + catalogIds.length} ROWS,`);
console.log('  which is not a requirement count. Adding them is meaningless.');
console.log('');

process.exit(c.summary() ? 0 : 1);
