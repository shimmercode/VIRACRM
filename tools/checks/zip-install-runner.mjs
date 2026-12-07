#!/usr/bin/env node
/**
 * Run the ZIP install probe against the newest archive in dist/, or skip.
 *
 * WHY A WRAPPER
 * -------------
 * `zip-install-probe.mjs` needs an archive to probe. A fresh clone has none,
 * and a suite that fails because a build artefact is missing turns every
 * regression run red for a reason that is not a product defect — the same
 * "missing infrastructure looks like a broken product" problem that kept the
 * concurrency suites out of the roster for months.
 *
 * Exit 3 means SKIPPED. run-extra reports it separately and never folds it into
 * the pass count, so "skipped" can never drift into "passed".
 */
import { existsSync, readdirSync, statSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '..', '..');
const DIST = join(ROOT, 'dist');

if (!existsSync(DIST)) {
  console.log('SKIPPED: no dist/ directory — nothing has been packaged in this checkout.');
  process.exit(3);
}

const archives = readdirSync(DIST)
  .filter((f) => f.endsWith('.zip'))
  .map((f) => ({ f, m: statSync(join(DIST, f)).mtimeMs }))
  .sort((a, b) => b.m - a.m);

if (archives.length === 0) {
  console.log('SKIPPED: dist/ has no archive — run tools/release/build-package.mjs first.');
  process.exit(3);
}

// Explicit argument wins; otherwise the most recently built archive.
const arg = process.argv[2];
const target = arg ? resolve(arg) : join(DIST, archives[0].f);

if (!existsSync(target)) {
  console.error(`archive not found: ${target}`);
  process.exit(2);
}

console.log(`probing ${target}`);
try {
  execFileSync(process.execPath, [join(HERE, 'zip-install-probe.mjs'), target], {
    stdio: 'inherit',
    timeout: 280_000,
  });
} catch (e) {
  process.exit(e.status ?? 1);
}
