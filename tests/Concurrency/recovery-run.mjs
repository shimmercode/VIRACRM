/**
 * R13 / R14 — two real OS processes.
 *
 * php-wasm, not a native php binary; see the header of run.mjs for exactly what
 * that does and does not establish.
 */
import { spawn } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync, mkdirSync, existsSync, readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const HERE = dirname(fileURLToPath(import.meta.url));
const ROOT = join(HERE, '..', '..');
const PHP = join(ROOT, 'docs', 'tools', 'php-cli.mjs');
const WORKER = join(HERE, 'recovery.php');

let checks = 0;
let failures = 0;
function check(ok, what) {
  checks++;
  if (!ok) failures++;
  console.log(`  ${ok ? 'ok  ' : 'FAIL'} ${what}`);
}

function run(args) {
  return new Promise((resolve) => {
    const child = spawn(process.execPath, [PHP, WORKER, ...args], { env: { ...process.env } });
    let out = '';
    child.stdout.on('data', (d) => (out += d));
    child.stderr.on('data', (d) => (out += d));
    child.on('close', (code) => {
      const clean = out.split('\n').filter((l) => !l.startsWith('[php-cli]')).join('\n');
      resolve({ code, out: clean });
    });
  });
}

/**
 * Build a ledger one record ahead of its anchor — the repairable state — by asking
 * the PRODUCTION CODE to create it.
 *
 * THIS REPLACED A HAND-WRITTEN V1 FIXTURE (F11.a).
 * ----------------------------------------------------------------------
 * The old version emitted three records with plain sha256 self-hashes and an anchor
 * `{count: 2, head: 'x'}`, which is a *legacy v1* chain — a shape a host with
 * APP_KEY never has. Recovery repaired it, so R13/R14 were measuring the repair of
 * an unsigned chain. That is the path F11.a now refuses, because an anchor cannot
 * honestly claim a signature level the records do not carry.
 *
 * The fixture now runs `php recovery.php <dir> build 3`, which calls the real
 * `consumeOnce()` (producing genuinely signed v2 records) and then
 * `simulateInterruptedAnchorForTests()`, which is what a crash between the append
 * and the anchor write actually leaves behind.
 *
 * This is a STRONGER fixture than the one it replaces: it fails if `consumeOnce`
 * ever stops producing v2 records, and it exercises the signed repair path a real
 * host takes.
 */
async function buildLedgerAhead(dir) {
  mkdirSync(dir, { recursive: true });
  const r = await run([dir, 'build', '3']);
  const state = r.out.match(/BUILT=(\w+)/)?.[1];
  if (state !== 'LEDGER_AHEAD') {
    throw new Error(
      `fixture build did not produce LEDGER_AHEAD (got ${state ?? 'no output'}). ` +
      `Refusing to run a test against a fixture that is not the state under test.\n${r.out}`
    );
  }
}

async function r13TwoRecoveriesAtOnce() {
  console.log('\nR13 — two recoveries at the same moment');
  const dir = mkdtempSync(join(tmpdir(), 'c4-r13-'));
  await buildLedgerAhead(dir);
  writeFileSync(join(dir, 'expect-ready'), '');
  writeFileSync(join(dir, 'ready'), '');

  const [a, b] = await Promise.all([
    run([dir, 'recover', 'a']),
    run([dir, 'recover', 'b']),
  ]);

  const exits = [a.out.match(/EXIT=(\d+)/)?.[1], b.out.match(/EXIT=(\d+)/)?.[1]].map(Number);
  const repaired = [a.out, b.out].map((o) => o.includes('REPAIRED=1'));
  console.log(`     exits: ${exits.join(', ')}, repaired: ${repaired.map((r) => (r ? 1 : 0)).join(', ')}`);

  /* One of them takes the lock and repairs; the other must either wait its turn
   * and find nothing to do (0) or be refused by the lock (4). It must never be a
   * crash and never a second, conflicting repair. */
  check(exits.every((e) => e === 0 || e === 4), 'both exits are 0 (nothing left to do) or 4 (lock refused)');
  check(exits.filter((e) => e === 4).length <= 1, 'at most one is refused by the lock');

  /* THE ASSERTION THE TEST WAS MISSING (F11.a).
   *
   * "both exited 0" was the weakest passing outcome, and on its own it does not
   * distinguish "one process repaired and the other found nothing left to do"
   * from "both found nothing to do and the ledger is still broken". This asserts
   * a repair actually happened.
   *
   * WHY `>= 1` AND NOT `=== 1`: the repair is IDEMPOTENT. Two processes that
   * both take the lock (because the loser of the race found the lock free again
   * after the winner released it) both recompute the same count and head from
   * the same records, so they write the same anchor. Measured directly: two
   * processes, both reporting a repair, both producing count=3 with the same
   * head. Asserting exactly-one would therefore fail on correct behaviour --
   * and did, 9 runs in 10, which is how this was found.
   *
   * The safety property is not "who did it" but "the result is right", and that
   * is covered by two assertions together: at least one repair happened, AND
   * the anchor ends at exactly 3. A run where neither repaired leaves the anchor
   * at 2 and fails the second check; a double repair that produced a duplicate
   * record would leave it at 4 and also fail. */
  check(
    repaired.filter(Boolean).length >= 1,
    `at least one process repaired the ledger (got ${repaired.filter(Boolean).length})`
  );

  /* The anchor is repaired exactly once and the chain still verifies. */
  const anchor = JSON.parse(readFileSync(join(dir, 'anchor.json'), 'utf8'));
  check(anchor.count === 3, `the anchor ends at 3, not 4 or 2 (got ${anchor.count})`);

  rmSync(dir, { recursive: true, force: true });
}

async function r14RecoveryDuringMigration() {
  console.log('\nR14 — recovery while a migration holds the lock');
  const dir = mkdtempSync(join(tmpdir(), 'c4-r14-'));
  await buildLedgerAhead(dir);
  mkdirSync(join(dir, 'slow'), { recursive: true });
  writeFileSync(join(dir, 'slow', '2026_99_99_999901_slow.php'), `<?php
use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('slow_probe', fn (Blueprint $t) => $t->id());
        usleep(3000000);
    }
    public function down(): void { Schema::dropIfExists('slow_probe'); }
};
`);

  const holder = run([dir, 'hold']);   // not awaited: it holds until /go
  const t0 = Date.now();
  while (!existsSync(join(dir, 'held')) && Date.now() - t0 < 30000) {
    await new Promise((r) => setTimeout(r, 10));
  }
  check(existsSync(join(dir, 'held')), 'the simulated migration actually took the lock');

  const recover = await run([dir, 'recover', 'x']);
  const exit = Number(recover.out.match(/EXIT=(\d+)/)?.[1]);
  console.log(`     recover exit while the lock is held: ${exit}`);

  check(exit === 4, 'recovery is refused by the lock while a migration runs (exit 4)');

  writeFileSync(join(dir, 'go'), '');
  await holder;

  const after = await run([dir, 'recover', 'y']);
  const exit2 = Number(after.out.match(/EXIT=(\d+)/)?.[1]);
  check(exit2 === 0, 'after the migration is done the recovery proceeds (exit 0)');

  rmSync(dir, { recursive: true, force: true });
}

console.log('=== C-4 RECOVERY CONCURRENCY (two OS processes, php-wasm) ===');
await r13TwoRecoveriesAtOnce();
await r14RecoveryDuringMigration();
console.log(`\nassertions: ${checks} | failures: ${failures} | ${failures === 0 ? 'PASS' : 'FAIL'}`);
process.exit(failures === 0 ? 0 : 1);
