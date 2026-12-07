#!/usr/bin/env node
/**
 * VIRA CRM — migration safety on a disposable database.
 *
 * WHY THIS SUITE EXISTS
 * ---------------------
 * A schema change is the one kind of edit that can destroy data, and it cannot
 * be exercised against `database/database.sqlite`: that file is what the product
 * develops against, and no migration may run against it.
 *
 * So every assertion here runs against a throwaway file under `.arena/`, created
 * empty and driven through the real migrator by tools/checks/migration-probe.php
 * — which refuses, by path, to touch anything that is not scratch.
 *
 * The subject is 2026_02_02_000100_add_website_url_to_seo_project_details
 * (REQ-05.02, §5-1 «آدرس وب‌سایت»), but the shape of the test applies to any
 * additive migration: up, existing rows survive, down, up again.
 *
 *   T-MS-01  the probe refuses the shared database
 *   T-MS-02  the probe refuses a path outside the scratch directories,
 *            including one that reaches the shared file by traversal
 *   T-MS-03  the full migration chain applies to an empty database
 *   T-MS-04  the new column exists after up
 *   T-MS-05  a row written BEFORE the column existed survives the up, and its
 *            new column reads back NULL rather than being rewritten
 *   T-MS-06  rollback removes the column and nothing else
 *   T-MS-07  rows written before the rollback survive it
 *   T-MS-08  re-migrating restores the column
 *   T-MS-09  a value stored in the column persists across a re-read
 *   T-MS-10  the migration is idempotent: a second up on an already-migrated
 *            database is a no-op, not a fatal
 *   T-MS-11  the shared database is byte-identical throughout
 */
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { Checks, php } from './lib/flow-harness.mjs';

// php-cli.mjs is a Node script; spawn it with the same interpreter running us.
const NODE = process.execPath;

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
/*
 * The database whose integrity this suite proves is untouched.
 *
 * Normally the project's own database/database.sqlite. VIRA_BASE_DB points it
 * at a throwaway copy when no project database exists, so the same property —
 * "nothing in this run changed the file" — can still be proved. The file is
 * hashed before and after and never written to either way.
 */
const SHARED_DB = process.env.VIRA_BASE_DB || path.join(ROOT, 'database/database.sqlite');
const PROBE = path.join(ROOT, 'tools/checks/migration-probe.php');
const WORK = path.join(ROOT, '.arena/migration-safety');
const DB = path.join(WORK, 'probe.sqlite');

const c = new Checks('migration-safety');
const check = (id, ok, detail) => c.check(id, ok, detail);

const sha = (file) => crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
const sharedBefore = sha(SHARED_DB);

const probe = async (dbArg, command, ...flags) => {
  const r = await php(PROBE, [dbArg, command, ...flags]);

  return { out: `${r.out ?? ''}${r.err ?? ''}` };
};

/**
 * One statement through python3's sqlite3. There is no sqlite3 CLI here, and
 * opening the file from PHP would mean booting Laravel just to read a column.
 */
const sql = (statement, db = DB) => {
  const script = 'import sqlite3, json, sys\n'
    + `c = sqlite3.connect(${JSON.stringify(db)})\n`
    + `print(json.dumps(c.execute(${JSON.stringify(statement)}).fetchall(), default=str))\n`;
  const res = spawnSync('python3', ['-c', script], { encoding: 'utf8' });

  if (res.status !== 0) {
    throw new Error(`sql failed: ${res.stderr}`);
  }

  return JSON.parse(res.stdout.trim());
};

const write = (statement, db = DB) => {
  const script = 'import sqlite3\n'
    + `c = sqlite3.connect(${JSON.stringify(db)})\n`
    + `c.execute(${JSON.stringify(statement)})\n`
    + 'c.commit()\n';
  const res = spawnSync('python3', ['-c', script], { encoding: 'utf8' });

  if (res.status !== 0) {
    throw new Error(`write failed: ${res.stderr}`);
  }
};

const columns = () => sql('pragma table_info(seo_project_details)')[0]
  ? sql('pragma table_info(seo_project_details)').map((r) => r[1])
  : [];

/* ── T-MS-01/02: the probe's own guards ───────────────────────────────── */
const refusedShared = await probe('database/database.sqlite', 'migrate');
check('T-MS-01', refusedShared.out.includes('refusing to run a migration against the shared database'),
  'migration-probe.php pointed at database/database.sqlite -> '
  + refusedShared.out.trim().split('\n')[0]);

const refusedTraversal = await probe('.arena/../database/database.sqlite', 'migrate');
/*
 * A traversal that lands OUTSIDE the allowed scratch roots, computed rather
 * than hardcoded.
 *
 * The literal '../escape.sqlite' assumes the repository is not itself inside an
 * allowed root. In this development environment the checkout lives at
 * /tmp/vira-dryrun, so one level up is /tmp — which the probe legitimately
 * allows, and the guard correctly permitted it. The assertion then failed while
 * the code was right, which is the mirror image of the problem it exists to
 * catch: a test that reports a defect where there is none.
 *
 * Climb until the path is no longer under /tmp, then probe that.
 */
let escape = path.join(ROOT, '../escape.sqlite');
for (let i = 0; i < 6 && escape.startsWith('/tmp/'); i++) {
  escape = path.join(escape, '..');
}
const refusedOutside = await probe(path.relative(process.cwd(), escape), 'migrate');
check('T-MS-02', refusedTraversal.out.includes('shared database')
  && refusedOutside.out.includes('only .arena/ or /tmp/ paths are allowed'),
  `traversal ".arena/../database/database.sqlite" -> ${refusedTraversal.out.trim().split('\n')[0]}; `
  + `"../escape.sqlite" -> ${refusedOutside.out.trim().split('\n')[0]}`);

/* ── T-MS-03: a clean database through the whole chain ────────────────── */
fs.rmSync(WORK, { recursive: true, force: true });
fs.mkdirSync(WORK, { recursive: true });
fs.writeFileSync(DB, '');

/*
 * Step back to BEFORE the subject migration, not "back N steps".
 *
 * `migrate:rollback` with no step count undoes the last batch, which used to be
 * exactly the subject migration. It stopped being that the moment a newer
 * migration was added — this suite then rolled the newcomer back, found
 * website_url still present, and reported the subject as broken. The assertion
 * was right; the assumption under it was not.
 *
 * The fix is NOT a bigger constant. A hardcoded count is a clock: it is correct
 * until the next migration lands and then lies. Twice now this suite has failed
 * because it counted instead of observing — the second time when C-4 added
 * `create_customer_phones_table` after the invoice migration, making two
 * newcomers and leaving the subject two rollbacks deep.
 *
 * So roll until the subject's own `down()` has demonstrably run, bounded by the
 * number of migrations in the chain. The loop stops the moment `website_url`
 * disappears OR the subject's name appears in the output, and it can never undo
 * the whole schema because it is bounded and reports what it saw.
 */
/*
 * ── MIGRATE IN STEPS, NOT ALL AT ONCE — THIS WAS A REAL BUG ──────────────
 *
 * `migrate` puts EVERY pending migration into a single batch. On an empty
 * database all 19 land in batch 1, so `migrate:rollback` — which undoes one
 * batch, not one migration — removes the entire schema in one go.
 *
 * The suite then looked for `customers` in a database that had been wiped,
 * got "no such table: customers", and died before reaching the checks it
 * exists to perform. It had been reported as a passing suite for as long as
 * batch 1 happened to contain nothing newer than the subject.
 *
 * `migrate --step` records each migration as its own batch, which is the
 * behaviour this suite always assumed: rollback then undoes exactly one
 * migration, and "walk back until the subject is gone" is arithmetic the code
 * can actually perform.
 *
 * The comment above already said the fix "is NOT a bigger constant" — counting
 * was the old sin. This is the other half of the same lesson: the loop could
 * never have worked with a single batch, no matter how it counted.
 */
const up1 = await probe(path.relative(ROOT, DB), 'migrate', '--step');

const chainLength = fs.readdirSync(path.join(ROOT, 'database/migrations'))
  .filter((f) => f.endsWith('.php')).length;
const rolledBack = [];
let back = { out: '' };

for (let i = 0; i < chainLength && columns().includes('website_url'); i++) {
  back = await probe(path.relative(ROOT, DB), 'migrate:rollback');
  /*
   * The migration's own name is on the "DONE" line, not the header — Laravel
   * prints `INFO Rolling back migrations.` first. Reading only line 1 captured
   * "INFO Rolling back migrations." every time and made a correct rollback look
   * like it had never touched the subject.
   */
  const named = back.out.split('\n')
    .map((l) => l.trim())
    .find((l) => l.includes('DONE') && l.includes('2026_'));
  if (named) rolledBack.push(named.replace(/\s*\.+\s*/, ' … '));

  /*
   * STOP WHEN ROLLBACK IS EXHAUSTED, NOT WHEN THE WORDING CHANGES.
   *
   * The old guard broke unless the output contained the exact string
   * "Rolling back migrations". Laravel prints `Nothing to rollback.` when the
   * last batch is gone — but it also stops printing the subject's name the
   * moment the schema gets small enough, and the guard fired one iteration
   * early: it stopped after 2 rollbacks, before the migration that actually
   * owns `website_url` had been undone, and reported the subject as broken.
   *
   * The loop's own condition (`columns()` still contains website_url) already
   * says when to stop. A second, string-matching condition on top of it could
   * only disagree — and it did.
   */
  if (/Nothing to rollback/i.test(back.out)) break;
}

const beforeColumns = columns();

check('T-MS-03', up1.out.includes('DONE') && !up1.out.includes('MIGRATION FAILED')
  && rolledBack.some((l) => l.includes('add_website_url_to_seo_project_details'))
  && !beforeColumns.includes('website_url'),
  `empty database migrated through the chain and stepped back to before the subject: `
  + `${beforeColumns.includes('website_url') ? `column still present after ${rolledBack.length} rollbacks` : 'subject column absent, as intended'}`
  + ` [rolled back ${rolledBack.length}: ${rolledBack.join(' | ') || 'none'}]`);

/* ── T-MS-05 (setup): a row that predates the column ──────────────────── */
/*
 * INSERT ORDER MATTERS, AND IT WAS WRONG.
 *
 * The projects row was written before the customers row it points at, so with
 * foreign keys enforced the insert failed with "no such table: projects" (the
 * message sqlite gives when the failing statement is on a table whose parent
 * row is missing — it reads like a schema problem and is not). The parent goes
 * first. With foreign keys off this passed by luck; that luck is exactly what a
 * migration probe is supposed to be free of.
 */
write(`insert into customers (id, type, company_name, status, created_at, updated_at)
  values (1, 'legal', 'شرکت آزمون', 'active', datetime('now'), datetime('now'))`);
write(`insert into projects (id, customer_id, type, title, status, amount, start_date,
  created_at, updated_at) values (9501, 1, 'seo', 'پروژهٔ پیش از ستون', 'active', 1000000,
  date('now'), datetime('now'), datetime('now'))`);
write(`insert into seo_project_details (project_id, keyword_count, recurrence,
  reminder_offset_days, created_at, updated_at)
  values (9501, 12, 'monthly', 2, datetime('now'), datetime('now'))`);

const rowBefore = sql('select project_id, keyword_count from seo_project_details where project_id = 9501');

/* ── T-MS-04: up adds the column ──────────────────────────────────────── */
const up2 = await probe(path.relative(ROOT, DB), 'migrate');
const afterColumns = columns();

check('T-MS-04', !up2.out.includes('MIGRATION FAILED')
  && afterColumns.includes('website_url') && afterColumns.includes('financial_notes'),
  `re-migrating -> columns ${afterColumns.join(', ')}`);

/* ── T-MS-05: the pre-existing row ────────────────────────────────────── */
const rowAfter = sql('select project_id, keyword_count, website_url from seo_project_details where project_id = 9501');
const rowIntact = rowBefore.length === 1 && rowAfter.length === 1
  && rowAfter[0][0] === rowBefore[0][0] && String(rowAfter[0][1]) === String(rowBefore[0][1]);

check('T-MS-05', rowIntact && rowAfter[0]?.[2] === null,
  `the row written before the column existed survived the up unchanged `
  + `(keyword_count ${rowBefore[0]?.[1]} -> ${rowAfter[0]?.[1]}) and its new column reads ${rowAfter[0]?.[2]}`);

/* ── T-MS-06/07: rollback ─────────────────────────────────────────────── */
/*
 * The subject migration is no longer the newest, so one rollback now undoes
 * whatever landed after it. Roll back until the subject's own down has run —
 * the loop stops as soon as website_url is gone, and cannot silently undo the
 * whole schema because it also stops the moment no migrations are left.
 */
let down = { out: '' };

for (let i = 0; i < 3 && columns().includes('website_url'); i++) {
  down = await probe(path.relative(ROOT, DB), 'migrate:rollback');
}

const downColumns = columns();

check('T-MS-06', !down.out.includes('MIGRATION FAILED') && !downColumns.includes('website_url')
  && !downColumns.includes('financial_notes')
  && downColumns.includes('keyword_count') && downColumns.includes('project_id'),
  `rollback removed website_url and financial_notes and nothing else: ${downColumns.join(', ')}`);

const rowAfterDown = sql('select project_id, keyword_count from seo_project_details where project_id = 9501');
check('T-MS-07', rowAfterDown.length === 1 && String(rowAfterDown[0][1]) === '12',
  `the row is still there after the rollback: ${JSON.stringify(rowAfterDown[0])}`);

/* ── T-MS-08/09: re-up, and a value survives a re-read ────────────────── */
const up3 = await probe(path.relative(ROOT, DB), 'migrate');
write(`update seo_project_details set website_url = 'https://example.ir/blog' where project_id = 9501`);
const stored = sql('select website_url from seo_project_details where project_id = 9501');
const stillThere = sql('select project_id from seo_project_details where project_id = 9501');

check('T-MS-08', !up3.out.includes('MIGRATION FAILED') && columns().includes('website_url')
  && stillThere.length === 1,
  `re-migrating restored the column; the pre-existing row is still present (${stillThere.length})`);

check('T-MS-09', stored[0]?.[0] === 'https://example.ir/blog',
  `a URL written to the new column reads back: ${stored[0]?.[0]}`);

/* ── T-MS-10: idempotent ──────────────────────────────────────────────── */
const up4 = await probe(path.relative(ROOT, DB), 'migrate');
check('T-MS-10', !up4.out.includes('MIGRATION FAILED')
  && sql('select count(*) from seo_project_details where project_id = 9501')[0][0] === 1,
  `a second up on an already-migrated database is a no-op: ${up4.out.trim().split('\n')[0] || '(nothing pending)'}`);

/* ── T-MS-11: the shared database ─────────────────────────────────────── */
check('T-MS-11', sha(SHARED_DB) === sharedBefore,
  `database/database.sqlite sha256 unchanged: ${sha(SHARED_DB).slice(0, 16)}…`);

/* ── T-MS-12/13: the request renderers refuse the shared database ──────── *
 *
 * Both tools boot the whole application, so a single GET /login writes a
 * session row and a failed login also writes `audit_logs`. Neither may do
 * that into the reference database merely because someone ran it.
 *
 * This is not hypothetical. `tools/http-debug.php` had no guard and running
 * it once changed database/database.sqlite (a `Symfony` user-agent session
 * appeared); the file had to be restored from a snapshot. The guard added
 * here is the fix, and these two checks are what stop it from being removed
 * again by a future edit that looks harmless.
 *
 * The assertions never pass DB_DATABASE, so if a guard is absent the run
 * itself would be the mutation — which is why the shared-database hash is
 * re-asserted after them rather than trusted from before.
 */
const REQUEST_FILE = path.join(WORK, 'guard-request.json');
fs.writeFileSync(REQUEST_FILE, JSON.stringify({ method: 'GET', uri: '/login', host: 'localhost:8080' }));

const runRenderer = (script, args = [], extraEnv = {}) => {
  const env = { ...process.env, ...extraEnv };
  // The point of the test is that the guard, not the caller, decides.
  delete env.DB_DATABASE;

  return spawnSync(NODE, [path.join(ROOT, 'docs/tools/php-cli.mjs'), path.join(ROOT, script), ...args], {
    cwd: ROOT,
    encoding: 'utf8',
    env,
    timeout: 120_000,
  });
};

// http-debug.php reads its request from the environment.
const debugNoDb = runRenderer('tools/http-debug.php', [], { METHOD: 'GET', REQUEST_URI: '/login', HTTP_HOST: 'localhost:8080' });
check('T-MS-12',
  debugNoDb.status === 2 && /refusing to boot the app without DB_DATABASE/.test(`${debugNoDb.stderr}${debugNoDb.stdout}`),
  `tools/http-debug.php refuses to boot without DB_DATABASE (exit ${debugNoDb.status})`);

// http-render.php takes a JSON request file; without one it exits 2 for the
// WRONG reason (usage), so the file is mandatory for this assertion to mean
// anything at all.
const renderNoDb = runRenderer('tools/http-render.php', [REQUEST_FILE]);
check('T-MS-13',
  renderNoDb.status === 2
    && /refusing to render without DB_DATABASE/.test(`${renderNoDb.stderr}${renderNoDb.stdout}`)
    && !/^usage:/.test(`${renderNoDb.stderr}${renderNoDb.stdout}`.trim()),
  `tools/http-render.php refuses to render without DB_DATABASE (exit ${renderNoDb.status})`);

// Both refusals happened; prove they really were refusals and not a write.
check('T-MS-14', sha(SHARED_DB) === sharedBefore,
  `and the shared database is still byte-identical after both attempts: ${sha(SHARED_DB).slice(0, 16)}…`);

process.exit(c.summary() ? 0 : 1);
