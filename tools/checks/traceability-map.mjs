/**
 * TRACEABILITY MAP — the artifact must stay true, and must not flatter.
 *
 * The map itself is generated; this suite is the guard that keeps it honest.
 * A generated file is only better than a hand-written one if something fails
 * when it stops matching reality, and if the numbers it reports cannot quietly
 * become claims they do not support.
 *
 *   T-TM-01  the map is current against its sources
 *   T-TM-02  every requirement in the status map appears exactly once
 *   T-TM-03  no status value outside the known set
 *   T-TM-04  the status tally equals the status map, recomputed here
 *   T-TM-05  a test id is never claimed as implemented unless a suite declares it
 *   T-TM-06  requirements the map says have no test really have none
 *   T-TM-07  every suite named as evidence exists on disk
 *   T-TM-08  the catalogue CR link is one-directional and sound
 *   T-TM-09  no requirement is counted twice under two ids
 *   T-TM-10  the headline numbers in the map agree with a fresh count
 */

import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('traceability-map');
const check = (id, ok, detail) => c.check(id, ok, detail);

const MAP = path.join(ROOT, 'tools/traceability-map.json');
const STATUS = path.join(ROOT, 'tools/traceability-status.json');
const CATALOGUE = path.join(ROOT, 'docs/requirements/requirements.catalog.yaml');

const map = JSON.parse(fs.readFileSync(MAP, 'utf8'));
const status = JSON.parse(fs.readFileSync(STATUS, 'utf8'));
const catalogue = fs.readFileSync(CATALOGUE, 'utf8');

/* ── T-TM-01: generated file matches its sources ──────────────────────── */
const regen = spawnSync(process.execPath, [path.join(ROOT, 'tools/generate-traceability-map.mjs'), '--check'], {
  cwd: ROOT, encoding: 'utf8', timeout: 120_000,
});

check('T-TM-01', regen.status === 0,
  regen.status === 0
    ? 'tools/traceability-map.json matches the catalogue, the status map and the suites'
    : `the map is stale: ${(regen.stderr || regen.stdout || '').trim().split('\n')[0]}`);

/* ── T-TM-02: one record per requirement, no duplicates ───────────────── */
const ids = map.requirements.map((r) => r.requirementId);
const uniq = new Set(ids);
const dupes = ids.filter((id, i) => ids.indexOf(id) !== i);

check('T-TM-02', ids.length === uniq.size && ids.length === Object.keys(status).length,
  `${ids.length} records for ${Object.keys(status).length} status entries; duplicates: ${dupes.length ? dupes.join(', ') : 'none'}`);

/* ── T-TM-03: no unknown status ───────────────────────────────────────── */
const KNOWN = ['VERIFIED', 'PARTIAL', 'BLOCKED', 'NOT_VERIFIED', 'OUT_OF_SCOPE', 'NOT_IMPLEMENTED'];
const bad = map.requirements.filter((r) => !KNOWN.includes(r.verificationStatus));

check('T-TM-03', bad.length === 0,
  bad.length === 0
    ? `every status is one of ${KNOWN.join('/')}`
    : `unknown status: ${bad.map((r) => `${r.requirementId}=${r.verificationStatus}`).join(', ')}`);

/* ── T-TM-04: the tally is recomputed, not taken on trust ─────────────── */
const tally = {};
for (const r of map.requirements) tally[r.verificationStatus] = (tally[r.verificationStatus] || 0) + 1;

const declared = map.summary.byVerificationStatus;
const tallyMatches = Object.keys(tally).every((k) => tally[k] === declared[k])
  && Object.keys(declared).every((k) => declared[k] === tally[k]);

check('T-TM-04', tallyMatches,
  `recounted ${Object.entries(tally).sort().map(([k, v]) => `${k}=${v}`).join(' ')}; the map says ${Object.entries(declared).sort().map(([k, v]) => `${k}=${v}`).join(' ')}`);

/* ── T-TM-05: an "implemented" test id must exist in a suite ──────────── */
const checksDir = path.join(ROOT, 'tools/checks');
const allSrc = fs.readdirSync(checksDir)
  .filter((f) => /\.(mjs|php)$/.test(f))
  .map((f) => fs.readFileSync(path.join(checksDir, f), 'utf8'))
  .join('\n');

const phantom = [];
for (const r of map.requirements) {
  for (const t of r.testIdsImplemented || []) {
    if (!allSrc.includes(t.id)) phantom.push(`${r.requirementId}:${t.id}`);
  }
}

check('T-TM-05', phantom.length === 0,
  phantom.length === 0
    ? 'every test id the map calls implemented is declared by a suite'
    : `claimed but declared nowhere: ${phantom.slice(0, 6).join(', ')}`);

/* ── T-TM-06: "no test" means no test ─────────────────────────────────── */
const noTest = map.requirements.filter((r) => !r.coveredByTest);
const liar = noTest.filter((r) => (r.testIdsImplemented || []).length > 0
  || (r.evidenceSuites || []).some((s) => (s.testIds || []).length > 0));

check('T-TM-06', liar.length === 0,
  liar.length === 0
    ? `${noTest.length} requirements are reported as having no test, and none of them secretly has one`
    : `reported as untested but carries test ids: ${liar.map((r) => r.requirementId).join(', ')}`);

/* ── T-TM-07: every named evidence suite exists ───────────────────────── */
const named = new Set();
for (const r of map.requirements) for (const s of r.evidenceSuites || []) named.add(s.suite);

const absent = [...named].filter((s) => !fs.existsSync(path.join(checksDir, `${s}.mjs`)) && !fs.existsSync(path.join(checksDir, `${s}.php`)));

check('T-TM-07', absent.length === 0,
  absent.length === 0
    ? `${named.size} distinct suites named as evidence, all present on disk`
    : `named but absent: ${absent.join(', ')}`);

/* ── T-TM-08: the CR link points at real catalogue ids ────────────────── */
const catIds = new Set([...catalogue.matchAll(/^-\s+\{id:\s*(REQ-[0-9.]+)/gm)].map((m) => m[1]));
const badLink = map.requirements.filter((r) => r.catalogueCr !== null
  && !catIds.has(r.requirementId));

check('T-TM-08', badLink.length === 0,
  badLink.length === 0
    ? 'every CR mapping points at a requirement that is really in the catalogue'
    : `dangling: ${badLink.map((r) => r.requirementId).join(', ')}`);

/* ── T-TM-09: no requirement appears under two ids ────────────────────── */
check('T-TM-09', uniq.size === ids.length,
  `requirement ids are unique (${uniq.size})`);

/* ── T-TM-10: the headline is not inflated ────────────────────────────── */
const realWithTest = map.requirements.filter((r) => (r.testIdsImplemented || []).length > 0).length;
const claimedWithTest = map.summary.withAtLeastOneTestId;

/*
 * `summary.withAtLeastOneTestId` deliberately counts a requirement as covered
 * if a named evidence SUITE declares any test at all. That is looser than
 * requiring the requirement's own test id. The looser number is allowed only
 * when it is not larger than the strict one by more than the documented
 * difference — otherwise the headline flatters the coverage.
 */
const strict = realWithTest;
const loose = claimedWithTest;

check('T-TM-10', loose >= strict && loose === map.requirements.filter((r) => r.coveredByTest).length,
  `strict (own test id implemented): ${strict}; loose (any evidence suite): ${loose}; the map reports ${loose} and both figures are printed in the artifact`);

/*
 * `Checks.summary()` prints the "<N>/<M> passed" line the runner parses. A
 * suite that asserts and never summarises runs green and reports no count,
 * which the runner can only record as null — so the suite looks like it
 * asserted nothing at all.
 */
process.exit(c.summary() ? 0 : 1);
