#!/usr/bin/env node
/**
 * Release freeze guard.
 *
 * WHY THIS EXISTS
 * ---------------
 * The release artifact lives in dist/, which is gitignored — so Git cannot
 * notice that it changed. An artifact that is "frozen" only by an entry in a
 * document is frozen by hope: one stray build command overwrites it and every
 * downstream claim (hash, entry count, byte-identical duplicate) becomes a
 * description of a file that no longer exists.
 *
 * This reads docs/RELEASE_FREEZE_RC1.json and re-measures the artifact against
 * it. Run it before quoting any number from the freeze record.
 *
 * Exit 0 = the artifact is the frozen one. Exit 1 = it drifted, or is absent.
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const recordPath = path.join(ROOT, 'docs/RELEASE_FREEZE_RC1.json');

const results = [];
const check = (id, ok, detail) => {
  results.push({ id, ok, detail });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${id.padEnd(34)} ${detail}`);
};

if (!fs.existsSync(recordPath)) {
  console.log('FAIL  freeze record missing');
  process.exit(1);
}

const rec = JSON.parse(fs.readFileSync(recordPath, 'utf8'));
const artifact = path.join(ROOT, rec.artifact);

if (!fs.existsSync(artifact)) {
  /* An absent artifact is reported as LOST, not as a generic failure, and the
   * record is expected to say so. dist/ is gitignored: a workspace reset deletes
   * the archive while leaving every document that describes it, which is exactly
   * the state that makes a "frozen" claim misleading. Failing loudly here is the
   * point — the record must be updated by hand, not silently ignored. */
  const declaredLost = rec.status === 'LOST_ON_DISK';
  check('T-FREEZE-artifact-present', false,
    `${rec.artifact} is absent` +
    (declaredLost
      ? ' — record already marks this candidate LOST_ON_DISK; it cannot be re-verified, only re-documented'
      : ' — the freeze record describes a file that does not exist. Mark status LOST_ON_DISK or restore the artifact.'));
  console.log('\nThe record still carries the frozen identity, which remains the only description of RC1:');
  console.log(`  sha256 : ${rec.sha256}`);
  console.log(`  bytes  : ${rec.bytes}`);
  console.log(`  entries: ${rec.entries_total}`);
  process.exit(1);
}
check('T-FREEZE-artifact-present', true, rec.artifact);

const stat = fs.statSync(artifact);

check('T-FREEZE-size', stat.size === rec.bytes,
  stat.size === rec.bytes ? `${stat.size} bytes` : `size drifted: frozen ${rec.bytes}, actual ${stat.size}`);

const sha = crypto.createHash('sha256').update(fs.readFileSync(artifact)).digest('hex');
check('T-FREEZE-sha256', sha === rec.sha256,
  sha === rec.sha256 ? `${sha.slice(0, 16)}… (64 hex)` : `sha drifted: frozen ${rec.sha256}, actual ${sha}`);

check('T-FREEZE-mtime', stat.mtime.toISOString() === rec.mtime_utc,
  stat.mtime.toISOString() === rec.mtime_utc
    ? rec.mtime_utc
    : `mtime drifted: frozen ${rec.mtime_utc}, actual ${stat.mtime.toISOString()}`);

/* The entry count is what catches a rebuild that happens to produce the same
 * byte length — rare but possible, and cheap to rule out. */
const listing = execFileSync('unzip', ['-l', artifact], { encoding: 'utf8' });
const rows = listing.split('\n').filter((l) => /^\s*\d+\s+\d{4}-\d{2}-\d{2}/.test(l));
const dirs = rows.filter((l) => /\/\s*$/.test(l)).length;
const files = rows.length - dirs;
const total = files + dirs;
check('T-FREEZE-entries', total === rec.entries_total,
  total === rec.entries_total
    ? `${files} files + ${dirs} dirs = ${total}`
    : `entry count drifted: frozen ${rec.entries_total}, actual ${total}`);

/* Sidecar: if it exists it must agree with the artifact. A stale sidecar is
 * worse than none, because it is what a downloader verifies against. */
const sidecar = path.join(ROOT, rec.sidecar);
if (fs.existsSync(sidecar)) {
  const first = fs.readFileSync(sidecar, 'utf8').trim().split(/\s+/)[0];
  check('T-FREEZE-sidecar-agrees', first === rec.sha256,
    first === rec.sha256 ? 'sidecar matches artifact' : `stale sidecar: holds ${first}`);
} else {
  check('T-FREEZE-sidecar-agrees', false, `${rec.sidecar} missing`);
}

const passed = results.filter((r) => r.ok).length;
console.log(`\n--- summary ---\n${passed}/${results.length} passed`);
process.exit(passed === results.length ? 0 : 1);
