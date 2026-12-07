#!/usr/bin/env node
/**
 * THE CONCURRENCY GUARANTEES, PROVEN WITH REAL OPERATING-SYSTEM PROCESSES.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * WHAT THIS EXACTLY IS — AND WHAT IT IS NOT
 * ═══════════════════════════════════════════════════════════════════════════
 *
 * Two NODE processes are started (`spawn(process.execPath, ...)`), and each one
 * loads a php-wasm runtime and executes a PHP script inside it.
 *
 * THEY ARE NOT TWO PHP CLI PROCESSES, and the difference is not cosmetic:
 *
 *   IS TRUE
 *     - two separate operating-system processes, with separate address spaces,
 *       separate file-descriptor tables, separate PHP statics;
 *     - `flock()` is a real kernel call against a real file on a real
 *       filesystem, and the two processes contend for it exactly as two php
 *       binaries would;
 *     - the ledger, the lock file and the anchor are ordinary files under /tmp.
 *
 *   IS NOT TRUE
 *     - the interpreter is WebAssembly, not a native binary. Timing, syscall
 *       interleaving and crash behaviour are those of the WASM runtime;
 *     - `PHP_BINARY` is empty here, so a PHP process cannot fork another PHP
 *       process. That is why the driver is Node;
 *     - a real `php artisan migrate` under load has budget and scheduling
 *       behaviour this cannot reproduce.
 *
 * SO: this is evidence that the flock+ledger design excludes a concurrent writer
 * at the syscall level, obtained with two real processes. It is NOT evidence that
 * the same holds for two php-cli processes under a real deploy, and it is
 * recorded as BLOCKED for that stronger claim (C4-CLI-01 in the audit) until it
 * runs on a host with a native PHP binary.
 *
 * WHY A SINGLE-PROCESS TEST IS USELESS HERE
 * -----------------------------------------
 * Inside one PHP process the question does not exist: `flock` is re-entrant on
 * the same handle and MigrationGate's in-process array is shared.
 *
 * SCENARIOS
 * ---------
 *   C01  two processes, SAME nonce      → exactly one records; the other refuses
 *   C02  two processes, DIFFERENT nonce → the lock refuses the second
 *   C03  after a race, the ledger still verifies and holds one record
 *
 * Exit 0 when every assertion holds, 1 otherwise. No skip path: if the runner
 * cannot start two processes it reports that as a failure.
 */
import { spawn } from 'node:child_process';
import { mkdirSync, mkdtempSync, writeFileSync, existsSync, readFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = resolve(HERE, '../..');
const PHP = join(ROOT, 'docs/tools/php-cli.mjs');
const WORKER = join(HERE, 'worker.php');

/**
 * Purpose-built slow migration; lifetime is a scratch dir, not the repo.
 *
 * WHY IT IS CREATED HERE AND NOT ASSUMED
 * -------------------------------------
 * Both this file and lockhold.php accepted a path, and NOTHING EVER CREATED IT.
 * The suite was green only because /tmp/slowmig happened to exist from an
 * earlier manual run; a sandbox reset deleted it and C03 immediately reported the
 * lock guard as broken — "a probe is refused while the migration runs (got:
 * LOCK-FREE)" — when in fact the migrate command had no files to run, so it
 * finished before any lock could be observed.
 *
 * A test that passes only on a machine where someone once typed a command is not
 * a test. The fixture is generated per run, into a temp directory owned by this
 * process.
 */
const SLOW_DIR = mkdtempSync(join(tmpdir(), 'vira-slowmig-'));

/*
 * One migration that does measurable work. It has to take long enough that the
 * lock is still held when a probe process — which needs ~1.5 s just to boot
 * php-wasm — arrives. A plain CREATE TABLE is instantaneous, which is the failure
 * mode above: the migration ends, the lock releases, and the probe correctly
 * reports FREE.
 *
 * 400k inserts in a transaction is deliberate slowness with no external
 * dependency, and it is discarded with the temp directory.
 */
mkdirSync(join(SLOW_DIR), { recursive: true });
writeFileSync(
  join(SLOW_DIR, '2026_01_01_000000_slow_probe_migration.php'),
  `<?php

use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Support\\Facades\\Schema;
use Illuminate\\Support\\Facades\\DB;

/**
 * A migration that is slow ON PURPOSE, so the migrator stays inside the guarded
 * region long enough to be observed. Nothing here is product code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('slow_probe', function ($t) {
            $t->id();
            $t->string('payload')->default('');
        });

        DB::transaction(function () {
            for ($i = 0; $i < 400000; $i++) {
                DB::table('slow_probe')->insert(['payload' => 'row']);
            }
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('slow_probe');
    }
};
`,
);

process.on('exit', () => {
  try { rmSync(SLOW_DIR, { recursive: true, force: true }); } catch { /* best effort */ }
});

let failures = 0;
let assertions = 0;

function check(ok, message) {
  assertions++;
  if (!ok) {
    failures++;
    console.log('  FAIL ' + message);
  } else {
    console.log('  ok   ' + message);
  }
  return ok;
}

/** Start one worker and resolve with its printed verdict (or '' if it died). */
function startWorker(args, script = 'worker', extraEnv = {}) {
  const file = script === 'worker' ? WORKER : join(HERE, script + '.php');

  return new Promise((resolvePromise) => {
    const child = spawn(process.execPath, [PHP, file, ...args], {
      cwd: ROOT,
      env: { ...process.env, ...extraEnv },
    });
    let out = '';
    child.stdout.on('data', (d) => (out += d.toString()));
    child.stderr.on('data', (d) => (out += d.toString()));
    child.on('close', () => {
      /* php-cli writes a `[php-cli] exit=... time=...` line to stderr on every
       * run. It is not part of the verdict, and leaving it in made assertions
       * such as "the probe said LOCK-HELD" compare against a string with a
       * timestamp glued to it. */
      out = out
        .split('\n')
        .filter((l) => !l.startsWith('[php-cli]'))
        .join('\n');
      if (script !== 'worker') {
        /* The lock scenarios print several lines and the runner reads them all. */
        resolvePromise(
          out
            .split('\n')
            .map((l) => l.trim())
            .filter((l) => l !== '')
            .join(' '),
        );

        return;
      }

      const line = out
        .split('\n')
        .map((l) => l.trim())
        .find((l) => /^(CONSUMED|REFUSED|VERIFIED|INTEGRITY-FAILED|Fatal error)/.test(l));
      resolvePromise(line || '');
    });
  });
}

function verdict(line) {
  if (line.startsWith('CONSUMED')) return 'consumed';
  if (line.startsWith('REFUSED')) return 'refused';
  if (line.startsWith('VERIFIED')) return 'verified';
  if (line.startsWith('INTEGRITY-FAILED')) return 'integrity-failed';
  return 'none';
}

async function race({ tag, nonces }) {
  const dir = mkdtempSync(join(tmpdir(), 'c4-conc-' + tag + '-'));
  const ledger = join(dir, 'grants.log');
  const lock = join(dir, 'lock');
  const barrier = join(dir, 'GO');

  const runs = nonces.map((nonce, i) =>
    startWorker([ledger, lock, nonce, 'w' + i, barrier, 'consume']),
  );

  /* Both workers are polling for this file. A moment's delay first makes it
   * overwhelmingly likely that both are inside the poll loop when it appears,
   * so they leave for the lock together. */
  await new Promise((r) => setTimeout(r, 1500));
  writeFileSync(barrier, '');

  const results = await Promise.all(runs);
  const kinds = results.map(verdict);

  return { dir, ledger, lock, results, kinds };
}

/**
 * C03 — the lock is genuinely held for the duration of a real `migrate`.
 *
 * This is the claim the whole design rests on, and it was FALSE before it was
 * measured: a probe process acquired the lock while a migration was running,
 * because an inner per-file release had already dropped the outer one. The
 * depth counter in MigrationLock fixed it. This scenario is what would catch a
 * regression.
 */
async function scenarioLockHeldDuringMigration() {
  console.log('\nC03 — the lock during a real migrate command');

  const dir = mkdtempSync(join(tmpdir(), 'c4-hold-'));
  const db = join(dir, 'h.sqlite');
  const lock = join(dir, 'lock');
  writeFileSync(db, '');

  const migrate = startWorker([db, lock, 'migrate', SLOW_DIR], 'lockhold');

  /*
   * WAIT FOR THE LOCK TO APPEAR, NOT FOR A GUESSED DURATION.
   *
   * This was `setTimeout(900)` and it was wrong: the whole migrate run takes
   * about 1.7 s of process start-up and 300 ms of work, so by 900 ms the lock
   * had usually been taken AND released, and the probe correctly said FREE. The
   * test then reported the guard as broken.
   *
   * A fixed sleep is a race, and a race that fails in the "guard looks broken"
   * direction is worst: it invites someone to weaken the assertion to make it
   * pass. Polling for the file to become non-empty is deterministic.
   */
  const lockedAt = Date.now() + 20000;

  while (Date.now() < lockedAt) {
    try {
      if (readFileSync(lock, 'utf8').trim() !== '') {
        break;
      }
    } catch {
      /* not created yet */
    }

    await new Promise((r) => setTimeout(r, 25));
  }

  const during = await startWorker([db, lock, 'probe'], 'lockhold');

  let owner = '(unreadable)';
  try {
    owner = readFileSync(lock, 'utf8').trim() || '(empty)';
  } catch {
    owner = '(missing)';
  }

  const finished = await migrate;
  const after = await startWorker([db, lock, 'probe'], 'lockhold');

  check(during === 'LOCK-HELD', `a probe is refused while the migration runs (got: ${during})`);
  check(
    owner.includes('what=migrate'),
    `the lock file names its owner (${owner || '(empty)'})`,
  );
  check(finished.includes('DONE'), `the migration completed (${finished})`);
  check(
    finished.includes('LOCK-HELD-AFTER=no'),
    'the lock is not held once the migrator returns',
  );
  check(after === 'LOCK-FREE', 'a probe succeeds after the migration finishes');

  rmSync(dir, { recursive: true, force: true });
}

/**
 * C04 — an exception inside the guarded region releases the lock.
 *
 * A migration that throws must not leave the host locked out. `flock` is released
 * by the kernel when the descriptor closes, but the class must also close it in a
 * finally — otherwise the handle stays open for the life of the process and a
 * second migration in the same process would see it as already held.
 *
 * TWO ASSERTIONS HERE WERE DECORATION AND ARE NOT ANY MORE
 * --------------------------------------------------------
 * The first asked whether the lock was held while the thrower was inside. The
 * thrower held it for 1.5 s; a probe process needs ~1.5 s to boot, so the probe
 * arrived after the release and reported FREE. The suite called that a product
 * failure. The window is now 9 s, and the driver waits for a marker file the
 * finally writes rather than guessing a duration.
 *
 * The second asked whether the lock was free after the thrower DIED — which is
 * true even when release() was never called, because the kernel closes the
 * descriptor at exit. Deleting the release() call was verified to leave the
 * suite green. That is not a test, it is a comment that runs. There is now a
 * probe between the throw and the exit, while the thrower is still alive, and
 * the same deletion turns it red.
 */
async function scenarioLockReleasedOnException() {
  console.log('\nC04 — a throw inside the guard releases the lock');

  const dir = mkdtempSync(join(tmpdir(), 'c4-throw-'));
  const db = join(dir, 'h.sqlite');
  const lock = join(dir, 'lock');
  writeFileSync(db, '');

  /*
   * LINGER_MS keeps the thrower ALIVE after its release() for the probe that
   * runs between the throw and process exit.
   *
   * Without it, "the lock is free after the thrower died" proves nothing: the
   * kernel drops flock when the process exits, so a MISSING release() would
   * still look correct. Removing the release() call and re-running confirmed
   * that — the suite passed. LINGER_MS makes the code under test the only thing
   * that can free the lock while the probe looks.
   */
  const thrower = startWorker([db, lock, 'throw'], 'lockhold', { LINGER_MS: '6000' });

  /* Same polling rule as C03: wait for the lock file to name an owner. */
  const lockedAt = Date.now() + 20000;

  while (Date.now() < lockedAt) {
    try {
      if (readFileSync(lock, 'utf8').trim() !== '') {
        break;
      }
    } catch {
      /* not created yet */
    }

    await new Promise((r) => setTimeout(r, 25));
  }

  const during = await startWorker([db, lock, 'probe'], 'lockhold');

  /*
   * THE PROBE THAT MAKES THIS SCENARIO MEAN ANYTHING.
   *
   * "LOCK-FREE after the thrower died" is true even when release() was never
   * called — the kernel closes the descriptor at exit and drops the flock. So
   * the old assertion held for a broken implementation. Verified by deleting
   * the release() call: the suite still passed. An assertion that cannot fail
   * is decoration.
   *
   * This probe runs while the thrower is STILL ALIVE (LINGER_MS=6000), after
   * its finally block has run. At that moment the only thing that could have
   * freed the lock is the code under test.
   */
  /*
   * WAIT FOR THE ACTUAL RELEASE, NOT FOR A GUESSED DURATION.
   *
   * The first version of this probe ran immediately after the throw and found
   * the lock still held — correctly: the thrower had thrown and was sleeping in
   * its linger, but release() had not necessarily executed yet. Timing a
   * concurrent observation by guesswork makes a correct implementation look
   * broken, which is the same mistake as the 1.5s window that was too short.
   *
   * The thrower writes `lock.released` from inside its finally, after
   * release(). Waiting for that file means the probe observes the world AFTER
   * the code under test ran, which is the only moment the question is
   * meaningful.
   */
  const releasedAt = Date.now() + 30000;
  while (Date.now() < releasedAt) {
    if (existsSync(lock + '.released')) break;
    await new Promise((r) => setTimeout(r, 25));
  }

  const afterThrowStillAlive = await startWorker([db, lock, 'probe'], 'lockhold');

  await thrower;
  const afterExit = await startWorker([db, lock, 'probe'], 'lockhold');

  check(during === 'LOCK-HELD', 'the lock is held while the thrower is inside');
  check(afterThrowStillAlive === 'LOCK-FREE',
    'the lock is free after the throw while the thrower is STILL ALIVE — '
    + 'so release() in the finally is what freed it, not process exit');
  check(afterExit === 'LOCK-FREE', 'and it is still free after the thrower exits');

  rmSync(dir, { recursive: true, force: true });
}

async function scenarioSameNonce() {
  console.log('\nC01 — two processes, the SAME nonce');
  const { dir, ledger, lock, results, kinds } = await race({
    tag: 'same',
    nonces: ['a1b2c3d4e5f60718', 'a1b2c3d4e5f60718'],
  });

  check(
    kinds.filter((k) => k === 'consumed').length === 1,
    `exactly one process records the nonce (got: ${kinds.join(', ')})`,
  );
  check(
    kinds.filter((k) => k === 'refused').length === 1,
    'exactly one process is refused',
  );

  const verify = await startWorker([ledger, lock, 'zzzzzzzzzzzzzzzz', 'v', '/none', 'verify']);
  check(verdict(verify) === 'verified', `the ledger still verifies afterwards (${verify})`);
  check(
    verify.includes('records=1'),
    `and holds exactly one record (${verify})`,
  );

  rmSync(dir, { recursive: true, force: true });
  return results;
}

async function scenarioDifferentNonces() {
  console.log('\nC02 — two processes, DIFFERENT nonces for the same migration');
  const { dir, ledger, kinds } = await race({
    tag: 'diff',
    nonces: ['1111111111111111', '2222222222222222'],
  });

  check(
    kinds.filter((k) => k === 'consumed').length === 1,
    `two different grants must not both proceed (got: ${kinds.join(', ')})`,
  );
  check(
    kinds.filter((k) => k === 'refused').length === 1,
    'the second is refused by the migration lock, not by the ledger',
  );

  rmSync(dir, { recursive: true, force: true });
}

async function main() {
  if (!existsSync(PHP)) {
    console.log('  FAIL the php-cli runner is missing: ' + PHP);
    process.exit(1);
  }

  console.log('=== C-4 CONCURRENCY EVIDENCE ===');
  console.log('    two separate OS processes, each running a php-wasm interpreter.');
  console.log('    This is NOT two native php-cli processes — see the header. The');
  console.log('    native-CLI claim is BLOCKED until run on a host with a real php binary.');
  console.log('');

  await scenarioLockHeldDuringMigration();
  await scenarioLockReleasedOnException();
  await scenarioSameNonce();
  await scenarioDifferentNonces();

  console.log(
    `\nassertions: ${assertions} | failures: ${failures} | ` +
      `${failures === 0 ? 'PASS' : 'FAIL'}`,
  );

  process.exit(failures === 0 ? 0 : 1);
}

main().catch((e) => {
  console.log('  FAIL runner crashed: ' + e.message);
  process.exit(1);
});
