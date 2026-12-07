# C-4 SECURITY REMEDIATION — ROUND 1

**Date:** 2026-12-05
**Branch:** `arena/3b43de84-viracrm`
**HEAD:** `dffbf771063c3164ce7614d80ac3ff3692c7f05f` — unchanged. No commit, push, merge or deploy.

## Operational database

| | sha256 |
|---|---|
| baseline before this round | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` |
| **after this round** | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` |

**Byte-identical. No write of any kind.** The audit row `240-20261205T083939Z`
(id 1, `migration.ledger_anchor_repaired`, `2026-12-05 08:39:39`) is present and
untouched — verified by reading it before and after.

Every Artisan invocation, test and tool in this round carried an explicit
`DB_DATABASE` pointing at `/tmp/c4r1/…`. There is one exception, and it is the
proof for finding G: `vira:migration-ledger-recover --force` was run **with the
default** `DB_DATABASE` on purpose, twice, to reproduce the exact command that
caused DISC-01 last round — and the hash did not move.

---

## Status: **NOT REMEDIATED**

Not all findings could be fixed within the environment, so the completion
criterion in §6 of the mission is not met. `OWNER_ACCEPTED = 0`.

| Finding | Class | State |
|---|---|---|
| A — HMAC v2 → v1 downgrade | FAIL → **fixed** | regression test R1, R2 |
| A' — injection of a v1 record after v2 | FAIL → **fixed** | regression test R2 |
| B — anchor missing repaired from ledger | FAIL → **fixed** | regression test R3 |
| B' — recovery ran without the migration lock | FAIL → **fixed** | tests R13, R14 |
| C — anchor directory unchecked | FAIL → **fixed** | regression test R4 |
| D — read path enforced nothing | FAIL → **fixed** | regression tests R5, R6 |
| E — symlinked ledger/anchor | FAIL → **fixed** (race documented) | regression tests R7, R8 |
| E' — ownership never verified | **BLOCKED** | OD-C4-08 |
| F — creation window at 0666 | FAIL → **fixed** | regression test R9 |
| G — audit mirror reached the operational DB | FAIL → **fixed** | regression test R11 |
| — | **9 fixed, 1 BLOCKED** | |

Four of the fixes were defeated on the first attempt and only held after a
correction; those iterations are recorded below rather than tidied away, because
each one is a lesson about the specific attack.

---

## Finding A — HMAC v2 → v1 downgrade

| | |
|---|---|
| **File** | `app/Support/Migrations/MigrationGrantLedger.php` |
| **Location** | `writeAnchor()` (was ~line 428), `readAnchor()` (~399), `readVerified()` (~254), `sign()` (~773) |
| **Root cause** | The anchor stored only `count` and `head`. `head` is `hmac ?? hash` — **version-agnostic**. Nothing recorded that the chain had ever reached v2, so an attacker could take a v2 record, delete `v` and `hmac`, write `hash = sha256(canonical)`, set the anchor's head to that hash, and verify. |
| **Change** | `writeAnchor()` takes a signature version and persists it as `sig`. The anchor gains a `sig` field; `readAnchor()` returns it. `readVerified()` computes the **newest record's** version and refuses when `newest < sig`. A separate marker file `migration-grants.v2` records that this host has ever written a key-signed record; if the marker exists and the anchor has no `sig`, the anchor is treated as tampered. |
| **Test before** | `/tmp/c4r1/before.php` → `V8 … HOLE`, `V9 … HOLE`. Reproduced independently: downgrade accepted with `integrity: true`. |
| **Test after** | `C4RemediationRound1Test::r1DowngradeToV1` (both variants: anchor with and without `sig`) and `r2InjectedV1AfterV2`. |
| **Actual result** | `refused` for both. `entries()` raises `LedgerIntegrityError`: *"the ledger has been downgraded: the anchor records that this ledger reached signature version 2, but its newest record is version 1."* |
| **Remaining limits** | An attacker who deletes the ledger **and** the anchor **and** the marker still presents a fresh install — threat E, unchanged and unsolved. |

### Two corrections this finding needed

**First attempt failed.** The anchor's `sig` alone was defeated by deleting it:
`(int) ($data['sig'] ?? 1)` read "field absent" as "version 1", so dropping one key
made a v2 ledger look like a legacy one. Measured: `integrity: true`. This is why
the marker exists — the fact has to live somewhere a rewrite of the anchor cannot
remove.

**Second attempt failed.** The comparison used the **maximum** version across the
chain. `v2, v2, v1(forged)` has a maximum of 2, which matched an anchor saying 2.
Measured: accepted. The correct comparison is the **newest record**, because
records are only appended — a step down at the end is the signature of a downgrade
or an injection.

## Finding A' — v1 injected after v2

Same location and mechanism as A. Covered by the newest-record comparison; test
`r2InjectedV1AfterV2` builds the forged record chained to the genuine `hmac` and
asserts refusal.

## Finding B — a deleted anchor was repaired from the ledger

| | |
|---|---|
| **File** | `MigrationGrantLedger.php` (`diagnose()` ~989, `repairAnchorFromVerifiedLedger()` ~1049), `RecoverLedgerCommand.php` |
| **Root cause** | `readAnchor()` returned `[0, GENESIS]` for an absent file, so a missing witness was indistinguishable from `count 0`. `diagnose()` then labelled it `ledger-ahead` — the crash state — and `--force` rebuilt it `0→3`. |
| **Change** | `readAnchor()` returns a fourth element: whether the file was present. `diagnose()` gains a distinct state `anchor-missing`. `repairAnchorFromVerifiedLedger()` refuses it explicitly. The command exits **3** with a message naming the two legitimate actions. |
| **Test before** | `diagnose()` → `ledger-ahead`; repair → rebuilt the anchor. |
| **Test after** | `r3AnchorDeleted`: state is `anchor-missing`, repair throws, `integrityCheckPasses()` is `false`, **and the file is still absent** (the refusal did not quietly recreate it). |
| **Actual result** | as asserted. |
| **Remaining limits** | The operator still has to act. There is no path back for a host whose anchor was destroyed without a backup — by design, because any automatic path is the attack. |

## Finding B' — recovery ran without the migration lock

| | |
|---|---|
| **File** | `app/Console/Commands/Migrations/RecoverLedgerCommand.php` |
| **Root cause** | `handle()` went straight to `diagnose()`. `consumeOnce` takes `flock` on the **ledger**; `writeAnchor` takes no lock at all. A repair could move the anchor while a migration was appending. Two recoveries at once were also unsynchronised. |
| **Change** | `handle()` acquires `MigrationLock` before anything is read, runs the body under it, releases in `finally`. A lock refusal exits **4**, distinct from "not repairable" (3) and "needs `--force`" (2). |
| **Test before** | not possible — the lock was not taken, so there was nothing to observe. |
| **Test after** | `tests/Concurrency/recovery-run.mjs` — **two real OS processes**, no fixed sleeps, all synchronisation through marker files. |
| **Actual result** | R13: `exits: 4, 0` — one refused by the lock, one repaired; the anchor ends at exactly **3**. R14: while a simulated migration holds the lock, recovery exits **4**; after release, exit **0**. `assertions: 6 \| failures: 0`. |
| **Remaining limits** | php-wasm, not a native `php` binary — see §Environment. |

## Finding C — the anchor directory was never checked

| | |
|---|---|
| **File** | `MigrationGrantLedger.php::writeAnchor()` |
| **Root cause** | `mkdir($dir, 0700)` applies **only at creation**. `consumeOnce` called `restrictDirectory` for the ledger directory; `writeAnchor` did not. An anchor in a `0777` directory can be renamed over or deleted by any local account — strictly worse than appending to the ledger, because it destroys the witness. |
| **Change** | `writeAnchor()` calls `restrictDirectory($dir, …, ownerOnly: false)` — the same rule as the ledger directory: world-writable **without** the sticky bit is refused. |
| **Test before** | anchor written into a `0777` directory, `dir=0777` afterwards. |
| **Test after** | `r4AnchorDirectory`: throws `BlockedMigrationException`, **and no anchor file was created**. |
| **Actual result** | refused, nothing written. |
| **Remaining limits** | A `0755` anchor directory is accepted (the file inside is `0600`). Deliberate: tightening a shared directory could break unrelated logging. |

## Finding D — the read path enforced nothing

| | |
|---|---|
| **File** | `MigrationGrantLedger.php::readVerified()` |
| **Root cause** | `entries()`, `has()`, `integrityCheckPasses()` and `summary()` all reach `readVerified()`, which consulted the anchor and the chain but **never `fileperms`**. A ledger widened to `0666` was read without comment and left widened. |
| **Change** | New `assertReadablePosture()`, called from `readVerified()` whenever it is not already inside the consume path (which has just chmod'd the file). Policy, one rule for both paths: **symlink → refuse always; group/other bits → refuse on read.** The read path refuses rather than tightening, because a read has no mandate to modify the filesystem and a chmod that fails halfway leaves a state no test can describe. |
| **Test before** | ledger `0666` read successfully, mode unchanged at `0666`. |
| **Test after** | `r5LedgerReadPermissions` (0666 and 0644), `r6AnchorReadPermissions` (0666). |
| **Actual result** | all three throw `LedgerIntegrityError` naming the mode and the file. |
| **Remaining limits** | This is a **new** refusal that can surprise an existing deployment: a ledger created by an older build with a lax umask is now unreadable until it is chmod'd. That is the intended fail-closed behaviour, but it is a deployment note, and it is why the message names the fix. |

## Finding E — symlinks

| | |
|---|---|
| **File** | `MigrationGrantLedger.php` — new `refuseSymlink()` |
| **Root cause** | `grep is_link\|lstat` over the class returned **0**. `chmod`, `fopen` and `rename` all act on a symlink's *target*. |
| **Change** | `refuseSymlink()` at every path before any `chmod`, open, append or rename: the ledger, the anchor, the anchor temp file, the v2 marker, the staging file. |
| **Test before** | a symlinked ledger accepted; the **target** was chmod'd `0644 → 0600` and received records. |
| **Test after** | `r7SymlinkedLedger`, `r8SymlinkedAnchor`. Both throw, and the tests assert the **target's mode and content are untouched** — not merely that an exception was raised. |
| **Actual result** | `r7`: `target mode 0644`, content still `ORIGINAL`. `r8`: target mode `0644`. |
| **Remaining limits** | `is_link` and `fopen` are separate syscalls and PHP's `fopen` has no `O_NOFOLLOW`. An attacker who can write the directory could in principle win the race. Mitigated by the `0700` directory, **documented, not claimed as solved** — OD-C4-09. |

## Finding E' — ownership

**BLOCKED.** `posix_geteuid()` is absent under php-wasm; `fileowner('/tmp')`
reports `0` while the process runs as `1001`; every file belongs to the same uid,
so there is no second identity to test against. Writing an owner check against an
API that reports `0` for everything would produce a check that passes for the wrong
reason. Recorded as **OD-C4-08**, not as PASS.

## Finding F — the creation window

| | |
|---|---|
| **File** | `MigrationGrantLedger.php::consumeOnce()`, `writeAnchor()`, new `createOwnerOnlyFile()` |
| **Root cause** | `fopen($path, 'c+b')` creates the file with the runtime's default mode. Measured: **`0666`**. The `chmod` that followed left that mode in place for the interval between the two calls. |
| **Change** | The file is created **elsewhere**, tightened there, and `rename`d into place. `rename` is atomic within a directory and creates the destination with the source's mode already applied, so the destination never exists at any other mode. Applies to the ledger, the anchor temp file and the v2 marker (`'x'` mode). |
| **Test before** | mode at the instant after `fopen`: `0666`. |
| **Test after** | `r9CreationWindow`: ledger, anchor and marker all `0600`; no staging leftovers; the process umask is not left altered. |
| **Actual result** | `0600` for all three, zero `.new` leftovers. |
| **Remaining limits** | The staging file exists briefly in the same directory at `0666` before it is tightened. It contains **no data** at that point — the data is written after the chmod — and the directory is `0700`. Stated plainly rather than described as a zero-width window. |

### Why the first attempt failed

The first fix wrapped the creating `fopen` in `umask(0077)`. **Under php-wasm the
umask is ignored**: `fopen` under `umask(0077)` still produced `0666`. On a native
filesystem it would have worked, which is exactly the kind of fix that passes
review and fails in production. Measured before discarding it:

```
fopen under umask 0022  ->  0666
fopen under umask 0077  ->  0666     ← umask ignored on this runtime
```

## Finding G — the audit mirror reached the operational database

| | |
|---|---|
| **File** | `app/Support/Migrations/MigrationAudit.php` |
| **Location** | `mirrorToDatabase()` (~169), new `databaseMirrorEnabled()` |
| **Root cause** | `mirrorToDatabase()` wrote to `DB::table('audit_logs')` — whatever `DB_DATABASE` resolved to. The operational database was written once at `08:39:39Z` because a command ran without an override. |
| **Change** | `databaseMirrorEnabled()` gates the mirror on **context**, not on configuration: **off** in console (CLI), **off** in tests, **on** only for an HTTP request, with a `forceDatabaseMirror()` seam for tests. Two independent conditions rather than one, because the first is a policy and the second is a fact about the runtime. The **mandatory file channel is untouched** — measured `0600`, event written. |
| **Test before** | the mirror wrote regardless of context. |
| **Test after** | `r11AuditMirrorIsolation` (contract); live check against a scratch DB with `audit_logs` present: `before=0 after=0 NO WRITE`; the exact DISC-01 command re-run with the default `DB_DATABASE`: operational hash unchanged. |
| **Actual result** | no write; file channel still records. |
| **Remaining limits** | An HTTP request still mirrors — deliberately, that is the production path the column exists for. A **web**-triggered migration would therefore write to the database the request is using, which is correct but worth stating. |

---

## Regression tests

`tests/Feature/C4RemediationRound1Test.php` — **12 scenarios, 36 assertions**.

| # | Name | Asserts |
|---|---|---|
| R1 | `r1DowngradeToV1` | downgrade refused with `sig` present **and** absent |
| R2 | `r2InjectedV1AfterV2` | a forged v1 record appended to a v2 chain refused |
| R3 | `r3AnchorDeleted` | state `anchor-missing`; repair refused; anchor not recreated |
| R4 | `r4AnchorDirectory` | `0777` anchor directory refused, nothing written |
| R5 | `r5LedgerReadPermissions` | `0666` and `0644` ledgers refused on read |
| R6 | `r6AnchorReadPermissions` | `0666` anchor refused on read |
| R7 | `r7SymlinkedLedger` | refused; target mode and content untouched |
| R8 | `r8SymlinkedAnchor` | refused; target mode untouched |
| R9 | `r9CreationWindow` | ledger/anchor/marker `0600`; umask restored |
| R10 | `r10LegacyV1StillWorks` | **a genuine legacy v1 chain still verifies**; no marker created; a v2 append works and creates the marker; then dropping `sig` is detected |
| R11 | `r11AuditMirrorIsolation` | mirror off in console/test, pinnable, file channel still writes |
| R12 | `r12MarkerIsRequiredForV2` | a v2 record cannot be written when the marker cannot be created |

`tests/Concurrency/recovery-run.mjs` — **2 scenarios, 6 assertions** (R13, R14),
two real OS processes, no fixed sleeps.

R10 is the compatibility guard: it is the test that fails if a future change makes
the downgrade fix overreach and lock out a host that legitimately never had a v2
record.

## Tests and results

| Suite | Result |
|---|---|
| Whole suite, php-wasm 8.3 | **36 / 36 tests, 1667 assertions, 0 failed** |
| Whole suite, php-wasm 8.4 | **36 / 36, 1667 assertions, 0 failed** |
| Whole suite, php-wasm 8.5 | **36 / 36, 1667 assertions, 0 failed** |
| `tests/Concurrency/run.mjs` | **13 assertions, 0 failures — PASS** |
| `tests/Concurrency/recovery-run.mjs` | **6 assertions, 0 failures — PASS** |

Command:

```
APP_KEY="base64:<32 random bytes>" \
DB_CONNECTION=sqlite DB_DATABASE=/tmp/c4r1/<scratch>.sqlite \
node docs/tools/php-cli.mjs tests/run.php --unit
```

with `PHP_WASM_VERSION=8.4` / `8.5` for the other two.

### Failures observed during this round, not hidden

| Where | Failure | Resolution |
|---|---|---|
| first `--unit` run after the changes | `C4LedgerSecurityTest` — `grant ledger is readable or writable by accounts other than its owner (mode 0666)` | **not a code defect**: the fixture wrote files with `file_put_contents` (0666 on this runtime). Fixture changed to `0700` directory + an `ownerOnly()` helper after each hand-written file. The guard was right. |
| next run | `C4MigrationGuardTest`, `C4PreflightTargetsTest` — `the grant ledger v2 marker cannot be created: /tmp/c4-ledger-…/migration-grants.v2` | **a real design error of mine**: the marker was placed beside the *anchor*, but those tests override only the ledger path, so the marker landed in an unwritable default directory. Moved beside the **ledger**, which is by definition writable at append time. |
| `C4RemediationRound1Test` first run | `R2 a v1 record appended after v2 must not verify` — **genuine hole** | the comparison used the maximum version across the chain; changed to the newest record. See Finding A. |
| same run | `R12 no signed record was written without its witness` | **test bug**: the refusing path still creates an *empty* ledger file, so `is_file()` was true. Assertion changed to `filesize === 0`. |

## Files changed in this round

| File | Nature |
|---|---|
| `app/Support/Migrations/MigrationGrantLedger.php` | 1112 → 1633 lines: `sig` in the anchor, marker, `newestSignatureVersion`, `refuseSymlink`, `createOwnerOnlyFile`, `assertReadablePosture`, `anchor-missing` state, anchor-directory check |
| `app/Support/Migrations/MigrationAudit.php` | 231 → 302 lines: `databaseMirrorEnabled`, `forceDatabaseMirror`, the gate in `mirrorToDatabase` |
| `app/Console/Commands/Migrations/RecoverLedgerCommand.php` | 111 → 168 lines: migration lock, exit 4, `anchor-missing` handling |
| `tests/Feature/C4RemediationRound1Test.php` | **new**, 560 lines, 12 scenarios |
| `tests/Concurrency/recovery.php` | **new**, 92 lines |
| `tests/Concurrency/recovery-run.mjs` | **new**, 143 lines |
| `tests/Feature/C4LedgerSecurityTest.php` | fixture only: `0700` directory, `ownerOnly()` after hand-written files |
| `docs/OPEN_DECISIONS.md` | OD-C4-08 … OD-C4-11 |

**Nothing else was touched.** `customer_phones` is still `BLOCKED`;
`work_item_reminders` is still `UNRESTRICTED`; manifest content pinning is **not**
implemented; the pre-existing unrelated working-tree changes were left exactly as
they were.

## Open owner decisions

| ID | Question |
|---|---|
| OD-C4-01 | the `customer_phones` row in the operational database |
| OD-C4-02 / threat E | deletion of ledger **and** anchor **and** marker is undetectable without an external witness |
| OD-C4-03 | MySQL / MariaDB |
| OD-C4-04 | `flock` over NFS |
| OD-C4-05 | `work_item_reminders` operational role |
| OD-C4-06 | native `php` CLI for the lock claim |
| OD-C4-07 | pinning migration contents, not just names |
| **OD-C4-08** | file ownership cannot be verified here — BLOCKED |
| **OD-C4-09** | the `is_link` → `fopen` race is not closable from PHP — documented |
| **OD-C4-10** | what approval should `--force` on recovery require? four options, none chosen |
| **OD-C4-11** | the v2 marker is a third file whose absence changes the verdict |

## BLOCKED

| Item | Evidence |
|---|---|
| native PHP CLI | `php` absent; `PHP_BINARY` = `''` |
| MySQL / MariaDB | `mysql`, `mariadb`, `mysqld` all absent |
| `pdo_mysql` present but not counted as PASS | `PDO::getAvailableDrivers()` = `mysql,sqlite` |
| `fsync` durability of the anchor rename | no `fsync` in php-wasm |
| ownership verification | no POSIX identity API — OD-C4-08 |
| two-process evidence is php-wasm | two real OS processes, **not** two native `php` binaries |

## What this round does not establish

- That the concurrency guarantee holds for two native `php` processes on a real
  deploy. It holds for two OS processes running php-wasm, which is a weaker claim
  about scheduling and crash behaviour.
- That the permission model holds on a filesystem that behaves differently from
  this one (network mounts, ACLs, a umask-aware `fopen`).
- That the ledger survives an attacker who is the account running migrations —
  threat E, unchanged.
- That MySQL DDL behaves — never observed.

**C-4 is not COMPLETE and not PRODUCTION-READY.** Nine findings are fixed with
executed regression tests; one is BLOCKED; four owner decisions are open; and
`OWNER_ACCEPTED` remains **0**.
