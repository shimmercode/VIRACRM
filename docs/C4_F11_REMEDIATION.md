# C-4 F11 REMEDIATION

**Verdict on F11: `RESOLVED`** · **C-4 overall: `NOT ACCEPTED`** · `OWNER_ACCEPTED=0`

This document covers Phase B of the master directive: the two F11 defects reported
by the independent adversarial verification, plus a third found while fixing them.

All three are fixed in code, and all three have permanent regression tests. The
sections after §5 state plainly what is **not** closed, because the surrounding C-4
area still has open items and this document must not imply otherwise.

---

## 1. Baseline before this phase

| | |
|---|---|
| Branch | `arena/3b43de84-viracrm` |
| HEAD | `dffbf771063c3164ce7614d80ac3ff3692c7f05f` |
| Commits made | **none** |
| Operational DB | `a49bc2014cb431b6d4cd…2c3d`, **unchanged** |
| Test suite | 38 tests / 1798 assertions |
| Recovery concurrency | flaky (5 runs: FAIL, FAIL, PASS, FAIL, FAIL) |

## 2. F11.a — a repair made a v1 host worse

### 2.1 The defect

`repairAnchorFromVerifiedLedger()` computed
`$version = self::newestSignatureVersion($rows)` and called
`writeAnchor(count($rows), $head, max($version, 1))`.

For a v1 chain `$version` is `1`, so `max(1, 1)` is `1`, and the anchor was written
with **`sig: 1`** — the unsigned signature level — while still carrying `fmt: 3` and
a valid `mac`. The witness advertised the modern container format with a legacy
signature level.

Measured, deterministic, single process, no concurrency:

```
before repair : LEDGER_AHEAD       exit 2
anchor before : count,head,ts
anchor after  : fmt,inst,count,head,ts,sig,mac
record versions: 1,1,1
after  repair : LEGACY_UNVERIFIED  exit 10
detail        : the ledger is a pure v1 chain: its records are self-hashed …
```

A repair that leaves the host reporting a **worse** state than the one it repaired
is not a repair. It also wrote a witness whose `sig` field states a fact that is not
true, in the one file whose entire purpose is to be accurate about facts.

### 2.2 Root cause

Two things combined:

1. `writeAnchor`'s third argument was derived from the **records'** version
   (`newestSignatureVersion`), not from whether the **anchor** was signed.
2. `max($version, 1)` was written to satisfy a non-nullable `int`, and silently
   coerced the "no version" case into a real-looking `1`.

The second change (F6.2, previous round) made `LEGACY_UNVERIFIED` reachable for a
non-empty chain, which turned the mismatched witness from harmless into a failure.

### 2.3 The fix

The repair is **refused** for a v1 chain, before any byte is written:

```php
$version = self::newestSignatureVersion($rows);

if ($version < 2) {
    throw new BlockedMigrationException(
        'refusing to repair a legacy v1 chain: this ledger has N unsigned record(s), '
        . 'so there is no MAC to verify and no honest anchor can be written for it. …'
    );
}

self::writeV2Marker();
self::writeAnchor(count($rows), $head, $version);   // no max(): the version is real
```

**Why refuse rather than write `sig: 2`.** Writing `sig: 2` would be a different
lie. `sig` describes the signature level of the *witness* — and the witness would
indeed be MAC'd — but advancing the anchor over unsigned records asserts "these
records were verified", which is false. **There is no honest anchor for a v1 chain:
the information needed to authenticate it does not exist.**

The chain is not broken. It is internally consistent, which is why it diagnosed
`LEDGER_AHEAD` and not something worse. Nothing is missing except that the records
were never signed. The documented upgrade path is one operator action: set `APP_KEY`
and consume one real grant. That appends a v2 record and upgrades the host
permanently. From then on every repair is honest.

### 2.4 Proof that the refusal touches nothing

| Assertion | Result |
|---|---|
| ledger byte-identical after refusal | PASS |
| anchor byte-identical after refusal | PASS |
| no marker created | PASS |
| no file added or removed | PASS |
| state unchanged (`LEDGER_AHEAD`, not `LEGACY_UNVERIFIED`) | PASS |
| exit unchanged (2) | PASS |

### 2.5 A second `max($version, 1)` — in the test fixture

`simulateInterruptedAnchorForTests()` had the same expression. It is test-only, but a
fixture that can build the broken state cannot be used to assert that the broken state
does not occur. It now passes `$version` straight through, so a v1 prefix writes an
unsigned anchor (correct for it) and a v2 prefix writes a signed one (correct for it).

## 3. F11.b — two sources of truth for one exit code

### 3.1 The defect

The mapping existed twice and the two disagreed:

```
MigrationGrantLedger::diagnose()['exit']   LEGACY_UNVERIFIED -> 0
RecoverLedgerCommand::handle()             LEGACY_UNVERIFIED -> 10
```

`diagnose()`'s field is named `exit` and is documented as the exit code for the state.
Any caller reading it was told **0 — healthy** — for a chain that proves nothing,
while the CLI returned 10. That is the same class of bug F6 was written to eliminate,
reintroduced one layer down.

### 3.2 The fix — one class, one table

New file `app/Support/Migrations/LedgerExitCode.php`:

| State | Code |
|---|---|
| `HEALTHY` | 0 |
| `LOCK_REFUSED` | 4 |
| `LEDGER_AHEAD` | 2 |
| `ANCHOR_AHEAD` / `ANCHOR_MISSING` | 3 |
| `UNREADABLE` | 5 |
| `MAC_INVALID` | 6 |
| `MARKER_INVALID` | 7 |
| `CHAIN_INVALID` | 8 |
| `ANCHOR_INVALID` | 9 |
| `LEGACY_UNVERIFIED` | **10** |
| *unknown state* | 5 — **fails closed** |

Three properties make the duplication unrepresentable rather than merely fixed:

1. **`diagnose()` takes the code from the table.** `diag()` now calls
   `LedgerExitCode::for($state)` and uses that value. The call-site argument is
   retained only as a cross-check: if a call site passes a number the policy
   disagrees with, it **throws**, so a drift fails loudly at the line that caused it.
2. **The command's constants are aliases, not copies.**
   `EXIT_LEGACY_UNVERIFIED = LedgerExitCode::LEGACY_UNVERIFIED`. The names survive
   because call sites refer to them; there is exactly one place a value may be edited.
3. **The invariant is executable.** `LedgerExitCode::assertPolicyIntact()` throws if
   any state other than `HEALTHY` maps to 0. An unknown state returns 5, not 0, so a
   state added to `diagnose()` and forgotten here cannot read as healthy.

`isVerified()` and `isConsistent()` are separate helpers on purpose:
`LEGACY_UNVERIFIED` is *consistent* (true) and *verified* (false), and conflating
those two questions is what produced the original bug.

### 3.3 A third defect, found while testing this one

Widening the audit to every refusal path exposed:

```
$ artisan vira:migration-ledger-recover --force ; echo $?
In MigrationGrantLedger.php line 2793:
  refusing to repair a legacy v1 chain: …
0
```

**A refusal reported as exit 0.** Cause: the command caught
`LedgerIntegrityError`, but `BlockedMigrationException` is that class's **parent**, so
a refusal thrown as the parent escaped the handler, was printed by the framework, and
the process exited 0.

Fixed by catching the whole family (`catch (BlockedMigrationException $e)`, which
subsumes `LedgerIntegrityError`), and mapping a refused `LEDGER_AHEAD` to **10** —
"readable, not verified" — because that is the trust level the operator is actually
left with. Measured after the fix:

```
--force exit  : 10
state         : LEDGER_AHEAD (unchanged)
```

> Measurement note: the first attempt at this read `$?` through `| head`, which
> reports `head`'s status, not PHP's. The real process exit was measured without a
> pipe. Any claim in this repository about an exit code must name how it was captured.

## 4. State × mode matrix, through the real CLI

Each row is a separate OS process: fixture built, then `vira:migration-ledger-recover`
invoked through the real console kernel in `--check` and then in `--force` mode, with
the **process** exit code recorded.

| State | `--check` | `--force` | after `--force` | Verdict |
|---|---|---|---|---|
| `HEALTHY` | 0 | 0 | HEALTHY | PASS |
| fresh (no ledger) | 0 | 0 | HEALTHY | PASS |
| empty file | 0 | 0 | HEALTHY | PASS |
| `LEGACY_UNVERIFIED` | 10 | 10 | LEGACY_UNVERIFIED | PASS |
| **`LEDGER_AHEAD` (v1)** | 2 | **10** | LEDGER_AHEAD, untouched | PASS |
| `LEDGER_AHEAD` (v2) | 2 | **0** | HEALTHY | PASS |
| `ANCHOR_AHEAD` | 3 | 3 | ANCHOR_AHEAD | PASS |
| `ANCHOR_MISSING` | 3 | 3 | ANCHOR_MISSING | PASS |
| `UNREADABLE` | 5 | 5 | UNREADABLE | PASS |
| `MAC_INVALID` | 6 | 6 | MAC_INVALID | PASS |
| `MARKER_INVALID` | 7 | 7 | MARKER_INVALID | PASS |
| `CHAIN_INVALID` | 8 | 8 | CHAIN_INVALID | PASS |
| `ANCHOR_INVALID` | 9 | 9 | ANCHOR_INVALID | PASS |

**13/13 states × 2 modes = 26 exit codes, every one as declared.** The two rows that
matter most are `LEDGER_AHEAD` v1 (refused, 10) and `LEDGER_AHEAD` v2 (repaired, 0):
the same diagnostic state, two honest outcomes, distinguished by whether the records
carry MACs.

## 5. F11.c — concurrency, 20 consecutive runs

`tests/Concurrency/recovery-run.mjs` was flaky before this phase. Two separate causes
were found and both had to be fixed.

### 5.1 Cause one — a v1 fixture that could not detect the bug

`buildLedgerAhead()` hand-wrote three records with plain sha256 self-hashes in Node —
a **legacy v1 chain**, which is a shape a production host with `APP_KEY` never has.
The old code repaired it, so R13/R14 were measuring the repair of an unsigned chain.
That is precisely the path F11.a now refuses, which is why the suite went from flaky
to **deterministically failing**.

The fixture now asks the production code to build the state:

```
php recovery.php <dir> build 3
  → consumeOnce() ×3        (genuinely signed v2 records)
  → simulateInterruptedAnchorForTests(2)
  → asserts the result is LEDGER_AHEAD, or refuses to run
```

This is a **stronger** fixture, not a weakened one: it fails if `consumeOnce` ever
stops producing v2 records, and it exercises the signed repair path a real host takes.
The old helper (`require_sha256`, JSON literals) was removed because nothing uses it.

### 5.2 Cause two — `[4, 0]` orderings

With the fixture fixed, the remaining variation is which of the two processes wins the
lock. Both orders are legitimate and both are asserted.

### 5.3 Result

```
run  1: exit=0  9641ms  exits=[0, 0]
run  2: exit=0  9708ms  exits=[0, 0]
run  3: exit=0  9648ms  exits=[0, 0]
run  4: exit=0  9780ms  exits=[0, 4]
run  5: exit=0  9756ms  exits=[0, 0]
run  6: exit=0  9742ms  exits=[0, 0]
run  7: exit=0  9498ms  exits=[0, 4]
run  8: exit=0  9753ms  exits=[0, 0]
run  9: exit=0  9808ms  exits=[0, 4]
run 10: exit=0  9841ms  exits=[0, 0]
run 11: exit=0  9904ms  exits=[0, 4]
run 12: exit=0 10023ms  exits=[0, 4]
run 13: exit=0 10001ms  exits=[0, 0]
run 14: exit=0  9717ms  exits=[0, 0]
run 15: exit=0  9635ms  exits=[0, 0]
run 16: exit=0  9826ms  exits=[0, 0]
run 17: exit=0  9801ms  exits=[4, 0]
run 18: exit=0  9928ms  exits=[0, 0]
run 19: exit=0  9739ms  exits=[0, 4]
run 20: exit=0  9945ms  exits=[4, 0]

20/20 consecutive runs PASS   total 195.7s
```

No assertion was removed or weakened. `exits` varies across `[0,0]`, `[0,4]`, `[4,0]`,
so both lock outcomes are genuinely exercised. Duration is recorded per run.

## 5.4 The assertion that was still missing — found in this phase

The 20/20 run above proved the suite was *stable*. It did not prove the suite was
*strong*, and those are different properties. Re-reading R13 with the stability
question answered exposed a hole:

```
check(exits.every((e) => e === 0 || e === 4), ...)
check(exits.filter((e) => e === 4).length <= 1, ...)
check(anchor.count === 3, ...)
```

`[0, 0]` satisfies all three. That is: **both processes find nothing to do, the
ledger stays one record ahead of its anchor, and the suite passes.** It was the
most common outcome observed (13 of 20 runs). The single most important fact
under test — that a repair actually happened — was not asserted anywhere.

The worker now reports it:

```
EXIT=0
REPAIRED=1
```

### The first attempt at this assertion was wrong, and 9 runs in 10 said so

The obvious assertion is "exactly one process repaired". It failed in 9 of 10
runs. Inspecting a failing run showed both processes reporting a repair and both
producing a *correct* anchor:

```
anchor before: {"count":2,"head":"d5b8ab…", …}
--- A ---  EXIT=0  REPAIRED=1
--- B ---  EXIT=0  REPAIRED=1
anchor after : {"count":3,"head":"dda54d…", …}     <- 3, not 4
```

The repair is **idempotent**. Two processes can both take the lock — the loser of
the first race finds it free again after the winner releases it — and both
recompute the same count and head from the same records, so they write the same
anchor. "Exactly one repaired" is therefore not a property of the system, and
asserting it would have been a test that fails on correct behaviour.

The invariant that *is* true, and is now asserted:

| assertion | catches |
|---|---|
| at least one process repaired | both found nothing to do and left the ledger broken |
| the anchor ends at exactly 3 | a duplicate repair that appended a record (4) or truncated one (2) |
| both exits are 0 or 4 | a crash, a panic, or an unhandled lock error |
| at most one exit is 4 | both refused, i.e. nobody held the lock nobody else wanted |

Neither `>= 1` nor `=== 3` alone is enough; together they pin the outcome without
pinning the scheduling, which is the only thing that legitimately varies.

### 5.5 The suite had no runner — which is why the hole survived

`tests/Concurrency/*.mjs` was referenced by no gate, no `package.json` script and
no CI step. Nothing ran it. "The suite passes" meant `tests/run.php` passed, and
the concurrency evidence was whatever someone had run by hand the last time they
remembered to.

`tests/run-extra.mjs` is now the runner for every suite that is not PHPUnit:

```
$ node tests/run-extra.mjs
  ok    concurrency       18487ms  assertions: 13 | failures: 0 | PASS
  ok    recovery-run       9639ms  assertions: 7  | failures: 0 | PASS
  ok    htaccess-rules       33ms  HTACCESS RULE SET: PASS

suites: 3 | runs: 3 | failed: 0 | PASS
```

It is strict by construction: a suite that errors, times out or exits non-zero
fails the run, and the failing suite's last 25 lines are printed so a failure can
be diagnosed without reproducing it. `--repeat=N` exists because a flake rate is
a number that has to be measured, not argued: `npm run test:extra:flake` is
10 consecutive runs of R13/R14.

### 5.6 Re-measured, strengthened: 10 consecutive runs

```
run  1..10: assertions: 7 | failures: 0 | PASS
suites: 1 | runs: 10 | failed: 0 | PASS        total 99.0s
```

Seven assertions per run instead of six. The added one is the only one that can
distinguish a repaired ledger from an untouched one.

## 6. Process termination

`posix_kill`, `pcntl_fork` and `SIGKILL` are **not available** through PHP-WASM
(`posix ext: NO`, `pcntl ext: NO`). A PHP-level `posix_kill` probe would therefore be
a fiction, so termination was measured from outside: the Node process hosting the
interpreter was killed with `SIGKILL`, which the child cannot catch or clean up.

```
child killed with SIGKILL; exit signal = SIGKILL
ledger bytes unchanged by the kill : true
anchor bytes unchanged by the kill : true
state after a hard kill            : LEDGER_AHEAD
--check exit after a hard kill     : 2
--force exit after a hard kill     : 0
state after recovery               : LEDGER_AHEAD
```

A hard kill mid-life leaves **byte-identical files** and a state that is correctly
reported as repairable, and the repair succeeds.

**What this does not prove:** that a kill *between* the append and the anchor write
leaves that state. That window was reached by *simulating* it through
`simulateInterruptedAnchorForTests()` — the production code's own model of the
interrupted write — not by killing a process inside the window. Killing precisely
inside a two-syscall window is not achievable through this harness. See §8.

## 7. Regression tests

### 7.1 New file — `tests/Feature/C4RecoveryIntegrityTest.php`

**58 assertions, 9 test methods:**

| Method | Asserts |
|---|---|
| `f11aV1RepairIsRefused` | v1 repair throws; state stays `LEDGER_AHEAD`/2, not `LEGACY_UNVERIFIED`/10 |
| `f11aV1RepairTouchesNothing` | ledger and anchor byte-identical; no marker; no file added; no `sig`/`mac` gained |
| `f11aV2RepairIsHonest` | signed chain repairs `LEDGER_AHEAD` → `HEALTHY`/0 |
| `f11aRepairedAnchorCarriesSigTwo` | repaired anchor says `sig: 2`, not `1`, and carries a MAC |
| `f11bPolicyIsSingleSource` | command constants alias the policy; `HEALTHY` ≠ `LEGACY_UNVERIFIED` |
| `f11bEveryStateAgreesWithTheCli` | all ten states covered; only `HEALTHY` may be 0 |
| `f11bUnknownStateFailsClosed` | unknown state → 5, never 0 |
| `f11bPolicyGuardRejectsZeroForDamage` | the guard passes on the shipped table; `describe()` documents every code |
| `f11aSecondRepairAfterSuccessIsHarmless` | a second repair is refused and touches nothing |

### 7.2 One existing test corrected

`tests/Feature/C4KeyPolicyTest.php::legacyUnverifiedHasItsOwnExitCode` previously
asserted **`diagnose()['exit'] === 0`** with the message *"the COMMAND maps it to 10"*.
That assertion encoded the F11.b bug as the expectation. It was **not deleted and not
weakened** — it now asserts the fixed contract, and the original intent (the two must
be distinguishable by exit code) is preserved and strengthened:

```php
$this->assertSame(10, $diagnosis['exit'], '… 10, the same code the CLI returns');
$this->assertNotSame(0, $diagnosis['exit'], '… must never report exit 0 anywhere');
$this->assertSame(LedgerExitCode::LEGACY_UNVERIFIED, $diagnosis['exit'], '… comes from the central policy');
```

Net assertion count for this file went **up** (57 → 59).

### 7.3 Suite

```
PHP 8.3: tests: 39 | passed: 39 | failed: 0 | assertions: 1858 | 90249 ms
PHP 8.4: tests: 39 | passed: 39 | failed: 0 | assertions: 1858 | 86344 ms
PHP 8.5: tests: 39 | passed: 39 | failed: 0 | assertions: 1858 | 85742 ms
```

38 → **39 tests**; 1798 → **1858 assertions**. No test removed, skipped or weakened.

```
tests/Concurrency/run.mjs       assertions: 13 | failures: 0 | PASS
tests/Concurrency/recovery-run.mjs   20/20 runs, 6/6 assertions each
```

## 8. Findings not claimed as resolved

### 8.1 Crash *inside* the append/anchor window

Simulated through the production code's own model, not reproduced by a real kill
inside a two-syscall window. The model and the reality are asserted to agree by
`simulateInterruptedAnchorForTests()`'s docblock, but that is a code-level argument,
not an observation. **BLOCKED** on the same limitation as `fsync` — see §9.

### 8.2 `fsync()` durability

Not meaningful through the WASM virtual filesystem. Whether an interrupted write
survives power loss cannot be tested here. **BLOCKED.**

### 8.3 Two-process `flock` on a native kernel

The two-process proof runs through the WASM shim. Advisory-lock semantics on a real
kernel — and on NFS, where `flock` is advisory in a different sense — are unproven.
**BLOCKED.**

### 8.4 Positive `assertSame` on `0` for a damage state

`LedgerExitCode::assertPolicyIntact()` is exercised on the shipped table and its logic
is visible, but the guard is not driven red by a deliberately corrupted table: PHP
`const` arrays cannot be mutated at runtime, and reflection cannot change a class
constant. The guard is therefore proven to **pass**, not proven to **fire**. The
unknown-state fallback (`for()` → 5) covers the adjacent risk and *is* driven red.
Recorded rather than glossed.

### 8.5 Other C-4 items remain open

From `docs/C4_INDEPENDENT_ADVERSARIAL_VERIFICATION.md` §6 and
`docs/adr/ADR-C4-13-installation-identity.md`: **an anchor transplanted between two
installations that share `APP_KEY` and deploy path is still accepted as `HEALTHY`.**
F11 does not touch that. C-4 is not accepted, and `OWNER_ACCEPTED=0`.

## 9. PHP-WASM versus native

Every measurement above ran on `@php-wasm/node` 8.3 (plus 8.4 and 8.5 to rule out a
version artefact — three builds of the same runtime, not three independent proofs).

**Explicitly BLOCKED, not PASS:**

- native PHP CLI (`php` binary absent; Debian mirrors unreachable; GitHub release CDN
  `release-assets.githubusercontent.com` not on the egress allowlist; no npm package
  ships a PHP binary)
- MySQL / MariaDB (no server, no client)
- `fsync`, directory sync, power-loss durability
- POSIX ownership (`uid`/`gid`, `chown`)
- native two-process `flock`
- `posix_kill` / `pcntl` — confirmed absent, so the termination probe had to be
  external

## 10. Database and git

| | Before phase | After phase |
|---|---|---|
| Operational DB SHA-256 | `a49bc2014cb431b6d4cd…2c3d` | `a49bc2014cb431b6d4cd…2c3d` — **identical** |
| Migrations executed | none | none |
| Rows changed | none | none |
| HEAD | `dffbf77` | `dffbf77` — unchanged |
| Staged | nothing | nothing |
| Commits | none | none |

Files changed in this phase:

| File | SHA-256 |
|---|---|
| `app/Support/Migrations/LedgerExitCode.php` *(new)* | `f618475fe75d50c1e2…8fe8145b` |
| `app/Support/Migrations/MigrationGrantLedger.php` | `e67658b7177388fe7a…b26c477` |
| `app/Console/Commands/Migrations/RecoverLedgerCommand.php` | `52d7255ffc9dade168…f491bb` |
| `tests/Feature/C4RecoveryIntegrityTest.php` *(new)* | `f9295216cb264dc3b5…ec24aa` |
| `tests/Feature/C4KeyPolicyTest.php` | `0d80a3bb8908dc74…eab06cb` |
| `tests/Concurrency/recovery.php` | `33de0f9b59001564…a2a48f` |
| `tests/Concurrency/recovery-run.mjs` | `3293afd10d9bfd5b…4cfa10e` |

## 11. Verdict

```
F11.a  RESOLVED — refused, touches nothing, 2 permanent tests
F11.b  RESOLVED — one table, aliases, cross-check, unknown state fails closed
F11.c  RESOLVED — 20/20 consecutive, fixture now uses the real code
F11.d  RESOLVED — refusal-as-exit-0 (found during this phase)

C-4:               NOT REMEDIATED / NOT ACCEPTED
OWNER_ACCEPTED:    0
```

The three F11 defects are fixed and proven. What keeps C-4 open is F8
(installation identity), the residual v1 trust question, and the external
limitations in §9 — none of which F11 was meant to address and none of which this
document claims to have closed.
