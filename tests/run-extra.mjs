#!/usr/bin/env node
/**
 * RUN EVERY SUITE THAT IS NOT tests/run.php.
 *
 * ══ THE GAP THIS CLOSES ══════════════════════════════════════════════════════
 *
 * The C-4 concurrency suites (tests/Concurrency/*.mjs) drive two real OS
 * processes against the ledger. They were referenced by no gate, no npm script
 * and no CI step, so nothing ran them. "The suite passes" meant the PHPUnit
 * suite passed, and the concurrency evidence was whatever someone had run by
 * hand the last time they remembered to.
 *
 * A test nobody runs is not evidence; it is a file. This runner is the thing
 * that makes it evidence, and it is deliberately unforgiving: a suite that
 * errors, times out, or exits non-zero fails the whole run.
 *
 * ══ WHAT IT DOES NOT DO ══════════════════════════════════════════════════════
 *
 * It does not run tests/run.php — that is the main suite and running it from
 * here would make every invocation cost two minutes. This is the complement.
 *
 * Usage:
 *   node tests/run-extra.mjs             # everything
 *   node tests/run-extra.mjs --only=recovery-run
 *   node tests/run-extra.mjs --repeat=10 # flake hunting
 */
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = join(HERE, '..');

/** Every suite that is not part of the PHPUnit run, and what it proves. */
const SUITES = [
  {
    name: 'concurrency',
    file: 'tests/Concurrency/run.mjs',
    proves: 'the ledger lock is exclusive across real OS processes',
    timeoutMs: 180_000,
  },
  {
    name: 'recovery-run',
    file: 'tests/Concurrency/recovery-run.mjs',
    proves: 'two simultaneous recoveries each repair or refuse by lock, the anchor lands exactly once, and neither crashes (R13/R14)',
    timeoutMs: 180_000,
  },
  {
    name: 'requirement-ledger',
    file: 'tools/checks/ledger-gate.mjs',
    proves: 'every requirement status is derived from an executed run, and the run is current',
    timeoutMs: 60_000,
  },
  {
    name: 'htaccess-rules',
    file: 'tools/checks/htaccess-rules.mjs',
    proves: 'the root .htaccess denies every secret and still serves the app',
    timeoutMs: 60_000,
  },
  {
    /*
     * WHY THE INSTALLED ARCHIVE AND NOT THE CHECKOUT
     * ----------------------------------------------
     * «قابل نصب روی cPanel» is judged on the ZIP, and a working checkout says
     * nothing about it: a file excluded from the build, a path that only
     * resolves inside the repo, an asset built but not copied, a licence in
     * docs/ but missing from the bundle. This extracts the newest archive into
     * a directory that is not the repo and boots it there.
     *
     * It SKIPS (exit 3) when dist/ has no archive, which is the normal state on
     * a fresh clone. Skipping is reported, never silently counted as a pass.
     */
    name: 'zip-install',
    file: 'tools/checks/zip-install-runner.mjs',
    proves: 'the released archive is self-contained and boots from a directory of its own',
    timeoutMs: 300_000,
  },
];

const only = process.argv.find((a) => a.startsWith('--only='))?.split('=')[1] ?? null;
const repeat = Number(process.argv.find((a) => a.startsWith('--repeat='))?.split('=')[1] ?? 1);

const selected = only ? SUITES.filter((s) => s.name === only) : SUITES;

if (selected.length === 0) {
  console.error(`no suite matches --only=${only}. Known: ${SUITES.map((s) => s.name).join(', ')}`);
  process.exit(2);
}

function runOnce(suite) {
  return new Promise((resolve) => {
    const child = spawn(process.execPath, [suite.file], {
      cwd: ROOT,
      env: { ...process.env },
    });

    let out = '';
    let timedOut = false;

    const timer = setTimeout(() => {
      timedOut = true;
      child.kill('SIGKILL');
    }, suite.timeoutMs);

    child.stdout.on('data', (d) => (out += d));
    child.stderr.on('data', (d) => (out += d));

    child.on('close', (code) => {
      clearTimeout(timer);
      resolve({ code, out, timedOut });
    });
  });
}

const results = [];
let totalRuns = 0;
let failedRuns = 0;

for (let i = 0; i < repeat; i++) {
  for (const suite of selected) {
    totalRuns++;

    const started = Date.now();
    const { code, out, timedOut } = await runOnce(suite);
    const ms = Date.now() - started;

    /* The summary line each suite prints. Printed verbatim so a failure here can
     * be diagnosed without re-running. */
    const summary =
      out.split('\n').find((l) => /^assertions:/.test(l.trim()))?.trim() ??
      out.trim().split('\n').pop()?.trim() ??
      '(no output)';

    /* exit 3 = SKIPPED, and it is kept in its own bucket.
     *
     * A skip is not a pass. Folding it into `ok` would let a suite that never
     * ran be counted as evidence, which is precisely the failure mode this
     * runner was built to end. It is also not a failure: the archive probe has
     * nothing to probe on a fresh clone, and turning that into a red run would
     * train everyone to ignore red. */
    const skipped = !timedOut && code === 3;
    const ok = !timedOut && code === 0;

    if (!ok && !skipped) {
      failedRuns++;
    }

    results.push({ name: suite.name, ok, skipped, code, timedOut, ms, summary });

    console.log(
      `  ${ok ? 'ok  ' : skipped ? 'SKIP' : 'FAIL'}  ${suite.name.padEnd(16)} ` +
        `${String(ms).padStart(6)}ms  ${summary}${repeat > 1 ? `   [${i + 1}/${repeat}]` : ''}`
    );

    if (!ok && !skipped) {
      console.log('        ---- output ----');
      for (const line of out.trim().split('\n').slice(-25)) {
        console.log('        ' + line);
      }
      console.log('        ----------------');
    }
  }
}

console.log();
for (const suite of selected) {
  console.log(`  ${suite.name.padEnd(16)} proves: ${suite.proves}`);
}

console.log();
const skippedRuns = results.filter((r) => r.skipped).length;
const passedRuns = results.filter((r) => r.ok).length;

console.log(
  `suites: ${selected.length} | runs: ${totalRuns} | passed: ${passedRuns} | ` +
    `skipped: ${skippedRuns} | failed: ${failedRuns} | ` +
    (failedRuns === 0 ? 'PASS' : 'FAIL')
);

process.exit(failedRuns === 0 ? 0 : 1);
