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
const PENDING_MIGRATIONS = [
  '2026_02_02_000100_add_website_url_to_seo_project_details',
  /*
   * WP-1 / REQ-05.08 — «تاریخ سررسید فاکتور» and «تاریخ سررسید گزارش» on the
   * SEO project. The seeded base database predates them, so every flow copy
   * inherits a schema without the two columns; the project form then tries to
   * write them and every create/edit returns 500 with "no column named
   * invoice_due_date".
   *
   * Adding the migration here is what makes the flow copies current. The
   * list is not a cache to prune — a name is removed only once the seeded base
   * database itself has been rebuilt from the full migration set.
   */
  '2026_03_01_000100_add_invoice_and_report_dates_to_seo_project_details',
  /*
   * WP-4 / GAP-P2-01 — `customer_phones` was listed here so flow copies could
   * save extra phone numbers. That was wrong on two counts and both matter.
   *
   * 1. OWNER DECISION C-4 forbids running this migration without separate
   *    authorization. The harness ran it on every flow copy, dozens of times per
   *    regression run. Being a throwaway file does not make it authorised; C-4
   *    is about the migration, not about which database happens to receive it.
   * 2. It was unnecessary. app/Models/Customer.php is built for the absence:
   *    `phones()` checks the table exists and `phonesFromColumns()` falls back to
   *    the contact columns, so the form and profile work with or without it.
   *
   * Removed. If the owner ever authorises the migration, it goes back here AND
   * into tools/migrate.php's authorized path — in that order, deliberately.
   */
];

/** Run one PHP script through the WASM CLI and return its stdout. */
export function php(script, args = [], { env = {} } = {}) {
  return new Promise((resolve) => {
    const child = spawn(NODE, [PHP_CLI, script, ...args], {
      cwd: ROOT,
      env: { ...process.env, PHP_WASM_PATH, ...env },
    });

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
    fs.copyFileSync(BASE_DB, this.db);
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
   * Bring this flow's private copy up to the current schema.
   *
   * Only ever touches `this.db`, which is a throwaway file under .arena/flows/.
   * The shared database is not opened for writing here or anywhere in this file.
   */
  async _applyPendingMigrations() {
    if (PENDING_MIGRATIONS.length === 0) {
      return;
    }

    const dir = path.join(ROOT, 'database/migrations');
    const files = fs.readdirSync(dir).filter((f) => f.endsWith('.php')).sort();
    const applied = files
      .map((f) => f.replace(/\.php$/, ''))
      .filter((name) => !PENDING_MIGRATIONS.includes(name));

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
