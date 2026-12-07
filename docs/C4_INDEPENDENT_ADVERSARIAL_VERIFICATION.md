# C-4 INDEPENDENT ADVERSARIAL VERIFICATION

**Verdict: `NOT REMEDIATED` · `OWNER_ACCEPTED=0` · `PRODUCTION READY: NO`**

Independent re-verification of F5, F6, F6.2, F7, F9, F10 plus F8 (design) and F11
(newly found). Nothing here relies on re-running the project's own suite: every
claim is attached to a probe executed in its own OS process, through the real
artisan kernel where a command exists, with the real process exit code recorded.

**Two new defects were found during this verification (F11).** One is a security
regression introduced by the F6.2 fix; the other is a two-sources-of-truth bug in
the diagnosis contract. Both are documented in section 5 and neither is fixed —
this round is read-only.

---

## 1. Baseline

| | |
|---|---|
| Branch | `arena/3b43de84-viracrm` |
| HEAD | `dffbf771063c3164ce7614d80ac3ff3692c7f05f` |
| HEAD after this round | `dffbf771063c3164ce7614d80ac3ff3692c7f05f` — **unchanged** |
| Commits made | **none** |
| Anything staged | **none** (`git diff --cached` is empty) |
| Files changed by this round | **none** in `app/`, `tests/`, `database/`. Two documents added under `docs/`. |
| PHP runtime | `@php-wasm/node` 8.3 (also verified 8.4, 8.5 — section 9) |

This round added exactly two files, both documentation:

- `docs/C4_INDEPENDENT_ADVERSARIAL_VERIFICATION.md` (this document)
- `docs/adr/ADR-C4-13-installation-identity.md` (the F8 deliverable)

No application code, no test, and no migration was touched.

## 2. Git evidence

### 2.1 `git diff --name-status` — tracked, modified before this round

```
M  .gitignore
M  app/Providers/AppServiceProvider.php
M  database/migrations/2026_01_01_001200_add_organization_dimensions_to_employees.php
M  database/migrations/2026_04_01_000100_create_customer_phones_table.php
M  docs/OPEN_DECISIONS.md
M  docs/tools/php-cli.mjs
M  resources/views/work-items/show.blade.php
M  tests/support/DatabaseHarness.php
M  tools/checks/lib/flow-harness.mjs
M  tools/checks/make-test-db.php
M  tools/checks/migration-probe.php
M  tools/checks/query-performance.php
M  tools/migrate.php
```

None of these were modified in this round. They carry the F1–F4 and F5–F10 work.

### 2.2 `git status --short` — untracked

```
?? app/Console/Commands/Migrations/
?? app/Support/Migrations/
?? docs/C4_CRITICAL_REMEDIATION_REPORT.md
?? docs/C4_FINAL_GAP_REVIEW.md
?? docs/C4_FINAL_VERIFICATION.md
?? docs/C4_POST_FIX_VERIFICATION.md
?? docs/C4_SECURITY_REMEDIATION_ROUND1.md
?? tests/Concurrency/
?? tests/Feature/C4CommandWiringTest.php
?? tests/Feature/C4CriticalRemediationTest.php
?? tests/Feature/C4KeyPolicyTest.php
?? tests/Feature/C4LedgerSecurityTest.php
?? tests/Feature/C4ManifestScenarioTest.php
?? tests/Feature/C4MigrationCycleTest.php
?? tests/Feature/C4MigrationGuardTest.php
?? tests/Feature/C4PreflightTargetsTest.php
?? tests/Feature/C4RemediationRound1Test.php
?? tests/Feature/WorkItemDetailHttpTest.php
?? tools/checks/migration-policy.php
```

The entire C-4 implementation is untracked — it has never been committed. That is
consistent with every previous round.

### 2.3 File identity — three independent probes per file

`sha256sum` is the repository-independent digest. `git hash-object` is the Git blob
id, which only exists for content Git has hashed. Both are recorded so that a future
"the file did not change" claim can be checked against something other than the
document that makes the claim.

| File | SHA-256 (head…tail) | `git hash-object` | In HEAD? |
|---|---|---|---|
| `MigrationGrantLedger.php` | `b02979d700eaeb25…3144061714b43200` | `cc65c4f957f7` | no |
| `MigrationGate.php` | `36d608fbc49437b6…f652b008b41e94a4` | `c611bad7624d` | no |
| `RecoverLedgerCommand.php` | `59c255a97abb2cee…a7349407f7eccd6d` | `22a29cde7835` | no |
| `C4KeyPolicyTest.php` | `b66e10fa3988c58e…87c62bcceedd84ae` | `dccf46cd54dd` | no |
| `C4CriticalRemediationTest.php` | `fc406713dd3c0369…3027ed2b6f793148` | `6a42a43df1b1` | no |
| `C4LedgerSecurityTest.php` | `cef161981fd02263…7fb099dc38bb75c8` | `13379dd4fb91` | no |
| `C4RemediationRound1Test.php` | `84cb98b41e4347ac…dd6aca9b4a5937a1` | `d2a6f266f033` | no |
| `tests/Concurrency/worker.php` | `a107fa1362429c3b…9a9793d406ad3471` | `7a1174b24c4e` | **no** |

The three pre-existing C-4 test files match the hashes the previous report claimed
they had after that round, which is the check that matters for "no test was
weakened": if a test had been edited, its SHA-256 would differ and the claim would
be falsifiable. All three are unchanged.

## 3. F9 — the `worker.php` contradiction, resolved

The previous report contained a row that could not be true:

```
| tests/Concurrency/worker.php | a107fa13…ad3471 (pre-existing) | modified |
```

A hash in the *Before* column and the word "modified" in the *After* column, with no
second hash. Three independent probes settle it:

```
$ git cat-file -e HEAD:tests/Concurrency/worker.php
fatal: path 'tests/Concurrency/worker.php' exists on disk, but not in 'HEAD'

$ git log --all --oneline -- tests/Concurrency/worker.php | wc -l
0

$ git hash-object tests/Concurrency/worker.php
7a1174b24c4e7ef436f07ee8e5231604d02386db

$ sha256sum tests/Concurrency/worker.php
a107fa1362429c3b0ec1579135ebdf83d1542eff29f16baa9a9793d406ad3471

$ stat -c '%s bytes, mtime=%y'
3104 bytes, mtime=2026-12-05 11:16:57
```

**Answer, precisely:**

1. **Did the file change?** It cannot be known from Git, because the file has **no
   committed version**. It appears in zero commits. There is no "before".
2. **Why were the previous and new hashes identical?** They were not two hashes.
   There was **one** hash — `a107fa13…ad3471` — printed in the *Before* column, while
   the *After* column said "modified" and printed nothing. The report asserted a
   change without recording the evidence of it, and put the post-change hash where
   the pre-change hash belongs.
3. **Which version is actually on disk?** The one containing the bootstrap the
   previous narrative describes. Verified by reading the file:

```
$ grep -n "bootstrap/app.php\|Kernel::class)->bootstrap\|APP_KEY" tests/Concurrency/worker.php
34: * because a missing container meant a missing APP_KEY, which meant v1 (unsigned)
48:$app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
49:$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
```

So the **narrative was accurate and the evidence was mislabelled.** The file genuinely
boots the kernel; the report simply had no baseline to compare against and presented
its only hash as if it were one. The previous round corrected this in
`docs/C4_CRITICAL_REMEDIATION_REPORT.md` §File hashes and it remains corrected.

Any statement of the form "worker.php's hash is unchanged" is **false** and must not
be made. The correct statement is: *the file is untracked, has no committed baseline,
and its current content is `a107fa13…ad3471`.*

## 4. Results table

| Finding | Verdict | Basis |
|---|---|---|
| **F5** — APP_KEY fail-closed | **PASS** | 35 checks over 10 independent processes, section 4.1 |
| **F6** — exit codes, 10 states | **PASS** | 12 states through the real CLI, real process exit codes, section 4.2 |
| **F6.2** — empty/fresh ledger | **PASS** | `fresh` and `emptyfile` both `HEALTHY`/0; **but see F11** |
| **F7** — grant lifecycle | **PASS** | 22 checks over 10 scenarios, section 4.3 |
| **F8** — installation identity | **OPEN** | design only; ADR written; the transplant is still undetected, section 6 |
| **F9** — hash / git evidence | **PASS** (as a documentation correction) | section 3 |
| **F10** — bootstrap cache | **PASS** with a negative control | section 4.4 |
| **F11** — recovery breaks the chain | **FAIL — new defect, not fixed** | section 5 |

`BLOCKED` items are enumerated in section 8 and are **not** counted as PASS.

## 5. F11 — two new defects

### 5.1 F11.a — `repairAnchor` demotes a repairable host to `LEGACY_UNVERIFIED`

**Severity: high. This is a regression introduced by the F6.2 change and it makes a
repair strictly worse than no repair.**

The concurrency harness `tests/Concurrency/recovery-run.mjs` became **flaky** after
the previous round. Five consecutive runs:

```
run 1: exits: 10, 0   assertions: 6 | failures: 1 | FAIL
run 2: exits: 0, 10   assertions: 6 | failures: 1 | FAIL
run 3: exits: 4, 0    assertions: 6 | failures: 0 | PASS
run 4: exits: 0, 10   assertions: 6 | failures: 1 | FAIL
run 5: exits: 0, 10   assertions: 6 | failures: 1 | FAIL
```

`R13` expects both exits to be `0` or `4`. `10` is `LEGACY_UNVERIFIED`, which R13
does not allow. The fixture is a **v1** chain three records long with an unsigned
anchor claiming two — i.e. `LEDGER_AHEAD`, whose repair is permitted.

Reproduced deterministically, single-threaded, with no concurrency at all
(`/tmp/c4adv/f11.php`):

```
1 before repair       : LEDGER_AHEAD       exit=2
  anchor fields before : count,head,ts
  anchor fields after  : fmt,inst,count,head,ts,sig,mac
  record versions      : 1,1,1
2 after repair        : LEGACY_UNVERIFIED  exit=0
3 second recovery     : BlockedMigrationException: nothing to repair: the ledger is a
                        pure v1 chain…
4 final               : LEGACY_UNVERIFIED  exit=0
```

The anchor after repair:

```
   fmt    = 3
   inst   = 514f3b85d1a2b5ff2a3a7d88…
   count  = 3
   head   = 1e8e3a490e0bc207cffffb37…
   ts     = 2026-12-05T14:16:59+00:0…
   sig    = 1
   mac    = 4c8598f020a35478849574ba…
```

**Root cause.** `repairAnchorFromVerifiedLedger()` computes
`$version = self::newestSignatureVersion($rows)` and calls
`self::writeAnchor(count($rows), $head, max($version, 1))`. For a v1 chain
`$version` is `1`, so the anchor is written with **`sig: 1`** — an unsigned
signature version — while still carrying `fmt: 3` and a valid `mac`. The anchor
therefore advertises the modern container format with a legacy signature level.

Before the F6.2 change, that combination diagnosed `LEDGER_AHEAD` again (the count
now matched), so a second recovery found "nothing to do" and the CLI exited 0. After
F6.2, `newestSignatureVersion($rows) < 2` on a non-empty chain routes to
`LEGACY_UNVERIFIED`, so the **repaired** host reports a lower trust level than the
unrepaired one did.

**Why it matters.** An operator whose host is `LEDGER_AHEAD` is told to run
`--force`. After doing so, the exit code changes from `2` (repairable, act) to `10`
(readable, not verified) and `diagnose` says the chain proves nothing. The repair
did not damage the records — it damaged the *witness*, making it claim a signature
level that the records do not support. The correct behaviour is either:

- write `sig` as the **anchor's** signature version (2, because the anchor IS now
  MAC'd) and let the record-level version be reported separately, or
- refuse to repair a v1 chain at all and say so, rather than producing a mixed
  witness.

Either is a code change and **this round is read-only**, so this is recorded as a
defect, not fixed. `tests/Concurrency/recovery-run.mjs` was **not** modified and
**not** weakened; it fails intermittently, which is the honest state.

**Independently confirmed as pre-existing-but-newly-reachable:** the `sig: 1` write
path exists in earlier rounds; it became *observable* as a failure only because F6.2
made `LEGACY_UNVERIFIED` reachable for a repaired chain. The two changes conflict.

### 5.2 F11.b — `diagnose()['exit']` and the command's exit code disagree

**Severity: medium. Two sources of truth for the same question.**

```
diagnose state = LEGACY_UNVERIFIED
diagnose exit  = 0     <-- what the ARRAY says
command exit   = 10    <-- what the CLI actually returns
```

`MigrationGrantLedger::diagnose()` returns `'exit' => 0` for `LEGACY_UNVERIFIED`
(line 2610), because the state is internally consistent and there is nothing to
repair. `RecoverLedgerCommand::handle()` independently maps the same state to
`self::EXIT_LEGACY_UNVERIFIED` (10).

Any caller that reads `$diagnosis['exit']` — which is the documented shape of the
return value — gets `0`, i.e. "healthy". The command gets it right; the data
structure does not. This is the *same class of bug* F6 was created to eliminate
("automation reads 0 as verified"), reintroduced one layer down.

The fix is one of: make `diagnose()` return 10 for this state and let the command
use it directly, or rename the field to something that does not promise an exit code
(`'severity'`) and force callers to map explicitly. **Not fixed this round.**

Note the interaction with F11.a: because `diagnose()['exit']` is 0 for
`LEGACY_UNVERIFIED`, a script that inspects the array sees "healthy" for a host the
CLI calls "unverified". Section 5.1 makes that state easier to reach.

## 6. F8 — installation identity

Delivered as `docs/adr/ADR-C4-13-installation-identity.md`. No code.

Measured on this baseline (`/tmp/c4adv/f8threat.php`) — two installations with the
same key and the same deploy path, i.e. the ordinary staging/production pair:

```
A.inst == B.inst ?                         YES — no distinction
A.mac  == B.mac  ?                         YES — identical records
A.head == B.head ?                         YES
A with B's anchor transplanted             HEALTHY            exit=0
  => TRANSPLANT UNDETECTED.

inst survives an APP_KEY rotation ?        NO — it moves
  before rotation                          e874548b28de128b619c…
  after  rotation                          3691e26702b206321f55…
```

The ADR specifies a random per-installation id plus an independent secret, storage
at `0600` outside the repository, clone/backup/restore/server-move behaviour, both
rotation paths, migration from the current format with a hard refusal to re-sign an
unverified anchor, and an explicit threat model that names what **cannot** be
defended: an attacker with write access to both the ledger and the identity files.
It also names the only construction that would defeat that — an external witness —
and puts it out of scope.

**F8 remains OPEN.** The transplant above is still accepted.

## 7. Raw evidence index

Every probe below is reproducible with the command shown. All run on
`@php-wasm/node` 8.3; see section 9.

| # | What | Command | Result |
|---|---|---|---|
| 1 | F5 matrix, 10 scenarios | `node /tmp/c4adv/runf5.mjs` | 35 checks, 35 PASS |
| 2 | F6 state matrix, 12 states | `node /tmp/c4adv/runmatrix.mjs` | 12/12 PASS |
| 3 | F7 lifecycle, 8 scenarios | `node /tmp/c4adv/runf7.mjs` | 22 checks PASS |
| 4 | F7 `--pretend` agreement | `node docs/tools/php-cli.mjs /tmp/c4adv/f7pretend.php` | 6 checks PASS |
| 5 | F10 bootstrap cache | `node /tmp/c4adv/runf10.mjs` | 12 checks PASS |
| 6 | F10 negative control | `node docs/tools/php-cli.mjs /tmp/c4adv/f10neg.php` | 3 checks PASS |
| 7 | F11.a repair demotion | `node docs/tools/php-cli.mjs /tmp/c4adv/f11.php` | **defect reproduced** |
| 8 | F11.b exit disagreement | `node docs/tools/php-cli.mjs /tmp/c4adv/f11b.php` | **defect reproduced** |
| 9 | F8 transplant | `node docs/tools/php-cli.mjs /tmp/c4adv/f8threat.php` | **OPEN** |
| 10 | F9 git evidence | `/tmp/c4adv/f9.sh` | resolved |
| 11 | Project suite | `node docs/tools/php-cli.mjs tests/run.php` | 38/38, 1798 assertions |
| 12 | Concurrency | `node tests/Concurrency/run.mjs` | 13/13 PASS |
| 13 | Recovery concurrency | `node tests/Concurrency/recovery-run.mjs` | **flaky, see 5.1** |

### 7.1 F5 — 35 checks, 10 processes

Each scenario is a separate `node docs/tools/php-cli.mjs /tmp/c4adv/f5.php <scenario>`
invocation with its own ledger directory.

```
════ absent ════
F5.1 canIssueSignedGrants() is false           PASS
F5.2 issuing a grant is refused                PASS  (blocked)
F5.2 refusal names APP_KEY                     PASS
F5.3 zero files created                        PASS  (files=0)

════ empty ════
F5.1 empty string cannot sign                  PASS
F5.2 refused                                   PASS
F5.3 zero files created                        PASS  (files=0)

════ base64empty ════
F5.1 "base64:" with no body cannot sign        PASS
F5.2 refused                                   PASS
F5.3 zero files created                        PASS

════ badbase64 ════
F5.1 corrupt base64 cannot sign                PASS
F5.2 refused                                   PASS
F5.3 zero files created                        PASS

════ raw ════
F5.5 a raw key is legitimate material          PASS
F5.5 and it can issue                          PASS

════ consume ════
F5.3 peek() does not report a spendable grant  PASS
F5.3 MigrationGate::consume refused            PASS  (blocked)
F5.3 the refusal did not record a consumption  PASS
F5.3 zero files created                        PASS  (files=0)

════ legacy ════
F5.4 a v1 chain is still readable without a key PASS  (records=2)
F5.4 read as v1, not silently upgraded         PASS
F5.5 diagnose says LEGACY_UNVERIFIED           PASS  (LEGACY_UNVERIFIED)
F5.5 and never HEALTHY                         PASS
F5.4 appending to v1 without a key is refused  PASS
F5.4 and the file is byte-identical            PASS

════ no-v1-write ════
F5.4 a new record is v2                        PASS  (v=2)
F5.4 and carries a MAC                         PASS

════ rotate ════
F5.6 the old signature does not verify under a new key PASS  (LedgerIntegrityError)
F5.6 the anchor was NOT rebuilt                PASS
F5.6 the ledger was NOT rewritten              PASS
F5.6 and the state names the damage            PASS  (MARKER_INVALID)
F5.6 repair is refused                         PASS

════ restore ════
F5.6 refused while the key is gone             PASS
F5.6 the original key verifies again           PASS  (HEALTHY)
F5.6 and a new grant issues                    PASS

checks: 35 | PASS: 35 | FAIL: 0
```

Note the distinction the matrix makes between `base64:` with an empty body and a
`base64:` payload that is not valid base64 — both refuse, and both were tested
separately because a fix that handled only one would look complete. A *raw*
(non-`base64:`) string is legitimate key material and still signs, which is the
correct behaviour and is asserted so that the refusal above cannot be mistaken for
"signing is broken".

### 7.2 F6 — 12 states through the real CLI

Each row: a fixture built by `/tmp/c4adv/mk.php`, then
`vira:migration-ledger-recover --check` called through the real console kernel by
`/tmp/c4adv/diag.php`, which exits with the command's own return code. The Node
driver records the **process** exit code.

```
state              exit  expected  diag-state         expected           VERDICT
--------------------------------------------------------------------------------------------
healthy           0     0         HEALTHY            HEALTHY            PASS
fresh             0     0         HEALTHY            HEALTHY            PASS
emptyfile         0     0         HEALTHY            HEALTHY            PASS
legacy            10    10        LEGACY_UNVERIFIED  LEGACY_UNVERIFIED  PASS
ledger_ahead      2     2         LEDGER_AHEAD       LEDGER_AHEAD       PASS
anchor_ahead      3     3         ANCHOR_AHEAD       ANCHOR_AHEAD       PASS
anchor_missing    3     3         ANCHOR_MISSING     ANCHOR_MISSING     PASS
unreadable        5     5         UNREADABLE         UNREADABLE         PASS
mac_invalid       6     6         MAC_INVALID        MAC_INVALID        PASS
marker_invalid    7     7         MARKER_INVALID     MARKER_INVALID     PASS
chain_invalid     8     8         CHAIN_INVALID      CHAIN_INVALID       PASS
anchor_invalid    9     9         ANCHOR_INVALID     ANCHOR_INVALID     PASS

12/12 states reproduce their declared exit code
```

`UNREADABLE` is covered here for the first time — the previous round claimed it was
asserted elsewhere but never showed a CLI transcript. Raw output:

```
STATE: unreadable  exit= 5
--- STDOUT ---
  ledger : /tmp/c4adv/matrix/unreadable/grants.log
  anchor : /tmp/c4adv/matrix/unreadable/anchor.json
  records: 1   anchor: -1   state: UNREADABLE

  grant ledger is readable or writable by accounts other than its owner (mode 0644):
  /tmp/c4adv/matrix/unreadable/grants.log. The record cannot be trusted while another
  account can rewrite it between reads. Run the migration from a shell that owns the
  file, or chmod 0600 it.

  Refusing to repair: the ledger is not in a repairable state.
--- STDERR ---
(empty)
```

`fresh` — no ledger file at all — raw output:

```
STATE: fresh  exit= 0
--- STDOUT ---
  ledger : /tmp/c4adv/matrix/fresh/grants.log
  anchor : /tmp/c4adv/matrix/fresh/anchor.json
  records: 0   anchor: 0   state: HEALTHY

  no grant has ever been recorded on this host, and the anchor agrees. There is no
  evidence to verify because there is no evidence yet.

  Nothing to repair.
--- STDERR ---
(empty)
```

`legacy` — raw output, showing the 10 is deliberate and not an error path:

```
STATE: legacy  exit= 10
--- STDOUT ---
  records: 2   anchor: 2   state: LEGACY_UNVERIFIED

  the ledger is a pure v1 chain: its records are self-hashed, not key-signed, so it
  proves internal consistency and nothing more. …

  Nothing to repair, and nothing was verified.
  …
  exit 10 = readable but NOT verified (do not treat as healthy).
--- STDERR ---
(empty)
```

Every state produced an empty stderr. No state that should be damaged reported
`HEALTHY`, and no state that should be damaged returned 0.

### 7.3 F7 — lifecycle, 22 checks

```
════ peek-vs-consume ════
F7.1 with a key, peek is true                              PASS
F7.2 without a key, peek is FALSE                          PASS
F7.2 and consume agrees (refused)                          PASS  (blocked)
F7.2 the two answers are consistent                        PASS
F7.2 with the key back, peek is true again                 PASS

════ absent-grant ════
F7.3 no grant on argv: peek false                          PASS
F7.3 consume says "no grant", not a key problem            PASS  (no-grant)

════ once-per-process ════
F7.4 the first consume succeeds                            PASS
F7.4 the second consume in the same process is refused     PASS  (already)
F7.4 exactly one record was written                        PASS

════ replay ════
F7.5 replaying the same nonce is refused                   PASS  (BlockedMigrationException)
F7.5 and no record was added                               PASS  (records=1)

════ peek-no-write ════
F7.6 five peeks write nothing                              PASS
F7.6 and do not create a ledger that did not exist         PASS

════ no-bypass ════
F7.7 ViraMigration::up() is final                          PASS
F7.7 ViraMigration::down() is final                        PASS
F7.7 MigrationGate public API is small and known           PASS
     (consume,consumed,nonce,parseArgv,peek,refusals,reset,stateOf)

════ policy-vs-gate ════
F7.8 BLOCKED migration with no grant is refused            PASS  (blocked)
F7.8 the customer_phones migration is still BLOCKED         PASS  (blocked)
F7.8 and its owner decision is still C-4                    PASS  (C-4)

════ failure-does-not-refund ════
F7.9 a consumed nonce is not refunded after a reset        PASS  (blocked)
```

`--pretend` agreement, measured directly:

```
F7.10 with a key: peek true (migrate lists it as runnable)  PASS
F7.10 without a key: peek FALSE (migrate lists it as skipped) PASS
F7.10 without a key: the real run refuses                   PASS  (refused)
F7.10 --pretend and the real run AGREE                      PASS  (pretend=false real=refused)
F7.10 a genuine grant is listed as runnable                 PASS
F7.10 and the real run then succeeds                        PASS
```

The bypass question was answered structurally rather than by inspection: `up()` and
`down()` are `final` on `ViraMigration`, and the complete public surface of
`MigrationGate` is eight methods, enumerated above. There is no other entry point to
reach a guarded migration.

Two harness bugs were found and corrected **in the probe**, not in the repository:
`file_get_contents` on a missing file aborts the WASM runtime, and the policy is
keyed by **migration file name**, not by the gate token — the first version of the
check asserted `MigrationPolicy::for('customer_phones')` and got `unknown`.

### 7.4 F10 — bootstrap cache, with a negative control

The previous round could not prove F10 in-process, because the suite runs inside an
already-booted kernel. This round runs it the way `worker.php` does.

```
════ key-pre (APP_KEY present) process exit=0 ════
F10.1 pre-bootstrap ask returns false                PASS  (false)
F10.3 post-bootstrap ask re-resolves to true         PASS  (true)
F10.4 a grant issues after bootstrap                 PASS
F10.4 the record is v2 (signed)                      PASS
F10.4 and the chain diagnoses HEALTHY                PASS

════ nokey-pre (APP_KEY ABSENT) process exit=0 ════
F10.5 pre-bootstrap ask is false                     PASS
F10.5 post-bootstrap ask is still false (no key)     PASS
F10.5 issuing is refused and says APP_KEY            PASS
F10.5 zero files created                             PASS

════ worker (APP_KEY present) process exit=0 ════
F10.6 worker ordering: can issue after bootstrap     PASS
F10.6 worker ordering: grant issued                  PASS
F10.6 worker ordering: exactly one record            PASS
```

**No `forgetDerivedKey()` is called between the two questions.** That was the
requirement and it is met: the scenario asks, bootstraps, asks again, and the second
answer differs from the first.

**Negative control** — replaying the old caching rule to prove the scenario has
discriminating power:

```
NEG: with the old rule the answer stays stale false  PASS  (false)
NEG: therefore the scenario DOES detect the old bug  PASS
NEG: the real implementation resolves to true        PASS
```

Without this control, a PASS above would be consistent with a scenario that simply
cannot see the bug. With it, the same ordering that now yields `true` yields `false`
under the old rule, in the same process shape.

## 8. Database before and after

| Probe | Value |
|---|---|
| Before this round | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` |
| After this round | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` |
| Migrations executed | **none** |
| Tables created / dropped / altered | **none** |
| Rows deleted or rewritten | **none** |

Every probe wrote only under `/tmp/c4adv/`. The one place the operational database
was read — to inspect `customer_phones` and `work_item_reminders` — was done on a
**copy** (`/tmp/c4adv/cpq.sqlite`), and the copy's SHA-256 equals the original's,
which proves the copy was faithful and the original was not opened for writing.

### 8.1 State of the two restricted objects

Verified on the copy:

```
migration rows:
  batch=2  2026_04_01_000100_create_customer_phones_table
customer_phones rows = 0
work_item_reminders rows = 0
```

**`customer_phones` is already applied in the operational database** (batch 2, table
exists, zero rows). This predates this round and is disclosed rather than smoothed
over: "BLOCKED" means *the policy forbids running or rolling back this migration*,
not *it has never run*. The policy state is `BLOCKED` with owner decision `C-4`,
asserted in `F7.8` above, and no migration was executed this round.

`work_item_reminders` exists and is intact (zero rows in this database).

## 9. PHP-WASM versus native PHP CLI

Every result in this document was produced by `@php-wasm/node` — a real PHP
interpreter compiled to WebAssembly, running under Node. It is not a substitute for
a native binary, and the following are **BLOCKED**, not PASS:

| Item | Status | Why |
|---|---|---|
| Native PHP CLI 8.3 / 8.4 / 8.5 | **BLOCKED** | no native `php` binary in this sandbox |
| MySQL / MariaDB | **BLOCKED** | no server; every DB assertion runs on SQLite |
| `fsync()` durability across power loss | **BLOCKED** | not meaningful through the WASM virtual filesystem |
| POSIX ownership (`uid`/`gid`, `chown`) | **BLOCKED** | WASM runs as one synthetic uid |
| Two-process `flock` on a native kernel | **BLOCKED** | the two-process proof runs through the WASM shim |
| Cross-filesystem `rename()` atomicity | **BLOCKED** | only same-directory rename was measured |
| NFS / SMB semantics (`flock` is advisory) | **BLOCKED** | out of scope, unmeasured |

The three interpreter versions were run to rule out a version-specific artefact, not
to broaden coverage — they are three builds of the *same* runtime:

```
PHP 8.3: tests: 38 | passed: 38 | failed: 0 | assertions: 1798
PHP 8.4: tests: 38 | passed: 38 | failed: 0 | assertions: 1798
PHP 8.5: tests: 38 | passed: 38 | failed: 0 | assertions: 1798
```

One concrete consequence worth naming: the `UNREADABLE` state is detected by reading
the file's mode via `fileperms()`. Under WASM this is a single synthetic uid, so the
check passes on `0644` for a reason that is *structural* rather than *permission
based*. On a native host the same code runs against real `uid`/`gid` semantics, which
were not exercised. The state is proven to fire; the **reason it fires on a real
host is not proven here.**

## 10. Grant caller inventory

Every path that can issue, consume, peek, or examine a grant, with file and line on
this baseline.

| # | Path | File:line | Verifies | Needs key | Writes | Lock |
|---|---|---|---|---|---|---|
| 1 | `MigrationGrantLedger::consumeOnce` | `MigrationGrantLedger.php:212` | yes | **yes** | ledger + anchor | `flock` on ledger |
| 2 | `MigrationGate::consume` | `MigrationGate.php:172` | via 1 | **yes** | via 1 | via 1 |
| 3 | `ViraMigration::runGuarded` → consume | `ViraMigration.php:133` | via 2 | **yes** | via 1 | outer `MigrationLock` |
| 4 | `MigrationPreflight::assertSafe` | `MigrationPreflight.php:146` | via 2 | **yes** | via 1 | outer |
| 5 | `GuardedMigrator::pretendToRun` | `GuardedMigrator.php:195` | peek only | peek only | **none** | n/a |
| 6 | `GuardedWipeCommand` | via preflight | via 4 | **yes** | via 1 | outer |
| 7 | `RecoverLedgerCommand::handle` | `RecoverLedgerCommand.php:118`, `:221` | `diagnose` | only to repair | anchor | `MigrationLock::acquire` |
| 8 | `MigrationGrantLedger::has` | `MigrationGrantLedger.php:2259` | yes | read-only | none | none |
| 9 | `MigrationGrantLedger::entries` | read path | yes | read-only | none | none |
| 10 | `MigrationGrantLedger::diagnose` | `MigrationGrantLedger.php:2405` | yes | read-only | none | none |
| 11 | `repairAnchorFromVerifiedLedger` | `MigrationGrantLedger.php:2666` | `diagnose` | **yes** | anchor | caller |
| 12 | `MigrationGate::peek` | `MigrationGate.php:157` | presence + key | yes (F7) | **none** | none |
| 13 | `ViraMigration::shouldRun` | `ViraMigration.php:90` | via 12 | via 12 | **none** | none |

Row 12 is the F7 fix: `peek` now requires the key, so rows 5 and 13 — which act on a
prediction without ever consuming — cannot report a success that row 1 would refuse.
Row 5 is asserted directly in `F7.10`.

## 11. Limitations this round did not close

- **F11.a is a security regression introduced by F6.2.** A `--force` repair of a v1
  `LEDGER_AHEAD` host downgrades its reported trust level from 2 to 10 and produces
  an anchor with `fmt: 3, sig: 1`. `tests/Concurrency/recovery-run.mjs` is flaky as a
  result. Not fixed (read-only round).
- **F11.b** — `diagnose()['exit']` returns 0 for `LEGACY_UNVERIFIED` while the
  command returns 10. Any caller reading the array is misled. Not fixed.
- **F8 remains OPEN.** A staging anchor transplanted into production is accepted as
  `HEALTHY`.
- **Every BLOCKED row in section 9 remains BLOCKED.**
- **`customer_phones` is applied in the operational database** (batch 2). Disclosed in
  section 8.1; the policy still BLOCKS it.
- The externals — `flock` on a native kernel, `fsync`, real ownership, MySQL — are the
  same gap they were in every previous round.

## 12. Verdict

```
F5    PASS
F6    PASS
F6.2  PASS — but it is the cause of F11.a
F7    PASS
F8    OPEN
F9    PASS (documentation corrected)
F10   PASS, with a negative control
F11   FAIL — two defects, both unfixed

C-4:                NOT REMEDIATED
OWNER_ACCEPTED:     0
PRODUCTION READY:   NO
```

What this round establishes, with evidence:

- Every one of the twelve ledger states returns its declared exit code through the
  real CLI, with raw stdout and empty stderr recorded. `UNREADABLE` is covered.
- No `APP_KEY` variant — absent, empty, `base64:` with no body, corrupt base64 —
  produces a grant, and a refusal creates zero files.
- A v1 chain is readable and never reported `HEALTHY`. A new record is always v2.
- `peek()` and `consume()` cannot disagree, so `--pretend` cannot print green for a
  migration the real run refuses.
- A pre-bootstrap question no longer caches "no key", proven in the `worker.php`
  ordering with a negative control.
- `worker.php` has **no committed baseline**; its only hash is `a107fa13…ad3471`, and
  the earlier Before/After row was a mislabelled single value.

What keeps the verdict:

- **F11.a**: the previous round's F6.2 fix makes a successful repair report a *worse*
  state than the failure it repaired. That is a regression, it is reproducible in one
  process, and it makes the concurrency harness flaky.
- **F11.b**: the diagnosis array and the command disagree about the same state, which
  is the class of bug F6 existed to remove.
- **F8** is a design document. The transplant is still accepted.
- Every external limitation is still untested.

This is the third consecutive round in which independent verification found a new
defect. The pattern has not been shown to be exhausted, and F11.a is direct evidence
that a fix in one round can create a worse behaviour in the next — which is the
strongest available argument against declaring this closed.

Nothing was committed, staged, or deployed. The operational database is
byte-identical. `OWNER_ACCEPTED=0`.
