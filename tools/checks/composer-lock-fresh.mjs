#!/usr/bin/env node
/**
 * composer.lock must match the versions vendor/ was built from.
 *
 * WHY THIS IS A SEPARATE CHECK FROM composer-lock-acceptance
 * ---------------------------------------------------------
 * Acceptance asks whether the lock is well-formed and whether every required
 * package is in it. It cannot ask whether the lock is CURRENT: it does not read
 * tools/dev/reconstruct-vendor.py, because that table is a build input rather
 * than a property of the artefact.
 *
 * That distinction is what lets a lock rot. Bump a version in the table, rebuild
 * vendor/, and acceptance still passes — the lock is valid, complete, and
 * describes a dependency set nobody is running. The failure would surface as a
 * confusing runtime difference on the host, months later.
 *
 * The generator already knows how to answer this: `--check` compares the
 * committed file with what it would write now. This wrapper makes that answer
 * part of the suite instead of a command somebody has to remember.
 */
import { execFileSync } from 'node:child_process';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

try {
  const out = execFileSync('python3', [
    path.join(ROOT, 'tools/dev/make-composer-lock.py'),
    '--check',
  ], { cwd: ROOT, encoding: 'utf8', timeout: 120_000 });

  console.log('PASS  T-COMP-03  composer.lock is derived from, and matches, the build table');
  console.log('      ' + out.trim());
  process.exit(0);
} catch (error) {
  console.log('FAIL  T-COMP-03  composer.lock is stale or missing');
  console.log('      ' + String(error.stdout || error.stderr || error.message).trim());
  console.log('      fix: python3 tools/dev/make-composer-lock.py');
  process.exit(1);
}
