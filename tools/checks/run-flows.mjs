#!/usr/bin/env node
/**
 * RUN EVERY FLOW SUITE — the 60 checks that had no runner.
 *
 * ══ THE GAP THIS CLOSES ══════════════════════════════════════════════════════
 *
 * tools/checks/ contains ~114 suites. Until now exactly five were wired into
 * any runner. The rest were files that someone had run by hand at some point,
 * and whose "21/21 passed" figures were quoted in documentation and in the
 * requirement ledger as if they were current evidence.
 *
 * They were not. A test nobody runs is not evidence; it is a transcript of a
 * past afternoon. The ledger was crediting requirements on the strength of
 * numbers that nobody could reproduce without knowing which shell had been used.
 *
 * This runner discovers them, runs them, and exits non-zero if any fails — so
 * the numbers in the docs have a command behind them again.
 *
 * ══ WHY PARALLEL, AND WHY THAT IS SAFE ══════════════════════════════════════
 *
 * Sequentially these take close to an hour, which is long enough that nobody
 * would run them, which reproduces the original problem. Each flow already gets
 * a PRIVATE SQLite database and cookie jar under .arena/flows/<name>/ (see
 * lib/flow-harness.mjs), so they were designed to be isolated; running four at
 * a time is the use the harness was built for, not a shortcut around it.
 *
 * ══ WHAT IS DELIBERATELY EXCLUDED ═══════════════════════════════════════════
 *
 *   · ledger-gate / htaccess-rules / zip-install — already in run-extra
 *   · lock-concurrency — in run-extra as the concurrency suite
 *   · build-requirement-ledger — a builder, not a test
 *   · any file without a Checks/Flow harness that needs a browser or network
 *
 * The exclusion list is EXPLICIT and each entry states why. A pattern-match
 * exclusion would quietly stop covering a suite the day someone renamed it.
 *
 * USAGE
 *   node tools/checks/run-flows.mjs                 # all discovered
 *   node tools/checks/run-flows.mjs --only=pdf-flow
 *   node tools/checks/run-flows.mjs --jobs=4
 *   node tools/checks/run-flows.mjs --list
 */
import { spawn, execFileSync } from 'node:child_process';
import { readdirSync, existsSync, readFileSync, writeFileSync, mkdirSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '..', '..');

/*
 * A suite needs a HEADLESS BROWSER if it imports one.
 *
 * This was first written as a hand-kept list built from `grep -l playwright`,
 * which matched the WORD in comments and produced a list that was wrong in both
 * directions: it blocked acceptance-consistency (never opens a browser) and
 * missed a11y.mjs (imports lib/browser-flow.mjs, which does). The list is gone.
 * A suite that imports browser-flow or playwright is blocked; that is a fact
 * about the file, and it cannot drift.
 *
 * There is no Chromium here and the download CDN is unreachable, so these are
 * BLOCKED: not passes, not product failures. A contrast check that cannot open
 * a page has proven nothing either way, and calling it red would train people
 * to ignore red.
 */
/** Suites that live here but are NOT flow tests, with the reason stated. */
const NOT_A_FLOW = {
  'build-requirement-ledger.mjs': 'a builder that writes the ledger; counting it as a test would be circular',
  'ledger-gate.mjs': 'in run-extra (requirement-ledger)',
  'htaccess-rules.mjs': 'in run-extra (htaccess-rules)',
  'lock-concurrency.mjs': 'in run-extra (concurrency)',
  'zip-install-probe.mjs': 'in run-extra (zip-install)',
  'zip-install-runner.mjs': 'a wrapper for zip-install',
  'run-all.mjs': 'the full orchestrator — it runs the whole suite including browser suites, '
    + 'so running it as one member of a fleet is recursive and took 30 minutes before timing out',
  'run-flows.mjs': 'this file',
};

const argv = process.argv.slice(2);
const only = argv.find((a) => a.startsWith('--only='))?.split('=')[1] ?? null;
const jobs = Number(argv.find((a) => a.startsWith('--jobs='))?.split('=')[1] ?? 4);
const listOnly = argv.includes('--list');
const jsonOut = argv.find((a) => a.startsWith('--json='))?.split('=').slice(1).join('=') ?? null;

/* A suite is a flow if it imports the harness. That is a structural test, not a
 * name match: the harness is what gives the flow a private database, and a file
 * without it is not a flow regardless of what it is called. */
const all = readdirSync(HERE)
  .filter((f) => f.endsWith('.mjs'))
  .filter((f) => !(f in NOT_A_FLOW))
  .sort();

/* Two structural classes, decided by what the file imports rather than by its
 * name, so a rename cannot move a suite between them by accident. */
const needsBrowser = (file) => {
  try {
    const src = readFileSync(join(HERE, file), 'utf8');
    return /from '(\.\/lib\/browser-flow\.mjs|playwright)'/.test(src);
  } catch { return false; }
};
const isFlow = (file) => {
  try {
    return /flow-harness/.test(readFileSync(join(HERE, file), 'utf8'));
  } catch { return false; }
};

const selected = only ? all.filter((f) => f === `${only}.mjs` || f === only) : all;

if (selected.length === 0) {
  console.error(`no suite matches --only=${only}`);
  process.exit(2);
}

if (listOnly) {
  console.log(`${selected.length} flow suites:`);
  for (const f of selected) console.log(`  ${f}`);
  process.exit(0);
}

/*
 * Every child gets the SAME database the runner built or found.
 *
 * scheduler-flow reads VIRA_BASE_DB directly and exits with
 * "no base database at (unset); set VIRA_BASE_DB" when it is absent — a
 * precondition, not a defect, but one the runner must supply. Suites that copy
 * a database and silently fall back to a made-up path are the reason three
 * different filenames drifted apart in the first place.
 */
const TEST_DB_DEFAULT = process.env.VIRA_TEST_DB || '/tmp/vira-regression.sqlite';

const FLOW_ENV = {
  ...process.env,
  VIRA_BASE_DB: process.env.VIRA_BASE_DB || TEST_DB_DEFAULT,
  VIRA_TEST_DB: process.env.VIRA_TEST_DB || TEST_DB_DEFAULT,
};

function runOne(file) {
  return new Promise((done) => {
    const started = Date.now();
    const child = spawn(process.execPath, [join(HERE, file)], {
      cwd: ROOT,
      env: FLOW_ENV,
    });

    let out = '';
    let timedOut = false;
    const timer = setTimeout(() => {
      timedOut = true;
      child.kill('SIGKILL');
    }, 1_800_000);

    child.stdout.on('data', (d) => (out += d));
    child.stderr.on('data', (d) => (out += d));

    child.on('close', (code) => {
      clearTimeout(timer);
      /* A suite reports `--- name: N/M passed ---`. Prefer the counts over the
       * exit code alone: a suite that prints 0/0 and exits 0 proved nothing, and
       * that must not read as a pass. */
      const m = out.match(/---\s+([\w -]+):\s+(\d+)\/(\d+)\s+passed\s---/);
      const asserts = m ? { pass: Number(m[2]), total: Number(m[3]) } : null;

      const noTests = asserts !== null && asserts.total === 0;
      const ok = !timedOut && code === 0 && !noTests;

      done({
        file,
        ok,
        code,
        timedOut,
        noTests,
        asserts,
        ms: Date.now() - started,
        out,
        summary: m ? `${m[2]}/${m[3]}` : `exit ${code}`,
      });
    });
  });
}

/*
 * ── THE PRECONDITION NOBODY DOCUMENTED ────────────────────────────────────
 *
 * Several suites copy a SEEDED database before they start and fail with
 * ENOENT — "no such file or directory, copyfile /tmp/vira-regression.sqlite" —
 * if it is absent. That reads as a broken suite and is not one; it is a
 * missing fixture.
 *
 * Worse, three different filenames were in use (/tmp/vira-demo.sqlite,
 * /tmp/vira-regression.sqlite, /tmp/vira-preview.sqlite) with no single
 * producer, so a developer could build one, run the fleet, and watch suites
 * that use a different name fail for a reason that had nothing to do with the
 * code. Build the canonical one here, once, before anything starts.
 */
const TEST_DB = process.env.VIRA_TEST_DB || '/tmp/vira-regression.sqlite';

/*
 * ensureDb() — AND WHY IT RUNS BEFORE EVERY SUITE, NOT ONCE AT STARTUP.
 *
 * The build was done once, at startup, and that was not enough: a full run
 * takes hours, and something in it (or the sandbox reclaiming /tmp) removed
 * the file partway through. Every suite after that point failed with
 *   ENOENT: copyfile '/tmp/vira-regression.sqlite' -> '.arena/flows/…'
 * which reads as a broken suite and is really a missing fixture.
 *
 * The cost is one EXISTS check per suite. The benefit is that a long run cannot
 * decay: whatever happens to /tmp, the next suite gets a database.
 */
function ensureDb(force = false) {
  if (!force && existsSync(TEST_DB)) return true;
  console.log(`building the seeded test database at ${TEST_DB} …`);
  try {
    execFileSync(process.execPath, [
      join(ROOT, 'docs/tools/php-cli.mjs'),
      join(ROOT, 'tools/checks/make-test-db.php'),
    ], { cwd: ROOT, env: { ...process.env, VIRA_TEST_DB: TEST_DB, VIRA_TEST_DEMO: '1' }, stdio: 'pipe', timeout: 600_000 });
    return true;
  } catch (e) {
    console.error('  could not build the test database:');
    console.error(String(e.stdout ?? '').slice(-800));
    return false;
  }
}

/* Build it once up front for a clear message, then per-suite in the worker. */
ensureDb();

console.log(`\nFLOW SUITES — ${selected.length} discovered, ${jobs} in parallel\n`);

const results = [];
let cursor = 0;
const width = Math.max(...selected.map((f) => f.length));

async function worker() {
  while (cursor < selected.length) {
    const file = selected[cursor++];

    if (needsBrowser(file)) {
      const r = { file, ok: false, skipped: true, reason: 'needs a headless browser; none is installed and the download CDN is unreachable', summary: 'BLOCKED', ms: 0 };
      results.push(r);
      console.log(`  BLOCKED  ${file.padEnd(width)}  ${r.reason}`);
      continue;
    }

    /* A file with neither a browser nor the flow harness is a static analyser.
     * Those are legitimate but they are not flows, and running them here would
     * report "109 suites" while a third of them never opened a page. */
    if (!isFlow(file)) {
      const r = { file, ok: false, skipped: true, reason: 'not a flow suite (no flow-harness import) — static analyser', summary: 'SKIP', ms: 0 };
      results.push(r);
      console.log(`  SKIP     ${file.padEnd(width)}  ${r.reason}`);
      continue;
    }

    ensureDb();
    const r = await runOne(file);
    results.push(r);
    console.log(
      `  ${r.ok ? 'ok  ' : 'FAIL'}  ${r.file.padEnd(width)}  ${String(r.ms).padStart(6)}ms  ${r.summary}` +
        (r.timedOut ? '  TIMEOUT' : '') +
        (r.noTests ? '  NO TESTS RAN' : '')
    );
  }
}

await Promise.all(Array.from({ length: Math.min(jobs, selected.length) }, worker));

const failed = results.filter((r) => !r.ok && !r.skipped);
const skipped = results.filter((r) => r.skipped);
const ran = results.filter((r) => !r.skipped);
const blocked = skipped.filter((r) => r.summary === 'BLOCKED');
const totalAsserts = ran.reduce((n, r) => n + (r.asserts?.total ?? 0), 0);
const passedAsserts = ran.reduce((n, r) => n + (r.asserts?.pass ?? 0), 0);

console.log();
for (const r of failed) {
  console.log(`  ── ${r.file} ───────────────────────────────`);
  for (const line of r.out.trim().split('\n').filter((l) => /FAIL|Error|error:/.test(l)).slice(0, 8)) {
    console.log(`     ${line.slice(0, 200)}`);
  }
}

console.log(
  `\nsuites: ${results.length} | ran: ${ran.length} | passed: ${ran.length - failed.length} | ` +
    `failed: ${failed.length} | skipped: ${skipped.length} (blocked: ${blocked.length}) | ` +
    `assertions: ${passedAsserts}/${totalAsserts} | ` +
    (failed.length === 0 ? 'PASS' : 'FAIL') +
    '\n'
);
if (blocked.length) {
  console.log(`  ${blocked.length} suite(s) need a headless browser and were NOT run — they are not`);
  console.log('  passes, and they are not product failures either.\n');
}

/*
 * --json= writes the run so it can be merged into the ledger evidence. Shape is
 * deliberately simple and stable; merge-flow-evidence.mjs is the only consumer.
 * `blocked` and `skipped` are carried through, not dropped, so the merge can
 * refuse them with a reason instead of silently counting them.
 */
if (jsonOut) {
  const payload = {
    generated_at: new Date().toISOString(),
    suites: results.map((r) => ({
      name: r.file.replace(/\.mjs$/, ''),
      ms: r.ms,
      blocked: Boolean(r.skipped && r.summary === 'BLOCKED'),
      skipped: Boolean(r.skipped && r.summary !== 'BLOCKED'),
      reason: r.reason ?? null,
      ok: Boolean(r.ok),
      assertions: r.asserts ?? null,
      exit: r.code ?? null,
    })),
  };
  mkdirSync(dirname(resolve(ROOT, jsonOut)), { recursive: true });
  writeFileSync(resolve(ROOT, jsonOut), JSON.stringify(payload, null, 2) + '\n');
  console.log(`  wrote ${jsonOut}`);
}

process.exit(failed.length === 0 ? 0 : 1);
