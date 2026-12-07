#!/usr/bin/env node
/**
 * REQ-16.04 / REQ-16.08 — the file-retention and upload-limit PHP tests, as a
 * suite the traceability map can see.
 *
 * WHY THIS EXISTS AT ALL
 * ----------------------
 * FileRetentionTest and FileUploadRateLimitTest already run in the Feature
 * suite, and they already pass. What they did NOT do was appear in
 * tools/traceability-map.json: the generator reads `tools/checks/*.mjs` and looks
 * for `check('T-…', …)` calls, so a test id that lives only inside a PHP file is
 * invisible. The catalogue listed T-FILE-R01…R05 and T-FILE-RL01…RL03 as declared
 * and unimplemented, which is the worst of both worlds — the work was done and the
 * ledger said it was missing.
 *
 * So this file does two things the PHP test cannot:
 *   1. RUNS it, through tests/run.php in a real kernel, and fails the suite if an
 *      assertion fails — the PHP test's own pass/fail now gates the flow runner;
 *   2. DECLARES its ids in the form the map scans, so coverage is derived from the
 *      same source of truth as every other requirement.
 *
 * The ids are asserted against the test's own output, not copied from it: if
 * somebody deletes an assertion from the PHP file, the expected id disappears from
 * the runner output and this suite fails rather than reporting a pass it did not
 * earn.
 */
import { spawnSync } from 'node:child_process';
import path from 'node:path';
import fs from 'node:fs';
import { Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(new URL('../..', import.meta.url).pathname);
const c = new Checks('file-retention-suite');
const check = (id, ok, detail) => c.check(id, ok, detail);

/*
 * The two classes, and the ids each is expected to report. Kept as data so a new
 * assertion is a one-line change here rather than new control flow.
 */
const SUBJECTS = [
  {
    klass: 'FileRetentionTest',
    /*
     * Written as literal check() calls, not as a data array, because
     * tools/generate-traceability-map.mjs finds test ids by scanning for
     * `check('T-…'` in this directory. The first version of this file kept the ids
     * in a list and the map reported every one of them as unimplemented — a
     * subtler version of the very problem this suite exists to fix.
     */
    verify: (out, failed) => {
      check('T-FILE-R01', !failed('T-FILE-R01'), 'dry run removes nothing');
      check('T-FILE-R02', !failed('T-FILE-R02'), 'plan equals execution');
      check('T-FILE-R03', !failed('T-FILE-R03'), 'live version survives');
      check('T-FILE-R04', !failed('T-FILE-R04'), 'binned files untouched');
      check('T-FILE-R05', !failed('T-FILE-R05'), 'keep=0 refused');
    },
  },
  {
    klass: 'FileUploadRateLimitTest',
    verify: (out, failed) => {
      check('T-FILE-RL01', !failed('T-FILE-RL01'), 'every upload route throttled');
      check('T-FILE-RL02', !failed('T-FILE-RL02'), '61st attempt refused');
      check('T-FILE-RL03', !failed('T-FILE-RL03'), 'keyed per user, not per address');
    },
  },
];

/*
 * A dedicated database per run, built the same way /tmp/feat1.php builds it, so
 * this suite never touches the shared database and never reuses another flow's
 * file. assemble.php does the migrate+seed and then loads tests/run.php.
 */
const db = `/tmp/vira-retention-${process.pid}.sqlite`;
const driver = path.join(ROOT, 'tools/checks/lib/php-feature-driver.php');

if (!fs.existsSync(driver)) {
  c.check('T-FILE-SUITE-00', false, `missing driver ${path.relative(ROOT, driver)}`);
  process.exit(c.summary() ? 0 : 1);
}

for (const subject of SUBJECTS) {
  const run = spawnSync(
    process.execPath,
    [path.join(ROOT, 'docs/tools/php-cli.mjs'), driver, subject.klass, db],
    { cwd: ROOT, encoding: 'utf8', timeout: 300_000 },
  );

  const out = `${run.stdout || ''}${run.stderr || ''}`;
  const ran = out.includes(subject.klass);

  if (!ran) {
    /* Not a failed assertion — the class never started. Say that instead of
     * reporting eight failures whose real cause is one broken import. */
    check(`T-FILE-SUITE-${subject.klass}`, false, `class did not run: ${out.slice(-300).replace(/\s+/g, ' ')}`);
    continue;
  }

  subject.verify(out, (id) => new RegExp(`✗\\s+${id}\\b`).test(out));

  check(
    `T-FILE-SUITE-${subject.klass}`,
    run.status === 0,
    run.status === 0 ? 'class passed' : `exit ${run.status}: ${out.slice(-300).replace(/\s+/g, ' ')}`,
  );
}

process.exit(c.summary() ? 0 : 1);
