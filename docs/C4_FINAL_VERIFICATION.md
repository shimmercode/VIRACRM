# C-4 — FINAL TECHNICAL VERIFICATION

**Date:** 2026-12-05
**Branch:** `arena/3b43de84-viracrm`
**HEAD:** `dffbf77` — unchanged throughout. No commit, push, merge or deploy.
**Operational database:** `database/database.sqlite`
`sha256 19028c839941520e6f1d1eb9dc57fd775301db53aaed213eb7d9ce971ebd3cec`
**Pre-mission backup:** `/home/user/db-backups/vira-database-20261204T144035Z.sqlite`
`sha256 19028c839941520e6f1d1eb9dc57fd775301db53aaed213eb7d9ce971ebd3cec`
→ **identical before and after.** No test touched it; every scenario ran against
a scratch SQLite file under `/tmp`.

**Status: C-4 is NOT complete and NOT accepted.** 4 findings are FIXED and
evidenced; 3 are BLOCKED by the environment; 3 are OPEN owner decisions.

---

## 1. Findings in this phase

Two of these are real defects that the earlier green suite did not catch. They
are listed first because they change the verdict on the ledger design.

| ID | Threat / path | Precondition | Operation | Expected | Actual | Exit | File state | DB state | Evidence |
|---|---|---|---|---|---|---|---|---|---|
| **F-01** | Ledger and anchor readable and writable by every local account | The process runs with a lax umask — php-wasm's is `0022`, so `fopen` creates `0666` | create a ledger, then `stat` it | `0600` files, `0700` dir | **`0666` files, `0755` dir** | — | world-writable | n/a | `/tmp/perm.php` before/after; `restrictToOwner()` |
| **F-02** | A second process enters *during* a migration | Two processes, one holding the lock inside `up()` | probe acquires the lock while a `migrate` runs | refused | **acquired** — an inner `release()` dropped the outer `flock` | — | — | — | `tests/Concurrency` C03 (was `LOCK-FREE`, now `LOCK-HELD`) |
| **F-03** | Ledger-ahead after a legitimate crash is permanently unrecoverable | crash between append and anchor write | every command refuses; only way out was deleting the ledger | explicit, audited repair | same | — | — | unusable host | `/tmp/rec.php`; `vira:migration-ledger-recover` |
| **F-04** | Whole-chain forgery by a writer without `APP_KEY` | write access to the ledger file | rewrite every record with plain `sha256` | refused | **accepted** under v1 | — | — | — | `/tmp/hmac.php`; HMAC v2 |

### F-01 — file permissions (FIXED)

Measured before the fix: directory `0755`, `migration-grants.log` `0666`,
`migration-grants.anchor` `0666`. A `0666` ledger makes the threat model
meaningless — any local account can append, truncate or replace it, so the
"detects modification" property protects against nothing.

Fixed in three classes, each **fail-closed**: `restrictToOwner()` calls `chmod`
and then **reads the mode back**; if any group or other bit survives, it throws
`BlockedMigrationException` rather than continuing on a file it cannot protect.

Directories: `mkdir($dir, 0700)`. Because `mkdir`'s mode applies only at
creation, an already-existing directory is examined separately — a
world-writable directory *without* the sticky bit is refused, while `1777`
(`/tmp`, where the tests live) is accepted because the sticky bit restricts
rename and delete to the owner, which is the property that matters.

Measured after: directory `0700`, both files `0600`. Asserted by
`C4LedgerSecurityTest` L23–L25.

**Limit, stated plainly:** this protects the file from *other local accounts*.
It does not protect it from root, and it does not protect it from the account
running the application. That was already true and is unchanged.

### F-02 — the lock leaked during a migration (FIXED)

This is the most serious finding of the phase, because it invalidated the
central claim while the suite was green.

`GuardedMigrator::guarded()` takes the lock for the whole command and releases
it in a `finally`. `ViraMigration` takes it again per file. `acquire()` returned
early when the lock was already held — correct, that is how nesting works — but
`release()` had no matching counter, so the **inner** release dropped the
`flock` that the **outer** caller still relied on. A probe process acquired the
lock while a real `migrate` was in progress.

Fixed with a depth counter (`MigrationLock::$depth`): nested `acquire`
increments, `release` decrements and only closes the handle at zero.

Observed after the fix, from a second OS process:

```
during migration : LOCK-HELD
lock file owner  : pid=476 since=2026-12-05T07:51:20+00:00 what=migrate
migration output : START DONE LOCK-HELD-AFTER=no
after  migration : LOCK-FREE
```

The test that catches this is `tests/Concurrency/run.mjs` C03. It does **not**
use a fixed sleep: `migrate` completes in ~300 ms of real work, and an early
version slept 900 ms, by which time the lock was correctly free — the test then
reported the guard as broken. It now polls the lock file until an owner appears,
and the `migrate` phase runs against a purpose-built slow migration (creates a
table, sleeps 4 s) in a scratch `--path` directory so the window is observable.

### F-03 — no recovery from ledger-ahead (FIXED)

A crash between the ledger append and the anchor write leaves the ledger one
record ahead. Both files are intact and the ledger verifies; the design refuses,
correctly. But there was **no exit**: every command fails, including the ones
whose job would be to fix it, and the only documented way out was deleting the
ledger — the very attack the design exists to detect.

Two halves were missing: a diagnosis that distinguishes "ahead" (recoverable)
from "ahead *and* unverifiable" (not), and a repair that moves the anchor
forward only after verifying every record's chain and MAC.

`vira:migration-ledger-recover {--check} {--force}`:

| Command | Condition | Exit |
|---|---|---|
| `--check`, consistent | — | 0 |
| `--check`, ledger ahead | would need `--force` | 2 |
| `--force`, ledger ahead, whole chain verifies | anchor moved forward, audit line written | 0 |
| any, anchor ahead of ledger | never repaired — the ledger lost a record | 3 |
| any, chain does not verify | never repaired — forgery is not laundered | 3 |

**Recovery is never automatic.** A crash is not evidence of honesty; an
automatic repair would give a writer without `APP_KEY` a way to make a removal
look like a crash. It takes an explicit owner command, and it is audited with
event `ledger_anchor_repaired`.

`Repair only the ledger-ahead direction` is not a convenience: the anchor is
written *after* the ledger record. If the anchor is ahead, a record that was
legitimately written has since been **removed**, and moving the ledger up to
match would erase the evidence of that removal.

### F-04 — SHA-256 alone could be forged (FIXED)

The v1 chain used `sha256(prev . field . field ...)`. Anyone with write access
and no `APP_KEY` could recompute the whole chain from genesis and pass
verification. The ledger detected *accidental* corruption and *partial*
tampering, not a competent adversary with write access.

v2: `hmac = hmac_sha256(subkey, canonical(record without hmac))`, where
`subkey = hmac_sha256("vira:migration-ledger:v2", raw APP_KEY bytes)`.

| Property | v1 | v2 |
|---|---|---|
| Detects accidental truncation | yes | yes |
| Detects a removed middle record | yes | yes |
| Detects a whole-chain rewrite without `APP_KEY` | **no** | yes |
| Detects a whole-chain rewrite with `APP_KEY` read access | no | **no** |
| Detects deletion of both files | no | **no** |
| Records signed before the change still verify | — | yes (v1 accepted) |
| Mixed v1+v2 chain | — | yes |

Compatibility was kept deliberately: records written by the deployed code are
`v1`, and refusing them would have locked every existing host out. A `v1`
record is verified by the v1 rule, a `v2` record by the MAC, and a `v2` record
that appears under a build with no `APP_KEY` is refused rather than downgraded
(`LedgerIntegrityError`) — otherwise removing `APP_KEY` would be a way to turn
the check off.

Verified: a chain of two records, one `v1` and one `v2`, verifies. The raw
`APP_KEY` and its base64 form do not appear anywhere in the ledger, the anchor,
or the audit log.

**Where this stops.** An adversary who can *read* `APP_KEY` can sign. An
adversary who can delete both the ledger and the anchor can make the host look
like a fresh install, and nothing in a file-based design prevents that — there
is no external witness. This is recorded in the threat model as threat **E**,
not as a property of the design. The honest claim is: *tampering by a local
account without `APP_KEY` is detected; a local account with write access to
`storage/` is contained only while it does not also read `APP_KEY` and does not
delete both files.*

---

## 2. Ledger evidence

| ID | Threat | Operation | Expected | Actual | Exit | Evidence |
|---|---|---|---|---|---|---|
| L-01 | ledger file deleted | `has()`, `entries()`, `readVerified()` | refuse | refuse | — | `C4LedgerSecurityTest` |
| L-02 | ledger replaced with an older valid copy | truncate to a shorter prefix | refuse (anchor ahead) | refuse, exit 3 on repair | 3 | `LedgerIntegrityError` |
| L-03 | one record rewritten | change a field, keep `prev` | refuse | refuse | — | MAC mismatch |
| L-04 | truncation (line removed) | drop the last line | refuse | `LedgerIntegrityError` | — | `/tmp/crash.php` C5 |
| L-05 | torn write — partial final line, no newline | append half a record | refuse | refuse | — | `/tmp/crash.php` C4 |
| L-06 | torn write — trailing garbage after a newline | append junk | refuse | refuse | — | `verifyChainText` |
| L-07 | anchor deleted | delete only the anchor | refuse | refuse | 3 | `/tmp/repair.php` R3 |
| L-08 | ledger *and* anchor deleted | delete both | **accepted** (looks like a fresh install) | accepted | — | threat model E, OPEN |
| L-09 | whole chain rewritten with plain `sha256` | recompute every record | refuse | refuse | — | `/tmp/hmac.php` |
| L-10 | `v2` record with no `APP_KEY` | unset the key | refuse, not downgrade | refuse | — | `LedgerIntegrityError` |
| L-11 | `v1` records from an earlier build | verify | accepted | accepted | — | `/tmp/compat.php` |
| L-12 | mixed `v1`+`v2` chain | verify | accepted | accepted | — | `/tmp/compat.php` |
| L-13 | raw `APP_KEY` or its base64 in any file | grep | absent | absent | — | L28 |
| L-14 | file mode after write | `stat` | `0600` | `0600` | — | L23–L25 |
| L-15 | directory mode | `stat` | not world-writable | `0700`, sticky accepted | — | L23 |

## 3. Crash and durability matrix

Each case: kill the process at that point, then ask every command whether it
will run.

| ID | Crash point | Expected | Actual | Recovery | Evidence |
|---|---|---|---|---|---|
| C1 | after the ledger append, before the anchor write | refuse; repairable | refuse (`state: ledger-ahead`) | `--force` moves the anchor forward | `/tmp/crash.php` |
| C2 | anchor written, ledger record missing | refuse; **never** repaired | refuse (`state: anchor-ahead`), exit 3 | none — evidence preserved | `/tmp/repair.php` R3 |
| C3 | stale `.tmp` left beside the anchor | accepted (harmless) | accepted | none needed | `/tmp/crash.php` |
| C4 | torn final line, no newline | refuse | refuse | none | `/tmp/crash.php` C4 |
| C5 | record present but unsigned | refuse | refuse | none | `/tmp/crash.php` C5 |
| C6 | crash before the append | accepted | accepted | none needed | `/tmp/crash.php` |
| C7 | crash after rename, before the directory `fsync` | on a journalling filesystem the rename is atomic; the file may be lost | not reproducible here | — | see limit below |
| C8 | ledger and anchor both missing | accepted as a fresh install | accepted | — | threat E |

**Limit on C7.** php-wasm exposes no `fsync`, so the durability of the rename
itself cannot be measured in this environment. It is reasoned about, not
observed, and it is not counted as PASS.

New behaviour: `--check` on a healthy ledger is `exit 0`, and on the operational
tree it reports `records: 0  anchor: 0  state: ok`.

## 4. The lock, in the real cycle

**What the evidence actually is.** `tests/Concurrency/run.mjs` spawns two
**Node** processes (`spawn(process.execPath, ...)`); each loads a php-wasm
runtime and executes a PHP script in it. They are two separate OS processes with
separate address spaces and descriptor tables, and `flock` between them is a real
kernel call on a real file. They are **not two native `php` binaries**: there is
no native `php` in this environment, `PHP_BINARY` is empty under php-wasm, and
`popen`/`proc_open` raise `SPAWN_UNSUPPORTED`, so PHP cannot fork here.

The distinction is not cosmetic and is not folded into a PASS:
- *established*: the design excludes a concurrent writer at the syscall level,
  demonstrated with two real processes;
- *not established*: the same for two native `php artisan migrate` processes
  under a real deploy. Recorded BLOCKED (OD-C4-06) until run on such a host.

| ID | Scenario | Expected | Actual | Evidence |
|---|---|---|---|---|
| K-01 | two processes, **same** nonce | exactly one proceeds | one `consumed`, one `refused` | C01 |
| K-02 | two processes, **different** nonces, same migration | the lock refuses the second | `consumed` + `refused` by the lock, not the ledger | C02 |
| K-03 | lock held for the **whole** `migrate` | a probe is refused *during* | `LOCK-HELD`, owner `what=migrate`, `LOCK-FREE` after | C03 |
| K-04 | first process throws inside the guard | released | `LOCK-FREE` afterwards | C04 |
| K-05 | first process killed mid-migration | released by the kernel when the descriptor closes | flock semantics; not separately staged | OD-C4-06 |
| K-06 | second process after release | proceeds | `LOCK-FREE` | C03 |
| K-07 | nesting within one process | one release is a decrement | depth 2 → 1 → 0 | `C4MigrationGuardTest` |

`assertions: 13 | failures: 0`.

## 5. Every execution path

`grep` over `app/ tools/ tests/ database/ routes/ bootstrap/` for
`call('migrate`, `Artisan::call`, `->rollback(`, `->reset(`, `->run([`,
`migrate:fresh`, `db:wipe`, `migrate:refresh`, `migrate:reset`,
`migrate:rollback`.

| Path | Preflight | Manifest | Ledger | Lock | Audit |
|---|---|---|---|---|---|
| `migrate` → `GuardedMigrator::run` | yes | yes (first) | yes, per file | yes | yes |
| `migrate:rollback` → `::rollback` | yes | yes | yes | yes | yes |
| `migrate:reset` → `::reset` | yes | yes | yes | yes | yes |
| `migrate:refresh` → reset + run | yes (both) | yes | yes | yes | yes |
| `migrate:fresh` → `db:wipe` + run | yes | yes | yes | yes | yes |
| `db:wipe` | yes | yes | `WIPE_TOKEN` | via wrapper | yes |
| `--pretend` | yes | yes | n/a (no SQL) | yes | yes |
| `--path` / `--realpath` | yes | yes | yes | yes | yes |
| `--database` / `--connection` | yes | yes | yes | yes | yes |
| `Artisan::call('migrate')` | yes — same kernel | yes | yes | yes | yes |
| `tools/preview-migrate.php` | yes | yes | yes | yes | yes |
| `tools/migrate.php` | yes | yes | yes | yes | yes |
| `tools/checks/make-test-db.php` | yes | yes | yes | yes | yes |
| `tools/checks/query-performance.php` | yes | yes | yes | yes | yes |
| direct `Migrator` from the container | yes — `AppServiceProvider` rebinds it | yes | yes | yes | yes |
| `php artisan migrate` (native CLI) | yes by construction | — | — | — | BLOCKED: no native CLI here |

No path was found that reaches the migrator without `GuardedMigrator`. The old
gap — three tools with their own lists, one of which had no C-4 awareness and
applied `customer_phones` to the real database on 2026-12-04 — is closed because
the lists are gone and the policy is asked at runtime.

**Authorised vs unauthorised, measured.** On a database where the 18 permitted
migrations have run and `customer_phones` has *not*:

| Command | Tables before → after | Result |
|---|---|---|
| `migrate:rollback` | 60 → 2 | proceeds (nothing blocked is recorded) |
| `migrate:reset` | 60 → 2 | proceeds |
| `migrate:refresh` | 60 → 60 | proceeds |
| `migrate:fresh` | 60 → 60 | **refused** — `WIPE_TOKEN` |
| `db:wipe` | 60 → 60 | **refused** — `WIPE_TOKEN` |

On a database where `customer_phones` **is** recorded as having run (the state
the careless tool left the operational database in), all five refuse **before any
change**:

```
migrate:rollback   BLOCKED  tables 60->60 | aborted before any change: '2026_04_01_000100_create_customer_p…
migrate:reset      BLOCKED  tables 60->60 | aborted before any change: …
migrate:refresh    BLOCKED  tables 60->60 | aborted before any change: … (via reset)
migrate:fresh      BLOCKED  tables 60->60 | db:wipe is disabled by default …
db:wipe            BLOCKED  tables 60->60 | db:wipe is disabled by default …
```

`migrate` itself is `exit 0` and changes nothing — it is idempotent, which is
correct.

## 6. Manifest and policy

`C4ManifestScenarioTest` — 42 assertions.

| ID | Scenario | Expected | Actual |
|---|---|---|---|
| M-01 | a migration file with no declaration | refuse, named | refuse; `has no policy declaration` |
| M-02 | a declaration with no file | refuse, named | refuse; `no such migration file exists` |
| M-03 | an invalid state value | refuse | refused; `UNKNOWN` is not a legal positive state |
| M-04 | an undeclared name at runtime | `UNKNOWN`, never open | `UNKNOWN`; never `UNRESTRICTED` |
| M-05 | the real tree | 19 files, 19 declarations, no problems | 19 / 19 / `[]` |
| M-06 | `customer_phones` | `BLOCKED`, decision `C-4` | `BLOCKED`, `C-4` |
| M-07 | `work_item_reminders` | `UNRESTRICTED`, file intact | `UNRESTRICTED`, no decision, DDL present |
| M-08 | cached integrity result | recomputed after forget | recomputed |

**Not covered.** The manifest pins *names*, not *contents*. A declared migration
whose body is edited afterwards is not detected — recorded as OD-C4-07, OPEN.
For `customer_phones` this is masked by a second mechanism (`up()` is `final` and
asserts); for the 18 unrestricted migrations it is not.

Runtime and CI agree because they read the same constant:
`MigrationPolicy::DECLARED` is the only list. `tools/checks/migration-policy.php`
and `vira:migration-status` both consume it, and the old
`PENDING_MIGRATIONS` array in `flow-harness.mjs` is deleted.

## 7. Cycles and destructive commands

`up → down → up` over all 18 permitted migrations, isolated SQLite database:

```
initial   tables=0   ran=0
up        exit=0 tables=60  ran=18
down      exit=0 tables=2   ran=0      ← only Laravel's own tables remain
up again  exit=0 tables=60  ran=18
customer_phones recorded: no
reminders recorded       : yes
```

Preflight computes the **whole** target set before the first change. `rollback`
uses `getMigrationsForRollback()` (batch or `--step`), `reset`/`refresh` reverse
the whole ran list, and the check runs over that entire list — so a blocked
migration at the *end* of a batch stops the command before the first table is
dropped, rather than after fifteen have gone.

## 8. Environment

| Requirement | Result |
|---|---|
| PHP 8.3 | 35/35, 1631 assertions, 0 failed |
| PHP 8.4 | 35/35, 1631 assertions, 0 failed |
| PHP 8.5 | 35/35, 1631 assertions, 0 failed |
| SQLite | used throughout, all scenarios |
| MySQL / MariaDB | **BLOCKED** — no isolated server here (OD-C4-03) |
| Native `php` CLI | **BLOCKED** — `PHP_BINARY` empty under php-wasm (OD-C4-06) |
| PDO driver alone as PASS | rejected — a driver proves the extension loads, not that DDL behaves |

## 9. Results

### By suite

| Suite | Assertions | Result |
|---|---|---|
| `C4MigrationCycleTest` | 145 | PASS |
| `C4LedgerSecurityTest` | 66 | PASS |
| `C4MigrationGuardTest` | 59 | PASS |
| `C4ManifestScenarioTest` | 42 | PASS |
| `C4CommandWiringTest` | 26 | PASS |
| `C4PreflightTargetsTest` | 19 | PASS |
| **C-4 subtotal** | **357** | — |
| `tests/Concurrency/run.mjs` | 13 | PASS (php-wasm; see §4) |
| Whole suite | 1631 across 35 tests | 35/35 PASS |
| PHP 8.4 / 8.5 | 1631 each | PASS |

**Assertions are not coverage.** 1631 assertions say the asserted properties
hold. They say nothing about the properties nobody wrote down — and this phase
found two real defects (F-01, F-02) in code that was already "all green".

### Verdict

| State | Count | Items |
|---|---|---|
| **PASS** (executed evidence) | 4 | F-01, F-02, F-03, F-04 |
| **FAIL** (open, reproducible) | 0 | — |
| **BLOCKED** (environment) | 3 | MySQL/MariaDB; native PHP CLI; `fsync`/C7 |
| **OPEN** (owner or infrastructure) | 3 | threat E; OD-C4-07 content pinning; operational-DB `customer_phones` row |

`OWNER_ACCEPTED = 0`.

## 10. Changed files (uncommitted, as instructed)

Modified: `.gitignore`, `app/Providers/AppServiceProvider.php`,
`database/migrations/2026_01_01_001200_add_organization_dimensions_to_employees.php`,
`database/migrations/2026_04_01_000100_create_customer_phones_table.php`,
`docs/OPEN_DECISIONS.md`, `docs/tools/php-cli.mjs`,
`resources/views/work-items/show.blade.php`, `tests/support/DatabaseHarness.php`,
`tools/checks/lib/flow-harness.mjs`, `tools/checks/make-test-db.php`,
`tools/checks/migration-probe.php`, `tools/checks/query-performance.php`,
`tools/migrate.php`.

New: `app/Support/Migrations/` (10 classes), `app/Console/Commands/Migrations/`
(3 commands), `tests/Concurrency/` (`run.mjs`, `worker.php`, `lockhold.php`),
`tests/Feature/C4{CommandWiring,LedgerSecurity,ManifestScenario,MigrationCycle,MigrationGuard,PreflightTargets}Test.php`,
`tests/Feature/WorkItemDetailHttpTest.php`, `tools/checks/migration-policy.php`,
`docs/C4_FINAL_VERIFICATION.md`.

## 11. Open decisions

| ID | Question | Why it is open |
|---|---|---|
| OD-C4-01 | the `customer_phones` row in the operational database | data repair is an owner decision, not a code change |
| OD-C4-02 | threat E — a local account with write access to `storage/` | no external witness without infrastructure |
| OD-C4-03 | MySQL / MariaDB | no isolated server in this environment |
| OD-C4-04 | `flock` over NFS | needs the deployment topology |
| OD-C4-05 | `work_item_reminders` operational role | recorded; not a defect |
| OD-C4-06 | native `php` CLI for the lock claim | no native binary here |
| OD-C4-07 | pinning migration contents, not just names | a design decision |

**C-4 is not declared complete or accepted.** The four fixes above are
evidenced; the three BLOCKED and three OPEN items are not resolved by anything
in this document.
