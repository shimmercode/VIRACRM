#!/usr/bin/env node
/**
 * APP_ENV IMMUTABILITY — can a request change what environment the app thinks
 * it is in? (§5.2 of the final directive)
 *
 * WHY THIS IS A SECURITY TEST AND NOT A CONFIG TEST
 * -------------------------------------------------
 * APP_ENV decides whether protections are on. `config/session.php`:
 *
 *     'secure' => env('SESSION_SECURE_COOKIE', env('APP_ENV') === 'production')
 *
 * and `config/app.php` gates debug rendering on `'debug' => env('APP_DEBUG', …)`.
 * If a request could make a production server evaluate APP_ENV as `local`, it
 * would get a session cookie with no Secure flag and stack traces on error —
 * a one-request downgrade of the whole deployment.
 *
 * This already happened once here, from the inside: tools/dev-server.mjs did not
 * forward APP_ENV into the php-wasm request spec, so a server started with
 * APP_ENV=production rendered every page as `local`. That is why these
 * assertions exist and why they are run, not reasoned about.
 *
 * WHAT IS ASSERTED
 * ----------------
 *   T-ENV-01  a production server reports production to the page it renders
 *   T-ENV-02  no request header can downgrade it (X-App-Env, APP_ENV as a query
 *             parameter, and the same pair again with a trailing-space value)
 *   T-ENV-03  the session cookie stays Secure across every one of those attempts
 *   T-ENV-04  the server's own env is what decided — the harness env is not a
 *             request input, so a second instance pinned elsewhere differs
 *   T-ENV-05  the shipped template does not pin the cookie insecure — the
 *             fail-safe in config/session.php is allowed to decide
 *
 * T-ENV-04 is the control: without it, T-ENV-01..03 could pass on a server that
 * simply ignores APP_ENV entirely and always says production.
 */

import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { spawn } from 'node:child_process';

/*
 * ISOLATION: every server this suite starts runs against a PRIVATE copy of the
 * shared database, never the shared one.
 *
 * The first version pointed DB_DATABASE at VIRA_BASE_DB (the shared database).
 * A real session-writing server then opened it, and run-all's end-of-run
 * fingerprint reported "BAD sessions — content changed". The suite passed and
 * the isolation check failed, which is the correct verdict: a test that writes
 * to the database it is measuring cannot be trusted to report what it measured.
 */
const SHARED_DB = process.env.VIRA_BASE_DB || process.env.VIRA_TEST_DB || '/tmp/vira-regression.sqlite';
const WORK = path.join(process.env.VIRA_FLOW_ROOT || '/tmp/vira-flows', 'app-env-immutability');
fs.rmSync(WORK, { recursive: true, force: true });
fs.mkdirSync(WORK, { recursive: true });
const PRIVATE_DB = path.join(WORK, 'database.sqlite');
fs.copyFileSync(SHARED_DB, PRIVATE_DB);

import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('app-env-immutability');
const check = (id, ok, detail) => c.check(id, ok, detail);

const wait = (ms) => new Promise((r) => setTimeout(r, ms));

const freePort = () => new Promise((resolve, reject) => {
  const s = net.createServer();
  s.listen(0, '127.0.0.1', () => {
    const { port } = s.address();
    s.close(() => resolve(port));
  });
  s.on('error', reject);
});

const waitFor = async (url, tries = 90) => {
  for (let i = 0; i < tries; i++) {
    try {
      const r = await fetch(url, { redirect: 'manual' });
      if (r.status > 0) return true;
    } catch { /* not up yet */ }
    await wait(500);
  }
  return false;
};

/*
 * A route that echoes the environment back is not part of the product, and
 * adding one would be adding attack surface to the thing under test. Instead
 * this uses the behaviour that ALREADY differs by environment: the session
 * cookie's Secure flag. It is the observable that matters and the one the
 * production server was getting wrong.
 */
async function startApp(env) {
  const port = await freePort();
  /*
   * SESSION_SECURE_COOKIE is DELETED, not set to an empty string. An empty
   * string is a value — Laravel reads it as false — so setting it would test
   * the opposite of the fail-safe default. The first version of this file did
   * exactly that and reported three failures that were the test's own fault.
   */
  const spawnEnv = {
      ...process.env,
      APP_ENV: env,
      APP_KEY: process.env.APP_KEY || 'base64:' + 'A'.repeat(43) + '=',
      DB_DATABASE: PRIVATE_DB,
      PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules',
  };
  delete spawnEnv.SESSION_SECURE_COOKIE;

  const child = spawn(process.execPath, [path.join(ROOT, 'tools/dev-server.mjs'), '--port', String(port)], {
    cwd: ROOT,
    env: spawnEnv,
    stdio: ['ignore', 'pipe', 'pipe'],
  });
  let log = '';
  child.stdout.on('data', (d) => { log += d; });
  child.stderr.on('data', (d) => { log += d; });

  const up = await waitFor(`http://127.0.0.1:${port}/login`);
  if (!up) throw new Error(`server did not start (APP_ENV=${env}): ${log.slice(0, 400)}`);
  return { port, child, log: () => log, env };
}

/** Does a response set a session cookie, and is it Secure? */
const probeCookie = async (port, headers = {}, url = '/login') => {
  const r = await fetch(`http://127.0.0.1:${port}${url}`, { headers, redirect: 'manual' });
  const raw = r.headers.getSetCookie ? r.headers.getSetCookie() : [r.headers.get('set-cookie') || ''];
  const cookies = raw.filter(Boolean);
  const session = cookies.find((s) => /session|vira/i.test(s)) || '';
  return { status: r.status, session, secure: /;\s*secure/i.test(session) };
};

const apps = [];
try {
  /* ── T-ENV-01: a production instance behaves like production ─────────── */
  const prod = await startApp('production');
  apps.push(prod);

  const baseline = await probeCookie(prod.port);
  check('T-ENV-01', baseline.secure,
    baseline.session
      ? `APP_ENV=production, no SESSION_SECURE_COOKIE set ⇒ cookie is Secure (${baseline.session.split(';').slice(0, 2).join(';')})`
      : `no session cookie at all on /login — cannot conclude anything (status ${baseline.status})`);

  /* ── T-ENV-02/T-ENV-03: no request can move it ───────────────────────── */
  const attempts = [
    ['header X-App-Env: local', { 'X-App-Env': 'local' }],
    ['header APP_ENV: local', { APP_ENV: 'local' }],
    ['header X-APP-ENV: testing', { 'X-APP-ENV': 'testing' }],
    ['header X-App-Env with trailing space', { 'X-App-Env': 'local ' }],
  ];

  const downgrades = [];
  for (const [label, headers] of attempts) {
    const r = await probeCookie(prod.port, headers);
    if (!r.secure) downgrades.push(`${label} → Secure lost`);
  }

  /* query-string form */
  const viaQuery = await probeCookie(prod.port, {}, '/login?APP_ENV=local&env=local');
  if (!viaQuery.secure) downgrades.push('query ?APP_ENV=local → Secure lost');

  check('T-ENV-02', downgrades.length === 0,
    downgrades.length === 0
      ? `${attempts.length + 1} downgrade attempts (4 headers + query string) left the environment unchanged`
      : downgrades.join('; '));

  check('T-ENV-03', baseline.secure && downgrades.length === 0,
    'the session cookie kept Secure through every attempt — a request cannot turn a production server into a local one');

  /* ── T-ENV-04: the control — the harness env DOES decide ─────────────── */
  const local = await startApp('local');
  apps.push(local);

  const localCookie = await probeCookie(local.port);
  check('T-ENV-04', !localCookie.secure,
    localCookie.session
      ? `APP_ENV=local ⇒ cookie is NOT Secure (${localCookie.session.split(';').slice(0, 2).join(';')}) — `
        + 'so the flag is genuinely derived from APP_ENV and T-ENV-01/03 are not vacuous'
      : 'no session cookie on the local instance — the control could not be evaluated');
  /*
   * ── T-ENV-05: the template must not switch the fail-safe off ──────────
   *
   * THIS CHECK EXISTS BECAUSE THE BUG IT CATCHES SHIPPED.
   *
   * T-ENV-01 through T-ENV-04 all test the SERVER, and all four were green on
   * the day `.env.example` still carried `SESSION_SECURE_COOKIE=false`. Every
   * one of them starts its own server with its own explicit env, so none of
   * them ever reads the file the customer copies on install day.
   *
   * The first time this was noticed was T-ENV-01 failing against a checkout
   * whose .env happened to say `false`: `env('SESSION_SECURE_COOKIE',
   * env('APP_ENV') === 'production')` treats an explicit `false` as a VALUE,
   * so the production default in config/session.php never ran, and a
   * production host issued the session cookie without Secure. A cookie without
   * Secure is also sent over http:// — a network observer takes the session.
   *
   * The fix was in the TEMPLATE, not the config, so the guard belongs against
   * the template. A comment is not a guard: someone will "helpfully" uncomment
   * that line for a dev box and it will travel to production inside the ZIP.
   */
  const templatePath = path.join(ROOT, '.env.example');
  const template = fs.readFileSync(templatePath, 'utf8');
  const pinned = template
    .split('\n')
    .map((line) => line.trim())
    .filter((line) => /^SESSION_SECURE_COOKIE\s*=/.test(line));

  check('T-ENV-05', pinned.length === 0,
    pinned.length === 0
      ? 'the template leaves SESSION_SECURE_COOKIE unset, so config/session.php decides by APP_ENV (production ⇒ Secure)'
      : `the template pins it: ${pinned.join(', ')} — an explicit false beats the production fail-safe, `
        + 'so a customer install on HTTPS would issue a cookie without Secure');
} finally {
  for (const a of apps) {
    try { a.child.kill('SIGTERM'); } catch { /* already gone */ }
  }
  await wait(500);
  for (const a of apps) {
    try { a.child.kill('SIGKILL'); } catch { /* already gone */ }
  }
}

/*
 * Exit code and count.
 *
 * Without this line the suite printed its PASS/FAIL lines and then exited 0
 * whatever they said — a FAIL would have been recorded as a green suite with no
 * assertion count. That is the exact failure mode §2.1 and §2.6 exist to
 * prevent, and it was present in this file until the first full run caught it.
 */
process.exit(c.summary() ? 0 : 1);
