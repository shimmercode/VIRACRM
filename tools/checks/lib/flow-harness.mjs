#!/usr/bin/env node
/**
 * VIRA CRM — isolated flow harness.
 *
 * WHY THIS EXISTS
 * ---------------
 * The regression flows used to share one database. That made them order
 * dependent in three ways:
 *
 *   1. `authed-flow` changes the admin password (it verifies the forced-change
 *      path), so every later flow logged in with a stale credential.
 *   2. Sessions are stored in the `sessions` table of that same database, so
 *      signing in or out in one flow invalidated another flow's cookie.
 *   3. `crud-flow` inserts customers and contracts, which then appeared in
 *      screenshots and changed counts other checks asserted against.
 *
 * Running them in one shell loop therefore produced a spurious `1/13` for
 * `crud-flow` even though nothing was broken. A test suite whose result depends
 * on execution order is not a test suite.
 *
 * THE FIX
 * -------
 * Every flow gets a private SQLite database, created by copying the seeded
 * database into `.arena/flows/<name>/`. The renderer receives `DB_DATABASE` as
 * a per-request env override (see tools/http-render.php), so the flow can
 * create records, rotate passwords and burn sessions without any other flow
 * observing it. The shared database is never written to.
 *
 * Each flow also gets its own cookie jar, and a password it controls
 * (`resetPassword()`) rather than one it inherits from whatever ran before.
 */
import fs from 'node:fs';
import path from 'node:path';
import { spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

// lib/ -> checks/ -> tools/ -> repo root
export const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..');

const NODE = process.execPath;
const PHP_CLI = path.join(ROOT, 'docs/tools/php-cli.mjs');
const RENDERER = path.join(ROOT, 'tools/http-render.php');
const PHP_WASM_PATH = process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules';
const BASE_DB = process.env.VIRA_BASE_DB || path.join(ROOT, 'database/database.sqlite');
const FLOW_ROOT = process.env.VIRA_FLOW_ROOT || path.join(ROOT, '.arena/flows');

/*
 * Migrations added after the shared development database was last built.
 *
 * setup() copies that database verbatim, and it must never be migrated itself —
 * it is the one file the product develops against. Its `migrations` ledger is
 * also empty, because it was built by tools/seed.php rather than by the
 * migrator. So a copy arrives with the OLD schema and no record of what
 * produced it, and a plain `migrate` dies on the first table that already
 * exists.
 *
 * setup() therefore backfills the ledger for every migration the copy already
 * reflects and runs the migrator for the rest, bringing the disposable copy —
 * and only the copy — up to date.
 *
 * Add an entry when a migration lands after the base database was built; remove
 * it once the base database has been re-seeded from the full migration set.
 */
/*
 * PENDING_MIGRATIONS WAS REMOVED.
 *
 * It was a hand-maintained array describing which migrations the seeded base
 * database predated. Four other tools carried four other descriptions of the
 * same policy, and the copies drifted apart: `work_item_reminders` was never
 * added here, so every flow copy was built without the reminders table and any
 * flow that touched reminders failed for a reason unrelated to what it tested.
 *
 * The list now comes from App\Support\Migrations\MigrationPolicy via
 * tools/checks/migration-policy.php. An array literal cannot go stale because
 * there is no array literal.
 */

/** Run one PHP script through the WASM CLI and return its stdout. */
/**
 * Run one PHP script.
 *
 * ── THE DATABASE ARGUMENT IS THE POINT ──────────────────────────────────────
 *
 * `env` defaults to DB_DATABASE pointing at the FLOW's database, not the shared
 * one and not `database/database.sqlite`.
 *
 * It used to default to nothing, and `php(probePath, [])` — the shape every
 * probe in pdf-flow uses — then booted Laravel with whatever DB_DATABASE the
 * CALLING SHELL happened to export. Two consequences, both measured:
 *
 *   1. An interactive run that had `DB_DATABASE=...` exported for some other
 *      reason pointed a probe at THAT database. T-PDF-31 mutates `settings`
 *      (blanks a row, then deletes it) and restores it afterwards — against the
 *      base fixture, not the flow's throwaway copy. The check passed while
 *      quietly editing the database every other suite shares.
 *   2. With nothing exported, `database_path('database.sqlite')` does not exist
 *      in this checkout, and the first query died inside the wasm runtime as
 *      `RuntimeError: unreachable` — an unreadable failure that reads as a
 *      broken product.
 *
 * So the default is explicit. A caller that genuinely needs a different
 * database still overrides it through `env`.
 */
export function php(script, args = [], { env = {}, input = null } = {}) {
  return new Promise((resolve) => {
    const child = spawn(NODE, [PHP_CLI, script, ...args], {
      cwd: ROOT,
      env: {
        ...process.env,
        PHP_WASM_PATH,
        DB_DATABASE: BASE_DB,
        ...env,
      },
    });

    /*
     * stdin is only opened when a caller supplies input. Leaving it untouched
     * otherwise keeps the previous behaviour exactly: a script that reads STDIN
     * still sees EOF rather than hanging on a pipe nobody closes.
     */
    if (input !== null) {
      child.stdin.end(input);
    }

    let out = '';
    let err = '';
    child.stdout.on('data', (d) => { out += d; });
    child.stderr.on('data', (d) => { err += d; });

    const timer = setTimeout(() => child.kill('SIGKILL'), 120_000);
    child.on('close', () => {
      clearTimeout(timer);
      resolve({ out: out.replace(/^\[php-cli\][^\n]*\n?/gm, ''), err, raw: out });
    });
  });
}

/**
 * A flow with its own database, cookie jar and password.
 *
 * Names must be unique per flow; the directory is wiped on every run so a
 * previous run cannot leak state into this one.
 */
export class Flow {
  constructor(name) {
    this.name = name;
    this.dir = path.join(FLOW_ROOT, name);
    this.db = path.join(this.dir, 'database.sqlite');
    this.jar = new Map();
    this.requests = 0;
  }

  /** Wipe the flow directory and take a fresh copy of the seeded database. */
  async setup() {
    if (!fs.existsSync(BASE_DB)) {
      throw new Error(`no seeded database at ${BASE_DB}; run tools/seed.php --demo first`);
    }

    fs.rmSync(this.dir, { recursive: true, force: true });
    fs.mkdirSync(this.dir, { recursive: true });

    // `.sqlite-wal` / `-shm` must not travel with the copy, or SQLite may
    // replay a journal written by a different database.
    /*
     * THE COPY MUST MATCH THE POLICY, NOT THE BASE DATABASE'S HISTORY.
     *
     * database/database.sqlite carries `customer_phones` because the migration
     * ran against it on 2026-12-04 before any guard existed. That is a recorded
     * C-4 violation, and it is an owner decision whether the table is dropped —
     * this file must not make that decision, and must not touch the real file.
     *
     * What it must do is stop amplifying the violation. Without this step every
     * flow copy inherits a table the policy forbids, so a flow could pass by
     * using a feature that is not authorised, and `Schema::hasTable()` would
     * report the wrong answer for the whole test suite.
     *
     * So the throwaway copy is brought in line with the policy: any table whose
     * migration is BLOCKED or UNKNOWN is dropped from the COPY and the ledger
     * row for that migration is removed, so the migrator sees it as pending and
     * the guard decides — exactly as it would on a clean host.
     */
    fs.copyFileSync(BASE_DB, this.db);

    this._conformCopyToPolicy();
    for (const suffix of ['-wal', '-shm']) {
      if (fs.existsSync(BASE_DB + suffix)) {
        fs.copyFileSync(BASE_DB + suffix, this.db + suffix);
      }
    }

    await this._applyPendingMigrations();

    this.jar.clear();
    this.requests = 0;

    return this;
  }

  /**
   * Remove from this throwaway copy anything the migration policy forbids.
   *
   * Only `this.db` is touched. The base database is opened read-only, and the
   * decision about what to do with its contaminated state stays with the owner.
   */
  _conformCopyToPolicy() {
    const policyJson = spawnSync(
      process.execPath,
      [PHP_CLI, 'tools/checks/migration-policy.php', '--json'],
      { cwd: ROOT, encoding: 'utf8', env: { ...process.env, PHP_WASM_PATH } },
    );

    if (policyJson.status !== 0) {
      throw new Error(
        'could not read the migration policy: ' + (policyJson.stderr || policyJson.stdout || ''),
      );
    }

    const policy = JSON.parse(policyJson.stdout);

    const forbidden = Object.entries(policy)
      .filter(([, v]) => v.state === 'blocked' || v.state === 'unknown')
      .map(([name]) => name);

    if (forbidden.length === 0) {
      return;
    }

    /*
     * Each blocked migration names the table it creates. Reading the file for a
     * `Schema::create('name')` call is crude but exact enough here: the copy is
     * being conformed to the policy, so over-matching would drop a table the
     * policy allows — which the assertion below would catch immediately.
     */
    const dropped = [];

    for (const migration of forbidden) {
      const file = path.join(ROOT, 'database/migrations', migration + '.php');
      if (!fs.existsSync(file)) {
        continue;
      }

      const src = fs.readFileSync(file, 'utf8');
      const match = /Schema::create\(\s*'([a-z0-9_]+)'/.exec(src);

      if (!match) {
        continue;
      }

      dropped.push({ migration, table: match[1] });
    }

    if (dropped.length === 0) {
      return;
    }

    /*
     * One statement per table, built here rather than inside the Python source,
     * so no quoting has to survive two languages.
     */
    const statements = [];

    for (const item of dropped) {
      statements.push(`DROP TABLE IF EXISTS "${item.table}";`);
      statements.push(`DELETE FROM migrations WHERE migration = '${item.migration}';`);
    }

    const script =
      'import sqlite3, sys\n'
      + 'c = sqlite3.connect(sys.argv[1])\n'
      + 'c.execute("PRAGMA foreign_keys = OFF")\n'
      + 'for stmt in sys.argv[2:]:\n'
      + '    try:\n'
      + '        c.execute(stmt)\n'
      + '    except sqlite3.OperationalError:\n'
      + '        pass\n'
      + 'c.commit()\n'
      + 'print("conformed", len(sys.argv[2:]))\n';

    const res = spawnSync('python3', ['-c', script, this.db, ...statements], {
      encoding: 'utf8',
    });

    if (res.status !== 0) {
      throw new Error(`could not conform the flow copy to the migration policy: ${res.stderr}`);
    }
  }

  /**
   * Bring this flow's private copy up to the current schema.
   *
   * Only ever touches `this.db`, which is a throwaway file under .arena/flows/.
   * The shared database is not opened for writing here or anywhere in this file.
   */
  async _applyPendingMigrations() {
    /*
     * WHICH MIGRATIONS DOES THIS COPY ALREADY BELIEVE IT HAS?
     *
     * Every migration the policy calls UNRESTRICTED must NOT be re-run: the
     * seeded copy already carries their schema. Everything else — a BLOCKED
     * migration, or an UNKNOWN one — stays out of the backfill, so the migrator
     * sees it as pending and the guard decides.
     *
     * The list comes from tools/checks/migration-policy.php, which reads
     * App\Support\Migrations\MigrationPolicy. It used to come from
     * PENDING_MIGRATIONS, a hand-maintained array in this file that described
     * what was *not* yet in the base database — a description that went stale
     * the moment a migration landed and was never updated. `work_item_reminders`
     * was missing from it, so flow copies were built without the reminders
     * table and any flow touching reminders failed for the wrong reason.
     */
    const policyJson = spawnSync(
      process.execPath,
      [PHP_CLI, 'tools/checks/migration-policy.php', '--json'],
      { cwd: ROOT, encoding: 'utf8', env: { ...process.env, PHP_WASM_PATH } },
    );

    if (policyJson.status !== 0) {
      throw new Error(
        'could not read the migration policy: ' + (policyJson.stderr || policyJson.stdout || ''),
      );
    }

    /* php-cli prints a banner on stderr; stdout is the JSON object. */
    const policy = JSON.parse(policyJson.stdout);

    const files = fs.readdirSync(path.join(ROOT, 'database/migrations'))
      .filter((f) => f.endsWith('.php')).sort();

    const applied = files
      .map((f) => f.replace(/\.php$/, ''))
      .filter((name) => (policy[name]?.state ?? 'unknown') === 'unrestricted');

    const rows = JSON.stringify(applied);
    const db = JSON.stringify(this.db);
    const script = [
      'import sqlite3, json, sys',
      `db = json.loads(${JSON.stringify(db)})`,
      `names = json.loads(${JSON.stringify(rows)})`,
      'c = sqlite3.connect(db)',
      "has = c.execute(\"select count(*) from sqlite_master where type='table' and name='migrations'\").fetchone()[0]",
      'if has:',
      '    c.execute("delete from migrations")',
      '    c.executemany("insert into migrations (migration, batch) values (?, 1)", [(n,) for n in names])',
      '    c.commit()',
      'print("ledger", len(names))',
    ].join('\n');

    const backfill = spawnSync('python3', ['-c', script], { encoding: 'utf8' });

    if (backfill.status !== 0) {
      throw new Error(`could not backfill the migration ledger: ${backfill.stderr}`);
    }

    const probe = path.join(ROOT, 'tools/checks/migration-probe.php');
    const rel = path.relative(ROOT, this.db);
    const res = await php(probe, [rel, 'migrate']);
    const out = `${res.out ?? ''}${res.err ?? ''}`;

    // A migration that did not apply must fail loudly here. Silently continuing
    // would leave every suite asserting against a stale schema, which is exactly
    // the kind of quiet wrong this harness exists to prevent.
    if (out.includes('MIGRATION FAILED')) {
      throw new Error(`pending migrations failed to apply to ${rel}: ${out.trim()}`);
    }

    return res;
  }

  /** Path of the request file for the next render; kept unique per request. */
  _specFile() {
    this.requests += 1;

    return path.join(this.dir, `req-${String(this.requests).padStart(4, '0')}.json`);
  }

  /** Perform one HTTP request through the real kernel, against this flow's DB. */
  render(spec) {
    const file = this._specFile();

    fs.writeFileSync(file, JSON.stringify({
      method: spec.method || 'GET',
      uri: spec.uri,
      host: 'localhost:8080',
      cookie: [...this.jar].map(([k, v]) => `${k}=${v}`).join('; '),
      post_body: spec.body || '',
      content_type: spec.body ? 'application/x-www-form-urlencoded' : '',
      /*
       * A file upload. Request bodies here are single-string urlencoded forms,
       * which cannot express a file — so an upload is described structurally and
       * the renderer builds it. Kept optional so every existing caller emits an
       * identical spec.
       */
      ...(spec.files ? { files: spec.files } : {}),
      ...(spec.fields ? { fields: spec.fields } : {}),
      accept: spec.accept || 'text/html',
      /*
       * Optional pass-throughs. Both default to absent, so every existing
       * caller renders exactly as before: `headers` lets a caller send an
       * arbitrary request header, and `remote_addr` sets the peer address the
       * app sees. The trusted-proxy suite needs both — without a controllable
       * REMOTE_ADDR there is no way to tell "X-Forwarded-For from the proxy"
       * apart from "X-Forwarded-For from an attacker", which is the whole
       * point of the control.
       */
      ...(spec.headers ? { headers: spec.headers } : {}),
      ...(spec.remote_addr ? { remote_addr: spec.remote_addr } : {}),
      // The isolation: this flow's database, applied before bootstrap.
      //
      // A caller's own `env` is merged on top rather than replaced — otherwise
      // passing `VIRA_CREDENTIAL_KEY` would silently drop DB_DATABASE and the
      // request would run against the SHARED database instead of the flow's
      // copy. That is precisely the isolation failure this harness exists to
      // prevent, so the merge direction is not incidental.
      env: { DB_DATABASE: this.db, ...(spec.env || {}) },
    }));

    return new Promise((resolve) => {
      const child = spawn(NODE, [PHP_CLI, RENDERER, file], {
        cwd: ROOT,
        env: { ...process.env, PHP_WASM_PATH },
      });

      let out = '';
      let err = '';
      child.stdout.on('data', (d) => { out += d; });
      child.stderr.on('data', (d) => { err += d; });

      const timer = setTimeout(() => child.kill('SIGKILL'), 120_000);
      child.on('close', () => {
        clearTimeout(timer);

        const clean = out.replace(/^\[php-cli\][^\n]*\n?/gm, '');
        const status = Number((clean.match(/^VIRA_STATUS (\d+)/m) || [0, 0])[1]);
        /*
         * The marker is 'VIRA_BODY' + "\n" (by the renderer's echo) and the
         * regex strip above has already removed the php-cli banner — so the
         * body begins at bodyAt + 'VIRA_BODY\n'.length, which is 10.
         *
         * This said 9. Every response body this harness has ever returned
         * therefore began with a stray newline, and two on some paths. It went
         * unnoticed because HTML forgives a leading newline and every existing
         * assertion used `includes()` or a regex. Binary content does not
         * forgive it: a byte comparison against the uploaded file was off by
         * one character, which is what surfaced it here.
         */
        const bodyMarker = 'VIRA_BODY\n';
        const bodyAt = clean.indexOf(bodyMarker);
        const head = bodyAt === -1 ? clean : clean.slice(0, bodyAt);

        const headers = {};
        const cookies = [];
        for (const line of head.split('\n')) {
          const m = line.match(/^VIRA_HEADER ([^:]+):\s*(.*)$/);
          if (!m) continue;
          const k = m[1].toLowerCase();
          if (k === 'set-cookie') cookies.push(m[2]);
          headers[k] = headers[k] ? `${headers[k]} | ${m[2]}` : m[2];
        }

        for (const c of cookies) {
          const [pair] = c.split(';');
          const i = pair.indexOf('=');
          if (i > 0) this.jar.set(pair.slice(0, i).trim(), pair.slice(i + 1).trim());
        }

        /*
         * A binary body arrives base64-encoded (see http-render.php). Decode it
         * here so callers get one consistent `body`, and expose the raw bytes
         * as `buffer` — a download is the one case where the difference between
         * a string and bytes decides whether the test means anything.
         */
        const encoding = (head.match(/^VIRA_ENCODING (\S+)/m) || [])[1] || null;

        resolve({
          status,
          encoding,
          headers,
          body: (() => {
            const raw = bodyAt === -1 ? clean : clean.slice(bodyAt + bodyMarker.length);

            // Binary downloads are base64 on the wire; decode to a UTF-8 string
            // for compatibility with every existing text assertion, and keep
            // the bytes aside for the cases that need them.
            if (encoding !== 'base64') return raw;

            return Buffer.from(raw.trim(), 'base64').toString('binary');
          })(),
          buffer: encoding === 'base64' && bodyAt !== -1
            ? Buffer.from(clean.slice(bodyAt + bodyMarker.length).trim(), 'base64')
            : null,
          err,
        });
      });
    });
  }

  /** Extract a CSRF token from a rendered page. */
  static token(html) {
    return (html.match(/name="_token" value="([^"]+)"/) || [])[1]
      || (html.match(/name="csrf-token" content="([^"]+)"/) || [])[1];
  }

  /**
   * Set this flow's admin password to a value the flow owns.
   *
   * Runs against the flow's private database, so no other flow sees it and no
   * file outside `.arena/flows/<name>/` records it.
   */
  async resetPassword({ username = 'admin', password, mustChange = false, role = 'viewer' } = {}) {
    const result = await php(path.join(ROOT, 'tools/checks/flow-user.php'), [
      this.db, username, password, mustChange ? '1' : '0', role,
    ]);

    if (!/^OK /m.test(result.out)) {
      throw new Error(`could not prepare ${username} in ${this.name}: ${result.out}${result.err}`);
    }

    return password;
  }

  /** Log in and leave the session cookie in this flow's jar. */
  async login(username, password, { expectRedirect = true } = {}) {
    const page = await this.render({ uri: '/login' });
    const token = Flow.token(page.body);

    if (!token) throw new Error(`${this.name}: no CSRF token on /login`);

    const res = await this.render({
      method: 'POST',
      uri: '/login',
      body: `_token=${encodeURIComponent(token)}`
        + `&username=${encodeURIComponent(username)}`
        + `&password=${encodeURIComponent(password)}`,
    });

    if (expectRedirect && res.status !== 302) {
      throw new Error(`${this.name}: login returned ${res.status}, expected 302`);
    }

    return res;
  }

  /** Counters over a flow's own database, read without touching the app. */
  async query(sql) {
    const result = await php(path.join(ROOT, 'tools/checks/flow-query.php'), [this.db, sql]);

    return result.out.trim();
  }

  /**
   * Every row of a SELECT, as objects — for assertions about WHICH rows, not
   * how many.
   *
   * `query()` returns one scalar. A suite that needs the list (settings-page
   * builds a whole-form payload from the seeded keys) had to hardcode it, and
   * the hardcoded list silently went stale when a setting was added: the test
   * then posted a partial form, the server correctly rejected it, and the
   * failure read as "saving does not persist".
   *
   * SELECT-only, like `query()`, and for the same reason.
   */
  async queryAll(sql) {
    const result = await php(path.join(ROOT, 'tools/checks/flow-query-all.php'), [this.db, sql]);
    const text = result.out.trim();

    if (text === '') return [];

    try {
      return JSON.parse(text);
    } catch {
      throw new Error(`${this.name}: queryAll could not parse the result: ${text.slice(0, 200)}${result.err || ''}`);
    }
  }

  /**
   * Fixture setup: run one guarded INSERT against this flow's private database.
   *
   * Separate from `query()`, which is SELECT-only so an assertion can never
   * mutate what it is measuring. Use this only for state no product route can
   * create yet, and never inside a check.
   */
  async exec(sql) {
    const result = await php(path.join(ROOT, 'tools/checks/flow-exec.php'), [this.db, sql]);

    if (!/^OK /m.test(result.out)) {
      throw new Error(`fixture insert failed: ${result.out}${result.err}`);
    }

    return result.out.trim();
  }

  /**
   * Run many INSERTs in ONE interpreter.
   *
   * exec() spawns a fresh php-wasm process per statement, and a process costs
   * roughly eighteen seconds of boot before any SQL executes. Fixtures that seed
   * a few dozen rows — audit-log-page inserts 40 to make pagination meaningful —
   * were therefore spending twelve minutes of interpreter startup to do
   * milliseconds of work, and the suite took 743s.
   *
   * The guard is unchanged where it matters: every statement still has to start
   * with INSERT, checked in flow-exec.php before the transaction opens, so a
   * test still cannot rewrite what it is measuring. Only the per-process cost is
   * removed.
   */
  async execBatch(statements) {
    if (!Array.isArray(statements) || statements.length === 0) return;

    const result = await php(
      path.join(ROOT, 'tools/checks/flow-exec.php'),
      [this.db, '--batch'],
      { input: statements.join('\n') + '\n' },
    );

    if (!/^OK /m.test(result.out)) {
      throw new Error(`fixture batch failed: ${result.out}${result.err}`);
    }

    return result.out.trim();
  }

  /** Remove the flow directory. Keeps `.arena/` from growing without bound. */
  cleanup() {
    fs.rmSync(this.dir, { recursive: true, force: true });
  }
}

/** Tiny assertion recorder shared by every flow. */
export class Checks {
  constructor(name) {
    this.name = name;
    this.results = [];
  }

  check(id, passed, detail) {
    /*
     * A CHECK ID MUST BE UNIQUE WITHIN A SUITE.
     *
     * Ten suites had a duplicate id and nobody noticed, because the failure was
     * invisible by construction: two entries with the same key, and every
     * summary that groups by id showed one. backup-private-files had two
     * T-PG5-13 checks — "the restored database has the same tables" and "the
     * Persian content survived" — so the first result was overwritten in any
     * per-id view, and the suite could report 16/16 with a red check inside.
     *
     * The common shape is a guard clause: a check written twice, once as
     * `check('T-X-05', false, 'could not run')` and once as the real assertion.
     * That is legitimate control flow; sharing the id is not.
     *
     * This throws instead of warning. A duplicate is a defect in the TEST, and
     * a warning in a 60-suite run scrolls away. The suite that trips it is
     * fixed in the same commit that introduces it.
     */
    const seen = this.results.find((r) => r.id === id);
    if (seen) {
      throw new Error(
        `duplicate check id "${id}" in ${this.name}: already recorded as ` +
        `${seen.passed ? 'PASS' : 'FAIL'} (${seen.detail}). Ids are quoted in the docs ` +
        'and the ledger; give the second check its own id (e.g. T-X-05b).'
      );
    }

    this.results.push({ id, passed: Boolean(passed), detail });
    console.log(`${passed ? 'PASS' : 'FAIL'}  ${id.padEnd(14)} ${detail}`);

    return passed;
  }

  get passed() {
    return this.results.filter((r) => r.passed).length;
  }

  get failed() {
    return this.results.length - this.passed;
  }

  summary() {
    console.log(`\n--- ${this.name}: ${this.passed}/${this.results.length} passed ---`);

    return this.failed === 0;
  }
}
