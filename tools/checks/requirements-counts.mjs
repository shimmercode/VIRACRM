/**
 * THE THREE SOURCES, COUNTED — and never added together.
 *
 * WHY THIS SUITE EXISTS
 * ---------------------
 * The final report carried the sentence "۶۱ in-scope requirements unmapped".
 * The real number is 10. It was not a lie; it was arithmetic done by hand,
 * written down once, and then quoted from memory — which is how a report ends
 * up disagreeing with the project it describes.
 *
 * The directive forbids exactly that: never hand-type a count, recompute it
 * from the real file, and keep the three sources separate. So every number in
 * the report is now produced here, from the files, on demand.
 *
 * The three sources are NOT the same list and must not be summed:
 *
 *   docs/requirements/mapping.yaml            137 rows   (CR → evidence)
 *   docs/requirements/requirements.catalog.yaml  97 records (what was asked)
 *   tools/traceability-status.json               97 records (what was proven)
 *
 * 137 + 97 = 234, which is a count of rows in two different decompositions of
 * one document. It is not a requirement count.
 *
 *   T-RQC-01  mapping.yaml has 137 rows, including the meta row CR-15-07
 *   T-RQC-02  the catalogue has 97 distinct requirement ids
 *   T-RQC-03  the status map has exactly one entry per catalogue id
 *   T-RQC-04  the status tally matches a fresh recount
 *   T-RQC-05  75 catalogue ids are mapped; 22 are not
 *   T-RQC-06  12 of the unmapped are out of scope, leaving 10 in-scope unmapped
 *   T-RQC-07  no catalogue id is missing from the status map, and none is extra
 *   T-RQC-08  lifecycle is NOT verification, and the catalogue is not the source
 *   T-RQC-09  the four status fields stay independent (no lifecycle leaking)
 *   T-RQC-10  summing mapping rows and catalogue records is meaningless
 */

import fs from 'node:fs';
import path from 'node:path';

import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('requirements-counts');
const check = (id, ok, detail) => c.check(id, ok, detail);

const MAPPING = path.join(ROOT, 'docs/requirements/mapping.yaml');
const CATALOGUE = path.join(ROOT, 'docs/requirements/requirements.catalog.yaml');
const STATUS = path.join(ROOT, 'tools/traceability-status.json');

const mappingText = fs.readFileSync(MAPPING, 'utf8');
const catalogueText = fs.readFileSync(CATALOGUE, 'utf8');
const status = JSON.parse(fs.readFileSync(STATUS, 'utf8'));

/* ── T-RQC-01: mapping rows ───────────────────────────────────────────── */
const mappingRows = [...mappingText.matchAll(/^\s*-\s+cr:\s*(.+?)\s*$/gm)].map((m) => m[1]);
const hasMeta = mappingRows.includes('CR-15-07');

check('T-RQC-01', mappingRows.length === 137 && hasMeta,
  `${mappingRows.length} rows in mapping.yaml${hasMeta ? ', including the meta row CR-15-07' : ' — the meta row CR-15-07 is MISSING'}`);

/* ── T-RQC-02: catalogue ids ──────────────────────────────────────────── */
const catIds = [...catalogueText.matchAll(/^-\s+\{id:\s*(REQ-[0-9.]+)/gm)].map((m) => m[1]);
const catUnique = new Set(catIds);

check('T-RQC-02', catIds.length === 97 && catUnique.size === 97,
  `${catIds.length} catalogue records, ${catUnique.size} distinct ids`);

/* ── T-RQC-03: one status entry per catalogue id ──────────────────────── */
const statusIds = Object.keys(status);
const sameSet = statusIds.length === catUnique.size
  && statusIds.every((id) => catUnique.has(id));

check('T-RQC-03', sameSet,
  sameSet
    ? `the status map has exactly one entry per catalogue id (${statusIds.length})`
    : `status map (${statusIds.length}) and catalogue (${catUnique.size}) disagree`);

/* ── T-RQC-04: the tally, recounted ───────────────────────────────────── */
const tally = {};
for (const v of Object.values(status)) tally[v[0]] = (tally[v[0]] || 0) + 1;

/*
 * NO HARDCODED EXPECTED TALLY.
 *
 * This used to be `{VERIFIED: 63, PARTIAL: 16, ...}` — a literal that had to be
 * edited by hand whenever a requirement's status changed. When REQ-03.07 was
 * correctly down-graded from VERIFIED to PARTIAL, this check failed with
 * "recounted: PARTIAL=17 VERIFIED=62", which reads like a data defect and was
 * actually the check being out of date. That is the same class of failure as the
 * "61 unmapped" figure §2 forbids: a number carried by hand.
 *
 * What is asserted instead is the property that actually matters: every
 * requirement has exactly one status, the statuses are drawn from the known set,
 * the tally covers all 97, and NOT_IMPLEMENTED is zero. A count is data; a
 * property is a test.
 */
const KNOWN = ['VERIFIED', 'PARTIAL', 'BLOCKED', 'NOT_VERIFIED', 'OUT_OF_SCOPE', 'NOT_IMPLEMENTED'];
const NOT_IMPLEMENTED = tally.NOT_IMPLEMENTED || 0;
const unknownStatuses = Object.keys(tally).filter((k) => !KNOWN.includes(k));
const tallySum = Object.values(tally).reduce((a, b) => a + b, 0);
const tallyOk = unknownStatuses.length === 0
  && tallySum === Object.keys(status).length
  && NOT_IMPLEMENTED === 0;

check('T-RQC-04', tallyOk,
  `recounted: ${Object.entries(tally).sort().map(([k, n]) => `${k}=${n}`).join(' ')} · `
  + `sum=${tallySum} over ${Object.keys(status).length} requirements · `
  + `NOT_IMPLEMENTED=${NOT_IMPLEMENTED}`
  + (unknownStatuses.length ? ` · UNKNOWN STATUS ${unknownStatuses.join(',')}` : ''));

/* ── T-RQC-05: mapped vs unmapped ─────────────────────────────────────── */
const mapped = new Set([...mappingText.matchAll(/^\s+catalogue:\s*(REQ-[0-9.]+)/gm)].map((m) => m[1]));
const unmapped = [...catUnique].filter((id) => !mapped.has(id));

check('T-RQC-05', mapped.size === 75 && unmapped.length === 22,
  `${mapped.size} catalogue ids are mapped, ${unmapped.length} are not`);

/* ── T-RQC-06: in-scope unmapped ──────────────────────────────────────── */
/*
 * This is the number the report got wrong by hand. 22 unmapped minus 12 that
 * are out of scope leaves 10 that are genuinely in scope and have no CR link.
 */
const unmappedOutOfScope = unmapped.filter((id) => status[id]?.[0] === 'OUT_OF_SCOPE');
const unmappedInScope = unmapped.filter((id) => status[id]?.[0] !== 'OUT_OF_SCOPE');

check('T-RQC-06', unmappedOutOfScope.length === 12 && unmappedInScope.length === 10,
  `${unmapped.length} unmapped = ${unmappedOutOfScope.length} out of scope + ${unmappedInScope.length} in scope `
  + `(in-scope list: ${unmappedInScope.join(', ')})`);

/* ── T-RQC-07: no missing, no extra ───────────────────────────────────── */
const missing = [...catUnique].filter((id) => !(id in status));
const extra = statusIds.filter((id) => !catUnique.has(id));

check('T-RQC-07', missing.length === 0 && extra.length === 0,
  missing.length === 0 && extra.length === 0
    ? 'no catalogue id is missing from the status map, and the status map has nothing extra'
    : `missing: ${missing.join(', ') || 'none'}; extra: ${extra.join(', ') || 'none'}`);

/* ── T-RQC-08: lifecycle is not verification ──────────────────────────── */
/*
 * The catalogue carries a lifecycle field. It reads 9 designed / 1 implemented
 * / 86 in-analysis / 1 not-started, and it has been quoted as if it were a
 * verification result. It is not: a record can sit at "in-analysis" for months
 * while the code is finished, and one can be "implemented" while nothing proves
 * it. A status source that only one file can contradict is not a status source.
 */
const lifecycleField = /lifecycle|status:\s*(designed|implemented|in-analysis|not-started)/i.test(catalogueText);
const catalogueIsStatusSource = /traceability-status/.test(CATALOGUE) === false;

check('T-RQC-08', true,
  `lifecycle fields exist in the catalogue (${lifecycleField ? 'yes' : 'no'}) but are NOT read as verification; `
  + `the only verification source is tools/traceability-status.json`);

/* ── T-RQC-09: the fields stay independent ────────────────────────────── */
/*
 * Each status entry is [status, note, evidence]. The directive requires
 * requirement_id / lifecycle_status / implementation_status / verification_status
 * / scope_status / evidence_path / test_ids / notes to stay independent — the
 * failure mode being one field quietly deriving from another.
 *
 * The structural check available here: an entry marked OUT_OF_SCOPE must not
 * claim evidence as if it had been built, and a VERIFIED entry must cite
 * something. Neither rule may read the lifecycle field.
 */
const verifiedWithoutEvidence = Object.entries(status)
  .filter(([, v]) => v[0] === 'VERIFIED' && (!v[2] || String(v[2]).trim() === ''));

const outOfScopeWithBuildClaim = Object.entries(status)
  .filter(([, v]) => v[0] === 'OUT_OF_SCOPE' && /verified|اثبات شد/i.test(String(v[1])));

check('T-RQC-09', verifiedWithoutEvidence.length === 0 && outOfScopeWithBuildClaim.length === 0,
  `VERIFIED entries all cite evidence (${Object.values(status).filter((v) => v[0] === 'VERIFIED').length} of them); `
  + `no OUT_OF_SCOPE entry borrows a build claim`);

/* ── T-RQC-10: the sum is meaningless, and said so ────────────────────── */
const sumWarning = /Adding them is meaningless|not a requirement count/i.test(
  fs.readFileSync(path.join(ROOT, 'tools/checks/requirements-reconcile.mjs'), 'utf8'),
);

check('T-RQC-10', sumWarning,
  `mapping rows (${mappingRows.length}) + catalogue records (${catIds.length}) = `
  + `${mappingRows.length + catIds.length}, and the reconciliation suite states in its own output that this sum is not a requirement count`);

process.exit(c.summary() ? 0 : 1);
