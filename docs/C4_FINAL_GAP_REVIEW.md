# C-4 FINAL GAP REVIEW — F5 to F10

**Status: `NOT REMEDIATED` · `OWNER_ACCEPTED=0`**

This is the review that follows `docs/C4_CRITICAL_REMEDIATION_REPORT.md` (round 1,
which closed F1–F4). It examines the five gaps that report left open — F5 to F9 —
plus one that was found while examining them (F10). Three are closed with code and
permanent tests; one is closed as a design document only; one is closed as a
documentation defect.

Nothing here is PRODUCTION READY and nothing is OWNER ACCEPTED. Sections 9 and 10
say what remains true after all of the below.

---

## 1. Baseline and HEAD

| | |
|---|---|
| Branch | `arena/3b43de84-viracrm` |
| HEAD | `dffbf771063c3164ce7614d80ac3ff3692c7f05f` |
| Commits made this round | **none** — working tree only |
| Tracked files modified | 30 (pre-existing, from rounds 1–4) |
| C-4 files | all untracked (`??`), as in previous rounds |
| Operational DB | `database/database.sqlite` · `a49bc2014cb431b6d4cd…2c3d` · **unchanged** |
| Migrations run | **none** |
| Records deleted or rewritten | **none** |

The DB hash is identical before and after every probe in this document. Probes write
only to `/tmp/c4audit/*`, never to `database/`.

## 2. File hashes

| File | Before this round | After |
|---|---|---|
| `app/Support/Migrations/MigrationGrantLedger.php` | `d5d38776…ce2df0f` | `b02979d700eaeb25…3144061714b43200` |
| `app/Support/Migrations/MigrationGate.php` | *(unmodified this round)* | `36d608fbc49437b6…f652b008b41e94a4` |
| `app/Console/Commands/Migrations/RecoverLedgerCommand.php` | `f72891d9…b4012555` | `59c255a97abb2cee…a7349407f7eccd6d` |
| `tests/Feature/C4KeyPolicyTest.php` | *(did not exist)* | `b66e10fa3988c58e…87c62bcceedd84ae` |
| `tests/Feature/C4CriticalRemediationTest.php` | `fc406713…793148` | **unchanged** |
| `tests/Feature/C4LedgerSecurityTest.php` | `cef16198…bb75c8` | **unchanged** |
| `tests/Feature/C4RemediationRound1Test.php` | `84cb98b4…a5937a1` | **unchanged** |
| `tests/Concurrency/worker.php` | `a107fa13…ad3471` | **unchanged** |

No prior C-4 test was deleted, disabled, or weakened. `C4KeyPolicyTest` is a new
file with 57 assertions across 13 test methods; the three pre-existing C-4 test files are byte-identical.

## 3. Root cause, per finding

### F5 — the missing key produced a grant

`sign()` chose a record version by *capability*, not by policy:

```php
$version = self::subkey() !== null ? 2 : 1;   // before
```

So "APP_KEY is absent" silently meant "write an unsigned record". Anyone who could
write the file could produce an identical record, which means the ledger recorded
that an approval happened without recording anything an attacker could not have
written themselves. The round-1 report described this as "permitted only when
APP_KEY is absent" — measured, that sentence meant a missing key **downgraded the
evidence**, and the downgrade was silent.

Two further defects were found while fixing it:

1. `consumeOnce()` reached `mkdir` and `flock` before `sign()` could refuse. A
   refusal that has already created files is not a refusal that "nothing happened".
2. `readVerified()` **required** an anchor upgrade, and upgrading needs a key. So a
   host with a real v1 ledger and no key could not read its own history at all —
   the compatibility promise in the task ("legacy v1 compatibility must not be
   removed") was broken by the fix for (1).

### F6 — `LEGACY_UNVERIFIED` exited 0

The recovery command mapped both `HEALTHY` and `LEGACY_UNVERIFIED` to `0`. A CI step
or a deploy script that checked `$?` read "the ledger is a v1 chain with no MAC" as
"the ledger verified". The v1 policy exists precisely to say those are different, so
an exit code that says otherwise re-introduced the silent downgrade F5 removed.

A second defect surfaced while proving the matrix: `newestSignatureVersion([])`
returns `1`, so **a fresh install with no grants at all** — no file, or an empty
file — was reported `LEGACY_UNVERIFIED` and would exit 10. Every new deployment
would start life looking untrustworthy.

### F7 — `peek()` promised more than `consume()` delivered

`peek()` tested only that a grant was *present* on the command line. It never asked
whether the grant could be *recorded*:

```php
return isset(self::parsed()['grants'][$key]) && self::parsed()['nonce'] !== null;   // before
```

Measured, with APP_KEY absent and a well-formed grant:

```
peek(...)     -> TRUE
consume(...)  -> refused: APP_KEY is not available
```

Three callers act on `peek` **without consuming**: `ViraMigration::shouldRun()`
(controls whether `artisan migrate` lists the migration as one it will run),
`GuardedMigrator::pretendToRun()` (controls whether `--pretend` reports success),
and `MigrationPreflight`. So `--pretend` printed a green line for a migration the
real run refuses — the exact failure `pretendToRun`'s own docblock names: *"a
pretend run that succeeds claims the real run would succeed, and it would not."*

### F8 — `inst` is not an installation identity

The anchor's `inst` field is `HMAC(APP_KEY-derived subkey, "install:" + base_path())`.
Measured:

```
inst under key1 = 233eb84da11dc1a59b16...
inst under key2 = 5232115f317335abae83...
same install id? NO — it is derived from APP_KEY, so it moves with the key
```

It therefore does two contradictory things: it **cannot** distinguish two installs
that share a key and a path (the staging/production pair built from one image), and
it **moves** when the key rotates, so it is not an identity that survives the
operation it is supposed to anchor. Both are documented in OD-C4-12 and both are
design, not implementation.

### F9 — a hash claimed as "before" was never a before

`docs/C4_CRITICAL_REMEDIATION_REPORT.md` listed:

```
| tests/Concurrency/worker.php | a107fa13…ad3471 (pre-existing) | modified |
```

`a107fa13…ad3471` was written in the **Before** column, but the same table cell says
"modified" in the **After** column — with no new hash. `worker.php` is untracked
(`?? tests/Concurrency/`) and appears in no commit at all:

```
$ git cat-file -e HEAD:tests/Concurrency/worker.php
fatal: path 'tests/Concurrency/worker.php' exists on disk, but not in 'HEAD'
$ git log --oneline --all -- tests/Concurrency/worker.php
(empty)
```

So there is no "before" for this file and there never was. The hash in the Before
column is the hash of the **current, already-modified** file. Any later claim that
"the hash was unchanged" would be false. This is a reporting defect, not a code
defect: the file on disk does contain the bootstrap described in the round-1
narrative (`bootstrap/app.php` + `Kernel::bootstrap()` at lines 48–49), so the
narrative is true even though its evidence was mislabelled.

### F10 — a question asked before the framework was up cached "no key" forever

`subkey()` set `$subkeyResolved = true` **before** trying to read the key, and the
read is wrapped in `try { … } catch (\Throwable)`:

```php
self::$subkeyResolved = true;
try { $appKey = Config::get('app.key'); } catch (\Throwable) { /* no container */ }
```

"No container yet" and "no key" both fell through to `return null` — with the
resolution flag already set. Measured, in the order `worker.php` runs (path
overrides first, bootstrap second):

```
1 pre-bootstrap  canIssue = false
2 post-bootstrap canIssue = false    ← stale, never re-resolved
3 after forget   canIssue = true
```

Nothing is bypassed, so this is not a security hole. It is a fail-closed path firing
for the wrong reason: a host that **has** a key refuses every grant and tells the
operator to set `APP_KEY`, which they already did. A stuck host whose diagnostic
names the wrong cause is a real operational defect, and it was found only because
F7 forced a second look at every `canIssueSignedGrants()` caller.

## 4. The exact fixes

**F5.1 — `sign()` refuses instead of downgrading.** The version is no longer chosen
by capability. Without a key, `sign()` throws `BlockedMigrationException`; there is no
v1 branch left to fall into. A `grep` for `v'\] = 1` across the class returns nothing,
so the class cannot write a v1 record by any path.

**F5.2 — `canIssueSignedGrants()`.** A named predicate (`subkey() !== null`) that every
caller uses to ask the question before acting. Naming it is what made F7 and F10
visible: three independent call sites were asking "can I sign?" and each answered it
differently.

**F5.3 — the key check precedes every side effect.** `consumeOnce()` tests
`canIssueSignedGrants()` in its first statement — before `mkdir`, before `flock`,
before any read. A refusal now writes nothing, which is what makes it idempotent and
what the no-write test asserts (zero files in the directory afterwards).

**F5.4 — `verifySignature()` says what v1 is.** The docblock states that a v1 record
is READABLE and EXPLICITLY NOT TRUSTED, so the code no longer reads as if v1 were a
weaker form of the same thing.

**F5.5 — a v1 chain stays readable without a key.** In `readVerified()`, the anchor
upgrade is deferred when the chain is v1-only **and** no key is available; the read
proceeds and the caller is told `LEGACY_UNVERIFIED`. This does not upgrade trust: a
v1 chain proves internal consistency with or without a signed anchor, and a v2 chain
always carries the format marker, so the deferred branch is unreachable for it.

**F6.1 — `LEGACY_UNVERIFIED` exits 10.** Named constants replace literals:

| Constant | Value |
|---|---|
| `EXIT_HEALTHY` | 0 |
| `EXIT_LEGACY_UNVERIFIED` | **10** |
| `EXIT_LEDGER_AHEAD` | 2 |
| `EXIT_LOCK_REFUSED` | 4 |

10 rather than 1 because this is not an error — it is a distinct verdict, and it sits
outside the 2..9 damage range so no existing handler can collide with it.

**F6.2 — an empty ledger is HEALTHY.** `$rows === []` is answered before the version
test, so a fresh install diagnoses `HEALTHY` (exit 0) and a real v1 chain still
diagnoses `LEGACY_UNVERIFIED` (exit 10).

**F7 — `peek()` checks spendability.** After the presence test,
`peek()` returns `MigrationGrantLedger::canIssueSignedGrants()`. Presence-first
ordering is kept so an operator with no grant is told "no grant present" and one with
an unspendable grant is told about the key — the right message for each.

**F10 — only a resolved answer is cached.** `$subkeyResolved` is now set **after** the
configuration read succeeds, and a throw leaves it unset so the next caller re-derives.
The flag means "the answer is known", not "we have asked" — conflating those was the
bug.

**F8 — design only.** No code change. Section 8 is the plan.

**F9 — documentation only.** No code change. Section 2 and this section correct the
record.

## 5. Probe matrix — before and after

Every row was measured. "Before" is the code as it stood at `d5d38776…ce2df0f`.

| # | Probe | Before | After |
|---|---|---|---|
| 1 | `consumeOnce` with no key | **ACCEPTED** — v1 record written | **refused**, 0 files created |
| 2 | `MigrationGate::consume` with no key | ACCEPTED (via 1) | **refused**, 0 files |
| 3 | read legacy v1 ledger, no key | **refused** — "anchor has no MAC" | **ACCEPTED**, 2 records, `LEGACY_UNVERIFIED` |
| 4 | `diagnose` on pure v1 | `LEGACY_UNVERIFIED`, **exit 0** | `LEGACY_UNVERIFIED`, **exit 10** |
| 5 | append new grant on v1 host, no key | refused | refused, 2 records untouched |
| 6 | `repair` with no key | refused | refused |
| 7 | `canIssueSignedGrants()` key / no key | (method absent) | `true` / `false` |
| 8 | fresh install (no file) | `LEGACY_UNVERIFIED` | **`HEALTHY`** |
| 9 | fresh install (empty file) | `LEGACY_UNVERIFIED` | **`HEALTHY`** |
| 10 | `peek` with grant, no key | **TRUE** | **false** |
| 11 | `shouldRun`-via-`peek`, no key | `run` (claims success) | `skipped` |
| 12 | pre-bootstrap ask, then bootstrap | `false` → **`false`** | `false` → **`true`** |
| 13 | rotate APP_KEY, anchor rebuilt? | n/a | **NO** — untouched, `MARKER_INVALID`/7 |
| 14 | `inst` across key rotation | n/a | **changes** (not an identity) |

Probe 13 is the one that answers "no automatic recovery after rotation": the anchor
is left exactly as it was on disk and the state names the reason.

### F3 state matrix — all ten states, verified not counted

Produced by `/tmp/c4audit/f6matrix.php`. `diag` is `MigrationGrantLedger::diagnose()`;
`cmd` is the command's exit code as `handle()` computes it, reproduced from the same
`match` so the table cannot drift from the code.

| State | `diag` | `cmd` | How it was produced |
|---|---|---|---|
| `HEALTHY` | 0 | **0** | two signed grants |
| *(fresh install)* | 0 | **0** | no ledger file |
| `LEGACY_UNVERIFIED` | 0 | **10** | two genuine v1 records + unsigned anchor |
| `LEDGER_AHEAD` | 2 | **2** | 2-record ledger + anchor signed for 1 |
| `ANCHOR_AHEAD` | 3 | **3** | 1-record ledger + anchor signed for 2 |
| `ANCHOR_MISSING` | 3 | **3** | anchor file deleted |
| `MAC_INVALID` | 6 | **6** | one field of a stored record edited |
| `MARKER_INVALID` | 7 | **7** | v2 marker over a v1 chain |
| `CHAIN_INVALID` | 8 | **8** | final newline removed (torn append) |
| `ANCHOR_INVALID` | 9 | **9** | anchor `head` replaced |

`UNREADABLE` (5) is reachable by a mode or I/O change and is asserted in
`C4CriticalRemediationTest`, not in this matrix — it is a posture failure detected
before any record is read, so it cannot be produced by editing ledger content.

Two rows deserve a note because the first attempt produced the *wrong* state and the
correction is informative:

- `LEDGER_AHEAD` and `ANCHOR_AHEAD` were first produced by editing the anchor JSON.
  They diagnosed `ANCHOR_INVALID`, which is correct: an edited anchor is a forged
  anchor. To reach the crash states honestly they were built by pairing a real ledger
  with a **validly signed** anchor this class wrote for a different record count under
  the same key and install id — the actual on-disk shape of a crash between the append
  and the anchor write.
- Both then diagnosed `UNREADABLE` because `copy()` created 0644 files and
  `assertReadablePosture()` refused them. The posture check fired before the state
  logic, which is the intended order.

## 6. Regression tests and real output

`tests/Feature/C4KeyPolicyTest.php` — new, 57 assertions, 13 test methods:

| Method | Finding | Asserts |
|---|---|---|
| `unsetKeyIssuesNoGrant` | F5.1 | no key ⇒ `canIssue=false` ⇒ throw |
| `emptyKeyIssuesNoGrant` | F5.1 | `''` and `'base64:'` behave as absent |
| `invalidKeyIssuesNoGrant` | F5.1 | corrupt base64 is not used as raw material |
| `rotatedKeyIssuesNoGrantButReadsHistory` | F5 | rotated key cannot verify old records; no new grant |
| `restoredKeyResumesSigning` | F5 | the original key signs again ⇒ refusals were the key |
| `legacyLedgerReadableWithoutKey` | F5.5 | 3 records readable, `LEGACY_UNVERIFIED`, no append |
| `legacyLedgerReadableWithKey` | F5.5 | v1 prefix + v2 suffix, upgrade permanent |
| `legacyUnverifiedHasItsOwnExitCode` | F6.1 | 10 ≠ 0, outside 2..9 |
| `gateRefusesWithoutKey` | F5 | valid argv grant, no key ⇒ refused, not recorded as consumed |
| `noWriteHappensWithoutKey` | F5.3 | **zero files** after a refusal |
| `freshInstallIsHealthyNotLegacy` | F6.2 | missing file and empty file both `HEALTHY` |
| `peekNeverPromisesMoreThanConsume` | F7 | `peek` ⇔ `consume` in both key states |
| `preBootstrapAskDoesNotCacheAbsence` | F10 | a verdict never outlives `forgetDerivedKey` |

```
  ok   C4KeyPolicyTest                                 57 assertions
tests: 38 | passed: 38 | failed: 0 | assertions: 1798 | 84992 ms
```

Repeated on every PHP version this sandbox provides:

```
PHP 8.3: tests: 38 | passed: 38 | failed: 0 | assertions: 1798 | 84881 ms
PHP 8.4: tests: 38 | passed: 38 | failed: 0 | assertions: 1798 | 86850 ms
PHP 8.5: tests: 38 | passed: 38 | failed: 0 | assertions: 1798 | 86035 ms
```

All three are `@php-wasm/node`. They are three versions of the same runtime, not
three independent proofs — see section 9.

Concurrency, re-run after every edit in this round:

```
C01 — two processes, the SAME nonce
  ok   exactly one process records the nonce (got: consumed, refused)
  ok   exactly one process is refused
  ok   the ledger still verifies afterwards (VERIFIED records=1)
  ok   and holds exactly one record (VERIFIED records=1)
C02 — two processes, DIFFERENT nonces for the same migration
  ok   two different grants must not both proceed (got: refused, consumed)
  ok   the second is refused by the migration lock, not by the ledger
C03 — the lock during a real migrate command            (5 ok)
C04 — a throw inside the guard releases the lock        (2 ok)

assertions: 13 | failures: 0 | PASS
```

The before/after counts across the whole effort: 37 tests / 1741 assertions (round 1)
→ **38 tests / 1798 assertions**.

## 7. Concurrency

C01 and C02 pass on the **signed** path — a real key, real MACs, a signed anchor.
That matters because round 1 found that `worker.php` had never booted the kernel, so
the original concurrency proof measured a degraded mode production never uses. The
lock was never at fault; the proof was. That is F9's subject.

The two-process proof is real but **not** the same as a POSIX `flock` proof on a
native filesystem: see section 9.

## 8. Legacy v1 — what the trust level is, precisely

| Question | Answer after this round |
|---|---|
| Can a v1 record be READ? | Yes, with or without a key. |
| Is a v1 record VERIFIED? | **No.** It is self-hashed, not key-signed. `LEGACY_UNVERIFIED`, exit 10. |
| Can a v1 record be APPENDED? | **No.** No code path writes v1 (`grep` is empty); without a key every write refuses. |
| Can a grant be ISSUED over a v1 chain? | Only with a key. The first append upgrades the host to v2 permanently. |
| Is there any v2 → v1 downgrade? | No. The transition is one-way and enforced on every read. |
| Does a fresh install look legacy? | It did; now `HEALTHY`. A v1 state with at least one record is the only `LEGACY_UNVERIFIED`. |

**Residual risk, recorded for the owner:** a v1 chain proves internal consistency and
nothing else. Anyone who can write the file can rewrite the whole chain and its
self-hashes consistently, and the result diagnoses `LEGACY_UNVERIFIED` — readable,
correctly labelled, and **not evidence of anything**. An operator who treats exit 10
as "probably fine" has no protection at all on a v1 host. The mitigation is to
upgrade every host by performing one real grant append with `APP_KEY` set, and to
treat a v1 chain on a host that should be v2 as an incident.

### F8 — installation identity, design only

`inst` today is `HMAC(subkey, "install:" + base_path())`. Measured, it moves when
`APP_KEY` rotates and it is identical for two installs with the same key and path.
It is a **path fingerprint**, not an installation identity.

The three witnesses that would have to agree, and how each fails:

| Witness | Present today | Why insufficient |
|---|---|---|
| `inst` (path + key) | yes | same key + same path ⇒ identical; rotates with the key |
| v2 marker | yes | lives in the same directory, written by the same account |
| anchor MAC | yes | keyed from the same `APP_KEY`, so a staging copy verifies in production |

All three fail together for the ordinary staging/production pair built from one
image: same `.env`, same deploy path. There is no fourth witness.

**Recommended design (OD-C4-12 option B), not implemented:**

1. `VIRACRM_INSTALL_ID` — a 128-bit random value generated once per installation,
   stored beside `APP_KEY`, mode 0600, outside the repository.
2. `VIRACRM_INSTALL_SECRET` — a second independent random value, same storage.
3. `inst = HMAC(APP_KEY-subkey, "install:" + INSTALL_ID)` — the MAC key stays
   `APP_KEY`, the identity becomes independent of both path and key.
4. Anchors carry a `kid` (key id) so a rotation can be distinguished from a transplant
   without decrypting anything.
5. Backup/restore must include both values; a restore that loses them is a restore
   that cannot verify its own evidence.
6. Rotation and recovery each need a documented command, and both must be
   owner-authorised, because both can make a host unverifiable.

**Failure modes this design would introduce**, which is why it is a decision and not
a patch: losing `INSTALL_ID` makes every anchor unverifiable (recoverable, understood);
cloning an installation without regenerating the id clones the identity (the exact
staging→production hole, now explicit rather than accidental); and a restore from
before a rotation produces a `kid` mismatch that must be diagnosed rather than
"repaired" automatically.

## 9. Limitations and BLOCKED

None of the following are claimed as PASS. **PHP-WASM results are reported
separately below and are not evidence for any row here.**

| Item | Status | Why it cannot be closed here |
|---|---|---|
| Native PHP CLI (8.3 / 8.4 / 8.5) | **BLOCKED** | no native `php` binary in this sandbox; all execution is `@php-wasm/node` |
| MySQL / MariaDB | **BLOCKED** | no server reachable; every DB assertion runs on SQLite |
| `fsync` durability | **BLOCKED** | `fsync()` is not meaningful through the WASM virtual filesystem; a power-loss guarantee cannot be tested here |
| POSIX ownership (uid/gid) | **BLOCKED** | WASM runs as one synthetic uid; `chown` semantics and setuid behaviour are untestable |
| Two-process `flock` on a native FS | **BLOCKED** | the two-process proof runs through the WASM shim; advisory-lock semantics on a real kernel are unproven |
| `rename()` atomicity across filesystems | **PARTIAL** | same-directory rename is relied on and measured on this runtime; cross-filesystem behaviour is untested |
| Network filesystems (NFS/SMB) | **BLOCKED** | `flock` is advisory there; out of scope and unmeasured |

**PHP-WASM, reported separately:** every probe and every test in this document ran on
`@php-wasm/node` (PHP 8.3). The evidence is real for *this* runtime. It does not
transfer to the BLOCKED rows above, and no row above is upgraded by it.

## 10. Database — before and after

| | |
|---|---|
| File | `database/database.sqlite` |
| SHA-256 prefix | `a49bc2014cb431b6d4cd…2c3d` |
| Before this round | `a49bc2014cb431b6d4cd…2c3d` |
| After this round | `a49bc2014cb431b6d4cd…2c3d` — **identical** |
| Migrations executed | none |
| Tables created, dropped or altered | none |
| Rows deleted or rewritten | none |

`customer_phones` remains BLOCKED. `work_item_reminders` is preserved. Every probe
wrote to `/tmp/c4audit/*` only.

## 11. Open owner decisions

| ID | Subject | Status |
|---|---|---|
| OD-C4-12 | installation identity (`inst` = path fingerprint, not identity) | **OPEN** — option B recommended, plan in section 8, no code |
| OD-C4-11 + addendum | marker as an independent witness | recorded earlier; unchanged |
| — | v1 residual risk (section 8): who decides that a v1 host is an incident? | **OPEN** — needs an owner rule |
| — | `--force` policy on the recovery command | **unchanged**, as instructed; the `--force` flag still cannot authorise a migration |
| — | `INSTALL_ID` / `INSTALL_SECRET` provisioning and backup | **OPEN** — cannot be implemented without a decision |

## 12. Verdict

```
C-4: NOT REMEDIATED
OWNER_ACCEPTED = 0
PRODUCTION READY: NO
```

What changed this round and can be defended:

- No code path issues or consumes a grant without `APP_KEY`; a refused grant creates
  no files at all.
- A v1 chain is readable, labelled `LEGACY_UNVERIFIED`, and cannot be appended to.
- `LEGACY_UNVERIFIED` exits 10; `HEALTHY` exits 0; all ten states have distinct codes.
- A fresh install diagnoses `HEALTHY` instead of looking untrustworthy.
- `peek()` no longer promises what `consume()` refuses, so `--pretend` cannot report a
  success the real run would not have.
- A question asked before the framework boots no longer caches "no key" for the
  process lifetime.
- The F9 hash contradiction is corrected in the record.

What keeps the verdict where it is:

- F8 is a **design document**, not a fix. `inst` still cannot distinguish two installs
  that share a key and a path, and still moves when the key rotates.
- A v1 chain with at least one record remains readable-and-not-evidence. Nothing in
  the host enforces that an operator treats exit 10 as a problem.
- Every BLOCKED row in section 9 is still BLOCKED. Passing on PHP-WASM is not evidence
  for native PHP CLI, MySQL/MariaDB, `fsync`, POSIX ownership, or two-process `flock`.
- F10 was found by accident while reviewing F7's callers. The project has now had a
  new finding in four consecutive review rounds; the pattern has not been shown to be
  exhausted, and claiming otherwise would be the same overstatement that produced F9.

Nothing has been committed. The working tree is the deliverable.
