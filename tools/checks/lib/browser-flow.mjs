#!/usr/bin/env node
/**
 * VIRA CRM — isolated dev server for the browser suites.
 *
 * The browser suites (layout, accessibility, login, calendar) drive a real HTTP
 * server rather than the PHP renderer directly, so isolating them means
 * isolating the *server*: each suite starts its own `tools/dev-server.mjs` on a
 * private port, pointed at a private copy of the seeded database.
 *
 * Before this existed, the browser suites wrote sessions and audit rows into
 * the shared database. That was invisible until `run-all.mjs` compared row
 * counts before and after and reported `sessions 158 -> 170`. A suite that
 * mutates shared state is exactly what this phase set out to eliminate, so the
 * browser suites got the same treatment as the PHP flows.
 */
import fs from 'node:fs';
import path from 'node:path';
import net from 'node:net';
import { spawn } from 'node:child_process';
import { createRequire } from 'node:module';

import { ROOT } from './flow-harness.mjs';

const BASE_DB = process.env.VIRA_BASE_DB || path.join(ROOT, 'database/database.sqlite');
const FLOW_ROOT = process.env.VIRA_FLOW_ROOT || path.join(ROOT, '.arena/flows');

/** Ask the OS for a free port, then release it. */
function freePort() {
  return new Promise((resolve, reject) => {
    const server = net.createServer();
    server.unref();
    server.on('error', reject);
    server.listen(0, '0.0.0.0', () => {
      const { port } = server.address();
      server.close(() => resolve(port));
    });
  });
}

async function waitForServer(port, timeoutMs = 60_000) {
  const deadline = Date.now() + timeoutMs;

  while (Date.now() < deadline) {
    try {
      const res = await fetch(`http://127.0.0.1:${port}/login`, {
        signal: AbortSignal.timeout(3000),
      });

      if (res.ok || res.status === 302) return true;
    } catch {
      // not up yet
    }

    await new Promise((r) => setTimeout(r, 400));
  }

  return false;
}

/**
 * Start an isolated server + database for a browser suite.
 *
 * Returns { baseUrl, password, chromium, browser, close }.
 */
export async function startBrowserFlow(
  name,
  { viewport = { width: 1440, height: 900 }, prepare = null, args = [] } = {},
) {
  const dir = path.join(FLOW_ROOT, name);
  const db = path.join(dir, 'database.sqlite');

  fs.rmSync(dir, { recursive: true, force: true });
  fs.mkdirSync(dir, { recursive: true });
  fs.copyFileSync(BASE_DB, db);
  for (const suffix of ['-wal', '-shm']) {
    if (fs.existsSync(BASE_DB + suffix)) fs.copyFileSync(BASE_DB + suffix, db + suffix);
  }

  // Give this suite its own admin password, in this database only.
  const password = `Browser-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 7)}`;
  const { php } = await import('./flow-harness.mjs');
  const prepared = await php(path.join(ROOT, 'tools/checks/flow-user.php'), [db, 'admin', password, '0']);

  if (!/^OK /m.test(prepared.out)) {
    throw new Error(`could not prepare admin for ${name}: ${prepared.out}${prepared.err}`);
  }

  /*
   * A suite may need more than one admin account. `prepare` receives this
   * suite's database path and runs before the server starts, so the fixture it
   * creates is visible from the first request. Without it, a suite testing the
   * review roles would have to duplicate the server-start logic — which is how
   * a leftover test server ended up on a port the preview proxy could reach.
   */
  if (typeof prepare === 'function') {
    await prepare({ db, password });
  }

  const port = await freePort();
  const server = spawn(process.execPath, [
    path.join(ROOT, 'tools/dev-server.mjs'),
    '--port', String(port),
  ], {
    cwd: ROOT,
    env: {
      ...process.env,
      PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules',
      // The renderer forwards this to every request it handles.
      DB_DATABASE: db,
      /*
       * APP_ENV, BECAUSE A MISSING ONE IS NOT A NEUTRAL ONE.
       *
       * Laravel without APP_ENV behaves as `production`, and config/review.php
       * only allows its surface in local/review/testing. So the review suites
       * got a 404 on /review, while simultaneously signalling 403 semantics
       * about authorization — a 404 that looks like an access-control bypass
       * and is actually the environment guard doing its job.
       *
       * The suites are test runs, so they say so. This is a default, not an
       * override: a suite that sets APP_ENV (tls-proxy deliberately starts
       * `production` to prove the fail-safe) keeps its own value.
       */
      APP_ENV: process.env.APP_ENV || 'testing',
    },
    stdio: ['ignore', 'pipe', 'pipe'],
  });

  let serverLog = '';
  server.stdout.on('data', (d) => { serverLog += d; });
  server.stderr.on('data', (d) => { serverLog += d; });

  const up = await waitForServer(port);

  if (!up) {
    server.kill('SIGKILL');
    throw new Error(`${name}: dev server did not start on :${port}\n${serverLog}`);
  }

  const requireFrom = createRequire(
    path.resolve(process.env.VIRA_PLAYWRIGHT || '/tmp/pwuse', 'noop.js')
  );

  let chromium;
  try {
    ({ chromium } = requireFrom('playwright-core'));
  } catch {
    server.kill('SIGKILL');
    /*
     * Two separate blockers get two separate messages, because conflating them
     * is how "the environment cannot run this" becomes "the code is broken".
     *
     *   1. the `playwright-core` package is not installed  → VIRA_PLAYWRIGHT
     *   2. it IS installed but no Chromium binary exists    → VIRA_CHROMIUM
     *
     * In this sandbox the first is now solved — `playwright-core@1.65.1` is
     * installed at /tmp/pwuse and `@sparticuz/chromium` extracts a 193 MB
     * binary to /tmp/chromium. What stops the browser suites is the second,
     * and specifically a third level below it: the binary needs libnspr4,
     * libnss3 and libnssutil3, which are not on this image, cannot be installed
     * (no reachable Debian mirror) and are not obtainable from npm.
     */
    throw new Error(
      'playwright-core not found. Set VIRA_PLAYWRIGHT to a directory containing it. '
      + '(Separate blocker: even with the package present, chromium.launch() needs '
      + 'the shared libraries libnspr4/libnss3/libnssutil3, which this image lacks.)',
    );
  }

  const browser = await chromium.launch({
    /*
     * THE DEFAULT HAS TO MATCH WHAT THE PROVISIONER WRITES.
     *
     * This said '/tmp/chromium/package/chromium-bin', a path that
     * tools/dev/provision-chromium.sh has never produced — it extracts the
     * binary to /tmp/chromium. So provisioning succeeded, the launcher then
     * looked somewhere else, and the suites reported "executable doesn't
     * exist", which reads as a missing browser rather than a wrong path.
     *
     * run-all.mjs documents VIRA_CHROMIUM=/tmp/chromium as the default it
     * exports; when the variable is absent the honest fallback is the same
     * path, not a second opinion about it.
     */
    executablePath: process.env.VIRA_CHROMIUM || '/tmp/chromium',
    args: [
      '--no-sandbox', '--disable-dev-shm-usage', '--disable-gpu', '--font-render-hinting=none',
      // Suites that need a named origin (a same-origin iframe wrapper) map it
      // to loopback here rather than editing this file.
      ...args,
    ],
    env: {
      ...process.env,
      /*
       * LD_LIBRARY_PATH: THE VARIABLE THAT WAS BEING THROWN AWAY.
       *
       * run-all.mjs prepends VIRA_CHROMIUM_LIBS to LD_LIBRARY_PATH precisely so
       * that it reaches the child processes it spawns. This block then replaced
       * the whole variable with a different, hardcoded pair of directories --
       * so the browser was launched against a library path nobody had populated,
       * failed to load libnss3, and died before Playwright could speak to it.
       * The error was "Target page, context or browser has been closed", which
       * points at the page rather than at the missing libraries.
       *
       * Now the explicit variable wins, then the inherited path, and only then
       * the historical fallback -- appended, not substituted, so a machine that
       * genuinely uses the old layout still works.
       */
      LD_LIBRARY_PATH: [
        process.env.VIRA_CHROMIUM_LIBS,
        process.env.LD_LIBRARY_PATH,
        '/tmp/chromium/libs/lib:/tmp/chromium/libs/lib64',
      ].filter(Boolean).join(':'),
    },
  });

  return {
    baseUrl: `http://127.0.0.1:${port}`,
    password,
    db,
    chromium,
    browser,
    context: await browser.newContext({ viewport }),
    async close() {
      try { await browser.close(); } catch { /* already gone */ }
      server.kill('SIGTERM');
      await new Promise((r) => setTimeout(r, 250));
      try { server.kill('SIGKILL'); } catch { /* already gone */ }
      fs.rmSync(dir, { recursive: true, force: true });
    },
  };
}

/** Log in through the UI, leaving the session cookie in the context. */
export async function uiLogin(page, baseUrl, username, password) {
  await page.goto(`${baseUrl}/login`, { waitUntil: 'domcontentloaded' });
  await page.fill('#username', username);
  await page.fill('#password', password);
  await Promise.all([
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
    page.click('button[type=submit]'),
  ]);
}
