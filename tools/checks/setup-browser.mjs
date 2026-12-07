#!/usr/bin/env node
/**
 * VIRA CRM — make a real browser available to the suites that need one.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * Nineteen suites drive a real browser: they measure layout at eight viewport
 * widths, trap focus in a dialog, count console errors, capture screenshots.
 * None of that can be faked from server-rendered HTML. They are the only tests
 * that caught the JavaScript bundle being a syntax error, and the only tests
 * that can catch it happening again.
 *
 * In a normal developer machine `npx playwright install chromium` is enough.
 * In a restricted network — no CDN, no apt mirror — it is not, and the suites
 * were recorded as BLOCKED for that reason alone.
 *
 * This script assembles a working browser from components that ARE reachable:
 *
 *   playwright-core       from the npm registry (the automation library)
 *   @sparticuz/chromium   ships a Chromium binary INSIDE the npm package, so no
 *                         second download is needed. It is built for minimal
 *                         container images and is missing the NSS libraries
 *                         that a Debian userland already provides.
 *   al2023.tar.br         the same package ships those libraries, compressed,
 *                         for Amazon Linux. They are ordinary .so files and
 *                         load fine here; they just have to be on the loader
 *                         path.
 *
 * The result is NOT a substitute for a properly provisioned machine. It is a
 * way to run the real browser tests in an environment that was cut off from
 * the usual sources, so that "BLOCKED: no browser" does not become a permanent
 * excuse for never testing the interface.
 *
 * USAGE
 *   node tools/checks/setup-browser.mjs [--dest /tmp/vira-browser]
 *
 *   then export:
 *     VIRA_PLAYWRIGHT=<dest>
 *     VIRA_CHROMIUM=<dest>/chromium
 *     VIRA_CHROMIUM_LIBS=<dest>/lib
 *
 * It prints those three lines at the end so they can be copied directly.
 * Nothing is written into the repository.
 */
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { createRequire } from 'node:module';
import zlib from 'node:zlib';

const dest = (() => {
  const i = process.argv.indexOf('--dest');
  return i > -1 && process.argv[i + 1] ? process.argv[i + 1] : '/tmp/vira-browser';
})();

const log = (s) => console.log(`  ${s}`);
const fail = (s) => { console.error(`\nSETUP FAILED: ${s}\n`); process.exit(1); };

fs.mkdirSync(dest, { recursive: true });

/* ── 1. playwright-core ────────────────────────────────────────────────── */
log('installing playwright-core …');

if (!fs.existsSync(path.join(dest, 'node_modules/playwright-core'))) {
  const npm = spawnSync('npm', [
    'install', '--prefix', dest, 'playwright-core@1.49.1', '--no-audit', '--no-fund',
  ], { encoding: 'utf8', stdio: 'pipe' });

  if (npm.status !== 0) {
    fail(`npm install playwright-core failed:\n${npm.stdout}${npm.stderr}`);
  }
}

/* ── 2. a Chromium binary, from inside an npm package ──────────────────── */
log('installing @sparticuz/chromium (carries its own binary) …');

if (!fs.existsSync(path.join(dest, 'node_modules/@sparticuz/chromium'))) {
  const npm = spawnSync('npm', [
    'install', '--prefix', dest, '@sparticuz/chromium@138', '--no-audit', '--no-fund',
  ], { encoding: 'utf8', stdio: 'pipe' });

  if (npm.status !== 0) {
    fail(`npm install @sparticuz/chromium failed:\n${npm.stdout}${npm.stderr}`);
  }
}

const binDir = path.join(dest, 'node_modules/@sparticuz/chromium/bin');
const chromeOut = path.join(dest, 'chromium');

if (!fs.existsSync(chromeOut)) {
  const packed = path.join(binDir, 'chromium.br');
  if (!fs.existsSync(packed)) fail(`missing ${packed}`);

  fs.writeFileSync(chromeOut, zlib.brotliDecompressSync(fs.readFileSync(packed)));
  fs.chmodSync(chromeOut, 0o755);
  log(`extracted chromium — ${(fs.statSync(chromeOut).size / 1e6).toFixed(1)} MB`);
}

/* ── 3. the NSS libraries it links against ─────────────────────────────── */
log('extracting shared libraries …');

const libDir = path.join(dest, 'lib');
const required = ['libnspr4.so', 'libnss3.so', 'libnssutil3.so'];

if (!required.every((f) => fs.existsSync(path.join(libDir, f)))) {
  const packed = path.join(binDir, 'al2023.tar.br');
  if (!fs.existsSync(packed)) fail(`missing ${packed}`);

  fs.mkdirSync(libDir, { recursive: true });

  const tar = path.join(dest, 'al2023.tar');
  fs.writeFileSync(tar, zlib.brotliDecompressSync(fs.readFileSync(packed)));

  /* --strip-components=1 turns lib/libnss3.so into <dest>/lib/libnss3.so. The
   * archive's own top-level directory is not stable between releases, so it is
   * not named here. */
  const untar = spawnSync('tar', ['-xf', tar, '-C', libDir, '--strip-components=1'], {
    encoding: 'utf8',
  });

  if (untar.status !== 0) fail(`tar failed:\n${untar.stdout}${untar.stderr}`);
  fs.rmSync(tar, { force: true });
}

for (const f of required) {
  if (!fs.existsSync(path.join(libDir, f))) fail(`library not extracted: ${f}`);
}

/* ── 4. prove it runs ─────────────────────────────────────────────────── */
log('checking the binary starts …');

const version = spawnSync(chromeOut, ['--version'], {
  encoding: 'utf8',
  env: { ...process.env, LD_LIBRARY_PATH: libDir },
});

if (version.status !== 0) {
  fail(`chromium did not start. Missing libraries?\n${version.stdout}${version.stderr}`
    + `\nrun: ldd ${chromeOut} | grep 'not found'`);
}

log(version.stdout.trim());

/* ── 5. print the environment ─────────────────────────────────────────── */
console.log('\nBrowser ready. Export these before running the suites:\n');
console.log(`  export VIRA_PLAYWRIGHT=${dest}`);
console.log(`  export VIRA_CHROMIUM=${chromeOut}`);
console.log(`  export VIRA_CHROMIUM_LIBS=${libDir}\n`);
console.log('Suites that use it: a11y, design-system, overflow, console-perf,');
console.log('filter-chips, calendar, ui-modules, regression-matrix, review-authz,');
console.log('asset-origin-audit, credential-shots, and the screenshot tools.\n');
