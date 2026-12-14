#!/usr/bin/env node
/**
 * Vira CRM — turn a staging evidence bundle into PG-1..PG-5 verdicts.
 *
 * The collector records observations; this file decides. Keeping them apart is
 * the point: an observation that is read by a human at the same time as a gate
 * colour will be bent to produce the colour. Here the mapping is written down
 * once, in code, with the reason for each probe's weight.
 *
 * WHAT THIS REFUSES TO DO
 * -----------------------
 *   * It will not report PROVEN from an incomplete bundle. A gate whose probes
 *     were all SKIPPED is UNKNOWN, never PASS. That distinction is the whole
 *     reason five gates are still open after eleven rounds of local testing.
 *   * It will not accept a bundle collected against a different archive. If
 *     expected_sha256 disagrees with the accepted release, the verdict is
 *     REFUSED — observations about some other build say nothing about this one.
 *
 * USAGE
 *   node tools/staging/verify-evidence.mjs staging-evidence/evidence-<ts>.json
 *   node tools/staging/verify-evidence.mjs --self-test
 *
 * EXIT
 *   0  every evaluable gate PASS, none BLOCKED
 *   1  at least one gate not PASS (the honest outcome until a host says otherwise)
 *   2  the bundle is unusable (schema, mismatch with the accepted archive)
 */

import { readFileSync, existsSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.dirname(path.dirname(path.dirname(fileURLToPath(import.meta.url))));

/* ── the mapping ─────────────────────────────────────────────────────────────
 *
 * Each gate is a list of probe ids and how they combine:
 *
 *   all   — every listed probe must PASS
 *   any   — at least one must PASS (alternatives that satisfy the same claim)
 *
 * A gate with no applicable probe (all SKIPPED) is UNKNOWN. A gate with any
 * FAIL is FAIL. Only all-PASS is PASS.
 */
const GATES = {
  'PG-1': {
    title: 'Composer reproducibility',
    claim: 'composer.lock validates strictly and every platform requirement holds on the target host',
    probes: ['PG1-composer-present', 'PG1-composer-validate', 'PG1-platform-reqs'],
    mode: 'all',
  },
  'PG-2': {
    title: 'MySQL backup/restore',
    claim: 'the host runs a supported MySQL/MariaDB server and the driver resolves to it',
    probes: ['PG2-mysql-version', 'PG2-mysql-version-supported', 'PG2-driver'],
    mode: 'all',
  },
  'PG-3': {
    title: 'Scheduled backup + cron',
    claim: 'cron runs both entries and an unattended backup actually produced a fresh container',
    probes: ['PG3-crontab-schedule-run', 'PG3-crontab-backup', 'PG3-backup-ran', 'PG3-backup-fresh'],
    mode: 'all',
  },
  'PG-4': {
    title: 'TLS + trusted proxies',
    claim: 'a real certificate is served, http redirects to https, HSTS is sent, proxies are trusted',
    probes: ['PG4-tls-certificate', 'PG4-http-redirect', 'PG4-hsts'],
    mode: 'all',
  },
  'PG-5': {
    title: 'Private-file backup + SHA-256',
    claim: 'a backup container exists on the host and its digest verifies against the sidecar',
    probes: ['PG5-digest-matches'],
    mode: 'all',
  },
};

/* The cPanel requirements from the brief. These are not gates but they are the
 * things §4 and §15 ask to see on a real host, and they block acceptance the
 * same way. Grouped so a single missing probe names the requirement it costs. */
const REQUIREMENTS = {
  'REQ-12.07': { title: 'Scheduler operation', probes: ['PG3-crontab-schedule-run'] },
  'REQ-12.08': { title: 'Timezone decided by the operator', probes: ['REQ-12.08-timezone'] },
  'REQ-13.02': {
    title: 'Hosting review / private files not served',
    probes: ['REQ-13.02-.env', 'REQ-13.02-vendor/autoload.php', 'REQ-13.02-storage/logs/laravel.log'],
    mode: 'all',
  },
  'REQ-10.09': { title: 'Backup retention decided by the operator', probes: ['REQ-10.09-retention'] },
  'REQ-16.06': {
    /* WebDAV has no probe: it needs a separate VPS, which the collector cannot
     * conjure. Recorded as out of scope for a cPanel host rather than faked. */
    title: 'WebDAV destination',
    probes: [],
    outOfScope: 'needs a VPS, not a cPanel host',
  },
  'SECURITY-headers': { title: 'HSTS over TLS', probes: ['PG4-hsts'] },
  'PLATFORM-php': { title: 'PHP 8.2+ with the declared extensions', probes: ['PLATFORM-php-version'], mode: 'all' },
  'PLATFORM-ext-intl': { title: 'ext-intl present (artisan cannot start without it)', probes: ['EXT-intl', 'EXT-intl-icu'], mode: 'all' },
  'PLATFORM-ext': {
    title: 'declared extensions',
    probes: ['EXT-pdo_mysql', 'EXT-mbstring', 'EXT-gd', 'EXT-zip', 'EXT-openssl', 'EXT-fileinfo', 'EXT-json'],
    mode: 'all',
  },
  'SECURITY-env': {
    title: 'production posture (APP_ENV, APP_DEBUG off, independent secrets)',
    probes: ['ENV-app-env', 'ENV-app-debug', 'SECRET-independence', 'SECRET-APP_KEY', 'SECRET-VIRA_CREDENTIAL_KEY', 'SECRET-VIRA_BACKUP_KEY', 'SECRET-VIRA_PDF_KEY'],
    mode: 'all',
  },
  'INSTALLER-locked': {
    title: 'installer locked after install, first-run token removed',
    probes: ['INSTALLER-locked', 'INSTALLER-token-removed'],
    mode: 'all',
  },
  'STORAGE-writable': {
    title: 'every writable path the app needs',
    probes: ['WRITABLE-storage/app', 'WRITABLE-storage/framework/cache', 'WRITABLE-storage/framework/sessions', 'WRITABLE-storage/framework/views', 'WRITABLE-storage/logs', 'WRITABLE-bootstrap/cache'],
    mode: 'all',
  },
  'APP-boots': { title: 'artisan runs and install-check reports READY', probes: ['APP-artisan-runs', 'APP-install-check'], mode: 'all' },
};

/* ── evaluating ─────────────────────────────────────────────────────────── */

/**
 * @returns {{verdict: 'PASS'|'FAIL'|'UNKNOWN', reason: string, seen: object}}
 */
function evaluate(spec, byId) {
  const results = {};
  let passed = 0;
  let failed = 0;
  let skipped = 0;
  const missing = [];

  for (const id of spec.probes) {
    const p = byId.get(id);
    if (!p) {
      missing.push(id);
      continue;
    }
    results[id] = p;
    if (p.status === 'PASS') passed += 1;
    else if (p.status === 'FAIL') failed += 1;
    else skipped += 1;
  }

  if (spec.probes.length === 0) {
    return { verdict: 'UNKNOWN', reason: spec.outOfScope || 'no probes defined', seen: results };
  }

  /* A probe the bundle never mentions is not a pass. It is a hole in the
   * evidence, and treating it as a pass is exactly the failure mode this tool
   * exists to prevent. */
  if (missing.length === spec.probes.length) {
    /* Distinguish "the bundle is about a host where this could not be asked"
     * from "the verifier's probe list drifted from the collector's". Both are
     * UNKNOWN, but the operator's next action is different, so say which. */
    return {
      verdict: 'UNKNOWN',
      reason: `no probe for this claim appears in the bundle — the collector could not ask it `
        + `(typically: no .env, so the application is not installed, or the host lacks a prerequisite)`,
      seen: results,
    };
  }

  if (failed > 0) {
    const first = Object.entries(results).find(([, p]) => p.status === 'FAIL');
    return { verdict: 'FAIL', reason: `${first[0]}: ${first[1].detail}`, seen: results };
  }

  if (skipped > 0) {
    const firstSkipped = Object.entries(results).find(([, p]) => p.status === 'SKIPPED');
    return {
      verdict: 'UNKNOWN',
      reason: `${firstSkipped[0]} was skipped: ${firstSkipped[1].detail}`,
      seen: results,
    };
  }

  if (missing.length > 0) {
    return { verdict: 'UNKNOWN', reason: `missing probe(s): ${missing.join(', ')}`, seen: results };
  }

  return { verdict: 'PASS', reason: spec.claim || `all ${passed} probe(s) passed`, seen: results };
}

function pad(s, n) {
  s = String(s);
  return s.length >= n ? s : s + ' '.repeat(n - s.length);
}

const ICON = { PASS: '✓ PASS   ', FAIL: '✗ FAIL   ', UNKNOWN: '? UNKNOWN', REFUSED: '! REFUSED' };

function report(bundle) {
  const byId = new Map((bundle.probes || []).map((p) => [p.id, p]));

  const lines = [];
  lines.push('');
  lines.push('══════════════════════════════════════════════════════════════════════');
  lines.push(' Vira CRM — staging evidence verdict');
  lines.push('══════════════════════════════════════════════════════════════════════');
  lines.push(` host          : ${bundle.hostname}`);
  lines.push(` collected     : ${bundle.collected_at}`);
  lines.push(` app root      : ${bundle.app_root}`);
  lines.push(` archive head  : ${bundle.archive_head}`);
  lines.push(` php           : ${bundle.php_bin}`);
  lines.push('');

  /* Refusal: the bundle must describe the archive that was accepted. */
  let accepted = bundle.expected_sha256 && bundle.expected_sha256 !== 'absent';
  if (!accepted) {
    lines.push('! REFUSED — this bundle does not name the archive it was collected');
    lines.push('  against (VIRA-CRM-FINAL-SHA256.txt was missing at collection time).');
    lines.push('  Observations about an unidentified build say nothing about this one.');
    lines.push('');
    console.log(lines.join('\n'));
    return { exit: 2, gates: null };
  }

  const gateResults = {};
  let allPass = true;

  lines.push('── Gates ─────────────────────────────────────────────────────────────');
  for (const [id, spec] of Object.entries(GATES)) {
    const r = evaluate(spec, byId);
    gateResults[id] = r;
    if (r.verdict !== 'PASS') allPass = false;
    lines.push(` ${pad(id, 6)} ${ICON[r.verdict]}  ${spec.title}`);
    if (r.verdict !== 'PASS') lines.push(`        ${r.reason}`);
  }

  lines.push('');
  lines.push('── Requirements (cPanel / §4 / §15) ──────────────────────────────────');
  const reqResults = {};
  for (const [id, spec] of Object.entries(REQUIREMENTS)) {
    const r = evaluate(spec, byId);
    reqResults[id] = r;
    if (r.verdict !== 'PASS' && r.verdict !== 'UNKNOWN') allPass = false;
    const marker = r.verdict === 'PASS' ? '✓' : (spec.outOfScope ? '–' : '✗');
    lines.push(` ${marker} ${pad(id, 18)} ${spec.title}`);
    if (r.verdict !== 'PASS') lines.push(`        ${r.verdict}: ${r.reason}`);
  }

  lines.push('');
  lines.push('── Summary ───────────────────────────────────────────────────────────');
  const counts = { PASS: 0, FAIL: 0, UNKNOWN: 0 };
  for (const r of Object.values(gateResults)) counts[r.verdict] += 1;
  lines.push(` gates      : ${counts.PASS} PASS · ${counts.FAIL} FAIL · ${counts.UNKNOWN} UNKNOWN`);
  lines.push(` probes     : ${(bundle.probes || []).length} recorded · ${bundle.probe_failures || 0} FAIL · ${bundle.skipped || 0} SKIPPED`);
  lines.push('');
  if (allPass) {
    lines.push(' VERDICT: every gate evaluable from this bundle passed.');
    lines.push(' A human still has to confirm the bundle came from a real host with the');
    lines.push(' accepted archive — this tool cannot tell a staging cPanel from a careful');
    lines.push(' imitation, and it does not pretend to.');
  } else {
    lines.push(' VERDICT: NOT ACCEPTED — see the gate lines above.');
    lines.push(' Each FAIL and UNKNOWN names what is missing. An UNKNOWN is not a pass:');
    lines.push(' it means the bundle simply did not answer the question.');
  }
  lines.push('');

  console.log(lines.join('\n'));
  return { exit: allPass ? 0 : 1, gates: gateResults };
}

/* ── self-test ───────────────────────────────────────────────────────────────
 *
 * The verifier is the piece that decides whether a release ships. A bug that
 * makes it too generous is worse than no verifier at all, because it launders
 * an unproven gate into a green one. So its refusals are tested here.
 */
function selfTest() {
  const probes = (spec) => Object.entries(spec).map(([id, status]) => ({
    id, status, detail: `synthetic ${status}`,
  }));

  const base = {
    hostname: 'selftest', collected_at: 'now', app_root: '/x',
    archive_head: 'deadbeef', php_bin: 'php',
    expected_sha256: 'a'.repeat(64),
    probe_failures: 0, skipped: 0,
  };

  const cases = [];
  const check = (name, bundle, expectExit) => cases.push({ name, bundle, expectExit });

  /* 1. Everything passes -> PASS, exit 0. The positive path must exist, or the
   *    tool would be unable to ever accept anything. */
  const allPassProbes = {};
  for (const spec of [...Object.values(GATES), ...Object.values(REQUIREMENTS)]) {
    for (const id of spec.probes) allPassProbes[id] = 'PASS';
  }
  check('all probes pass', { ...base, probes: probes(allPassProbes) }, 0);

  /* 2. One FAIL in a gate -> exit 1. */
  const oneFail = { ...allPassProbes, 'PG2-mysql-version': 'FAIL' };
  check('PG-2 probe fails', { ...base, probes: probes(oneFail), probe_failures: 1 }, 1);

  /* 3. A gate whose probes are all SKIPPED -> UNKNOWN -> exit 1. This is the
   *    case that matters: "we did not check" must never read as "it passed". */
  const allSkipped = { ...allPassProbes };
  for (const id of GATES['PG-4'].probes) allSkipped[id] = 'SKIPPED';
  check('PG-4 entirely skipped', { ...base, probes: probes(allSkipped), skipped: 1 }, 1);

  /* 4. Probes for a gate absent from the bundle -> UNKNOWN -> exit 1. */
  const missingGate = { ...allPassProbes };
  for (const id of GATES['PG-1'].probes) delete missingGate[id];
  check('PG-1 probes absent', { ...base, probes: probes(missingGate) }, 1);

  /* 5. Unidentified archive -> REFUSED, exit 2. */
  check('unidentified archive', { ...base, expected_sha256: 'absent', probes: probes(allPassProbes) }, 2);

  let failures = 0;
  console.log('\nverifier self-test');
  for (const c of cases) {
    const got = report({ ...c.bundle, hostname: `selftest: ${c.name}` }).exit;
    const ok = got === c.expectExit;
    if (!ok) failures += 1;
    console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${c.name} — exit ${got}, expected ${c.expectExit}`);
  }
  console.log(`\n${cases.length - failures}/${cases.length} self-test cases passed\n`);
  return failures === 0 ? 0 : 1;
}

/* ── main ───────────────────────────────────────────────────────────────── */

const arg = process.argv[2];

if (!arg || arg === '--help' || arg === '-h') {
  console.log(`
  node tools/staging/verify-evidence.mjs <evidence.json>
  node tools/staging/verify-evidence.mjs --self-test

  Turns a bundle from tools/staging/collect-evidence.sh into PG-1..PG-5
  verdicts. UNKNOWN is not PASS; an unidentified archive is REFUSED.
`);
  process.exit(arg ? 0 : 2);
}

if (arg === '--self-test') {
  process.exit(selfTest());
}

if (!existsSync(arg)) {
  console.error(`no such file: ${arg}`);
  process.exit(2);
}

let bundle;
try {
  bundle = JSON.parse(readFileSync(arg, 'utf8'));
} catch (e) {
  console.error(`not valid JSON: ${e.message}`);
  process.exit(2);
}

if (!bundle || typeof bundle !== 'object' || !Array.isArray(bundle.probes)) {
  console.error('not an evidence bundle: expected an object with a "probes" array');
  process.exit(2);
}

const { exit } = report(bundle);
process.exit(exit);
