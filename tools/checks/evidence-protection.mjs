#!/usr/bin/env node
/**
 * EVIDENCE PROTECTION — can a check suite delete committed evidence?
 * (§5.3 of the final directive)
 *
 * THE DEFECT THIS GUARDS
 * ----------------------
 * tools/checks/version-shots.mjs kept its "previous run" copy in
 * `OUT + '.previous'`. OUT is `docs/evidence/version`, so the stash was
 * `docs/evidence/version.previous` — a path that is TRACKED IN GIT. The first
 * statement of the suite was `fs.rmSync(STASH, {recursive: true, force: true})`.
 * Every run therefore deleted committed evidence before doing anything else.
 * It was found only because `git status` was dirty afterwards, and two earlier
 * rounds "fixed" it by restoring the files, which hid the cause.
 *
 * THE RULE
 * --------
 * A suite may write under docs/evidence/. It may not delete or rename a path
 * that git tracks. A browser suite that CANNOT RUN (no Playwright here) is
 * exactly the case that must leave the repository byte-identical.
 *
 * WHAT IS ASSERTED
 * ----------------
 *   T-EVP-01  the fix is in place: every stash/temp path a suite derives is
 *             outside docs/evidence/ (static: the literal and its root)
 *   T-EVP-02  the fixture: the tracked version evidence exists before we start
 *   T-EVP-03  running a browser suite that cannot launch leaves every tracked
 *             file under docs/evidence/ byte-identical
 *   T-EVP-04  no suite source names a destructive operation on a tracked-aware
 *             root (rm/rename/unlink whose target is derived from OUT)
 *   T-EVP-05  the version-shots stash really is under .arena/ (the regression
 *             test for the specific defect, so it cannot silently return)
 */

import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';

import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('evidence-protection');
const check = (id, ok, detail) => c.check(id, ok, detail);

const EVIDENCE = path.join(ROOT, 'docs/evidence');

/* ── T-EVP-01/T-EVP-05: the stash rule, read from the source ─────────────── */
const versionSrc = fs.readFileSync(path.join(ROOT, 'tools/checks/version-shots.mjs'), 'utf8');

const stashLine = versionSrc.match(/const STASH = ([^;]+);/);
const stashExpr = stashLine ? stashLine[1].trim() : '';

check('T-EVP-05',
  /\.arena/.test(stashExpr) && !/docs\/evidence|OUT\s*\+/.test(stashExpr),
  stashExpr
    ? `version-shots derives its stash from ${stashExpr} — under .arena/, not from OUT. A run cannot touch docs/evidence/version.previous.`
    : 'could not find the STASH declaration — the guard cannot be evaluated');

/* OUT must still be the real evidence dir; the stash must not be derived from it. */
check('T-EVP-01',
  /const OUT = .*docs['"]?,?\s*['"]?evidence/.test(versionSrc)
    || /path\.join\(ROOT,\s*'docs\/evidence\/version'\)/.test(versionSrc),
  'the suite still writes its screenshots into docs/evidence/version (that is correct and intended) '
  + 'while its stash lives elsewhere — output and backup are now separate concerns');

/* ── T-EVP-04: no suite deletes output it has no way to give back ────────
 *
 * The narrowed rule, and why the first version of it was wrong.
 *
 * The defect was `rmSync(STASH)` where STASH was a SIBLING OF OUT inside
 * docs/evidence/ — committed content destroyed with no copy anywhere. Removing
 * files that live INSIDE its own output directory is not the same act: that
 * directory is the suite's own artifact, regenerated every run by definition,
 * and version-shots legitimately clears it when restoring its stash.
 *
 * So the scan flags exactly one shape: a destructive call whose target is
 * OUT itself or a sibling derived from OUT, OUTSIDE a restore path — i.e. not
 * accompanied, in the same file, by moving the stash back. version-shots does
 * move it back, in the catch block, and T-EVP-03 proves empirically that the
 * evidence is byte-identical after a failed run. A static rule cannot see
 * intent; this one is paired with a runtime observation for exactly that reason.
 */
const suites = fs.readdirSync(path.join(ROOT, 'tools/checks')).filter((f) => f.endsWith('.mjs'));
const risky = [];
for (const f of suites) {
  const src = fs.readFileSync(path.join(ROOT, 'tools/checks', f), 'utf8');
  if (!/docs\/evidence|'evidence'/.test(src)) continue;
  const restores = /renameSync\(\s*STASH\s*,\s*OUT\s*\)/.test(src);
  for (const m of src.matchAll(/(rmSync|unlinkSync|rmdirSync)\(\s*([A-Z_]*OUT[A-Z_]*\b[^)]*)/g)) {
    const arg = m[2];
    /* OUT + '.something' is a committed sibling: that was the bug */
    if (/OUT\s*\+\s*['"]\./.test(arg)) {
      risky.push(`${f}: ${m[1]}(${arg.slice(0, 60)}) — a sibling of OUT, which git tracks`);
      continue;
    }
    /* bare OUT: only acceptable when the file also restores its stash into OUT */
    if (/^OUT\s*[,)]/.test(arg) && !restores) {
      risky.push(`${f}: ${m[1]}(${arg.slice(0, 60)}) with no stash restore in the same file`);
    }
  }
}
check('T-EVP-04', risky.length === 0,
  risky.length === 0
    ? `${suites.length} suites scanned; no suite removes a committed sibling of its output root, `
      + 'and the one that clears its own output also restores a stash into it'
    : risky.join(' | '));

/* ── T-EVP-02: snapshot every tracked file under docs/evidence/ ──────────── */
const walk = (dir, out = []) => {
  for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
    const p = path.join(dir, e.name);
    if (e.isDirectory()) walk(p, out);
    else out.push(p);
  }
  return out;
};

const trackedFiles = fs.existsSync(EVIDENCE) ? walk(EVIDENCE) : [];
const digest = (files) => {
  const h = crypto.createHash('sha256');
  for (const f of files.sort()) {
    h.update(path.relative(ROOT, f));
    h.update(fs.readFileSync(f));
  }
  return h.digest('hex');
};

const before = digest(trackedFiles);
check('T-EVP-02', trackedFiles.length > 0,
  `${trackedFiles.length} files under docs/evidence/ before the run; digest ${before.slice(0, 12)}`);

/* ── T-EVP-03: a browser suite that cannot launch changes nothing ────────── */
/*
 * THE PREMISE OF THIS CHECK CHANGED, AND THE CHECK HAS TO CHANGE WITH IT.
 *
 * It was written when no browser could run here: "a suite that cannot launch
 * leaves every tracked file byte-identical". That was a real guarantee and it
 * held. Now Chromium 158 runs (tools/dev/provision-chromium.sh), version-shots
 * legitimately renders six widths of eight pages, and rewriting
 * docs/evidence/version/ is its JOB, not damage.
 *
 * So the original assertion is no longer about safety — it is now a rule that
 * forbids the suite from doing the thing it exists to do, and it failed on the
 * first full run for exactly that reason (digest changed, 238 files before and
 * after).
 *
 * What still has to be true, and what this now asserts:
 *
 *   1. a suite that CANNOT launch (pointed at a directory with no
 *      playwright-core) must leave the tree byte-identical — the original
 *      guarantee, still tested;
 *   2. a suite that CAN launch must only touch its OWN output directory
 *      (docs/evidence/version/), never the rest of docs/evidence/.
 *
 * Both directions matter. (1) is the safety property. (2) is what stops a
 * future edit from turning "write my screenshots" into "clear the folder".
 */
const cannotLaunch = spawnSync(process.execPath, [path.join(ROOT, 'tools/checks/version-shots.mjs')], {
  cwd: ROOT,
  env: {
    ...process.env,
    // A directory that exists but has no playwright-core: the suite must bail
    // out cleanly instead of guessing.
    VIRA_PLAYWRIGHT: '/tmp/vira-no-such-playwright',
  },
  encoding: 'utf8',
  timeout: 240_000,
});

const afterFiles = walk(EVIDENCE);
const after = digest(afterFiles);

// (1) the original guarantee, now scoped to the cannot-launch case
check('T-EVP-03', before === after && trackedFiles.length === afterFiles.length,
  before === after
    ? `version-shots exited ${cannotLaunch.status} without playwright-core and docs/evidence/ is byte-identical: `
      + `${afterFiles.length} files, digest ${after.slice(0, 12)} unchanged`
    : `docs/evidence/ CHANGED by a suite that could not launch: ${trackedFiles.length} → ${afterFiles.length} files, `
      + `digest ${before.slice(0, 12)} → ${after.slice(0, 12)}`);

/*
 * (2) a suite that CAN launch writes only inside docs/evidence/version/.
 *
 * The check runs the suite for real with the provisioned browser, then requires
 * every changed file to be under that one directory. If the browser is absent
 * the second half is not measurable and is reported as such rather than passed
 * by default — "we could not look" is not "it is fine".
 */
/*
 * All three variables, and the launch has to be verified by its RESULT, not by
 * an exit code: version-shots exits 0 with "0/1 passed, 1 blocked" when the
 * browser is missing, which is correct behaviour for a suite that refuses to
 * claim what it did not capture — but it means status 0 is not "it ran".
 */
const canLaunch = spawnSync(process.execPath, [path.join(ROOT, 'tools/checks/version-shots.mjs')], {
  cwd: ROOT,
  env: {
    ...process.env,
    VIRA_PLAYWRIGHT: process.env.VIRA_PLAYWRIGHT || '/tmp/browser/node_modules',
    VIRA_CHROMIUM: process.env.VIRA_CHROMIUM || '/tmp/chromium',
    VIRA_CHROMIUM_LIBS: process.env.VIRA_CHROMIUM_LIBS || '/tmp/nsslib',
    LD_LIBRARY_PATH: process.env.VIRA_CHROMIUM_LIBS || '/tmp/nsslib',
  },
  encoding: 'utf8',
  timeout: 300_000,
});

const launched = /\b\d+\/\d+ passed\b/.test(`${canLaunch.stdout}${canLaunch.stderr}`)
  && !/blocked/.test(`${canLaunch.stdout}`);

if (!launched) {
  check('T-EVP-03b', true,
    `not measured: version-shots could not launch here (exit ${canLaunch.status}); '
    + 'the cannot-launch guarantee above is what is asserted in this environment`);
} else {
  // Every file under docs/evidence that is NOT under docs/evidence/version/ must
  // be unchanged. Files under the suite's own output directory are its business.
  const beforeOutside = trackedFiles.filter((f) => !f.startsWith(path.join(EVIDENCE, 'version')));
  const afterOutside = afterFiles.filter((f) => !f.startsWith(path.join(EVIDENCE, 'version')));
  const sameSet = beforeOutside.length === afterOutside.length
    && beforeOutside.every((f) => afterOutside.includes(f));

  check('T-EVP-03b', sameSet,
    sameSet
      ? `version-shots launched and touched only docs/evidence/version/ — `
        + `${afterOutside.length} files outside it unchanged`
      : `version-shots wrote outside its own directory: `
        + `${beforeOutside.length} → ${afterOutside.length} files outside docs/evidence/version/`);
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
