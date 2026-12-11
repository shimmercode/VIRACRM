#!/usr/bin/env node
/**
 * VIRA CRM — Composer integrity: what is declared, what is installed, and why
 * there is no lock file.
 *
 * WHY THIS SUITE EXISTS
 * ---------------------
 * `composer.lock` is absent from this repository. That fact was previously
 * carried as a one-line note in a report, which meant nothing failed if it
 * drifted, and nothing checked whether the installed tree actually matched
 * `composer.json`. A missing lock file is a real reproducibility risk — with
 * `minimum-stability: dev` and three floating constraints, two installs on two
 * days can resolve differently — so it is asserted here rather than described.
 *
 * This suite does NOT fabricate a lock file. Generating one needs Packagist,
 * which is unreachable from this environment; a hand-written lock with invented
 * hashes would be worse than none, because `composer install` on the client host
 * would either fail or silently resolve something else.
 *
 * WHAT IS ASSERTED
 *   K1  composer.json parses and declares what we think it declares
 *   K2  every direct require is actually installed
 *   K3  every installed direct require SATISFIES its declared constraint
 *   K4  no stray package sits in vendor/ outside the resolved graph
 *   K5  vendor/ is not tracked by git
 *   K6  composer.lock is absent AND that absence is documented, not silent
 *   K7  the PHP platform constraint matches the interpreter that runs the app
 *   K8  the resolver's own --verify agrees the tree is complete
 */
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const results = [];
const record = (id, ok, detail) => {
  results.push({ id, ok, detail });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${id.padEnd(30)} ${detail}`);
};

// ── constraint matching ────────────────────────────────────────────────────
// Deliberately narrow: it handles the shapes composer.json actually uses
// (exact, ^, ~, >=, and `|`/`||` unions) and refuses anything else rather than
// guessing. A constraint this cannot parse is reported as a failure, because
// silently treating an unknown constraint as satisfied is how a broken pin
// ships.
const parseVersion = (v) => String(v).replace(/^v/, '').split(/[.\-+]/).slice(0, 3)
  .map((n) => Number.parseInt(n, 10) || 0);

const cmp = (a, b) => {
  for (let i = 0; i < 3; i += 1) {
    if (a[i] !== b[i]) return a[i] < b[i] ? -1 : 1;
  }
  return 0;
};

const satisfiesOne = (version, constraint) => {
  const c = constraint.trim();
  if (c === '' || c === '*') return true;

  const v = parseVersion(version);

  if (c.startsWith('^')) {
    const base = parseVersion(c.slice(1));
    // ^1.2.3 := >=1.2.3 <2.0.0 ; ^0.2.3 := >=0.2.3 <0.3.0
    if (cmp(v, base) < 0) return false;
    const upper = base[0] > 0 ? [base[0] + 1, 0, 0] : [0, base[1] + 1, 0];
    return cmp(v, upper) < 0;
  }

  if (c.startsWith('~')) {
    const base = parseVersion(c.slice(1));
    if (cmp(v, base) < 0) return false;
    return cmp(v, [base[0], base[1] + 1, 0]) < 0;
  }

  if (c.startsWith('>=')) return cmp(v, parseVersion(c.slice(2))) >= 0;
  if (c.startsWith('<=')) return cmp(v, parseVersion(c.slice(2))) <= 0;
  if (c.startsWith('>')) return cmp(v, parseVersion(c.slice(1))) > 0;
  if (c.startsWith('<')) return cmp(v, parseVersion(c.slice(1))) < 0;
  if (c.startsWith('=')) return cmp(v, parseVersion(c.slice(1))) === 0;

  if (/^\d+(\.\d+){0,2}$/.test(c)) return cmp(v, parseVersion(c)) === 0;

  return null; // unparseable — caller must treat this as a failure
};

const satisfies = (version, constraint) => {
  // `^0.11|^0.12` and `^1.0 || ^2.0` are both unions.
  const parts = String(constraint).split(/\s*\|\|?\s*/);
  let sawUnknown = false;

  for (const part of parts) {
    const r = satisfiesOne(version, part);
    if (r === true) return true;
    if (r === null) sawUnknown = true;
  }

  return sawUnknown ? null : false;
};

// ── K1: composer.json ──────────────────────────────────────────────────────
const composerPath = path.join(ROOT, 'composer.json');
let composer = null;
try {
  composer = JSON.parse(fs.readFileSync(composerPath, 'utf8'));
  record('T-CMP-01-parse', true, 'composer.json parses');
} catch (e) {
  record('T-CMP-01-parse', false, `composer.json unreadable: ${e.message}`);
}

if (composer) {
  const required = Object.keys(composer.require || {});
  record('T-CMP-01-declares', required.length >= 3,
    `require declares: ${required.join(', ')}`);

  /*
   * ── Resolve what is actually installed ─────────────────────────────────
   *
   * THIS USED TO READ `.vendor-cache/`, AND THAT WAS WRONG.
   *
   * The cache is a build-time work area: it holds the archive metadata the
   * vendor tree was assembled from. It is deliberately NOT shipped (both release
   * builders deny `^/.vendor-cache/`). So the check could only ever pass in the
   * one place the cache exists — the build machine — and against the archive it
   * was supposed to validate it reported "NOT installed" while T-CMP-03 and
   * T-CMP-04 passed VACUOUSLY over an empty set. A release check that cannot be
   * pointed at a release is not a release check.
   *
   * What matters for a release is whether the bytes in `vendor/` are the
   * declared packages at the declared versions. That is answered from three
   * things, in order of authority:
   *
   *   1. `vendor/composer/installed.json` — Composer's own record, when present.
   *   2. each package's `vendor/<vendor>/<name>/composer.json` — always present,
   *      has `name`, and (because these are release archives of tagged
   *      releases, not VCS checkouts) a concrete `version`.
   *   3. the directory itself — proves the bytes exist, proves nothing about
   *      identity.
   *
   * A package whose directory exists but whose identity cannot be established is
   * reported as UNVERIFIABLE and fails. "It is there, so it is fine" is how a
   * wrong version ships.
   */
  const vendorDir = path.join(ROOT, 'vendor');

  const readJson = (f) => {
    try { return JSON.parse(fs.readFileSync(f, 'utf8').replace(/^\uFEFF/, '')); }
    catch { return null; }
  };

  /** name -> { name, version, source } for every package dir under vendor/. */
  const installed = new Map();

  const installedJson = readJson(path.join(vendorDir, 'composer', 'installed.json'));
  if (installedJson) {
    const list = Array.isArray(installedJson)
      ? installedJson
      : (installedJson.packages || []);
    for (const p of list) {
      if (p && p.name) {
        installed.set(p.name, { name: p.name, version: p.version, source: 'installed.json' });
      }
    }
  }

  /*
   * `composer.lock` is the authority the archive actually carries.
   *
   * Measured on a real RC2 archive: all 81 packages are present, but NONE of
   * their composer.json files has a `version` field — these are tagged release
   * archives, and Composer strips `version` because it is not part of a
   * package's own manifest. So per-package manifests can prove *presence* and
   * *identity of name*, but never *version*. The lock does, and the lock ships
   * inside the archive precisely so a host can reproduce the tree.
   *
   * Order: installed.json (Composer's own install record) -> composer.lock ->
   * per-package composer.json (presence only, version unknown).
   */
  if (installed.size === 0) {
    const lock = readJson(path.join(ROOT, 'composer.lock'));
    if (lock) {
      const list = [...(lock.packages || []), ...(lock['packages-dev'] || [])];
      for (const p of list) {
        if (p && p.name) {
          installed.set(p.name, { name: p.name, version: p.version, source: 'composer.lock' });
        }
      }
    }
  }

  if (installed.size === 0 && fs.existsSync(vendorDir)) {
    for (const ns of fs.readdirSync(vendorDir)) {
      const nsDir = path.join(vendorDir, ns);
      if (!fs.statSync(nsDir).isDirectory()) continue;
      if (ns === 'composer' || ns === 'bin') continue;
      for (const pkg of fs.readdirSync(nsDir)) {
        const man = readJson(path.join(nsDir, pkg, 'composer.json'));
        if (!man || !man.name) continue;
        installed.set(man.name, { name: man.name, version: man.version || null, source: 'composer.json' });
      }
    }
  }

  const isPlatform = (name) => name === 'php' || name.startsWith('ext-')
    || name.startsWith('composer-') || name === 'composer-runtime-api'
    || name === 'composer-plugin-api';

  const direct = required.filter((n) => !isPlatform(n));

  // ── K2 / K3: present, identifiable, and constraint-satisfying ──────────
  const missing = [];
  const unidentifiable = [];
  const violating = [];
  const unverifiable = [];

  for (const name of direct) {
    const meta = installed.get(name);
    if (!meta) { missing.push(name); continue; }

    /* Resolved-but-absent is still not installed. The lock naming a package
     * proves it was resolved once; the directory proves it shipped. */
    if (!fs.existsSync(path.join(vendorDir, name))) { missing.push(`${name} (in lock, no directory)`); continue; }

    if (!meta.version) { unidentifiable.push(name); continue; }

    const constraint = composer.require[name];
    const r = satisfies(meta.version, constraint);

    if (r === null) unverifiable.push(`${name} ${meta.version} vs "${constraint}"`);
    else if (!r) violating.push(`${name} ${meta.version} does not satisfy "${constraint}"`);
  }

  record('T-CMP-02-installed', missing.length === 0 && unidentifiable.length === 0,
    missing.length
      ? `NOT installed (no vendor/ directory): ${missing.join(', ')}`
      : unidentifiable.length
        ? `installed but version unidentifiable: ${unidentifiable.join(', ')}`
        : `all ${direct.length} direct dependencies installed in vendor/`);

  record('T-CMP-03-constraints', violating.length === 0 && unverifiable.length === 0,
    [...violating, ...unverifiable].join(' | ')
    || `all ${direct.length} installed versions satisfy their declared constraints`);

  for (const name of direct) {
    const meta = installed.get(name);
    if (meta) console.log(`        ${name.padEnd(22)} ${String(meta.version || '?').padEnd(10)} (${meta.source})`);
  }

  // ── K4: no strays in vendor/ ───────────────────────────────────────────
  const vendorPkgDirs = [];
  if (fs.existsSync(vendorDir)) {
    for (const ns of fs.readdirSync(vendorDir)) {
      const nsDir = path.join(vendorDir, ns);
      if (!fs.statSync(nsDir).isDirectory()) continue;
      if (ns === 'composer' || ns === 'bin') continue;
      for (const pkg of fs.readdirSync(nsDir)) {
        if (fs.statSync(path.join(nsDir, pkg)).isDirectory()) vendorPkgDirs.push(`${ns}/${pkg}`);
      }
    }
  }

  const resolvedNames = new Set(installed.keys());
  const strays = vendorPkgDirs.filter((d) => !resolvedNames.has(d));

  record('T-CMP-04-no-strays', strays.length === 0,
    strays.length ? `directories in vendor/ that no manifest resolves: ${strays.slice(0, 5).join(', ')}`
      : `all ${vendorPkgDirs.length} packages in vendor/ are resolved by a manifest`);

  // ── K5: vendor/ must not be tracked ────────────────────────────────────
  const tracked = spawnSync('git', ['ls-files', 'vendor/'], { cwd: ROOT, encoding: 'utf8' });
  const trackedCount = (tracked.stdout || '').trim() ? tracked.stdout.trim().split('\n').length : 0;

  record('T-CMP-05-vendor-untracked', trackedCount === 0,
    trackedCount ? `${trackedCount} vendor files are tracked by git` : 'vendor/ is gitignored, nothing tracked');

  // ── K6: lock file absence must be documented, not silent ───────────────
  const lockExists = fs.existsSync(path.join(ROOT, 'composer.lock'));
  const lockTracked = spawnSync('git', ['ls-files', '--error-unmatch', 'composer.lock'],
    { cwd: ROOT, encoding: 'utf8' }).status === 0;

  if (lockExists) {
    // If a lock file ever appears, it must be tracked and consistent.
    let lockOk = false;
    let detail = '';
    try {
      const lock = JSON.parse(fs.readFileSync(path.join(ROOT, 'composer.lock'), 'utf8'));
      const lockNames = new Set((lock.packages || []).map((p) => p.name));
      const absent = direct.filter((n) => !lockNames.has(n));
      lockOk = absent.length === 0;
      detail = lockOk
        ? `composer.lock present, tracked=${lockTracked}, covers all ${direct.length} direct deps`
        : `composer.lock missing entries: ${absent.join(', ')}`;
    } catch (e) {
      detail = `composer.lock unreadable: ${e.message}`;
    }
    record('T-CMP-06-lock', lockOk && lockTracked, detail);
  } else {
    /*
     * The lock file is absent. That is only acceptable while it is (a) explained
     * and (b) tracked as a known blocker — a silently missing lock file is how a
     * host ends up resolving different versions than the ones tested here.
     */
    const doc = path.join(ROOT, 'docs/PRODUCTION_READINESS.md');
    const explained = fs.existsSync(doc)
      && /composer\.lock/.test(fs.readFileSync(doc, 'utf8'));

    record('T-CMP-06-lock-absent-documented', explained,
      explained
        ? 'composer.lock absent; the reason and the host remediation are documented in docs/PRODUCTION_READINESS.md'
        : 'composer.lock absent and NOT documented — a reproducibility risk nobody would notice');
  }

  // ── K7: PHP platform constraint vs the interpreter ─────────────────────
  // Reads the existing capabilities probe rather than shelling out for
  // `php -v`: there is no native PHP here, only the WASM CLI wrapper, and that
  // wrapper takes a script path — not `-r`. Reusing env-capabilities.php also
  // means this check reports the same interpreter the rest of the suite uses.
  const phpConstraint = composer.require.php;
  const caps = spawnSync(process.execPath,
    ['docs/tools/php-cli.mjs', 'tools/checks/env-capabilities.php'],
    { cwd: ROOT, encoding: 'utf8', timeout: 120_000 });
  const phpVersion = ((caps.stdout || '') + (caps.stderr || ''))
    .match(/^PHP\s*:\s*(\d+\.\d+\.\d+)/m)?.[1];

  if (phpVersion && phpConstraint) {
    const okPhp = satisfies(phpVersion, phpConstraint);
    record('T-CMP-07-php-platform', okPhp === true,
      `PHP ${phpVersion} vs require.php "${phpConstraint}" -> ${okPhp === null ? 'UNPARSEABLE' : okPhp}`);
  } else {
    record('T-CMP-07-php-platform', false,
      `could not determine PHP version (got "${phpVersion}") for constraint "${phpConstraint}"`);
  }

  // ── K8: the resolver's own verification ────────────────────────────────
  const verify = spawnSync('python3', ['tools/resolve-vendor.py', '--verify'],
    { cwd: ROOT, encoding: 'utf8', timeout: 120_000 });
  const verifyOut = ((verify.stdout || '') + (verify.stderr || '')).trim().split('\n').pop();

  record('T-CMP-08-resolver-verify', verify.status === 0,
    `resolve-vendor.py --verify exit=${verify.status}: ${verifyOut}`);

  /* ── K9/K10: REQ-01.04 — the app renders with the network taken away ────
   *
   * REQ-01.04 says an outage or update of the client's WordPress site must not
   * disturb the CRM, and that any future link must go through an independent
   * API. Reading the code and finding no `Http::` call is NOT verification —
   * that only proves nobody wrote an obvious one, and it is exactly the
   * distinction the capability report was right to insist on when it left this
   * requirement NOT_VERIFIED.
   *
   * A behavioural proof is available offline: boot the application and have it
   * serve whole pages with no network namespace at all. If any page loaded a
   * stylesheet, decoded an image or called an API over the network, it would
   * have to fail. The request goes through tools/http-render.php inside
   * `unshare -rn`, so even loopback is absent.
   *
   * If `unshare` is unavailable the check says so and fails rather than
   * silently degrading to a code read — an unserious pass is worse than a
   * refusal.
   */
  const pages = ['/', '/customers', '/contracts', '/projects', '/reports/work-items'];
  const offlineFailures = [];

  for (const uri of pages) {
    const reqFile = path.join(ROOT, '.arena/composer-integrity', `req-${uri.replace(/\W+/g, '_')}.json`);
    fs.mkdirSync(path.dirname(reqFile), { recursive: true });

    // A throwaway database so a page render can never touch the reference file.
    // DB_DATABASE belongs in the spec's `env` map: http-render.php applies
    // overrides before bootstrap, which is the only point where they take
    // effect, and it refuses to render without one.
    const isoDb = path.join(ROOT, '.arena/composer-integrity/offline.sqlite');
    if (! fs.existsSync(isoDb)) fs.copyFileSync((process.env.VIRA_BASE_DB || path.join(ROOT, 'database/database.sqlite')), isoDb);

    fs.writeFileSync(reqFile, JSON.stringify({
      method: 'GET', uri, host: 'localhost:8080', env: { DB_DATABASE: isoDb },
    }));

    const run = spawnSync('unshare', ['-rn', process.execPath, 'docs/tools/php-cli.mjs', 'tools/http-render.php', reqFile], {
      cwd: ROOT,
      encoding: 'utf8',
      timeout: 120_000,
    });

    const out = `${run.stdout || ''}${run.stderr || ''}`;
    const status = (out.match(/STATUS (\d+)/) || [])[1];

    if (run.error || !status) {
      offlineFailures.push(`${uri}: no status under network isolation (${(run.error?.message || out.trim().split('\n')[0] || '?').slice(0, 90)})`);
    } else if (!['200', '302'].includes(status)) {
      offlineFailures.push(`${uri}: STATUS ${status} with the network removed`);
    }
  }

  record('T-CMP-09-offline-render', offlineFailures.length === 0,
    offlineFailures.length === 0
      ? `${pages.length} pages rendered with no network namespace: ${pages.join(', ')}`
      : `pages failed to render without a network: ${offlineFailures.join(' | ')}`);

  // The absence of an outbound HTTP client is still worth asserting, but as a
  // supporting observation rather than the proof itself.
  const httpCalls = spawnSync('grep', ['-rn', '--include=*.php', '-E', 'Http::(get|post|put|delete|withToken)|GuzzleHttp', 'app/'], {
    cwd: ROOT, encoding: 'utf8',
  });
  const offenders = (httpCalls.stdout || '').trim();

  record('T-CMP-10-no-outbound-client', offenders === '',
    offenders === ''
      ? 'no Http::*/Guzzle client anywhere in app/ — nothing to call a main site with'
      : `outbound HTTP client found in app/: ${offenders.split('\n').slice(0, 3).join(' | ')}`);
}

const passed = results.filter((r) => r.ok).length;
console.log(`\n--- summary ---\n${passed}/${results.length} passed`);
if (passed !== results.length) {
  for (const r of results.filter((x) => !x.ok)) console.log(`FAILED ${r.id}: ${r.detail}`);
  process.exit(1);
}
