#!/usr/bin/env node
/**
 * VIRA CRM — one command, whole regression suite.
 *
 *   node tools/checks/run-all.mjs                # FULL run (authoritative)
 *   node tools/checks/run-all.mjs --repeat 2     # full run, twice, must match
 *   node tools/checks/run-all.mjs --fast         # skips browser suites — NEVER authoritative
 *
 * EXIT CODES
 * ----------
 *   0  PASSED      — every required suite ran, every assertion passed
 *   1  FAILED      — a suite ran and failed, or isolation/repeatability broke
 *   2  INCOMPLETE  — a required suite did not run (e.g. `--fast`)
 *   3  LOCKED      — another run holds the execution lock (see lib/run-lock.mjs)
 *
 * The distinction matters. An incomplete run is not a passing run: `--fast` used
 * to print PASSED with exit 0 while silently skipping five suites, which is the
 * failure mode this file now exists to prevent. Any skip of a required suite
 * makes the verdict INCOMPLETE and the exit code non-zero, no matter how many
 * assertions passed.
 *
 * WHAT IS REQUIRED
 * ----------------
 * Every suite in SUITES is `required: true`. There is no per-suite opt-out; the
 * only way to skip is the global `--fast` flag, which is itself an explicit,
 * visible declaration whose result can never be reported as PASSED.
 *
 * WHY THE FLOWS NO LONGER INTERFERE
 * ---------------------------------
 * Each flow used to share one database, so it was order dependent: `authed-flow`
 * rotated the admin password, sessions lived in the same table, and
 * `crud-flow`'s inserted rows changed counts other checks asserted on.
 *
 * Now every flow builds a private database from the seeded baseline (see
 * `.arena/flows/<name>/`) and sets its own password. Browser suites go further
 * and start their own dev server on an OS-assigned port (lib/browser-flow.mjs),
 * so they no longer depend on a server already running on :8080 — that
 * dependency used to make them "unavailable" for reasons unrelated to the code.
 *
 * The runner asserts at the end that the shared database is unchanged in row
 * counts. `--repeat` runs the whole suite twice and fails if any suite's totals
 * differ.
 */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn, spawnSync, execFileSync } from 'node:child_process';

import { ROOT, php } from './lib/flow-harness.mjs';
import { acquireRunLock, EXIT_LOCKED } from './lib/run-lock.mjs';

const EXIT = { PASSED: 0, FAILED: 1, INCOMPLETE: 2 };

const argv = process.argv.slice(2);

if (argv.includes('--help') || argv.includes('-h')) {
  console.log(`VIRA CRM regression runner

  node tools/checks/run-all.mjs              full run — authoritative
  node tools/checks/run-all.mjs --repeat 2   full run twice, totals must match
  node tools/checks/run-all.mjs --fast       skip browser suites (exit 2, INCOMPLETE)
  node tools/checks/run-all.mjs --force-lock override a lock you know is stale

Exit codes: 0 passed, 1 failed, 2 incomplete (a required suite did not run),
              3 locked (another run holds the lock).`);
  process.exit(0);
}

const fast = argv.includes('--fast');

/*
 * --only <id[,id]> runs a named subset.
 *
 * The full roster takes about ninety minutes, which is too long to reach for
 * while changing one suite or one piece of the runner itself. Without a subset
 * flag the alternatives are to wait, or to run the suite's script by hand — and
 * running by hand is exactly what hid three environment bugs reported in c4fc300:
 * each of those suites passed by hand and failed under the runner.
 *
 * A subset run is NEVER authoritative. It is forced INCOMPLETE, because a
 * required suite that was not executed is a suite this run proves nothing about
 * — the same rule --fast already follows.
 */
const onlyIndex = argv.indexOf('--only');
const onlyIds = onlyIndex === -1 ? null : String(argv[onlyIndex + 1] || '').split(',').map((s) => s.trim()).filter(Boolean);

const repeatIndex = argv.indexOf('--repeat');
const repeats = repeatIndex === -1 ? 1 : Math.max(1, Number(argv[repeatIndex + 1] || 2));

const NODE = process.execPath;

/**
 * The suite, in dependency order.
 *
 * `required: true` on every entry. The list is not order-dependent any more —
 * `--repeat` proves it — but a stable order keeps output readable.
 */
/**
 * The suite list, optionally replaced by `VIRA_RUNNER_SUITES_FILE`.
 *
 * That hook exists so `runner-contract.mjs` can test this runner's exit codes
 * against stub suites in seconds instead of running all 18. It is read from a
 * file rather than an env var so a long list does not have to survive shell
 * quoting. In production the variable is unset and the list below is used.
 */
/*
 * The environment every in-process PHP suite needs.
 *
 * These suites boot Laravel themselves, so they must be told which database to
 * use. It is deliberately NOT database/database.sqlite: a regression run that
 * writes to the project's own database cannot be trusted to report what it
 * measured, and one stray `migrate` against it once ran the customer_phones
 * migration that decision C-4 forbids.
 *
 * APP_KEY must decode to exactly 32 bytes. A base64 string built from a
 * readable sentence decodes to 30 and Laravel reports it as "Unsupported cipher
 * or incorrect key length" — which surfaces as a bare 500 only on pages that
 * start a session, so a suite can look green while every real page is broken.
 */
/*
 * BROWSER DEFAULTS, DETECTED RATHER THAN TYPED.
 *
 * Seventeen suites are `kind: 'browser'`. They read three variables —
 * VIRA_PLAYWRIGHT, VIRA_CHROMIUM, VIRA_CHROMIUM_LIBS — through
 * lib/browser-flow.mjs. Nothing in the runner used to set them, so a full run
 * had to be preceded by a hand-typed export line, which is exactly the kind of
 * step that gets forgotten and then reads as an environment failure.
 *
 * tools/dev/provision-chromium.sh puts the pieces at these paths. Defaulting
 * here means `node tools/checks/run-all.mjs` is enough, and a runner that has
 * a system Chromium can still override with the variables.
 *
 * LD_LIBRARY_PATH is the one that matters and is easy to miss: the browser is
 * launched by browser-flow.mjs with its own env, so the path must reach the
 * CHILD process this runner spawns, not just this one.
 */
const BROWSER_DEFAULTS = {
  VIRA_PLAYWRIGHT: process.env.VIRA_PLAYWRIGHT || '/tmp/browser/node_modules',
  VIRA_CHROMIUM: process.env.VIRA_CHROMIUM || '/tmp/chromium',
  VIRA_CHROMIUM_LIBS: process.env.VIRA_CHROMIUM_LIBS || '/tmp/nsslib',
};

if (!process.env.LD_LIBRARY_PATH?.includes(BROWSER_DEFAULTS.VIRA_CHROMIUM_LIBS)) {
  process.env.LD_LIBRARY_PATH = [BROWSER_DEFAULTS.VIRA_CHROMIUM_LIBS, process.env.LD_LIBRARY_PATH]
    .filter(Boolean)
    .join(':');
}

const SUITE_ENV = {
  APP_ENV: 'testing',
  APP_NAME: 'VIRA CRM',
  APP_KEY: 'base64:' + 'A'.repeat(43) + '=',
  DB_CONNECTION: 'sqlite',
  DB_DATABASE: process.env.VIRA_BASE_DB || '/tmp/vira-regression.sqlite',
  VIRA_BASE_DB: process.env.VIRA_BASE_DB || '/tmp/vira-regression.sqlite',
  /*
   * VIRA_SCHEMA_DB — the database the schema and RBAC documents are generated
   * FROM. Without it, tools/generate-schema-doc.mjs falls back to
   * database/database.sqlite, which does not exist in a clean checkout, so
   * schema-dump.php printed its usage text and docs-integrity reported two
   * failures that were nothing but a missing variable. Observed directly: the
   * same two checks pass as soon as this is set.
   */
  VIRA_SCHEMA_DB: process.env.VIRA_SCHEMA_DB || process.env.VIRA_BASE_DB || '/tmp/vira-regression.sqlite',
  VIRA_FLOW_ROOT: process.env.VIRA_FLOW_ROOT || '/tmp/vira-flows',
  /*
   * The review surface is part of what is under test.
   *
   * routes/review.php is registered from bootstrap/app.php only when
   * config('review.enabled') is true, and two suites exercise it: accounting-flow
   * enumerates routes through it, and review-authz asserts that each role is
   * refused the pages it lacks. Neither can say anything true about a surface
   * that is not mounted — a 404 and a 403 are opposite verdicts.
   *
   * It stays false in production; .env.example ships VIRA_REVIEW_ENABLED=false.
   */
  VIRA_REVIEW_ENABLED: process.env.VIRA_REVIEW_ENABLED || 'true',
  // Paths, not binaries: browser-flow.mjs launches the browser itself and
  // needs to find all three.
  ...BROWSER_DEFAULTS,
};

/*
 * ── PRE-FLIGHT: THE REGRESSION DATABASE MUST ACTUALLY HAVE A SCHEMA ─────────
 *
 * Every PHP suite in this roster runs against DB_DATABASE, which defaults to
 * /tmp/vira-regression.sqlite. On a fresh machine that path does not exist, and
 * the suites then fail in ways that look like product bugs and are not: authz
 * and policies exit non-zero with "no such table: roles", docs-integrity reports
 * the schema and RBAC documents as stale, navigation reports 403s because no
 * user can be resolved, and the run takes twenty minutes to say so.
 *
 * Worse than absent is PRESENT AND EMPTY. A zero-byte file passes an
 * `existsSync` check and then behaves exactly like a missing schema, so the
 * guard checks the SIZE and, when sqlite is available, that the table count is
 * plausible — not merely that a path exists.
 *
 * This is a precondition check, not a repair: it never builds the database,
 * because a runner that silently creates its own fixture is a runner whose
 * results depend on state a previous run left behind.
 *
 * A schema is necessary and not sufficient. Suites address literal ids --
 * T-AZ-09 deletes customer 1 to prove it is refused -- and a database built
 * without VIRA_TEST_DEMO=1 has the tables and no rows, so those checks assert
 * about a missing record and report 404 rather than 403. The guard therefore
 * also requires the customers table to be populated, and says which flag was
 * missing rather than leaving it to be rediscovered.
 */
{
  const dbPath = SUITE_ENV.DB_DATABASE;
  const size = fs.existsSync(dbPath) ? fs.statSync(dbPath).size : 0;

  if (size < 4096) {
    console.error(
      `\nCannot run: the regression database at ${dbPath} is `
      + `${size === 0 ? 'missing' : 'empty'} (${size} bytes).\n\n`
      + 'Every PHP suite in this roster runs against it, and without a schema they\n'
      + 'fail in ways that look like product defects. Build it first:\n\n'
      + `  VIRA_TEST_DB=${dbPath} PHP_WASM_PATH=<path> node docs/tools/php-cli.mjs tools/checks/make-test-db.php\n\n`
      + 'Then run this again.\n',
    );
    process.exit(2);
  }

  /* The schema is there; is there anything in it? Counted with python3 because
   * it is already a hard dependency of the suites that this guard protects, and
   * sqlite3(1) is not guaranteed on a cPanel box. A failure to interrogate is
   * not treated as an empty database -- that would fail the run for the wrong
   * reason on a machine that simply lacks the interpreter. */
  const probe = spawnSync('python3', ['-c',
    `import sqlite3; c = sqlite3.connect(${JSON.stringify(dbPath)}); `
    + `print(c.execute('select count(*) from customers').fetchone()[0])`,
  ], { encoding: 'utf8' });

  if (probe.status === 0) {
    const n = Number((probe.stdout || '').trim());
    if (Number.isFinite(n) && n === 0) {
      console.error(
        `\nCannot run: ${dbPath} has a schema but no customers.\n\n`
        + 'Suites address literal ids — T-AZ-09 deletes customer 1 to prove the\n'
        + 'deletion is refused — and with an empty table they assert about a row\n'
        + 'that is not there, reporting 404 instead of 403.\n\n'
        + `  VIRA_TEST_DB=${dbPath} VIRA_TEST_DEMO=1 PHP_WASM_PATH=<path> \\\n    node docs/tools/php-cli.mjs tools/checks/make-test-db.php\n`,
      );
      process.exit(2);
    }
  }
}

const SUITES = (() => {
  const override = process.env.VIRA_RUNNER_SUITES_FILE;

  if (override && fs.existsSync(override)) {
    const parsed = JSON.parse(fs.readFileSync(override, 'utf8'));
    if (Array.isArray(parsed) && parsed.length) return parsed;
  }

  return [
  /*
   * THE ONLY DATABASE-BACKED ENTRY WITHOUT AN ENVIRONMENT.
   *
   * Every neighbouring suite passes `env: SUITE_ENV`, which pins DB_DATABASE to the
   * regression file these tests were built against. This one did not, so it inherited
   * `.env` — a different database — and any test whose fixture reads a seeded row
   * failed with 'No query results' while passing when run through the harness.
   *
   * FileRetentionTest and FileUploadRateLimitTest both read the seeded admin account,
   * so this is where it showed up. It was not a bug in those tests: two classes
   * reported 0 assertions in this roster and 13/9 assertions everywhere else.
   */
  { id: 'unit', label: 'Unit + feature tests', kind: 'php', script: 'tests/run.php', required: true, env: SUITE_ENV },
  { id: 'views', label: 'Blade compilation', kind: 'php', script: 'tools/checks/views.php', required: true, env: SUITE_ENV },
  { id: 'authorization', label: 'Authorization (PHP)', kind: 'php', script: 'tools/checks/authz.php', required: true, env: SUITE_ENV },
  { id: 'policies', label: 'Record-level policies (PHP)', kind: 'php', script: 'tools/checks/policies.php', required: true, env: SUITE_ENV },
  // REQ-10.03: routes/web.php claims every authenticated route declares the
  // permission it needs. That claim was previously unverified, so this suite
  // exists to make it a control rather than a comment.
  { id: 'route-permissions', label: 'Route permission audit (PHP)', kind: 'php', script: 'tools/checks/route-permissions.php', required: true, env: SUITE_ENV },
  // EVERY ROUTE, ASKED FOR A RESPONSE. The list comes from the live router, so
  // a route added tomorrow is swept tomorrow. Exists because a missing import
  // in one FormRequest made every customer create return 500 while the suite
  // stayed green: the narrower tests asserted a row existed, and seeded rows
  // exist whether or not the POST worked.
  { id: 'cutover-runbook', label: 'Cutover runbook: commands, env keys and headers match the app', kind: 'node', script: 'tools/checks/cutover-runbook.mjs', required: true },
  /* required:true is the roster's rule — no suite may be quietly optional, because
   * an optional check that starts failing is indistinguishable from one that was
   * never meant to run. This suite exits 1 on a genuine problem (an unparseable
   * lock file, a missing dependency, a package without provenance) and 0 only
   * when there is a valid lock file OR the absence is documented and BLOCKED.
   * Both of those are pass outcomes, so it belongs in the required set. */
  /*
   * The label used to read "(BLOCKED: no registry)" and the suite was written to
   * prove that a lock could not be produced. It can: the lock is derived from the
   * versions vendor/ was actually built from, which is a record rather than a
   * resolution. Renamed so the gate does not keep announcing a blocker that is
   * gone.
   */
  { id: 'composer-lock', label: 'composer.lock present, every package with provenance', kind: 'node', script: 'tools/checks/composer-lock-acceptance.mjs', required: true },
  /*
   * And it must match the table it was derived from. Without this, a dependency
   * bump in reconstruct-vendor.py updates vendor/ and leaves the lock pointing at
   * versions nobody installed — the exact drift a lock exists to prevent.
   */
  { id: 'composer-lock-fresh', label: 'composer.lock matches the versions vendor/ was built from', kind: 'node', script: 'tools/checks/composer-lock-fresh.mjs', required: true },
  /*
   * composer.json must declare the extensions the application treats as required.
   * It declared none of the seven, so `composer install` would succeed on a host
   * that fatals on the first Persian string. The installer knew; the manifest
   * disagreed; nothing compared them. This compares them.
   */
  { id: 'ext-declarations', label: 'composer.json declares every extension the application requires', kind: 'node', script: 'tools/checks/ext-declarations.mjs', required: true },
  /*
   * The two PHP tests for file retention and upload limits, run as a suite.
   * Without this, their ids are invisible to the traceability map (it scans
   * tools/checks/*.mjs for check() calls, and a PHP test declares nothing it can
   * read) and the catalogue reports finished work as unimplemented.
   */
  { id: 'file-retention-suite', label: 'file retention + upload rate limit (PHP tests)', kind: 'node', script: 'tools/checks/file-retention-suite.mjs', required: true },
  { id: 'tls-proxy', label: 'TLS terminator + proxy behaviour, security headers over TLS', kind: 'node', script: 'tools/checks/tls-proxy.mjs', required: true },
  { id: 'navigation-clarity', label: 'Every enabled sidebar entry reaches a real page; no false coming-soon', kind: 'node', script: 'tools/checks/navigation-clarity.mjs', required: true },
  { id: 'route-smoke', label: 'Every GET and POST route responds without a fatal', kind: 'node', script: 'tools/checks/route-smoke.mjs', required: true },
  // Composer state: what is declared vs installed, and the absent lock file.
  // A missing lock is a reproducibility risk, so it is asserted, not noted.
  { id: 'composer-integrity', label: 'Composer declared vs installed', kind: 'node', script: 'tools/checks/composer-integrity.mjs', required: true },
  // Query counts and N+1 detection under a realistic data volume. Every other
  // suite asserts on rendered HTML, which cannot see four hundred queries.
  { id: 'query-performance', label: 'Query count + N+1 (isolated volume DB)', kind: 'php', script: 'tools/checks/query-performance.php', required: true, env: SUITE_ENV },
  { id: 'source-extraction', label: 'Every requirement cites real text in the 15-section source (§2)', kind: 'node', script: 'tools/checks/source-extraction.mjs', required: true },
  { id: 'ui-evidence', label: 'UI evidence structure + no fabricated review claims (§6)', kind: 'node', script: 'tools/checks/ui-evidence-status.mjs', required: true },
  { id: 'acceptance-consistency', label: 'Acceptance document numbers match the data (§17)', kind: 'node', script: 'tools/checks/acceptance-consistency.mjs', required: true },
  { id: 'docs-integrity', label: 'Docs present + traceability current', kind: 'node', script: 'tools/checks/docs-integrity.mjs', required: true },
  /*
   * NOT SUITE_ENV: this suite must run with CSRF LIVE.
   *
   * VerifyCsrfToken::handle() short-circuits on `runningInConsole() &&
   * runningUnitTests()`, and `runningUnitTests()` is true whenever APP_ENV is
   * `testing`. Under SUITE_ENV — which the runner spreads into every suite —
   * the CSRF middleware is therefore inert, so a POST with no token is
   * processed and redirected (302) instead of rejected (419).
   *
   * T-AUTH-05 asserts exactly 419 and says so in a comment: it is the only
   * place CSRF enforcement is observable at all, and it must not accept 302.
   * The two requirements are contradictory, so this suite gets `local` and
   * keeps a real APP_KEY. Everything else it needs — the isolated database,
   * the flow root — is supplied per-render by the harness, not by the parent
   * environment. Verified directly: same command, APP_ENV=testing -> 302,
   * APP_ENV=local -> 419.
   */
  { id: 'flow-login', label: 'Flow: login', kind: 'node', script: 'tools/checks/login-flow.mjs', required: true, env: { ...SUITE_ENV, APP_ENV: 'local' } },
  { id: 'flow-authed', label: 'Flow: authenticated', kind: 'node', script: 'tools/checks/authed-flow.mjs', required: true },
  { id: 'flow-authz', label: 'Flow: authorization', kind: 'node', script: 'tools/checks/authz-flow.mjs', required: true },
  { id: 'flow-crud', label: 'Flow: CRUD', kind: 'node', script: 'tools/checks/crud-flow.mjs', required: true },
  // Creating a customer, asserted from the RESPONSE rather than from a table
  // scan. The checks that used to cover this read `order by id desc limit 1`
  // after the POST and asserted > 0, which passes on seeded rows whether or not
  // the request worked — that is how a 500 on every customer create stayed green.
  { id: 'customer-create', label: 'Customer create: real success, new id, isolation', kind: 'node', script: 'tools/checks/customer-create.mjs', required: true },
  { id: 'expert-workload', label: 'Expert workload report, reconciled against SQL (REQ-05.05/09.07)', kind: 'node', script: 'tools/checks/expert-workload.mjs', required: true },
  { id: 'project-assignment', label: 'Attach an expert to a project + effect on the report (REQ-05.05)', kind: 'node', script: 'tools/checks/project-assignment.mjs', required: true },
  { id: 'contract-report', label: 'Contract report: derived expiring state, reconciled buckets (REQ-09.04)', kind: 'node', script: 'tools/checks/contract-report.mjs', required: true },
  { id: 'project-keyword', label: 'Keyword CRUD + count computed from rows, not typed (REQ-05.03)', kind: 'node', script: 'tools/checks/project-keyword.mjs', required: true },
  { id: 'seo-packages', label: 'SEO package admin + keyword ceiling effect (REQ-15.01)', kind: 'node', script: 'tools/checks/seo-packages.mjs', required: true },
  { id: 'seo-website', label: 'SEO website address: valid, invalid, empty, legacy (REQ-05.02)', kind: 'node', script: 'tools/checks/seo-website.mjs', required: true },
  // Needs SUITE_ENV: it renders through the app to prove the renderers refuse to
  // boot without DB_DATABASE, and that proof only means something when
  // DB_DATABASE is otherwise valid. Without it the refusal test passed for the
  // wrong reason and the suite reported 13/14 from a clean environment.
  { id: 'migration-safety', label: 'Migration up/down/re-up on a disposable database', kind: 'node', script: 'tools/checks/migration-safety.mjs', required: true, env: SUITE_ENV },
  /*
   * REQ-15.04 said "upgrading without deleting data" could not be proven here
   * because the product has only one schema generation. That was too narrow:
   * the history is 22 ordered steps, so a database at step N is a previous
   * version. This builds step N, inserts rows, upgrades, and requires the rows
   * to survive by identity. Run across six different cut points.
   */
  { id: 'upgrade-preserves-data', label: 'REQ-15.04 — an upgrade over populated data keeps every row', kind: 'php', script: 'tools/checks/upgrade-preserves-data.php', required: true, env: SUITE_ENV },
  { id: 'admin-config', label: '§15 config screens and their effects (REQ-15.01)', kind: 'node', script: 'tools/checks/admin-config.mjs', required: true },
  { id: 'work-item-report', label: 'Due/done/overdue report + project owner filter (REQ-09.04)', kind: 'node', script: 'tools/checks/work-item-report.mjs', required: true },
  { id: 'phase4-integration', label: 'Phase 4 integration scenarios A–I end to end', kind: 'node', script: 'tools/checks/phase4-integration.mjs', required: true },
  { id: 'ui-modules', label: 'UI audit of the post-phase-3 modules: payroll, reports, org, settings', kind: 'browser', script: 'tools/checks/ui-modules.mjs', required: true },
  { id: 'security-headers', label: 'Security headers + session cookie flags over real HTTP (§10-5)', kind: 'node', script: 'tools/checks/security-headers.mjs', required: true },
  { id: 'ui-shots-auth', label: 'Login and employees at eight widths', kind: 'browser', script: 'tools/checks/ui-shots-auth.mjs', required: true },
  { id: 'security-deployment', label: 'Proxy IP detection, session invalidation/expiry, keys, backup path guards', kind: 'node', script: 'tools/checks/security-deployment.mjs', required: true },
  { id: 'backup-driver-matrix', label: 'Backup strategy per driver: refusals, format compatibility, guards', kind: 'node', script: 'tools/checks/backup-driver-matrix.mjs', required: true },
  { id: 'backup-hardening', label: 'Backup encryption at rest, key gates, document-root refusal (§14)', kind: 'node', script: 'tools/checks/backup-hardening.mjs', required: true },
  { id: 'flow-projects', label: 'Flow: projects', kind: 'node', script: 'tools/checks/project-flow.mjs', required: true },
  { id: 'flow-credentials', label: 'Flow: credentials (§6)', kind: 'node', script: 'tools/checks/credential-flow.mjs', required: true },
  // SECURITY AUDIT — the confidential export: who may take the passwords out,
  // what is written to disk, and that reveal does not imply export.
  { id: 'credential-export', label: 'Security: credential export (§6)', kind: 'node', script: 'tools/checks/credential-export-audit.mjs', required: true },
  // SECURITY AUDIT — the audit trail page: who may read it, that reading is
  // itself logged, that no secret reaches the HTML, and that it is read-only.
  { id: 'audit-log-page', label: 'Security: audit log page (§10)', kind: 'node', script: 'tools/checks/audit-log-page.mjs', required: true },
  // SETTINGS — the `settings` table, `Setting::get()/set()` and the
  // `settings.view`/`settings.manage` permissions already existed, and four
  // call sites already read the values; `Setting::set()` simply had no callers.
  // This proves the screen saves, records history, is audited, is refused
  // without the permission, and — the only check that really matters — that a
  // saved threshold moves what the dashboard reports.
  { id: 'settings-page', label: 'Settings screen persists and drives behaviour (§15)', kind: 'node', script: 'tools/checks/settings-page.mjs', required: true },
  // GLOBAL SEARCH — REQ-09.01 was recorded as NOT_IMPLEMENTED ("no global
  // search"). The topbar search form is on every authenticated page and
  // Customer::scopeSearch() covers all four fields §3 names. This proves it
  // works from a page that is not the customers list, rather than adding a
  // /search route to make a checklist item go green.
  { id: 'global-search', label: 'Global customer search (§9 REQ-09.01)', kind: 'node', script: 'tools/checks/global-search.mjs', required: true },
  /*
   * RECOVERED SUITES. These six end-to-end suites have existed in
   * tools/checks/ and passed when run by hand, but none was ever listed here,
   * so the "42/42 suites" regression figure silently excluded 121 assertions
   * covering contracts, templates, PDF generation, payroll, accounting,
   * organisation and work items. Registering them is the fix; the suites
   * themselves were not changed.
   */
  { id: 'contracts-flow', label: 'Contracts + template bank + finalisation (REQ-04)', kind: 'node', script: 'tools/checks/contracts-flow.mjs', required: true },
  /*
   * The three file flows over HTTP (§15, REQ-10.06).
   *
   * Required: upload is the one feature whose happy path can look fine while
   * being completely absent — a page with a form and a table with no writer
   * renders perfectly. This suite is the only place a real file travels through
   * the router, the permission gate and the controller, and the only place a
   * download is compared byte-for-byte with what was uploaded.
   */
  { id: 'attachments-flow', label: 'File flows: signed contract, employee contract, invoice scan (§15)', kind: 'node', script: 'tools/checks/attachments-flow.mjs', required: true },
  /*
   * The two-day reminder rule (§5-2, REQ-12.01–12.02) and the expected amount on
   * the notification (GAP-P2-05). Both are about what the manager SEES on the
   * landing page, which is a rendering question the unit tests cannot answer.
   */
  { id: 'reminder-window', label: 'Reminder window + amount on the notification (§5-2)', kind: 'node', script: 'tools/checks/reminder-window.mjs', required: true },
  /*
   * Suites added after the forensic audit.
   *
   * reminder-e2e closes a seam: scheduler-flow proved creation and
   * reminder-window proved filtering, but nothing followed one obligation from
   * a project's due date through the real generator to the manager's inbox.
   *
   * reschedule found a live defect — a due date moved within the same billing
   * period left the obligation on the old date forever, and a move to a new
   * period left a stale row beside a fresh one. Both are fixed and pinned here.
   *
   * security-throttle-idor tests the login throttle that existed and had no
   * test, plus cross-record refusal as a non-superadmin — the only way to prove
   * RBAC, since hasPermission() short-circuits for a superadmin.
   *
   * traceability-map and gates keep generated claims from drifting from
   * reality. backup-private-files is PG-5's implementation leg.
   */
  { id: 'reminder-e2e', label: 'Reminder end to end: schedule → generator → inbox (§5-2)', kind: 'node', script: 'tools/checks/reminder-e2e.mjs', required: true },
  { id: 'reschedule', label: 'Rescheduling: a moved due date follows the obligation', kind: 'node', script: 'tools/checks/reschedule.mjs', required: true },

  /* §5 of the final directive. These three exist because the directive names
   * three properties that had no test at all: the environment cannot be
   * downgraded by a request, a suite cannot delete committed evidence, and a
   * view-only role is refused the surfaces it must not see. */
  { id: 'app-env-immutability', label: '§5.2 — a request cannot downgrade APP_ENV', kind: 'node', script: 'tools/checks/app-env-immutability.mjs', required: true },
  /*
   * REQ-15.05 asked that deployment values come from the environment. The
   * status row said ".env driven" beside "no hardcode audit" -- a claim nobody
   * tested. This audits secrets, machine paths, env() usage and template
   * coverage. It found five variables the code requires that .env.example never
   * mentioned, which is a feature that silently stays off on a fresh install.
   */
  { id: 'hardcode-audit', label: 'No hardcoded secrets, paths or undocumented env vars (REQ-15.05)', kind: 'node', script: 'tools/checks/hardcode-audit.mjs', required: true },
  /*
   * REQ-11.05's row said "empty/error states exist" -- which answers none of the
   * four clauses (understandable error, confirmation for destructive actions,
   * short/stepped forms, clear navigation) and mentions success not at all.
   * This audits all four structurally and says what it cannot check.
   */
  { id: 'ui-states-audit', label: 'REQ-11.05 — error, confirm, form sections, success, empty, breadcrumbs', kind: 'node', script: 'tools/checks/ui-states-audit.mjs', required: true },
  { id: 'evidence-protection', label: '§5.3 — a browser suite cannot delete committed evidence', kind: 'node', script: 'tools/checks/evidence-protection.mjs', required: true },
  { id: 'non-superadmin-permissions', label: '§5.4 — every restricted role refused what it must not see', kind: 'node', script: 'tools/checks/non-superadmin-permissions.mjs', required: true },
  { id: 'security-throttle-idor', label: 'Login throttle + cross-record refusal as a restricted user', kind: 'node', script: 'tools/checks/security-throttle-idor.mjs', required: true },
  { id: 'traceability-map', label: 'Requirement → test → evidence map is current and honest (F-07)', kind: 'node', script: 'tools/checks/traceability-map.mjs', required: true },
  { id: 'backup-private-files', label: 'PG-5: private files + database backup and restore, SHA-256 verified', kind: 'node', script: 'tools/checks/backup-private-files.mjs', required: true },
  { id: 'gates', label: 'Five production gates: definitions, evidence and blockers (§12)', kind: 'node', script: 'tools/checks/gates.mjs', required: true },
  { id: 'requirements-counts', label: 'The three requirement sources, counted and never summed (§2)', kind: 'node', script: 'tools/checks/requirements-counts.mjs', required: true },
  { id: 'key-management', label: 'Key separation, absence and rotation status (§8)', kind: 'node', script: 'tools/checks/key-management.mjs', required: true },
  { id: 'rtl-static', label: 'RTL, Persian font and labels measured without a browser (§11)', kind: 'node', script: 'tools/checks/rtl-static.mjs', required: true },
  /*
   * The stylesheet has no behavioural test, by definition — no assertion about
   * a request can tell you that `.v-card__title` was defined twice at two
   * different sizes, or that a focus ring referenced a shadow token and was
   * therefore dropped by the browser. Those were found by reading screenshots.
   * This suite reads the CSS instead, so the next one is found by a test.
   */
  { id: 'design-system', label: 'Stylesheet integrity: duplicates, tokens, focus rings (§11)', kind: 'node', script: 'tools/checks/design-system.mjs', required: true },
  /*
   * Document-level accessibility over real rendered HTML. A screenshot review
   * is worst at exactly these failures — a missing label or an unnamed icon
   * button is invisible to a sighted reviewer and fatal to a screen reader
   * user. Needs a seeded database and a sign-in, so it gets SUITE_ENV.
   */
  { id: 'a11y-static', label: 'Accessibility from the rendered document, 22 pages (§13)', kind: 'node', script: 'tools/checks/a11y-static.mjs', required: true, env: SUITE_ENV },
  /*
   * Forms must work with JavaScript switched off. The customer form's website
   * rows lived inside an Alpine <template x-for> and Alpine is not shipped, so
   * those inputs never reached the DOM at all — a user could not record a
   * website, and the server silently received nothing. No existing suite could
   * see it, because they all drive the server directly.
   */
  { id: 'form-progressive', label: 'Forms are complete without JavaScript (§11)', kind: 'node', script: 'tools/checks/form-progressive.mjs', required: true, env: SUITE_ENV },
  /*
   * §3 customer dossier: invoices in the central profile, domain search, and the
   * permission gate that stops the dossier becoming a way to read financials a
   * user is otherwise refused (§6).
   */
  { id: 'customer-dossier', label: 'Customer dossier: invoices, domain search, financial gate (§3)', kind: 'node', script: 'tools/checks/customer-dossier.mjs', required: true },
  { id: 'template-to-pdf', label: 'Template -> contract -> finalise -> PDF, one chain (REQ-04/09.05)', kind: 'node', script: 'tools/checks/template-to-pdf.mjs', required: true },
  { id: 'pdf-flow', label: 'PDF generation: Persian, RTL, Jalali, access (REQ-09.05)', kind: 'node', script: 'tools/checks/pdf-flow.mjs', required: true },
  { id: 'payroll-flow', label: 'Payroll periods, amendments, confidentiality (REQ-08)', kind: 'node', script: 'tools/checks/payroll-flow.mjs', required: true },
  { id: 'accounting-flow', label: 'Invoices, ledger, balance sheet (REQ-07)', kind: 'node', script: 'tools/checks/accounting-flow.mjs', required: true },
  { id: 'organization-flow', label: 'Departments and structure (REQ-06)', kind: 'node', script: 'tools/checks/organization-flow.mjs', required: true },
  { id: 'work-item-flow', label: 'Invoices/SEO reports and reminders (REQ-05)', kind: 'node', script: 'tools/checks/work-item-flow.mjs', required: true },
  { id: 'review-seed-check', label: 'Review demo data repeatable, reversible, isolated', kind: 'node', script: 'tools/checks/review-seed-check.mjs', required: true },
  // PRODUCT AUDIT — the ten end-to-end user journeys, run as connected
  // journeys rather than per-module, to catch what breaks at the seams.
  { id: 'e2e-workflows', label: 'End-to-end user journeys (10 flows)', kind: 'node', script: 'tools/checks/e2e-workflows.mjs', required: true },
  /* The OWNER's walk: 22 steps in order on ONE session, each consuming the id the
   * previous step produced, checked against the database and the bytes. The suites
   * above prove each module independently; this one proves the seams between them,
   * which is the only way an owner actually uses the product. */
  { id: 'owner-acceptance', label: 'Owner acceptance walk (22 steps, one session)', kind: 'node', script: 'tools/checks/owner-acceptance.mjs', required: true },
  { id: 'css-audit', label: 'Token discipline', kind: 'node', script: 'tools/checks/css-audit.mjs', required: true },
  /* The bundle the browser loads is generated and gitignored. A source fix that
   * was never built is invisible at runtime, and only this check can see that. */
  { id: 'css-built', label: 'CSS bundle matches the stylesheet sources', kind: 'node', script: 'tools/build-assets.mjs', args: ['--check'], required: true },
  { id: 'contrast', label: 'Contrast', kind: 'node', script: 'tools/checks/contrast.mjs', required: true },
  { id: 'unstyled', label: 'Unstyled classes', kind: 'node', script: 'tools/checks/unstyled.mjs', required: true },
  { id: 'tokens', label: 'Undefined tokens', kind: 'node', script: 'tools/checks/tokens.mjs', required: true },
  { id: 'calendar', label: 'Jalali calendar', kind: 'browser', script: 'tools/checks/calendar.mjs', required: true },
  { id: 'a11y', label: 'Accessibility', kind: 'browser', script: 'tools/checks/a11y.mjs', required: true },
  { id: 'login-shots', label: 'Login page', kind: 'browser', script: 'tools/checks/ui-login-shots.mjs', required: true },
  { id: 'ui-shots', label: 'Layout (11 pages x 7 widths)', kind: 'browser', script: 'tools/checks/ui-shots.mjs', required: true },
  { id: 'table-cards', label: 'Responsive tables (cards on phones)', kind: 'browser', script: 'tools/checks/table-cards.mjs', required: true },
  { id: 'credential-shots', label: 'Credentials render + no secret in DOM', kind: 'browser', script: 'tools/checks/credential-shots.mjs', required: true },
  // REQ-15.04 «شماره نسخه»: the version exists in the files, which
  // cutover-runbook checks, and reaches a real screen, which only a browser
  // can prove. Kept separate from ui-shots because that suite asks about
  // layout, not about whether a specific string is on the page.
  /*
   * The 43 PHP tests, under a real kernel and a real database.
   *
   * These were reported BLOCKED for the whole project on the grounds that
   * Composer and Packagist are unreachable. They are — but every dependency,
   * PHPUnit included, resolves from GitHub, and the blocker was two bugs in the
   * resolver. With those fixed the suite runs, builds its own database from the
   * migrations, and honours owner decision C-4 by refusing to run the
   * customer_phones migration.
   *
   * One suite per process: tests/run.php exits, and spawning a child PHP from
   * inside php-wasm hangs because PHP_BINARY there is a shim.
   */
  { id: 'php-unit', label: 'PHP tests — Unit (real kernel, real database)', kind: 'php', script: 'tools/checks/php-suite.php', env: { VIRA_SUITE: 'Unit' }, required: true },
  /*
   * The Feature suite runs all 54 classes now.
   *
   * It did not before, and the reason is worth keeping: this suite set
   * BCRYPT_ROUNDS=4 "for speed", and that value — not any test — aborted the
   * php-wasm interpreter with `RuntimeError: unreachable` the moment a password
   * was hashed. stdout and stderr die with the trap, so the run produced no
   * summary at all and was recorded as a bare FAIL while 47 of 54 classes were
   * never executed. Measured A/B: rounds=4 -> no output; rounds=12 -> 54/54.
   * The suite now uses the framework default.
   */
  { id: 'php-feature', label: 'PHP tests — Feature (real kernel, real database)', kind: 'php', script: 'tools/checks/php-suite.php', env: { VIRA_SUITE: 'Feature' }, required: true },
  { id: 'pure-backup', label: 'Backup encryption and retention (PHP, real execution)', kind: 'php', script: 'tools/checks/pure-backup.php', required: true },
  /*
   * The framework-free core, driven for real.
   *
   * Most of the product cannot run here: no vendor/, no seeded database, no
   * browser. But the money arithmetic, the Jalali conversion, the credential
   * envelope, the PDF password derivation and the XLSX writer are plain PHP.
   * They were previously "verified" by reading them, which is not verification.
   * This suite loads them and calls them.
   */
  { id: 'pure-core', label: 'Framework-free domain logic (PHP, real execution)', kind: 'php', script: 'tools/checks/pure-core.php', required: true },
  // The requirement counts, derived rather than quoted. Three numbers have
  // been in circulation (137/136/97) because two documents decompose the same
  // 15-section source differently and one of them slips a digit. Anything that
  // states a count must be able to reproduce it.
  { id: 'requirements-reconcile', label: 'Requirement counts derive from the artefacts (F2)', kind: 'node', script: 'tools/checks/requirements-reconcile.mjs', required: true },
  // REQ-09.06 — the export as the APPLICATION serves it: a real download over
  // real HTTP, cell types read out of the sheet XML, and the permission gate
  // proven with two accounts that differ only in projects.view_financials.
  // It was never registered because it could not start; it can start now, and
  // T-XLSX-8, T-XLSX-9 and T-XLSX-9b — the checks the owner named as
  // insufficiently proven — all run and pass.
  { id: 'xlsx-flow', label: 'XLSX export over HTTP + permission gate (REQ-09.06)', kind: 'node', script: 'tools/checks/xlsx-flow.mjs', required: true },
  // REQ-05.17 / REQ-12.05 — the Scheduler's real execution path. Proves the
  // command CREATES the obligations a schedule implies, that a second run
  // creates nothing, and that the uniqueness the command's own docblock relies
  // on is actually enforced by the database. It cannot certify host cron, and
  // does not claim to: that needs evidence from the host (blocker V-1, PG-3).
  { id: 'scheduler-flow', label: 'Scheduler execution path + idempotency (REQ-05.17)', kind: 'node', script: 'tools/checks/scheduler-flow.mjs', required: true },
  // REQ-09.06 — the XLSX the export produces, judged by a foreign reader.
  // Separate from xlsx-flow (which proves the application serves it) because
  // this asks whether the FILE is valid to an implementation that has never
  // seen this code. It reports BLOCKED, not green, when openpyxl is absent.
  { id: 'xlsx-format', label: 'XLSX is valid to an independent reader (REQ-09.06)', kind: 'php', script: 'tools/checks/xlsx-format-validation.mjs', required: true },
  { id: 'version-shots', label: 'Application version visible at 6 widths (REQ-15.04)', kind: 'browser', script: 'tools/checks/version-shots.mjs', required: true },
  { id: 'overflow-1024', label: 'No overflow at 768/1024/1440', kind: 'browser', script: 'tools/checks/overflow.mjs', required: true },
    { id: 'filter-chips', label: 'Active filter chips', kind: 'browser', script: 'tools/checks/filter-chips.mjs', required: true },
    { id: 'regression-matrix', label: '7 widths x 4 pages', kind: 'browser', script: 'tools/checks/regression-matrix.mjs', required: true },
    // Every other browser suite asserts on the DOM. This one listens to what
    // the browser said while rendering: uncaught exceptions, console.error,
    // 4xx/5xx requests, cross-origin calls, and load time per page.
    { id: 'console-perf', label: 'Console errors + page timing (17 pages)', kind: 'browser', script: 'tools/checks/console-perf.mjs', required: true },
    { id: 'runner-contract', label: 'Runner exit codes 0/1/2', kind: 'node', script: 'tools/checks/runner-contract.mjs', required: true },
    { id: 'lock-concurrency', label: 'Regression lock + concurrency', kind: 'node', script: 'tools/checks/lock-concurrency.mjs', required: true },

    // ── review environment ────────────────────────────────────────────────
    // These run against the catalogue and the documentation, not the running
    // review server, so they are safe to include in the main regression: they
    // need no port, touch no database, and cannot leave state behind.
    { id: 'review-integrity', label: 'Review catalogue integrity', kind: 'node', script: 'tools/checks/review-integrity.mjs', required: true },
    { id: 'review-authz', label: 'Review page authorization (9 tests)', kind: 'browser', script: 'tools/checks/review-authz.mjs', required: true },
    // Proves the environment is viewable: it loads inside an iframe, the
    // stylesheet applies, and a preview page renders. A 200 from curl says
    // none of that — the environment was unusable for a while while every
    // request returned 200.
    // Needs SUITE_ENV so VIRA_REVIEW_ENABLED is set: the page it asserts on exists
  // only while the review surface is mounted. Without it the suite reported
  // "صفحه پیدا نشد" — a correct 404 for a surface nobody had switched on.
  { id: 'review-embed', label: 'Review environment is viewable (iframe + CSS)', kind: 'browser', script: 'tools/checks/review-embed.mjs', required: true, env: SUITE_ENV },
    // Asset loading broke three times, each time invisibly to a status code.
    // These measure the emitted URLs and the base-path matrix rather than
    // trusting that they are right.
    { id: 'asset-origin', label: 'Assets load from the page origin', kind: 'browser', script: 'tools/checks/asset-origin-audit.mjs', required: true },
    { id: 'asset-basepath', label: 'Asset base path matrix (root/prefix)', kind: 'browser', script: 'tools/checks/asset-basepath-matrix.mjs', required: true },
    { id: 'decision-audit', label: '36 decisions reconciled', kind: 'node', script: 'tools/checks/decision-audit.mjs', required: true },
    { id: 'decision-pack', label: 'Client pack 9 x 11 fields is current', kind: 'node', script: 'tools/checks/review-decision-pack-current.mjs', required: true },
    { id: 'review-report', label: 'Final report matches evidence', kind: 'node', script: 'tools/checks/review-report-current.mjs', required: true },
  ];
})();

// A duplicate id is not harmless. The roster once listed design-system twice -
// once as the static stylesheet check, once as an old browser suite that no
// longer exists. The id was reported twice in every summary, so the suite count
// read 102 when only 101 suites existed, and one of the two entries could never
// run. Counting the roster is how the discrepancy surfaced at all; this guard
// makes it impossible to reintroduce quietly.
{
  const counts = new Map();
  for (const s of SUITES) counts.set(s.id, (counts.get(s.id) ?? 0) + 1);
  const dupes = [...counts.entries()].filter(([, n]) => n > 1);

  if (dupes.length) {
    for (const [id, n] of dupes) console.error(`duplicate suite id: ${id} appears ${n} times in the roster`);
    console.error('A suite id must identify exactly one suite. Remove the stale entry.');
    process.exit(EXIT.INCOMPLETE);
  }
}

// Validated here, after SUITES exists: a mistyped --only id must fail loudly
// rather than silently run nothing and report a clean exit.
if (onlyIds) {
  const known = new Set(SUITES.map((s) => s.id));
  const unknown = onlyIds.filter((id) => !known.has(id));

  if (unknown.length) {
    console.error(`unknown suite id(s): ${unknown.join(', ')}`);
    console.error(`known ids: ${[...known].join(', ')}`);
    process.exit(EXIT.INCOMPLETE);
  }

  console.log(`only       running ${onlyIds.length} of ${SUITES.length} suites — this run is NOT authoritative`);
}

/*
 * Every process group this run has started, so an interrupted run can take its
 * servers down with it. run-all kills each group when its suite finishes; this
 * set is the belt-and-braces for the case where run-all itself is killed, which
 * is exactly how the 28 orphans were created.
 */
const RUNNING_GROUPS = new Set();
for (const sig of ['SIGINT', 'SIGTERM', 'SIGHUP']) {
  process.on(sig, () => {
    for (const pgid of RUNNING_GROUPS) {
      try { process.kill(-pgid, 'SIGKILL'); } catch { /* already gone */ }
    }
    process.exit(130);
  });
}
process.on('exit', () => {
  for (const pgid of RUNNING_GROUPS) {
    try { process.kill(-pgid, 'SIGKILL'); } catch { /* already gone */ }
  }
});

/** Last n lines of a captured output, for the failure record. */
function lastLines(text, n) {
  const lines = String(text).split('\n').filter((l) => l.trim() !== '');
  return lines.slice(-n).join('\n');
}

/**
 * Which absent thing stopped this suite, if any.
 *
 * This is deliberately a CLOSED list of signals that can be observed in a real
 * run's output, not a guess from a suite's name. If none matches, it returns
 * null and the suite is a plain FAIL.
 */
function dependencyHint(out) {
  const text = String(out);
  if (/executable doesn't exist at .*chromium|chromium-bin|libnspr4|libnss3|libnssutil3/i.test(text)) return 'chromium-binary';
  if (/playwright-core not found|Cannot find package 'playwright-core'/i.test(text)) return 'playwright-core';
  if (/no registry|ENOTFOUND|EAI_AGAIN|ETIMEDOUT/i.test(text)) return 'network';
  return null;
}

/** Run a script and capture its output plus a parsed "passed/total". */
function run(suite) {
  return new Promise((resolve) => {
    const child = spawn(NODE, [suite.kind === 'php' ? 'docs/tools/php-cli.mjs' : suite.script,
      ...(suite.kind === 'php' ? [suite.script] : []),
      ...(suite.args || [])], {
      cwd: ROOT,
      /*
       * detached + kill(-pgid)
       *
       * A suite that starts a server (flow-*.mjs, tls-proxy, app-env-immutability,
       * every browser suite) spawns dev-server.mjs, which spawns php-wasm
       * children of its own. Killing only the direct child leaves those
       * grandchildren alive and LISTENING. After a few aborted runs this
       * sandbox accumulated 28 orphaned dev-server processes, and the next full
       * run reported fifteen spurious failures — every page rendered 500 because
       * the machine was out of resources, not because the product was broken.
       *
       * `detached` puts the suite in its own process group, so the group can be
       * signalled as a unit and the grandchildren go with it.
       */
      detached: true,
      env: {
        ...process.env,
        /*
         * SUITE_ENV FOR EVERY SUITE, not just the PHP ones.
         *
         * Only `kind: 'php'` suites and two special cases used to receive it, so
         * a node suite that renders a page (security-headers, flow-login,
         * customer-create, and fifteen others) ran without APP_KEY. php-wasm
         * children do not inherit the parent environment — the request spec
         * carries what the renderer sees — so every one of those pages died with
         * MissingAppKeyException and the suites reported fifteen failures that
         * were nothing but a missing variable.
         *
         * A suite's own `env` still wins, because it is spread last.
         */
        ...SUITE_ENV,
        PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules',
        // The review server on :4173 forces https for the preview proxy. This
        // suite drives a plain-http browser, so point it at a server without
        // that setting. Overridable for a one-off run against another port.
        VIRA_AUTHZ_BASE: process.env.VIRA_AUTHZ_BASE
          || `http://127.0.0.1:${process.env.VIRA_AUTHZ_PORT || 4174}`,
        /*
         * A CACHE PREFIX PER SUITE, SO THE LOGIN THROTTLE IS PER SUITE.
         *
         * LoginController allows MAX_ATTEMPTS = 5 sign-ins per throttle key in a
         * 5-minute window, keyed on `login:<username>|<ip>`. That is correct for
         * a real deployment and it stays exactly as it is.
         *
         * But the rate limiter counts in the cache, and every suite in the run
         * shares one cache. Many suites sign in as `admin`, all from 127.0.0.1,
         * so a full run exceeds five sign-ins within five minutes and the
         * remaining suites are refused with 429 - which is the throttle working,
         * not a bug in it. customer-dossier failed exactly this way ("login
         * returned 429, expected 302"), and form-progressive could not render at
         * all because its sign-in was refused too ("customer create page
         * returned 0"). Both passed in isolation and both looked like product
         * defects in the report.
         *
         * Giving each suite its own cache prefix gives each its own counter. The
         * throttle is still exercised for real - a suite that mistypes a password
         * five times still gets throttled - it simply stops one suite from
         * spending another suite's budget.
         */
        CACHE_PREFIX: `vira_suite_${suite.id}_`,
        /* Per-suite environment, for suites that are one script run several
         * ways — the PHP runner takes its suite name this way. */
        ...(suite.env || {}),
      },
    });

    let out = '';
    child.stdout.on('data', (d) => { out += d; });
    child.stderr.on('data', (d) => { out += d; });

    RUNNING_GROUPS.add(child.pid);

    /* Kill the whole group: the suite AND whatever servers it started. */
    const killGroup = () => {
      try { process.kill(-child.pid, 'SIGKILL'); } catch { /* already gone */ }
      RUNNING_GROUPS.delete(child.pid);
    };

    const timer = setTimeout(killGroup, 900_000);
    child.on('close', (code) => {
      clearTimeout(timer);
      killGroup();

      // "12/12 passed", "tests: 7 | passed: 7", "compiled: 29, failed: 0"
      /*
       * Count formats the suites actually print.
       *
       * The pattern required the literal word "passed" after the fraction, so a
       * suite printing "8/8 pairs meet WCAG AA" or "10/10 checked" was recorded
       * as having no count — not because it failed to report, but because the
       * parser did not recognise the sentence.
       *
       * The trailing noun is optional now, while the fraction must still be a
       * real pass/total pair.
       */
      const fraction = out.match(/(\d+)\/(\d+)\s+(?:passed|passed\.|pairs|checked|ok)\b/i)
        || out.match(/^(\d+)\/(\d+)\s*$/m)
        || out.match(/(\d+)\/(\d+)\s+passed/);
      const failed = out.match(/failed:\s*(\d+)/);
      const compiled = out.match(/compiled:\s*(\d+)/);
      const phpTests = out.match(/tests:\s*(\d+)\s*\|\s*passed:\s*(\d+)\s*\|\s*failed:\s*(\d+)/);

      let passed = null;
      let total = null;

      if (phpTests) {
        passed = Number(phpTests[2]);
        total = Number(phpTests[1]);
      } else if (fraction) {
        passed = Number(fraction[1]);
        total = Number(fraction[2]);
      } else if (compiled && failed) {
        passed = Number(compiled[1]);
        total = Number(compiled[1]) + Number(failed[1]);
      }

      // Exit code 2 from a check means "precondition unavailable" (for example
      // Playwright is not installed). That is a failure of the run, not a skip:
      // an unavailable suite has proved nothing about the code.
      resolve({ code, out, passed, total, ok: code === 0, unavailable: code === 2 });
    });
  });
}

/**
 * Content fingerprint of the shared database: one digest per table, plus the
 * whole-database digest under `__whole__`.
 *
 * This replaced a row-count comparison over seven hardcoded tables. Row counts
 * are structurally blind to the class of leak that actually happened here:
 * `authz.php` rewrote `users.password` for `viewer1` on every single run, which
 * changes content while leaving every row count identical — so the old check
 * printed "shared database untouched" on runs that were not untouched, for as
 * long as it existed. A digest over every row of every table cannot be fooled
 * that way, and the per-table digests let the failure name the table.
 *
 * `__whole__` is a real table-shaped key so the existing comparison loop needs
 * no special case; it just prints alongside the tables.
 */
async function sharedFingerprint(file) {
  const target = file ?? (process.env.VIRA_BASE_DB || path.join(ROOT, 'database/database.sqlite'));

  /*
   * A MISSING FILE IS A VALID ANSWER, NOT A CRASH.
   *
   * The file this fingerprints in isolating mode is database/database.sqlite,
   * which is gitignored and therefore ABSENT in a clean checkout — the normal
   * state of a fresh clone. db-fingerprint.php exits 2 for "not a file", and the
   * parse below turned that into a thrown error that killed the whole run before
   * a single suite started.
   *
   * Worse, the failure was self-contradictory: the isolation guard exists to
   * notice a suite ESCAPING to that path, and the guard itself refused to run
   * when the path was empty. Returning null says "there is no repo database to
   * protect", which is true and is exactly what the comparison loops already
   * handle — they treat an unchanged pair of nulls as untouched.
   */
  if (! fs.existsSync(target)) {
    return null;
  }

  const result = await php('tools/checks/db-fingerprint.php', [target, '--json']);

  let parsed;
  try {
    parsed = JSON.parse(result.out.trim());
  } catch {
    // A fingerprint we cannot read is not a passing isolation check. Failing
    // loudly is the only safe reading of an unparseable digest.
    throw new Error(`db-fingerprint.php produced no parseable output: ${result.out.trim() || result.err.trim()}`);
  }

  return { __whole__: parsed.sha256, ...parsed.perTable };
}

/*
 * WHICH DATABASE THE ISOLATION CHECK IS ABOUT.
 *
 * It used to fingerprint VIRA_BASE_DB and declare the run contaminated if
 * anything in it changed. But VIRA_BASE_DB is a throwaway copy that every
 * rendering suite is SUPPOSED to write to - logging in creates a session row,
 * rendering the audit screen appends an audit row, the cache fills. So the
 * assertion could never pass, and it reported "SHARED DATABASE WAS MODIFIED" on
 * three consecutive otherwise-clean runs while `database/database.sqlite` itself
 * was never touched. A gate that always fails is not a gate.
 *
 * The invariant worth enforcing is that the REPOSITORY database is untouched:
 * a suite that writes to database/database.sqlite has escaped its sandbox and
 * corrupted the artefact the evidence is about. That is checked for real.
 * Drift in the disposable baseline is reported, but it is information, not a
 * failure - it is what the copy is for.
 */
const REPO_DB = path.join(ROOT, 'database/database.sqlite');
const WORK_DB = process.env.VIRA_BASE_DB || null;
const isolatingWorkCopy = Boolean(WORK_DB) && path.resolve(WORK_DB) !== path.resolve(REPO_DB);

// ── Execution lock ────────────────────────────────────────────────────────
// Suites cannot write the shared database, but they do share `.arena/flows/`
// and each suite re-creates its own directory there. Two concurrent runs both
// `rmSync` the same path, which is what produced the phase 2-E
// "Database file ... does not exist" failure in flow-crud. The lock is taken
// BEFORE any database read so the isolation baseline is measured by exactly
// one process.
const lock = acquireRunLock(ROOT, { force: argv.includes('--force-lock') });

if (!lock.acquired) {
  console.error(`\n⛔ CANNOT START — ${lock.reason}`);
  console.error('   The regression suite must not run concurrently: suites share');
  console.error('   .arena/flows/<name>/ and would delete each other\'s database.');
  console.error('   Wait for the other run, or remove .arena/run.lock if you are');
  console.error('   certain no run is active (or pass --force-lock).');
  process.exit(lock.exitCode);
}

/*
 * A BASELINE MUST NOT CARRY SESSIONS — but only the ones it had at START.
 *
 * security-deployment asserts that logging out leaves zero authenticated session
 * rows, which is the right assertion: it is how you prove a captured cookie
 * cannot be replayed. But it counts every row with a user_id, so a baseline that
 * already contained two authenticated sessions from an earlier manual render
 * fails it - and the failure reads as a session-invalidation vulnerability in
 * the product.
 *
 * That happened. The honest fix is not to weaken the assertion, it is to refuse
 * to start with a contaminated baseline and say why.
 *
 * THE FIRST VERSION OF THIS GUARD WAS ITSELF A BUG. It ran on every child
 * runner, and runner-contract spawns run-all with stub suites to test exit
 * codes. By the second spawn the OUTER run had legitimately written sessions,
 * so the child refused to start with exit 2 - which broke eleven
 * runner-contract assertions and produced exactly the class of false failure
 * this guard exists to prevent.
 *
 * So it now runs only at the top of the outermost run.
 * VIRA_RUNNER_SUITES_FILE marks a runner-contract child, and a child never
 * needs the check: it never runs a real suite.
 */
if (!process.env.VIRA_RUNNER_SUITES_FILE) {
  const base = process.env.VIRA_BASE_DB;
  if (base && fs.existsSync(base)) {
    // docs/tools/php-cli.mjs takes a script path, not -r, so the probe is a
    // temporary file rather than an inline expression.
    const probeFile = path.join(os.tmpdir(), `vira-baseline-probe-${process.pid}.php`);
    fs.writeFileSync(probeFile, `<?php
$d = new PDO('sqlite:' . $argv[1]);
echo (int) $d->query('select count(*) from sessions')->fetchColumn();
`);
    const probe = spawnSync(process.execPath, [
      path.join(ROOT, 'docs/tools/php-cli.mjs'), probeFile, base,
    ], {
      encoding: 'utf8', env: process.env, timeout: 60_000,
      cwd: ROOT,
    });

    const count = Number((probe.stdout ?? '').trim().match(/(\d+)\s*$/)?.[1] ?? NaN);

    if (Number.isFinite(count) && count > 0) {
      console.error(`\n⛔ BASELINE IS CONTAMINATED — ${base} holds ${count} session row(s).`);
      console.error('   security-deployment asserts that logout leaves zero authenticated rows,');
      console.error('   and leftover rows make that assert fail as if the product leaked sessions.');
      console.error('   Clean it first: DELETE FROM sessions, on a copy of database/database.sqlite.');
      process.exit(EXIT.INCOMPLETE);
    }
  }
}


/* The commit every evidence record is attributed to. `git` unavailable is
 * `null`, not a guess. */
const COMMIT_SHA = (() => {
  try {
    return execFileSync('git', ['rev-parse', 'HEAD'], { cwd: ROOT, encoding: 'utf8' }).trim();
  } catch {
    return null;
  }
})();

const runStartedAt = new Date().toISOString();
const before = await sharedFingerprint(isolatingWorkCopy ? REPO_DB : undefined);
const fingerprintBase = before?.__whole__ ?? null;

const runs = [];

// Per-pass row counts. The old code sampled the shared database once for the
// whole command, so a leak during an early pass that a later pass masked would
// have gone unnoticed. Measuring around every pass closes that gap.
const passIsolation = [];

for (let pass = 1; pass <= repeats; pass++) {
  if (repeats > 1) console.log(`\n══════════ pass ${pass} of ${repeats} ══════════`);

  const passBefore = repeats > 1 ? await sharedFingerprint(isolatingWorkCopy ? REPO_DB : undefined) : null;
  const passResults = [];

  for (const suite of SUITES) {
    // `--fast` is the ONLY way a suite is skipped, it is global, and it is
    // reported loudly here and in the verdict.
    if (fast && suite.kind === 'browser') {
      console.log(`SKIP  ${suite.id.padEnd(15)} ${suite.label}  (--fast: explicitly skipped)`);
      passResults.push({ ...suite, skipped: true, ok: null, passed: null, total: null });

      continue;
    }

    // --only: everything outside the subset is skipped and reported as such, so
    // the verdict becomes INCOMPLETE rather than PASSED. A subset proves things
    // about its members and nothing about the rest.
    if (onlyIds && !onlyIds.includes(suite.id)) {
      passResults.push({ ...suite, skipped: true, ok: null, passed: null, total: null });

      continue;
    }

    process.stdout.write(`RUN   ${suite.id.padEnd(15)} ${suite.label} … `);
    const started = Date.now();
    const suiteStartedAt = new Date(started).toISOString();
    const result = await run(suite);
    const seconds = ((Date.now() - started) / 1000).toFixed(1);

    const rating = result.passed === null ? (result.ok ? 'OK' : 'FAIL') : `${result.passed}/${result.total}`;
    console.log(`${result.ok ? '✓' : '✗'} ${rating}  (${seconds}s)`);

    if (!result.ok) {
      if (result.unavailable) {
        console.log('        UNAVAILABLE — a precondition is missing (not a pass, not a skip)');
      }
      // Show only the failing lines, so a failure is visible without scrolling
      // through 178 passing assertions.
      for (const line of result.out.split('\n').filter((l) => /^\s*FAIL/.test(l))) {
        console.log(`        ${line.trim()}`);
      }
    }

    // `seconds` is local to this loop; carry it onto the result so --json and
    // --repeat both see how long a suite took rather than null.
    passResults.push({
      ...suite,
      ...result,
      seconds,
      skipped: false,
      startedAt: suiteStartedAt,
      finishedAt: new Date().toISOString(),
    });
  }

  if (repeats > 1) {
    passIsolation.push({ pass, before: passBefore, after: await sharedFingerprint(isolatingWorkCopy ? REPO_DB : undefined) });
  }

  runs.push(passResults);
}

const after = await sharedFingerprint(isolatingWorkCopy ? REPO_DB : undefined);

// ── Per-pass isolation (§14.5: "تغییرات ناخواسته Database بررسی شود") ─────
// Measured around EVERY pass, not just around the whole command. A leak that
// pass 2 masks by coincidence would otherwise be invisible.
let passIsolationOk = true;

if (passIsolation.length > 0) {
  console.log('\n── isolation per pass ──');

  for (const { pass, before: b, after: a } of passIsolation) {
    if (b === null && a === null) {
      console.log(`  ok  pass ${pass}: no repository database to protect`);
      continue;
    }
    const drifted = Object.keys(b).filter((t) => b[t] !== a[t]);
    if (drifted.length > 0) passIsolationOk = false;
    const detail = drifted.length === 0
      ? 'unchanged'
      : drifted.map((t) => `${t} ${b[t]}->${a[t]}`).join(', ');
    console.log(`${drifted.length === 0 ? '  ok ' : '  BAD'} pass ${pass}: ${detail}`);
  }
}

// ── The isolation assertion: the repository database must be untouched ─────
console.log('\n── repository database untouched ──');
if (isolatingWorkCopy) {
  console.log(`  checking ${path.relative(ROOT, REPO_DB)} — suites run against the throwaway copy ${WORK_DB}`);
  console.log('  (the copy is expected to accumulate sessions, audit rows and cache; that is what a copy is for)');
}
let isolationOk = true;

/* An absent repository database (the normal clean-checkout state) fingerprints as
 * null on both sides. That is "nothing to protect, nothing changed" — not a drift
 * and not a crash. Reported explicitly so the log never implies a digest was
 * taken when none was. */
const noRepoDb = before === null && after === null;

// Over the union of keys, so a table that appeared or disappeared during the
// run is reported as drift rather than silently skipped.
const short = (d) => (d ?? '(absent)').slice(0, 16);
const drifted = noRepoDb
  ? []
  : [...new Set([...Object.keys(before), ...Object.keys(after)])]
    .filter((key) => before[key] !== after[key]);

if (noRepoDb) {
  console.log('  ok  no repository database exists to protect — a suite cannot have escaped to a file that is not there');
} else if (drifted.length === 0) {
  const tableCount = Object.keys(before).length - 1; // minus __whole__
  console.log(`  ok  ${tableCount} tables · every row identical · digest ${short(before.__whole__)}…`);
} else {
  for (const key of drifted) {
    isolationOk = false;
    const label = key === '__whole__' ? 'WHOLE DATABASE' : key;
    console.log(`  BAD ${label.padEnd(22)} ${short(before[key])}… -> ${short(after[key])}…`);
  }
  const named = drifted.filter((k) => k !== '__whole__');
  console.log(`  BAD ${named.length} table(s) changed content; a whole-database change with no named table means a table was added or dropped`);
  if (isolatingWorkCopy) {
    console.log('  a suite wrote to the repository database instead of its copy — that is a real sandbox escape');
  }
}

// ── Repeatability: every pass must produce the same totals per suite ──────
let repeatOk = true;

if (repeats > 1) {
  console.log('\n── repeatability ──');

  // The directive (§14.5) asks for more than "it ran twice": compare the SET of
  // suites, the assertion counts, and the pass/fail/skip status of each. A suite
  // that silently disappears between passes is as bad as one that changes count.
  const dims = [
    ['suite roster', (p) => p.filter((r) => !r.skipped).map((r) => r.id).sort().join(',')],
    ['assertion counts', (p) => p.map((r) => `${r.id}:${r.total}`).join('|')],
    ['assertion passes', (p) => p.map((r) => `${r.id}:${r.passed}`).join('|')],
    ['failed suites', (p) => p.filter((r) => !r.ok && !r.skipped).map((r) => r.id).sort().join(',')],
    ['skipped suites', (p) => p.filter((r) => r.skipped).map((r) => r.id).sort().join(',')],
  ];

  for (const [label, fn] of dims) {
    const first = fn(runs[0]);
    for (let i = 1; i < runs.length; i++) {
      const same = fn(runs[i]) === first;
      if (!same) repeatOk = false;
      console.log(`${same ? '  ok ' : '  BAD'} ${label.padEnd(17)} pass ${i + 1} vs pass 1`);
    }
  }

  // Persisted so a diff can be inspected after the fact, not just read on screen.
  const stamp = new Date().toISOString().replace(/[:.]/g, '-');
  const artifact = path.join(ROOT, '.arena', `repeat-${stamp}.json`);
  try {
    fs.writeFileSync(artifact, JSON.stringify({
      repeats,
      repeatOk,
      passIsolationOk,
      runs: runs.map((p, i) => ({
        pass: i + 1,
        suites: p.map((r) => ({ id: r.id, ok: r.ok, passed: r.passed, total: r.total, skipped: !!r.skipped })),
      })),
      isolation: passIsolation,
    }, null, 2));
    console.log(`  saved      ${path.relative(ROOT, artifact)}`);
  } catch { /* an unwritable .arena must not fail the verdict */ }

  console.log(`  ${repeatOk ? 'ok ' : 'BAD'} every compared dimension is identical across ${repeats} runs`);
}

// ── Counts: executed / passed / failed / skipped, always all four ─────────
const firstPass = runs[0];

const executedSuites = firstPass.filter((r) => !r.skipped);
const passedSuites = executedSuites.filter((r) => r.ok);
const failedSuites = executedSuites.filter((r) => !r.ok);
const skippedSuites = firstPass.filter((r) => r.skipped);
const skippedRequired = skippedSuites.filter((r) => r.required);

/*
 * A suite that prints no assertion count must not be added as zero.
 *
 * `r.total || 0` did exactly that, which is how OK-only suites came to look
 * like suites that ran and asserted nothing — a claim the run cannot support in
 * either direction. They are counted separately, so the total is never
 * presented as if it covered more than it does.
 */
const countedSuites = executedSuites.filter((r) => r.total !== null && r.total !== undefined);
const uncountedSuites = executedSuites.filter((r) => r.total === null || r.total === undefined);

const totalAssertions = countedSuites.reduce((sum, r) => sum + r.total, 0);
const passedAssertions = countedSuites.reduce((sum, r) => sum + (r.passed ?? 0), 0);
const failedAssertions = totalAssertions - passedAssertions;

const allOk = failedSuites.length === 0;

// A required suite that did not run makes the run INCOMPLETE, never PASSED.
const complete = skippedRequired.length === 0;

console.log('\n══════════════════════════════════════════');
console.log(`suites     ${SUITES.length} total · ${executedSuites.length} executed · ${passedSuites.length} passed · ${failedSuites.length} failed · ${skippedSuites.length} skipped`);
console.log(`assertions ${totalAssertions} reported by ${countedSuites.length} suites · ${passedAssertions} passed · ${failedAssertions} failed`
  + (uncountedSuites.length
    ? ` · ${uncountedSuites.length} suites reported NO COUNT (${uncountedSuites.map((r) => r.id).join(', ')})`
    : ''));

if (failedSuites.length) {
  console.log(`failed     ${failedSuites.map((r) => r.id).join(', ')}`);
}

if (skippedRequired.length) {
  console.log(`skipped    ${skippedRequired.map((r) => r.id).join(', ')} — REQUIRED, so this run proves nothing about them`);
}

const isolationVerdict = isolationOk && passIsolationOk
  ? 'shared database untouched (every pass)'
  : isolationOk
    ? 'SHARED DATABASE DRIFTED MID-RUN'
    : 'SHARED DATABASE WAS MODIFIED';
console.log(`isolation  ${isolationVerdict}`);
if (repeats > 1) console.log(`repeatable ${repeatOk ? 'yes' : 'NO'}`);

let verdict;
let exitCode;

if (!complete) {
  verdict = 'REGRESSION SUITE INCOMPLETE — required suites were skipped';
  exitCode = EXIT.INCOMPLETE;
} else if (!allOk || !isolationOk || !passIsolationOk || !repeatOk) {
  verdict = 'REGRESSION SUITE FAILED';
  exitCode = EXIT.FAILED;
} else {
  verdict = 'REGRESSION SUITE PASSED';
  exitCode = EXIT.PASSED;
}

console.log(`\n${verdict}`);
console.log(`exit ${exitCode}`);

/*
 * ── --json <path>: the same verdict, in a form another program can read ──
 *
 * The status report, the release manifest and the traceability checks all cite
 * numbers from this run. Transcribing them by hand out of a 90-minute log is
 * how a report ends up disagreeing with the run it claims to describe — which
 * already happened once here, in a document that said 85 suites when the roster
 * held 87.
 *
 * --json was passed to this script for weeks and silently ignored, because
 * nothing looked for it. It is honoured now, and written before the process
 * exits so a non-zero verdict still leaves its evidence behind.
 *
 * The file is written even on failure: a run that fails is the run whose exact
 * numbers most need to be kept.
 */
const jsonIndex = argv.indexOf('--json');

if (jsonIndex !== -1 && argv[jsonIndex + 1]) {
  const outPath = path.resolve(argv[jsonIndex + 1]);

  const payload = {
    generatedAt: new Date().toISOString(),
    head: COMMIT_SHA,
    roster: SUITES.length,
    verdict,
    exitCode,
    totals: {
      suitesExecuted: executedSuites.length,
      suitesPassed: passedSuites.length,
      suitesFailed: failedSuites.length,
      suitesSkipped: skippedSuites.length,
      assertionsExecuted: totalAssertions,
      assertionsPassed: passedAssertions,
      assertionsFailed: failedAssertions,
    },
    failed: failedSuites.map((r) => r.id),
    skipped: skippedSuites.map((r) => ({ id: r.id, required: !!r.required })),
    run_started_at: runStartedAt,
    run_finished_at: new Date().toISOString(),
    isolation: isolationVerdict,
    repeatable: repeats > 1 ? repeatOk : null,
    /*
     * §10 evidence record.
     *
     * `passed` and `total` are `null` when the suite printed no count — never
     * 0. `r.passed || 0` used to do that coercion, turning "this suite does not
     * report a number" into "this suite asserted nothing", and from there into a
     * confident total smaller than reality. A count we do not have is `null`
     * all the way through the artifact.
     */
    suites: firstPass.map((r) => ({
      suite_id: r.id,
      test_file: r.script ? String(r.script) : null,
      label: r.label,
      commit_sha: COMMIT_SHA,
      started_at: r.startedAt || runStartedAt,
      finished_at: r.finishedAt || null,
      exit_code: r.code === undefined ? null : r.code,
      status: r.skipped ? 'SKIPPED' : r.ok ? 'PASS' : 'FAIL',
      assertions_passed: r.skipped ? null : (r.passed === undefined ? null : r.passed),
      assertions_failed: (r.skipped || r.total === null || r.total === undefined || r.passed === null || r.passed === undefined)
        ? null
        : Math.max(0, r.total - r.passed),
      assertions_total: r.skipped ? null : (r.total === undefined ? null : r.total),
      duration_seconds: r.seconds === undefined ? null : Number(r.seconds),
      environment: {
        runtime: 'php-wasm 8.3',
        node: process.version,
        os: `${process.platform}-${process.arch}`,
        app_env: process.env.APP_ENV || null,
        db_connection: process.env.DB_CONNECTION || null,
      },
      /*
       * WHY THE FAILURE TEXT IS RECORDED
       *
       * Without it, nothing downstream can tell BLOCKED from FAIL. A browser
       * suite that exits 1 because chromium is not installed and a suite that
       * exits 1 because the product is wrong look identical in a JSON artifact —
       * same status, same exit_code, no assertions either way. §2.1 requires a
       * blocked suite never be recorded PASS, and its converse is just as
       * important: an environment limitation must not be recorded as a product
       * defect. `failure_text` is the evidence that lets the difference be read
       * off the artifact instead of guessed from the suite's name.
       *
       * `dependencies` stays null: the roster declares no dependency metadata
       * today, and inventing one here would be a claim rather than a record.
       */
      failure_text: r.ok ? null : String(lastLines(r.out, 8)).slice(0, 2000),
      dependency_hint: r.ok ? null : dependencyHint(r.out),
      database_fingerprint_before: fingerprintBase,
      database_fingerprint_after: after.__whole__ ?? null,
      evidence_paths: [],
      /* What this suite can establish, so a static check is never read as a
       * behaviour proof. */
      assertion_kind: r.kind === 'php' ? 'integration' : r.kind === 'browser' ? 'browser' : 'mixed',
    })),
    /*
     * The three numbers §10 requires, kept apart on purpose: how many suites
     * succeeded, how many assertions they reported, and how many suites had no
     * count at all. The third is why the second cannot be quoted as the
     * project's total.
     */
    evidence_summary: {
      suites_successful: passedSuites.length,
      suites_executed: executedSuites.length,
      suites_skipped: skippedSuites.length,
      suites_without_assertion_count: uncountedSuites.length,
      suites_without_assertion_count_ids: uncountedSuites.map((r) => r.id),
      total_assertions_reported: totalAssertions,
      total_assertions_passed: passedAssertions,
      note: 'total_assertions_reported covers only suites that print a count; suites listed in '
        + 'suites_without_assertion_count_ids reported none and are excluded, not counted as zero.',
    },
  };

  try {
    fs.mkdirSync(path.dirname(outPath), { recursive: true });
    fs.writeFileSync(outPath, JSON.stringify(payload, null, 2), 'utf8');
    console.log(`json       ${outPath}`);
  } catch (error) {
    // Not fatal: the verdict already printed, and a missing side file must not
    // turn a passing run into a failing one.
    console.log(`json       could not write ${outPath}: ${error.message}`);
  }
}

// Release before exiting so the next run is never blocked by a normal finish.
lock.release();

process.exit(exitCode);
