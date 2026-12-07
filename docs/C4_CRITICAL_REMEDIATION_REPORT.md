# C-4 CRITICAL SECURITY REMEDIATION — REPORT

**Status: NOT REMEDIATED.** Four Blocking findings from `C4_FINAL_SECURITY_CLOSURE_AUDIT`
were fixed and proved behaviourally, but C-4 as a whole is **not closeable**: five
capabilities remain BLOCKED (native PHP CLI, MySQL/MariaDB, fsync/crash durability,
POSIX ownership, native two-process concurrency), four owner decisions are still
OPEN, and one new limitation was found while fixing F4 and is recorded rather than
papered over.

`OWNER_ACCEPTED = 0`. No option was chosen on the owner's behalf.

---

## 1. Baseline and HEAD

| Item | Before | After |
|---|---|---|
| HEAD | `dffbf771063c3164ce7614d80ac3ff3692c7f05f` | unchanged |
| Branch | `arena/3b43de84-viracrm` | unchanged |
| Working tree | 28 entries (13 M, 15 ??) | 29 entries (one new test file) |
| Operational DB sha256 | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` | **identical** |
| `audit_logs` rows | 1 — `240-20261205T083939Z` (id 1) | **identical** |

No commit, push, merge or deploy was performed. No migration ran against the
operational database. `customer_phones` remains BLOCKED; `work_item_reminders` is
untouched.

### File hashes

**Correction (F9).** This table originally listed `tests/Concurrency/worker.php` as
`a107fa13…ad3471` in the *Before* column and "modified" in the *After* column. Both
cannot be true, and neither was: the file is untracked (`?? tests/Concurrency/`) and
appears in no commit, so it has no baseline to compare against. `a107fa13…ad3471` is
the hash of the **current** file. Any later claim that this hash was "unchanged" would
be false. The narrative below — that `worker.php` was changed to boot the kernel — is
accurate; only its evidence was mislabelled. See `docs/C4_FINAL_GAP_REVIEW.md` §3, F9.


| File | Before | After |
|---|---|---|
| `app/Support/Migrations/MigrationGrantLedger.php` | `49f9421d…fb64e6` | `d5d38776…ce2df0f` |
| `app/Console/Commands/Migrations/RecoverLedgerCommand.php` | `2ac4cfea…d45fc9` | `f72891d9…b4012555` |
| `tests/Concurrency/worker.php` | *(no baseline — file is untracked)* | `a107fa13…ad3471` |
| `tests/Concurrency/run.mjs` | `db61433e…a83c9a` | `b0148850…6416f` |
| `tests/Feature/C4CriticalRemediationTest.php` | (new) | `fc406713…793148` |
| `tests/Feature/C4LedgerSecurityTest.php` | (untracked, modified) | `cef16198…bb75c8` |
| `tests/Feature/C4RemediationRound1Test.php` | `c343fe5f…67ce6b8` | `84cb98b4…a5937a1` |
| `tests/Concurrency/recovery.php` | `dca12bd4…a57636` | unchanged |

`MigrationGate.php`, `MigrationLock.php`, `MigrationAudit.php` were **not modified**.

---

## 2. Root cause of each finding

### F1 — the marker was tested with `is_file()`, so it was never a witness

`v2MarkerExists()` returned `is_file($markerPath)`. `is_file()` **follows symlinks**:

| entry at the marker path | `is_file()` | old verdict |
|---|---|---|
| dangling symlink | `false` | "no marker" ← the bypass |
| symlink to a real file | `true` | "marker present", never inspected |
| directory | `false` | "no marker" |
| empty file | `true` | "marker present" |

The old `writeV2Marker()` began with `if (is_file($path)) { return; }`, which
returned **before** `refuseSymlink()` — so that check was dead code on exactly the
inputs it existed for.

Consequence, measured: replace the marker with a dangling symlink, downgrade the
newest record to v1, drop `sig` from the anchor → **ACCEPTED**. No file was deleted;
the original inode and mtime of the marker's directory were untouched.

### F2 — the marker only raised a *lower bound*, never a *floor*

`readVerified()` compared `newestSignatureVersion(rows)` against the **anchor's**
`sig`. Both files are writable by the same attacker, so the comparison was between
two numbers the attacker controlled.

The proved attack:

1. spend a grant `NONCE-2`;
2. spend a second, unrelated grant (the "decoy") so the ledger is non-empty;
3. delete the record that spent `NONCE-2`;
4. rewrite the decoy as `seq 1` with a plain v1 hash;
5. rewrite the anchor to `{count: 1, head: <decoy>, sig: 1}`;
6. spend `NONCE-2` again.

Before the fix: step 5 was **ACCEPTED** and step 6 **spent the grant twice**. The
missing fact was the marker: it is written once, it is signed, and it says *this
host has produced a key-signed record*. On such a host a chain ending in v1 is
impossible, and `sig: 1` is a lie — regardless of what the anchor says, because the
marker is the independent witness.

### F3 — `diagnose()` counted lines and called that a diagnosis

It never called the verifier. `records` was a line count and the only input was the
count comparison. Measured before:

| real state | `diagnose` | command output |
|---|---|---|
| newest record MAC broken | `ok` | **exit 0**, "Nothing to repair" |
| torn append (partial line) | `anchor-ahead` → "a record has been REMOVED" | wrong action named |
| forged v1 record appended | `ok` | exit 0 |
| ledger truncated to 0 | `anchor-ahead` | wrong action named |

`--force` on a broken MAC exited **0** and told the operator everything was fine,
while every migration was refusing to run. Fail-closed, but **fail-silent** — the
worst combination for an evidence file.

### F4 — the anchor was a copy, not a witness

`writeAnchor()` serialised `count`, `head`, `ts`, `sig` — **no MAC**. Anyone who
could rewrite the ledger could rewrite the anchor to match:

- truncate the newest record and rebuild the anchor consistently → **ACCEPTED**;
- delete a decoy-free record, keep one, rebuild the anchor → **ACCEPTED**, and the
  deleted grant's nonce became spendable.

The first design of the fix made this **worse**: it treated any anchor without a
`fmt` field as "pre-remediation" and **re-signed it from the ledger**. An attacker
who deleted `fmt` and `mac` got the code to produce a valid MAC over their own
`count` and `head`. Measured during this work: ACCEPTED. The final design requires
an independent witness (the marker) before any upgrade is allowed.

---

## 3. The fix, per finding

### F1 — `markerState()`, lstat-first

`v2MarkerExists()` is replaced as the *decision* by `markerState()`, which returns
one of `MARKER_ABSENT` / `MARKER_LEGACY` / `MARKER_SIGNED`, and **throws** for every
other state. The order is the fix: `is_link()` → `file_exists()` → `is_dir()` →
`is_file()` → read → parse. Nothing follows a link, ever.

`v2MarkerExists()` survives as a *predicate* for the guards, and throws nothing: an
unreadable or tampered marker counts as **present**, which makes every guard
strictly more suspicious. Returning `false` there would be fail-open.

The marker path stays derived from the ledger path only — `dirname(ledger) .
'/migration-grants.v2'` — with no `useMarkerPath()`, so test and production
evidence cannot be mixed by overriding one path and not the other.

The marker's own integrity is now checked on **every read** (`readVerified` calls
`markerState()`), not only on append. `diagnose` calls it too. Creation is
`'xb'` (O_CREAT|O_EXCL) plus `restrictToOwner`; a legacy marker is upgraded once by
staged rename, never truncated in place.

### F2 — the marker sets a floor, and the version transition is one-way

Two independent rules, in `readVerified()` and `verifyChainText()` respectively:

1. **Marker floor.** When a marker is present, an empty ledger is refused, a chain
   whose newest record is below v2 is refused, and an anchor claiming `sig < 2` is
   refused. These are checked *against the marker*, not against the anchor.
2. **One-way transition.** While walking the chain, once a v2 record has been seen,
   any later record with `v < 2` is refused. A v1 record carries no MAC and is
   forgeable by anyone who can write the file, so on an honest host one can never
   appear after a signed record. This is what rejects a *self-consistent* injected
   v1 record — every individual record in that chain verifies; only the transition
   rejects it.

Additionally: sequence must be contiguous, `prev` must chain, and the trailing
newline is mandatory (a torn append is damage, not data).

**Not done:** `max(2)` alone. It was rejected because it proves nothing about
ordering, nonce reuse or a self-consistent injected chain — and the fixtures above
show exactly those cases passing such a check.

### F3 — `diagnose()` runs the real verifier

It now calls `assertReadablePosture()`, `markerState()`, `verifyChainText()`,
`readAnchor()` and the version checks, and returns one of ten states, each with its
own exit code:

| state | exit | meaning |
|---|---|---|
| `HEALTHY` | 0 | chain + MAC + signed anchor + marker all agree |
| `LEGACY_UNVERIFIED` | 0 | pure v1 chain: readable, **explicitly not verified** |
| `LEDGER_AHEAD` | 2 | the only repairable state |
| `ANCHOR_AHEAD` | 3 | a record was removed |
| `ANCHOR_MISSING` | 3 | the witness is gone |
| `UNREADABLE` | 5 | mode / I/O |
| `MAC_INVALID` | 6 | a record was edited or forged |
| `MARKER_INVALID` | 7 | the witness is a link/directory/empty/corrupt/foreign |
| `CHAIN_INVALID` | 8 | sequence, chain, torn write, version regression |
| `ANCHOR_INVALID` | 9 | anchor corrupt, unsigned-when-signed, MAC wrong, foreign |

A torn append is reported as `CHAIN_INVALID` with a message that says *interrupted
append*, not `ANCHOR_AHEAD` with "a record was REMOVED". `repair` is allowed only
from `LEDGER_AHEAD`; every other state is refused **even with `--force`**, because
advancing the anchor over a chain that does not verify would launder the damage
into a signed witness.

The command's `--force` semantics were **not** changed — that is OD-C4-10, an owner
decision. What changed is that `--force` no longer has any path to turn `MAC_INVALID`,
`MARKER_INVALID` or `CHAIN_INVALID` into a healthy state.

### F4 — the anchor is signed over every decision-bearing field

```
fmt:3, inst:<install id>, count, head, ts, sig, mac
mac = HMAC-SHA256(canonical(fmt,inst,count,head,sig), anchor-subkey)
```

- Domain separation: the anchor uses `vira:migration-ledger:anchor:v3`, the marker
  uses `vira:migration-ledger:marker:v3`, records keep `vira:migration-ledger:v2`.
  Three keys from one root; a record MAC cannot be lifted into the anchor and vice
  versa.
- `ts` is **excluded** from the MAC: no decision reads it, and including it would
  make anchors written under clock skew unverifiable for no security gain.
- No key material is persisted: `subkey()` derives in memory only. Verified by
  scanning the ledger, anchor, marker and every log file for five encodings of the
  key — none appear.
- `APP_KEY` missing or rotated ⇒ the anchor cannot be verified ⇒ **refused**.
  Restoring the key restores verification, which is what proves the refusals were
  the key and not the file.
- An unsigned anchor is upgraded **only** when no marker exists. With a marker
  present, an anchor without `fmt`/`mac` is a *stripped* anchor and is refused.
  The upgrade writes the marker when the chain is v2, so the state cannot be
  re-entered.

---

## 4. Probe matrix — before and after

All probes run under php-wasm 8.3 with `DB_CONNECTION=sqlite` and a scratch
`DB_DATABASE` under `/tmp`. Nothing touched the operational database.

| # | Probe | Before | After |
|---|---|---|---|
| F1.1 | marker → **dangling symlink**, then v2→v1 downgrade | **ACCEPTED** | refused |
| F1.2 | marker → symlink to a real file | not inspected | refused |
| F1.3 | marker → **directory** | treated as absent | refused |
| F1.4 | marker **empty** | treated as present, never parsed | refused |
| F1.5 | marker **corrupt** | treated as present, never parsed | refused |
| F1.6 | marker replaced **between two reads** | not detected | refused |
| F1.7 | legacy marker (`v2`) | accepted, never upgraded | accepted **and upgraded once** |
| F1.8 | marker absent + v1 ledger | ACCEPTED | ACCEPTED (`LEGACY_UNVERIFIED`) |
| F1.9 | marker absent + v2 ledger | ACCEPTED | ACCEPTED (`HEALTHY`) |
| F1.10 | marker present + v1 ledger | **ACCEPTED** (with `sig: 1`) | refused |
| F1.11 | marker present + v2 ledger | ACCEPTED | ACCEPTED (`HEALTHY`) |
| F2.1 | delete spending record + decoy + `sig: 1` | **ACCEPTED** | refused |
| F2.2 | replay the spent nonce after F2.1 | **ACCEPTED — SPENT TWICE** | refused |
| F2.3 | v1 record appended after a v2 record | **ACCEPTED** | refused |
| F2.4 | second consumption of the same nonce | refused | refused |
| F3.1 | diagnose on a healthy chain | `ok`, exit 0 | `HEALTHY`, exit 0 |
| F3.2 | diagnose on a **broken MAC** | **`ok`, exit 0** | `MAC_INVALID`, exit 6 |
| F3.3 | diagnose on a **torn write** | `anchor-ahead` | `CHAIN_INVALID`, exit 8 |
| F3.4 | diagnose on a **forged v1 record** | `ok` | `MAC_INVALID`/`CHAIN_INVALID` |
| F3.5 | diagnose on **anchor-ahead** | `anchor-ahead`, exit 3 | `ANCHOR_AHEAD`, exit 3 |
| F3.6 | diagnose on **ledger-ahead** | `ledger-ahead`, exit 2 | `LEDGER_AHEAD`, exit 2 |
| F3.7 | diagnose on a **dangling marker** | `ok` | `MARKER_INVALID`, exit 7 |
| F3.8 | diagnose on an **edited anchor** | `anchor-ahead`/`ok` | `ANCHOR_INVALID`, exit 9 |
| F3.9 | `--force` on a broken MAC | **exit 0**, "Nothing to repair" | exit 6, refused |
| F4.1 | anchor rebuilt with **no MAC** | **ACCEPTED**, then self-signed | refused |
| F4.2 | anchor `count` edited, old MAC kept | **ACCEPTED** | refused (`ANCHOR_INVALID`) |
| F4.3 | anchor `head` edited | refused (count/head check) | refused |
| F4.4 | anchor `sig` edited | accepted in the `sig: 1` case | refused |
| F4.5 | **strip `fmt`+`mac`+`inst`** on a v2 host | **ACCEPTED** (re-signed by the code) | refused |
| F4.6 | anchor from a **different installation id** | n/a | refused |
| F4.7 | anchor from a **same key + same path** install | n/a | **ACCEPTED — KNOWN LIMIT, OD-C4-12** |
| F4.8 | `APP_KEY` removed | refused (records) | refused (records **and** anchor) |
| F4.9 | `APP_KEY` rotated | refused | refused |
| F4.10 | original key restored | ACCEPTED | ACCEPTED |
| F4.11 | crash between append and anchor write | `LEDGER_AHEAD` | `LEDGER_AHEAD`, repaired 2→3 |
| F4.12 | key material on disk (5 encodings) | none | **none** |

F4.7 is the honest gap. It is a *new* limitation created by the F4 fix's own
mechanism (`inst` derives from `base_path()`), it is asserted as a KNOWN LIMIT in
the suite so it cannot be mistaken for coverage, and it is recorded as **OD-C4-12**.

---

## 5. Regression tests and real output

New permanent suite: `tests/Feature/C4CriticalRemediationTest.php` — 14 methods,
**71 assertions**, one per probe above, each reproducing the attack rather than a
proxy for it.

Every pre-existing C-4 test was kept. Three were **changed**, and each change makes
the assertion stronger or corrects a fixture that the fix invalidated:

| Test | Change | Why it is not a weakening |
|---|---|---|
| `C4LedgerSecurityTest::T-C4-L05` | asserted "delete ledger+anchor = fresh install"; now asserts that is **refused**, and narrows the known limit to all three files | asserts *more* refusals than before |
| `C4LedgerSecurityTest::T-C4-L28/29/30` | fixtures lower the anchor by hand; now use `simulateInterruptedAnchorForTests()` | a hand-edited anchor is now a *different* state (`ANCHOR_INVALID`); the fixture must produce the real interrupted-write state or the test would pass for the wrong reason |
| `C4RemediationRound1Test::R3` | `'anchor-missing'` → `'ANCHOR_MISSING'` + asserts exit 3 | same assertion, plus one more |

No assertion was deleted, weakened or skipped to make anything green.

```
tests/Feature (32 tests)
  ok   C4CriticalRemediationTest     71 assertions
  ok   C4LedgerSecurityTest          55 assertions
  ok   C4RemediationRound1Test       39 assertions
  ...
tests: 32 | passed: 32 | failed: 0 | assertions: 1528
```

Full suite, all three interpreters:

```
PHP 8.3   tests: 37 | passed: 37 | failed: 0 | assertions: 1741 | 81963 ms | exit=0
PHP 8.4   tests: 37 | passed: 37 | failed: 0 | assertions: 1741 | 83940 ms | exit=0
PHP 8.5   tests: 37 | passed: 37 | failed: 0 | assertions: 1741 | 83158 ms | exit=0
```

---

## 6. Concurrency results

### Lock and single-consumption — `tests/Concurrency/run.mjs`

```
C01 — two processes, the SAME nonce
  ok   exactly one process records the nonce (got: refused, consumed)
  ok   exactly one process is refused
  ok   the ledger still verifies afterwards (VERIFIED records=1)
  ok   and holds exactly one record (VERIFIED records=1)

C02 — two processes, DIFFERENT nonces for the same migration
  ok   two different grants must not both proceed (got: consumed, refused)
  ok   the second is refused by the migration lock, not by the ledger

C03 — the lock during a real migrate command            (5 ok)
C04 — a throw inside the guard releases the lock        (2 ok)

assertions: 13 | failures: 0 | PASS
```

**This run exposed a real defect in the test harness, now fixed.** `worker.php`
never booted the application, so it ran with no container, hence no `APP_KEY`, hence
v1 records and an unsigned anchor. The concurrency proof was measuring a degraded
mode production never uses. Since F4 an anchor cannot be written without a key, so
the shortcut failed loudly instead of silently: `consumeOnce` appended the record,
then refused to write the anchor, leaving a permanently `LEDGER_AHEAD` ledger.
`worker.php` now boots the kernel, exactly as a real `artisan migrate` does, and
C01/C02 pass **on the signed path** with a real key and a real MAC. The lock itself
was never at fault; the proof was.

### Recovery under concurrency — `tests/Concurrency/recovery-run.mjs`

```
R13 — two recoveries at the same moment      exits: 0, 0
  ok   both exits are 0 (nothing left to do) or 4 (lock refused)
  ok   at most one is refused by the lock
  ok   the anchor ends at 3, not 4 or 2 (got 3)

R14 — recovery while a migration holds the lock
  ok   recovery is refused by the lock while a migration runs (exit 4)
  ok   after the migration is done the recovery proceeds (exit 0)

assertions: 6 | failures: 0 | PASS
```

**Known weakness in R13, unchanged and still recorded:** both processes exiting `0`
is tolerated, because the fixture's ledger is v1 and after the first repair the
second finds nothing to do. Neither "the anchor advanced exactly once" nor "only one
process wrote" is *proved* by that pair of assertions. The `anchor.count == 3` check
is a value, not a write count. A stronger fixture would use a v2 chain and count
anchor writes; it is not added here because it would mask whether the fix under test
is what makes it pass. Reported as a gap, not as coverage.

---

## 7. Legacy v1 policy

| Question | Answer |
|---|---|
| Is v1 still accepted for reading? | **Yes**, as `LEGACY_UNVERIFIED` — with its own state, its own message, and an explicit statement that no MAC exists and nothing was verified. It is never reported as `HEALTHY`. |
| May grants be issued as v1? | **Only** when `APP_KEY` is absent. That is a degraded mode, recorded in the record itself as `v: 1`. |
| When does the transition happen? | On the first append with a key present. `sign()` emits v2, the marker is written **before** the record, the anchor records `max(anchorSig, 2)`. |
| Is v1 refused after the transition? | **Yes.** Any v1 record after a v2 record is refused by the chain walk, and the marker's floor refuses a chain whose newest record is below v2. |
| Is there any v2 → v1 downgrade path left? | **No.** Three independent checks: the chain transition rule, the marker floor on the ledger, and the marker floor on the anchor's `sig`. |

**Residual risk, for the owner:** a host that has *only ever* written v1 records has
no marker, and its anchor is therefore re-signable by anyone who can write it. This
is asserted as a documented limit in `f4LegacyAnchorUpgradesOnce`. The first signed
append closes it permanently. Whether a v1-only host should be forced to transition
at deploy time (rather than on the next append) is a policy question for the owner.

---

## 8. Environment limits and BLOCKED items

| Capability | Status | Evidence |
|---|---|---|
| **Native PHP CLI** | **BLOCKED** | Only php-wasm is available. Every result above is php-wasm 8.3/8.4/8.5. |
| **MySQL / MariaDB** | **BLOCKED** | SQLite only. |
| **fsync / crash durability** | **BLOCKED** | php-wasm gives no real durability guarantee. The *state* a crash leaves is tested (`LEDGER_AHEAD`, repaired); the *physical* write ordering is not. |
| **POSIX ownership** | **BLOCKED** | `posix_getuid` absent; `chown()` returns `true` and changes nothing (measured: uid unchanged). Mode is enforced and verified; ownership is not checked at all — there is no `fileowner()` comparison in the class. |
| **Two-process native concurrency** | **BLOCKED** | Concurrency is proven with two Node processes each hosting a php-wasm runtime, not two native PHP processes. |
| **`umask` semantics** | **BLOCKED / bypassed** | `umask` is ignored under php-wasm (`fopen` under 0077 yields 0666). Mitigated by staged create + `rename`, which does not rely on it. |
| **`is_link` → `fopen` TOCTOU** | **OPEN (OD-C4-09)** | No `O_NOFOLLOW` in PHP userland. Mitigated by directory mode; documented, not claimed. |

None of these is reported as PASS anywhere in this document.

---

## 9. Database status

| Check | Result |
|---|---|
| `database/database.sqlite` sha256 before | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` |
| sha256 after | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` |
| `audit_logs` count | 1 → 1 |
| `audit_logs` id 1 | `migration.ledger_anchor_repaired`, `240-20261205T083939Z` — unchanged |
| Migrations run | **none** |
| DELETE / UPDATE / restore | **none** |

Every test and probe ran with an explicit `DB_CONNECTION=sqlite` and a scratch
`DB_DATABASE` under `/tmp`. No default path was ever used.

---

## 10. Open owner decisions

| ID | Question | Recommended (technical only) |
|---|---|---|
| **OD-C4-10** | What approval should `vira:migration-ledger-recover --force` require? A: as-is / B: typed confirmation / C: recorded `MigrationGate` grant / D: two operators | **C** — the only option shaped like the rest of C-4. **Unchanged from the audit: no selection made.** |
| **OD-C4-12** | *(new)* An anchor transplanted from an installation sharing the key **and** path verifies. A: leave as-is / B: per-install secret / C: machine-derived id | **B** — its failure mode is a lost secret (recoverable), not identity drift (silent). |
| **OD-C4-08** | POSIX ownership control | Blocked pending a native CLI + POSIX host |
| **OD-C4-09** | `is_link` → `fopen` race | Unfixable from userland; directory mode is the mitigation |
| **OD-C4-01..07, 11** | as recorded in `docs/OPEN_DECISIONS.md` | — |

Also open, from §7: whether a v1-only host must transition at deploy time rather
than waiting for its next append.

---

## 11. Final status of C-4

**NOT REMEDIATED.**

The four Blocking findings are fixed, and each is proved by a permanent,
reproducible test that fails on the pre-fix code:

| Finding | Fixed | Proved by |
|---|---|---|
| F1 marker bypass | **yes** | `f1MarkerIsWitnessNotIsFile`, `f1MarkerStateMatrix`, `f1MarkerReplacedBetweenCheckAndUse` |
| F2 grant replay | **yes** | `f2ReplayAfterDeletionAndSigReset`, `f2V1AfterV2IsRefused`, `f2GrantConsumedExactlyOnce` |
| F3 blind diagnose | **yes** | `f3DiagnoseStatesAndExitCodes`, `f3DiagnoseNeverExitsZeroOnDamage`, `f3RecoveryCannotLaunderDamage` |
| F4 unauthenticated anchor | **yes, with one recorded limit** | `f4AnchorMacOnEveryField`, `f4AnchorFromAnotherInstallation`, `f4MissingKeyAndRotation`, `f4LegacyAnchorUpgradesOnce`, `f4CrashBetweenAppendAndAnchor` |

C-4 cannot be declared closed, and this is not a formality:

1. five capabilities remain BLOCKED — no equivalent native test exists for any of
   them, and WASM results do not substitute;
2. OD-C4-10 and the new OD-C4-12 need an owner decision;
3. F4 added a limitation (OD-C4-12) rather than only removing one;
4. threat E — deleting all three witnesses — is unchanged and undefended.

`OWNER_ACCEPTED = 0`. This is not `PRODUCTION READY`.
