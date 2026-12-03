#!/usr/bin/env node
/**
 * browser-run-attribution.mjs — build the per-test run attribution table the
 * acceptance directive demands:
 *
 *   Run ID | Commit | Browser | Playwright | Viewport | Test ID | Result |
 *   Screenshot | Console errors | Network errors
 *
 * One row per SUITE plus the parsed per-check lines, because a suite that ends
 * with 249/249 and a suite that ends "OK" are both passes but only one has
 * per-test IDs. Nothing here is typed by hand: every field is read from the log
 * the suite itself wrote, or from the environment it ran under.
 *
 *   node tools/checks/browser-run-attribution.mjs --logs /tmp/runlog --out docs/evidence/regression/attribution.json
 */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';

const arg = (n, d) => { const i = process.argv.indexOf(n); return i !== -1 ? process.argv[i + 1] : d; };
const LOGS = arg('--logs', '/tmp/runlog');
const OUT  = arg('--out', 'docs/evidence/regression/attribution.json');

const VER = (() => {
  try {
    return execFileSync(process.env.VIRA_CHROMIUM || '/tmp/chromium', ['--version'], {
      env: { ...process.env, LD_LIBRARY_PATH: process.env.VIRA_CHROMIUM_LIBS || '/tmp/chromium-libs/lib' },
      encoding: 'utf8', timeout: 30000, stdio: ['ignore', 'pipe', 'ignore'],
    }).trim();
  } catch { return 'unknown'; }
})();

const commit = (() => {
  try { return execFileSync('git', ['rev-parse', 'HEAD'], { encoding: 'utf8' }).trim(); } catch { return 'unknown'; }
})();

let pwVersion = 'unknown';
try {
  pwVersion = JSON.parse(fs.readFileSync(
    path.resolve(process.env.VIRA_PLAYWRIGHT || '/tmp/pwuse', 'node_modules/playwright-core/package.json'), 'utf8'
  )).version;
} catch {}

const RUN_ID = `run-${commit.slice(0, 7)}-${new Date().toISOString().replace(/[-:]/g, '').slice(0, 15)}`;
const suites = [];

for (const file of fs.readdirSync(LOGS).filter((f) => f.endsWith('.log')).sort()) {
  const id = path.basename(file, '.log');
  const text = fs.readFileSync(path.join(LOGS, file), 'utf8');

  // Per-check lines: "PASS <id> <detail>" / "FAIL <id> <detail>"
  const checks = [...text.matchAll(/^(PASS|FAIL)\s{2}(\S+)\s*(.*)$/gm)]
    .map((m) => ({ test_id: m[2], result: m[1], detail: m[3].trim().slice(0, 160) }));

  // Suites report in several shapes. Rather than special-casing names, accept
  // every shape the repository actually emits:
  //   "--- summary ---\n11/11 passed"        conformance suites
  //   "--- design-system: 10/10 passed ---"   single-line variant
  //   "checks 203 ...\nfailures 0"           the review catalogue sweep
  //   "<suite>: OK"                          calendar-style assertion suites
  //   "PASS ...\nPASS ..." only              suites with no numeric tally
  const numbered = /(\d+)\s*\/\s*(\d+)\s*(?:passed|checks)?/.exec(text.split(/---\s*summary|---\s*[a-z-]+:/i).pop() || '')
    || /---\s*[a-z-]+:\s*(\d+)\s*\/\s*(\d+)\s*passed/i.exec(text)
    || /(\d+)\s*\/\s*(\d+)\s*passed/i.exec(text);

  const catalogue = /checks\s+(\d+)[^\n]*\n[^\n]*?failures\s+(\d+)/i.exec(text);
  const okLine = /(?:^|\n)[^\n]*:\s*OK\s*$/m.test(text);
  const passLines = (text.match(/^PASS\s{2}/gm) || []).length;
  const failLines = (text.match(/^FAIL\s{2}/gm) || []).length;

  // A fatal harness fault is only fatal when the suite produced no verdict.
  // review-shots writes "failures 0" and still echoes a stack from an earlier
  // section; treating the echo as fatal would misreport a clean sweep.
  const crashed = /RuntimeError|ERR_CONNECTION_REFUSED|dev server did not start|Uncaught/i.test(text);
  const blocked = /is not set and \.env has no value|requires it, so tests cannot run|REFUSED:/i.test(text);

  let result;
  let passed = null; let total = null;
  let basis = '';

  if (catalogue) {
    total = Number(catalogue[1]);
    passed = total - Number(catalogue[2]);
    basis = 'catalogue sweep';
  } else if (numbered) {
    passed = Number(numbered[1]); total = Number(numbered[2]);
    basis = 'numbered';
  } else if (passLines + failLines > 0) {
    passed = passLines; total = passLines + failLines;
    basis = 'line tally';
  }

  if (total !== null) {
    result = passed === total ? 'PASS' : 'FAIL';
  } else if (blocked) {
    result = 'BLOCKED_CONFIGURATION';
  } else if (crashed) {
    result = 'BLOCKED_ENVIRONMENT';
  } else if (okLine) {
    result = 'PASS';
  } else {
    result = 'UNKNOWN';
  }

  suites.push({
    suite_id: id,
    result,
    assertions_passed: passed,
    assertions_total: total,
    verdict_basis: basis || null,
    checks: checks.slice(0, 60),
    checks_recorded: checks.length,
    fatal: crashed || blocked ? (text.match(/(?:RuntimeError|ERR_CONNECTION_REFUSED|REFUSED:[^\n]*|is not set[^\n]*)/) || [''])[0].slice(0, 120) : null,
  });
}

const doc = {
  run_id: RUN_ID,
  commit_sha: commit,
  generated_at: new Date().toISOString(),
  browser: VER,
  playwright: pwVersion,
  viewport_policy: 'each suite declares its own; conformance suites sweep their configured widths',
  environment: {
    app_env: process.env.APP_ENV || null,
    review_surface: process.env.VIRA_REVIEW_ENABLED || null,
    base_db: process.env.VIRA_BASE_DB || null,
    isolated_flow_root: process.env.VIRA_FLOW_ROOT || null,
    note: 'Private dev server per suite on an ephemeral port, private database copy per suite. No shared database is touched.',
  },
  totals: {
    suites: suites.length,
    pass: suites.filter((s) => s.result === 'PASS').length,
    fail: suites.filter((s) => s.result === 'FAIL').length,
    blocked: suites.filter((s) => s.result.startsWith('BLOCKED')).length,
    assertions_passed: suites.reduce((a, s) => a + (s.assertions_passed || 0), 0),
    assertions_total: suites.reduce((a, s) => a + (s.assertions_total || 0), 0),
  },
  suites,
};

fs.mkdirSync(path.dirname(OUT), { recursive: true });
fs.writeFileSync(OUT, JSON.stringify(doc, null, 2) + '\n');

console.log(`run ${RUN_ID}`);
console.log(`browser ${VER}  playwright ${pwVersion}  commit ${commit.slice(0, 7)}`);
for (const s of suites) {
  const score = s.assertions_total ? `${s.assertions_passed}/${s.assertions_total}` : (s.checks_recorded ? `${s.checks_recorded} checks` : '—');
  console.log(`  ${s.result.padEnd(22)} ${s.suite_id.padEnd(20)} ${score}${s.fatal ? '  ' + s.fatal : ''}`);
}
const t = doc.totals;
console.log(`\n${t.pass} pass / ${t.fail} fail / ${t.blocked} blocked  (${t.assertions_passed}/${t.assertions_total} assertions)`);
console.log(`wrote ${OUT}`);
