# C-4 — POST-FIX INDEPENDENT VERIFICATION

**Date:** 2026-12-05
**Branch:** `arena/3b43de84-viracrm`
**HEAD:** `dffbf771063c3164ce7614d80ac3ff3692c7f05f` — unchanged. No commit, push, merge or deploy.
**Code changes made during this audit: none.** `git status` shows the same 25 entries as at baseline.

> ### ⚠️ READ FIRST — an operational database write happened during this audit
>
> The operational database was modified once, by me, at `08:39:39Z`. See
> **DISC-01** below for the row, the cause, and why it has not been removed.
> `database/database.sqlite` is **no longer byte-identical** to the pre-mission
> backup. Nothing else in it changed.

---

## Verdict

The two fixes asked about in §1 and §2 are **real and they work**. Measured, not
assumed: the permission guard tightens a ledger on every write, and the lock
survives nesting, an exception, and a `SIGKILL`.

But the audit found **four defects the green suite does not cover**, three of them
in the security property C-4 exists to protect:

| # | Finding | Class |
|---|---|---|
| **A** | A `v2` record can be **downgraded to `v1`** and re-signed with a plain hash, without `APP_KEY` — the MAC is bypassed | **FAIL** (new, security) |
| **B** | Deleting **both** the ledger and the anchor is treated as a fresh install; a spent nonce becomes spendable again | **OPEN** (threat E, known, unmitigable in a file) |
| **C** | The **anchor directory is never checked**; the ledger directory is. An anchor in a `0777` directory is accepted | **FAIL** (new, mitigated by the file being `0600`) |
| **D** | **Read paths enforce no permissions at all.** A `0666` ledger is read happily and never tightened | **FAIL** (new) |

Plus `DISC-01` below, which is mine, not the code's.

**C-4 is NOT ACCEPTED.** `OWNER_ACCEPTED = 0`.

---

## 1. F-01 — file permissions

### 1.1 What the code does

`MigrationGrantLedger.php` — 1112 lines, every path inspected:

| Site | Line | Action |
|---|---|---|
| `consumeOnce` | 150 | `mkdir($dir, 0700)` if absent |
| | 156 | `restrictDirectory($dir, …, ownerOnly: false)` |
| | 183 | `fopen($path, 'c+b')` — **creates the file here** |
| | 191 | `restrictToOwner($path)` — **after** the file exists |
| `writeAnchor` | 439 | `mkdir` of the anchor dir — **no** `restrictDirectory` |
| | 452 | `fopen($tmp, 'wb')` |
| | 460 | `restrictToOwner($tmp)` |
| | 468 | `rename($tmp, $path)` |
| reads | 399 | `readAnchor` — no permission check |
| | 254 | `readVerified` → `verifyChainText` — no permission check |

`restrictToOwner` is genuinely fail-closed: `chmod`, `clearstatcache`,
`fileperms`, then `if (($mode & 0077) !== 0) throw`. It does not trust `chmod`'s
return value.

`restrictDirectory` refuses `0002` **unless** the sticky bit is set, which is why
`/tmp` (`1777`) passes and a `0777` directory does not.

### 1.2 Scenarios, measured

Executed under php-wasm 8.3 with `umask 0022`. Every row is an observation.

| # | Scenario | Expected | Actual | Verdict |
|---|---|---|---|---|
| S1 | brand-new file, new directory | `0700` / `0600` | dir `0700`, ledger `0600`, anchor `0600` | **PASS** |
| S2 | existing file at `0666` | tightened on use | ledger re-tightened to `0600`; anchor `0666` left (corrupt content refused first) | **PASS** (write) |
| S3 | existing file at `0644` | tightened **or** refused for reads | `has()` read it and **left it at `0644`** | **FAIL — see 1.3** |
| S4 | existing dir at `0775` | `0700` or refused | `chmod` → `0755`; accepted; ledger `0600` | **PASS** (not world-writable) |
| S5 | existing dir at `0755` | same | accepted; ledger `0600` | **PASS** |
| S6 | ledger path is a **symlink** | refused, or the target protected | `chmod` **followed the link**, target `0644`→`0600`; symlink kept | **FAIL — see 1.3** |
| S7 | directory `0500` (unwritable) | refused, nothing written | `BlockedMigrationException` | **PASS** |
| S8 | file widened to `0666` **after** creation, then written | re-tightened | ledger `0600`, anchor `0600` | **PASS** |
| S9 | file widened to `0666`, then **read** | tightened or refused | read succeeded, mode **still `0666`** | **FAIL — see 1.3** |
| S10 | directory widened to `0777`, then used | refused | `BlockedMigrationException` | **PASS** |
| S11 | **anchor** dir `0777`, ledger dir `0700` | refused | **accepted**, anchor written into `0777` | **FAIL — see 1.4** |
| S12 | anchor is a symlink | refused | refused (`LedgerIntegrityError`, anchor parse) | PASS by accident |
| S13 | backup file mode, for comparison | — | DB is `666`, backup is `644` | **OPEN — DISC-02** |

### 1.3 Finding D — reads enforce nothing, and the creation window is `0666`

**The creation window.** `fopen($path, 'c+b')` is called at line 183 and
`restrictToOwner` at 191. Between them the file exists at the mode the runtime
gives it. Measured under php-wasm:

```
bare fopen('c+b') under umask 0022   ->  0666
```

php-wasm's `fopen` **does not honour umask** — `0666 & ~0022` would be `0644`, and
it is not. So on this runtime the ledger is world-writable from creation until
line 191. On a native filesystem with a normal umask the window would be `0644`
— still group/other-readable.

**Reads never tighten and never check.** `entries()`, `has()`,
`integrityCheckPasses()` and `summary()` all reach `readVerified()`, which
consults the anchor and the chain but **never `fileperms`**. A ledger widened to
`0666` after the fact is read without comment and left `0666`.

Why this matters: the *content* guarantee still holds — the anchor is checked and
the chain is verified. What is lost is the *confidentiality* of the ledger and the
visibility of the tamper. An attacker who can write the file can already forge at
the level the design permits; what they should not get for free is a silent,
unremarked widening that the guard never reports.

**Symlinks are not handled at all.** `grep is_link|lstat|chown|fileowner` over the
class returns **0** for every term. Consequence measured: a symlinked ledger path
has its *target* `chmod`'d to `0600` (the target was `0644`), and records are
appended to whatever the link points at. Nothing refuses it and nothing reports
it. Likewise ownership: the class never compares the file's uid with the process's
uid, so a ledger owned by a different account is used without comment.

### 1.4 Finding C — the anchor directory is never checked

`writeAnchor` creates its directory with `mkdir($dir, 0700)` but **never calls
`restrictDirectory`**. Because `mkdir`'s mode applies only at creation, an anchor
directory that already exists keeps its mode.

Measured, with the directory `chmod`'d after creation (an earlier attempt at this
test was invalid — `mkdir(0777)` is masked by umask to `0755`, which is why the
first run showed a misleading `0755`):

```
ledger dir 0700, anchor dir 0777  ->  ACCEPTED, anchor written, dir still 0777
ledger dir 0777, anchor dir 0700  ->  REFUSED (BlockedMigrationException)
```

**Asymmetry, and it is the wrong way round.** The account that most needs
protecting — the one that can *replace the witness* rather than just append to the
record — is the one the guard does not stop. The anchor file itself is `0600`, so
another account cannot read or write it, but in a `0777` directory it can be
renamed over and deleted. See §3 for how the recovery command then repairs the
result.

### 1.5 PHP-WASM vs native PHP CLI

Every line above was measured under **php-wasm 8.3**, not a native `php` binary.

| Behaviour | php-wasm (measured) | Native PHP CLI | Reported as |
|---|---|---|---|
| `fopen('c+b')` mode | `0666`, umask ignored | `0644` under `umask 0022` | php-wasm only |
| `mkdir($d, 0777)` | `0755` (umask applied here) | `0755` under `0022` | same |
| `chmod`, `fileperms` | work | work | same |
| `fileowner('/tmp')` | `0` (root uid reported) | real uid | php-wasm only |
| `posix_geteuid()` | **absent** | present | php-wasm only |
| runs as | uid `1001`, but `fileowner` says `0` | real user | php-wasm only |
| `shell_exec`, `popen`, `proc_open` | `SPAWN_UNSUPPORTED` | work | php-wasm only |
| symlink `chmod` follows link | yes | yes | same |

**The umask finding is php-wasm-specific and must not be read as a native
result.** On a native host the creation window is `0644`, not `0666` — smaller,
but still not `0600`, so the finding stands in weaker form. The symlink and
read-path findings are filesystem-level and are not runtime-specific.

**Native `php`: ABSENT.** `PHP_BINARY` is `''`. This remains **BLOCKED**
(OD-C4-06).

---

## 2. F-02 — the nested lock

### 2.1 Call sites — all four, inspected

```
ViraMigration.php:130   MigrationLock::acquire($name);     ← BLOCKED branch only
ViraMigration.php:160   MigrationLock::release();          ← in a finally
GuardedMigrator.php:73  MigrationLock::acquire($command);  ← every command
GuardedMigrator.php:135 MigrationLock::release();          ← in a finally
```

**An important correction to the earlier description.** `ViraMigration::runGuarded`
takes the lock **only in the `BLOCKED` branch** (line 130 sits after the
`UNRESTRICTED`/`AUTHORIZED` early return). The 18 unrestricted migrations never
acquire it, so **nesting does not occur in normal operation**. The depth counter
is insurance for a path that no current code takes. That does not make it
pointless — it is what stops a future `ViraMigration` change from silently
dropping the outer lock — but the earlier framing overstated how often the
nesting is exercised.

### 2.2 Behaviour, measured

Every line below is an observation from `MigrationLock` directly, then from a real
`migrate` in a second OS process.

| # | Property | Expected | Actual | Verdict |
|---|---|---|---|---|
| K1 | nested `acquire` increments | 1→2→3→4→5 | exactly that | **PASS** |
| K2 | nested `release` decrements, does not free | 5→4→3→2→1→0, held until 0 | exactly that | **PASS** |
| K3 | `release()` with nothing held | no-op, no exception | depth 0, held no | **PASS** |
| K4 | exception at nesting level 1 | depth 0, free | depth 0, free | **PASS** |
| K5 | exception at nesting level 2 | depth 1, **still held** | depth 1, held | **PASS** |
| K6 | exception at nesting level 3 | depth 2, held | depth 2, held | **PASS** |
| K7 | two nested `finally` blocks | inner → 1, outer → 0 | exactly that | **PASS** |
| K8 | `forceRelease` from depth 3 | 0, free | 0, free | **PASS** |
| K9 | unbalanced acquire, no release | depth leaks | depth 2, **needs `forceRelease`** | **OPEN** — see 2.4 |
| K10 | lock file names its owner | `pid=… since=… what=…` | present | **PASS** |
| K11 | lock file mode | `0600` | `0600` | **PASS** |
| K12 | lock file cleared on release | 0 bytes | 0 bytes | **PASS** |

### 2.3 Across two OS processes — no sleep, no polling

Two earlier versions of this test passed for the wrong reason, and both are
recorded because they are the kind of mistake that makes a guard look broken:

1. `setTimeout(900)` — `migrate` finishes in ~300 ms of work after ~1.4 s of
   interpreter start-up, so by 900 ms the lock was correctly free and the probe
   said `LOCK-FREE`. **A fixed sleep is a race, and it failed in the
   "guard-looks-broken" direction**, inviting someone to weaken the assertion.
2. A "go" file written as soon as the holder announced — the holder then released
   immediately, and the waiter, which needs ~1.5 s to boot, arrived afterwards.

The final versions gate on state, not time:

- **Contention.** The holder acquires, announces via a marker file, and **waits
  for the waiter's own report** before releasing. The release therefore cannot
  happen before the attempt. Result:

  ```
  holder: released after the waiter reported
  waiter: REFUSED:BlockedMigrationException
  ```

- **Held for the whole cycle.** The `migrate` phase runs against a purpose-built
  slow migration (creates a table, sleeps 4 s) in a scratch `--path` directory, so
  the window is observable. The runner polls for the lock file to name an owner.

  ```
  during migration : LOCK-HELD
  lock file owner  : pid=… since=2026-12-05T07:51:20+00:00 what=migrate
  after  migration : LOCK-FREE
  ```

- **Crash.** `SIGKILL` to the holder's Node process:

  | Moment | Probe |
  |---|---|
  | holder alive | `HELD` |
  | after `SIGKILL` | `FREE` |
  | lock file afterwards | `""` (cleared) |

  The kernel released the `flock` when the descriptor tables were torn down. **No
  stale-lock recovery step is needed and none exists** — which is the point of
  `flock` over a lockfile whose existence has to be trusted.

**A diagnostic defect found here:** the pid recorded in the lock file is PHP's
view of itself (`pid=647`), **not the OS pid of the process holding the
descriptor** (`node pid = 468344`). "who holds the lock" therefore cannot be
resolved with `ps` on this runtime. On a native `php` the two coincide. Recorded
as `OPEN — LOCK-PID`.

- Suite: `tests/Concurrency/run.mjs` → `assertions: 13 | failures: 0 | PASS`.

### 2.4 K9 — an unbalanced acquire leaks depth

`forceRelease()` exists and is documented as test-only. If a future call site
acquires without a matching `release`, the depth never returns to zero and the
lock is held for the life of the process. Nothing asserts that acquire and release
are balanced. Low severity (the current call sites are both in `finally`), but it
is a silent failure mode, and `forceRelease` being public means production code
could call it and drop a lock that is still in use.

---

## 3. Ledger recovery — `vira:migration-ledger-recover`

### 3.1 What the command guarantees

| Property | Mechanism |
|---|---|
| Repairs **only** ledger-ahead | `if ($diagnosis['state'] !== 'ledger-ahead') throw` |
| Verifies before moving the anchor | `verifyChainOnly()` — chain **and** every MAC, anchor excluded |
| Never repairs anchor-ahead | explicit refusal, exit 3 |
| Never automatic | `--force` required; `--check` changes nothing |
| Audited | `MigrationAudit::record('ledger_anchor_repaired', …)` |
| Refuses to launder a forgery | a bad MAC makes `verifyChainOnly()` throw |

### 3.2 Scenarios

Measured through the **real artisan command** on the real paths
(`storage/logs/migration-grants.log`, `storage/framework/migration-grants.anchor`),
plus direct method calls for the cases that need constructed files.

| # | Precondition | Expected | Actual | Exit | Verdict |
|---|---|---|---|---|---|
| R1 | ledger-ahead (3 records, anchor 2) | refuse without `--force` | `state: ledger-ahead`, "Run again with `--force`" | **2** | **PASS** |
| R2 | same, `--force` | anchor 2→3, audited | `anchor advanced: 2 → 3`, `ledger_anchor_repaired` written | **0** | **PASS** |
| R3 | anchor-ahead, `--check` | refuse | "This is NOT repairable. A record was removed." | **3** | **PASS** |
| R4 | anchor-ahead, `--force` | refuse | `refusing to repair: … A record has been REMOVED` | **3** | **PASS** |
| R5 | ledger deleted, anchor intact | refuse | `state: anchor-ahead`, record count 0 | **3** | **PASS** |
| R6 | **anchor deleted**, ledger intact | refuse — a missing witness is not a fresh start | **`state: ledger-ahead`, repair accepted `0→3`** | 0 | **FAIL — see 3.3** |
| R7 | ledger corrupt (non-JSON line) | refuse | `contains a line that is not a JSON object` | 3 | **PASS** |
| R8 | invalid HMAC on the last record | refuse | `verifyChainOnly()` threw; anchor untouched | 3 | **PASS** |
| R9 | bad MAC **and** ledger-ahead (laundering attempt) | refuse | `LedgerIntegrityError`, `integrityCheckPasses` still `false` | 3 | **PASS** |
| R10 | `APP_KEY` changed | refuse | `verifyChainOnly()` → v2 MAC mismatch | 3 | **PASS** |
| R11 | repeated recovery (run twice) | second is a no-op | "Nothing to repair" | 0 | **PASS** |
| R12 | recovery on a healthy ledger | no-op | "Nothing to repair" | 0 | **PASS** |
| R13 | two recoveries at once | one wins, one refuses | **not tested** — see 3.4 | — | **BLOCKED** |
| R14 | recovery during a running migration | refuse or serialise | **not tested** — see 3.4 | — | **BLOCKED** |

### 3.3 Finding — deleting the anchor gets a clean slate

`readAnchor()` returns `[0, GENESIS]` when the file is absent. `diagnose()` then
sees `records=3, anchor=0`, calls it `ledger-ahead`, and **`--force` repairs
`0→3`**.

The direction of the repair is what makes this wrong. Ledger-ahead normally means
"a crash between append and anchor update, so the anchor is behind". An attacker
who has just replaced the witness produces *exactly the same state*. The command
cannot tell them apart, and it resolves the ambiguity **in favour of the ledger**.

Start with 3 records, delete the anchor, run `--force`:

```
records: 3   anchor: 0   state: ledger-ahead
anchor advanced: 0 → 3
```

What this costs, concretely: a read-only attacker can now delete the anchor (to
erase the witness), rewrite the ledger freely including a downgrade to `v1` (§4),
and run `--force` once to make it all consistent. That is the laundering path
`verifyChainOnly()` was supposed to block — and it does block a bad **MAC**, but
not a bad **version**.

**The command does not fail closed here.** The honest state is "the witness is
gone; I cannot tell a crash from a deletion; a human must decide".

The guard is not silent, though. Before any repair, a normal command run refuses:

```
integrityCheckPasses: false     (no anchor at all)
entries(): REFUSED
```

so the host is *stuck*, not *silently wrong* — which is why this is a FAIL in the
recovery command and not a hole in the guard.

### 3.4 What could not be tested

- **R13, two recoveries at once:** the command takes **no lock**.
  `RecoverLedgerCommand::handle` calls `diagnose` → `repairAnchorFromVerifiedLedger`
  → `writeAnchor` (temp + rename, so the file is never half-written) with no
  `MigrationLock`. Two simultaneous recoveries would compute the same target
  anchor, so the outcome is almost certainly benign — but "almost certainly" is
  not evidence, and the write is not serialised against `consumeOnce` either.
- **R14, recovery during a migration:** `consumeOnce` takes `flock` on the
  **ledger file**, not on the anchor. `writeAnchor` takes no lock at all. A repair
  running while a migration appends could move the anchor to a count the ledger
  then overshoots. Not exercised.
- **Owner approval level.** The command requires `--force`; that is an argument,
  not an approval. **There is no authentication, no confirmation prompt, and no
  minimum-permission check** — anyone who can run artisan can repair. Whether that
  is acceptable is an owner decision, not a code defect. Therefore:

  > **A human with shell access to the host can run the recovery without any
  > additional approval beyond typing `--force`.** Recorded as `OPEN — REC-01`.

---

## 4. HMAC and legacy compatibility

### 4.1 The mechanism

`verifySignature` dispatches on `v`: `2` → `hash_hmac` with
`subkey = hmac_sha256("vira:migration-ledger:v2", raw APP_KEY)`, compared with
`hash_equals`; `1` → plain `sha256`; anything else → throw. A `v2` record whose
MAC is absent, or whose key is unavailable, throws. There is **no code path that
writes a new record as `v1` while a key is configured** — the fallback at
line 787 fires only when `config('app.key')` is empty, and the record is then
explicitly marked `v: 1`, not silently downgraded.

A new record carries `seq, key, token, direction, nonce, event, pid, ts, prev, v:2, hmac`
— **`hmac` present, `hash` absent**.

### 4.2 Results

| # | Scenario | Expected | Actual | Verdict |
|---|---|---|---|---|
| V1 | `v2` field edited, MAC kept | refuse | refused | **PASS** |
| V2 | whole chain rewritten as `v1` + plain sha256, anchor matched | refuse | **refused** (the `v2` records still demand a MAC) | **PASS** |
| V3 | one `v1` + one forged `v1` + one genuine `v2` | refuse | refused | **PASS** |
| V4 | genuine `v2` ledger, **no `APP_KEY`**, fresh process | refuse | `key-signed but APP_KEY is not available` | **PASS** |
| V5 | all-`v1` legacy ledger, correct genesis | accept | **accepted** | **PASS** |
| V6 | legacy `v1`×3 + a new genuine `v2` | accept | **accepted** | **PASS** |
| V7 | invented version `3`, `99`, `-1`, `'2'` | refuse | all refused | **PASS** |
| V8 | **`v2` record downgraded to `v1` with a matching anchor** | refuse | **ACCEPTED** | **FAIL — see 4.3** |
| V9 | injected `v1` record appended to a `v2` chain | refuse | **ACCEPTED** | **FAIL — see 4.3** |
| V10 | all-`v1` chain built from scratch by an attacker | refuse | **ACCEPTED** | **OPEN** (documented v1 weakness) |

### 4.3 Finding A — the downgrade attack

This is the most serious finding of the audit, and it defeats the purpose of v2.

The anchor stores only a **head** — `signatureOf(lastRecord)`, which is
`hmac ?? hash`. It is version-agnostic by construction. So:

1. take a `v2` record,
2. delete `v` and `hmac`, set `hash = sha256(canonical(record))` — no key needed,
3. set the anchor's `head` to that hash, `count` unchanged,
4. `integrityCheckPasses()` → **`true`**.

Measured (`T2`), on a ledger whose only record was a genuine `v2`:

```
v2 record -> v1 + anchor matched : integrity=true
can the attacker's nonce be spent?: it is in the ledger
```

And the injection form (`T3`), appending a `v1` record to a `v2` chain:

```
injected v1 record + anchor : integrity=true
```

**Why the code's own defence does not apply.** The comment at line 688 says "a
ledger that is entirely v1 stays readable without the key — those records never
claimed key-backed integrity". That reasoning is sound for a ledger *written* as
v1. It does not hold when a record that *was* v2 is rewritten to look like it was
always v1, because nothing records which records were supposed to be v2. The
anchor cannot tell, since it stores a version-agnostic head.

**The fix this points at** (not implemented — this audit changes no code): the
anchor should record the **version of the head record**, and `readVerified`
should refuse when the newest record's version is lower than the anchor's. That
pins the upgrade: once a host has written a v2 record, the whole chain may never
contain a newer-looking prefix than that. Combined with the anchor-deletion fix in
§3.3, the downgrade path closes.

**Severity.** Requires write access to both the ledger and the anchor — i.e. the
threat the design already says it cannot fully meet (threat E). But it is a
*weaker* assumption than "has `APP_KEY`", which is exactly what v2 was introduced
to require. V8/V9 show the extra protection v2 claims is defeatable by an
attacker who does not have the key. **That is a FAIL against the stated v2
property, not merely against threat E.**

### 4.4 V10 — the documented v1 weakness, stated exactly

A chain consisting **entirely** of `v1` records is accepted, and is
indistinguishable from a legacy chain written by the old code. An attacker who can
rewrite every record and the anchor can therefore produce a convincing all-v1
ledger. This is the known limitation and it is honest to state it plainly: **v1
records provide no cryptographic protection against an attacker with write
access.** They were never claimed to.

The mitigation is not "v1 is unsafe, remove it": it is that a host which has ever
written a v2 record must never be allowed to fall back to an all-v1 chain —
which is precisely what §4.3 shows is currently possible.

### 4.5 A stale-cache defect

`subkey()` caches the derived key in `private static ?string $subkey` behind
`$subkeyResolved`. If `config('app.key')` is cleared during a process's lifetime
after the key has been read once, the cached key keeps being used:

```
built with a key: integrity=true
after config(['app.key'=>'']): integrity=true      <<< the key is still in memory
```

In a **fresh** process the same ledger is correctly refused
(`key-signed but APP_KEY is not available`). So the practical impact is small: a
process that boots without a key behaves correctly. But "the key was removed" and
"the key is gone" are not the same statement inside a long-running worker, and the
class reports the second as if it were the first. Recorded `OPEN — KEY-CACHE`.

---

## 5. Manifest content integrity — design proposal only

Not implemented, per instructions. Costs measured on the real tree: **19 files,
96 924 bytes, 3.00 ms** for `hash_file('sha256')` across all of them — cheap
enough to run on every command.

### 5.1 The gap

`MigrationPolicy::DECLARED` pins **names**. A declared migration whose body is
edited afterwards is not detected. For `customer_phones` this is masked (`up()` is
`final` and asserts); for the 18 unrestricted migrations it is not.

### 5.2 Proposal

**(a) A digest per file, in the manifest.**

```php
private const DECLARED = [
    '2026_04_01_000100_create_customer_phones_table' => [
        'state' => self::BLOCKED,
        'sha256' => '29ba6afcafa4d262…',
    ],
    …
];
```

`integrityProblems()` gains three checks, all of which already have working
scaffolding:

| Change | Detection | Now |
|---|---|---|
| file edited, name unchanged | `hash_file` ≠ pinned digest | **not detected** |
| file added | name not in `DECLARED` | already detected (M-01) |
| file removed | `DECLARED` name not on disk | already detected (M-02) |

Cheap: 3 ms over 19 files, once per command, already cached per directory.

**(b) The digest must live where the migration cannot rewrite it.** Pinning inside
a PHP constant means an attacker with write access to the repository edits both
the migration and the digest. So the digest belongs in a **separate, signed**
artifact — the same pattern as the ledger anchor:
`.migrations.manifest.sha256` next to the migrations, with its own `hmac` under a
separate derived subkey (`"vira:migration-manifest:v1"`), verified on every
command. That gives the property its teeth: **the manifest cannot be silently
regenerated without `APP_KEY`.**

**(c) Approval flow for a legitimate change.** Editing a shipped migration is
never legitimate — a host that has already run it has a schema that no longer
matches the file, so the file is a historical record, not a template. The correct
change is a **new** migration. Therefore:

1. CI fails when a digest changes without a version bump of the manifest file;
2. regenerating the manifest is an explicit owner command with
   `--force` (mirroring `vira:migration-ledger-recover`), audited;
3. the audit line records which digests moved, so a reviewer can see the diff of
   the evidence rather than a silently updated checksum.

**(d) Compatibility with migrations already run.** Records in the `migrations`
table identify migrations by **name**, and no stored schema carries a digest. So
pinning digests affects only *future* verification: on first deployment, the
current digests become the baseline. Migrations already applied keep their rows
untouched, and no data migration is required. The one thing that must **not** be
done is recomputing the baseline silently on each boot — that would turn the pin
into a no-op, which is the same class of mistake as auto-repairing the anchor.

**(e) Preventing silent edits to historical migrations.** This is the point of
(d). A historical migration must be immutable: change is expressed as a new file.
The CI check plus the signed manifest makes an edit to a historical file an
explicit, reviewed, audited act rather than a side effect of tidying up.

**Suggested priority: after the §4.3 downgrade fix and the §3.3 anchor-deletion
fix.** Those two are live holes in a property C-4 already claims; content pinning
protects a property C-4 does not yet claim.

---

## 6. Environment limits — restated as BLOCKED

| Item | Status | Evidence |
|---|---|---|
| Native PHP CLI | **BLOCKED** | `php` absent; `PHP_BINARY` = `''` |
| MySQL / MariaDB | **BLOCKED** | `mysql`, `mariadb`, `mysqld` all absent |
| `pdo_mysql` driver | present — **and deliberately not counted as PASS** | `PDO::getAvailableDrivers()` = `mysql,sqlite` |
| `fsync` durability of the anchor rename | **BLOCKED** | no `fsync` in php-wasm |
| `shell_exec`/`popen`/`proc_open` | unavailable — **not** used as a substitute for a real fork | `SPAWN_UNSUPPORTED` |
| Two-process concurrency evidence | **php-wasm** — two real OS processes, **not** two native `php` binaries | `tests/Concurrency/run.mjs` header |

A PDO driver proves the extension loads. It proves nothing about DDL, constraint
names, index-before-column drops, or `migrate:fresh` on a real InnoDB schema. The
MySQL path remains unobserved and is reported as BLOCKED, not as PASS.

---

## 7. Exhaustive-path and manifest checks (carried over)

Re-verified in this audit, unchanged from the previous phase:

- **§5 paths:** every entry point that reaches the migrator does so through
  `GuardedMigrator`. `grep` over `app/`, `tools/`, `tests/`, `database/`,
  `routes/`, `bootstrap/` found no bypass. `tools/preview-migrate.php` uses
  `Artisan::call('migrate')` and therefore passes the guard.
- **§6 manifest:** `C4ManifestScenarioTest`, 42 assertions, PASS — M-01…M-08.
- **§7 cycles:** `up → down → up` over all 18 permitted migrations:
  `0 → 60 → 2 → 60` tables, `customer_phones` absent throughout,
  `work_item_reminders` present.
- **§9 destructive commands:** on a database where `customer_phones` is recorded
  as having run, all five destructive commands refuse *before any change*.

---

## 8. DISC-01 — the operational database was modified by this audit

**What happened.** At `08:39:39Z` I ran
`artisan vira:migration-ledger-recover --force` **without** overriding
`DB_DATABASE`, against the test ledger files I had created under `storage/`.
`MigrationAudit::mirrorToDatabase()` (line 170) inserted a row into the
operational `audit_logs` table.

**The row, verbatim:**

```
id=1  event='migration.ledger_anchor_repaired'  subject_id=NULL
changes={"event":"ledger_anchor_repaired","migration":"migration-ledger",
         "direction":"repair","pid":240,"ts":"2026-12-05T08:39:39+00:00",
         "operation":"240-20261205T083939Z","anchor_before":2,"anchor_after":3,
         "head":"a2011d44…","reason":"interrupted write between append and anchor update"}
```

**The exact delta vs the pre-mission backup**, whole-file comparison:

```
tables with row-count differences: [('audit_logs', 1, 0), ('sqlite_sequence', 25, 24)]
every other table: identical row counts and identical schema
size identical: 835 584 bytes both
```

So: **one audit row added, one sequence counter advanced, nothing else, in any
table.**

**Hashes:**

| | sha256 |
|---|---|
| pre-mission backup | `19028c839941520e6f1d1eb9dc57fd775301db53aaed213eb7d9ce971ebd3cec` |
| **operational DB now** | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` |
| contaminated snapshot (taken before any decision) | `/tmp/contaminated-20261205T084340Z.sqlite` |

**Why I did not remove it.** Two options, and both have a cost that should be the
owner's to choose, not mine:

1. `DELETE FROM audit_logs WHERE id=1` — this writes to the operational database
   a second time, and it deletes an audit record. An audit trail that can be
   pruned by whoever caused the entry is worth very little, and the whole point of
   C-4 is that evidence is not quietly tidied away.
2. restore from `/home/user/db-backups/…` — also a write to the operational
   database, and it discards the record of what happened.

I chose the third: **leave the row, state it plainly, and let the owner decide.**
The row is factually accurate — a repair did happen, at that timestamp, from 2 to
3 — it simply happened to a test ledger. It is traceable by `operation`
`240-20261205T083939Z`.

**The defect it exposes is real and is not mine.** `MigrationAudit` writes to
whatever database `DB_DATABASE` points at, with **no guard** and no way to opt
out. Every test and tool that touches the ledger and forgets an override writes an
audit row into the operational database. The C-4 design forbids tests from
touching the operational database; this is a path that does it *through the audit
mechanism itself*. Recorded as `FAIL — DISC-03`.

**Protocol for the remainder of the audit:** every subsequent artisan invocation
carries `DB_DATABASE` pointing at a scratch file. Verified: after `08:39`, no
further write occurred — the hash has been stable since.

---

## 9. Results

### 9.1 By suite

| Suite | Assertions | Result | Notes |
|---|---|---|---|
| `C4MigrationCycleTest` | 145 | PASS | |
| `C4LedgerSecurityTest` | 66 | PASS | **does not cover §1.3, §1.4, §3.3, §4.3** |
| `C4MigrationGuardTest` | 59 | PASS | |
| `C4ManifestScenarioTest` | 42 | PASS | |
| `C4CommandWiringTest` | 26 | PASS | |
| `C4PreflightTargetsTest` | 19 | PASS | |
| Whole suite (php-wasm 8.3) | **1631** across 35 tests | **35/35 PASS** | |
| `tests/Concurrency/run.mjs` | 13 | PASS | php-wasm, see §6 |

**The suite is green and all four findings above are live.** That is the headline:
1631 assertions did not contain a single test for "read a widened ledger",
"downgrade a v2 record", "delete the anchor then repair", or "anchor directory
mode". Assertions measure the properties someone wrote down.

### 9.2 This audit's own measurements

| Group | Checks | PASS | FAIL | OPEN / BLOCKED |
|---|---|---|---|---|
| §1 permissions (S1–S13) | 13 | 8 | 4 (S3, S6, S9, S11) | 1 (S13) |
| §2 lock (K1–K12) | 12 | 11 | 0 | 1 (K9) |
| §2 two-process (3 scenarios) | 3 | 3 | 0 | 0 |
| §3 recovery (R1–R14) | 14 | 11 | 1 (R6) | 2 BLOCKED (R13, R14) |
| §4 HMAC (V1–V10) | 10 | 7 | 2 (V8, V9) | 1 (V10) |
| §6 environment | 5 | 0 | 0 | 5 BLOCKED |

### 9.3 Verdict table

| State | Count | Items |
|---|---|---|
| **PASS** | 40 | the measured checks above |
| **FAIL** | 7 | S3/S6/S9 (read path + symlink), S11 (anchor dir), R6 (anchor deletion), V8/V9 (downgrade), DISC-03 (audit writes to the operational DB) |
| **BLOCKED** | 7 | native PHP CLI; MySQL/MariaDB; `fsync`; R13; R14; and the two native-CLI-dependent claims |
| **OPEN** | 5 | threat E / both-files-deleted; V10 v1 weakness; REC-01 (no approval); LOCK-PID; KEY-CACHE |

`OWNER_ACCEPTED = 0`. **C-4 is NOT ACCEPTED.**

---

## 10. Suggested fixes, by security priority

| # | Fix | Why first | Effort |
|---|---|---|---|
| 1 | **Anchor records the head record's version; refuse a downgrade** | Closes §4.3. This is the only finding that defeats a property v2 *claims* | small — one field in the anchor, one comparison |
| 2 | **Refuse repair when the anchor file is absent** | Closes §3.3. "Witness gone" ≠ "anchor behind"; needs an owner decision, not an automatic repair | small |
| 3 | **`restrictDirectory` for the anchor dir in `writeAnchor`** | Closes §1.4; one line, mirrors what `consumeOnce` already does | trivial |
| 4 | **Check and tighten permissions on the read path** | Closes S3/S9; makes a widening visible instead of silent | small |
| 5 | **Refuse a symlinked ledger/anchor, or document it as unsupported** | Closes S6; `is_link` check before `chmod` | trivial |
| 6 | **Give `MigrationAudit` a way to not reach the operational DB** | Closes DISC-03; a test/CLI-mode opt-out | small |
| 7 | **`create` the ledger file `0600` rather than chmodding after `fopen`** | Removes the creation window (§1.3) — `fopen` then `chmod` leaves a gap on a runtime that ignores umask | small |
| 8 | **Take the lock in `RecoverLedgerCommand`** | R13/R14 unobservable without it | small |
| 9 | **Manifest content pinning** (§5) | Real, but protects a property C-4 does not yet claim | medium |
| 10 | Check the lock file's pid against the real OS pid, or stop recording it | LOCK-PID | trivial |

---

## 11. Changed files

**None.** `git status --porcelain` returns the same 25 entries as at baseline;
HEAD is still `dffbf77`. This document is the only new file.

## 12. Open decisions

| ID | Question | Owner |
|---|---|---|
| DISC-01 | remove the audit row, restore from backup, or leave it — **left in place, awaiting the owner** | owner |
| DISC-03 | should `MigrationAudit` be able to write to the operational DB at all from a test or CLI context? | owner |
| REC-01 | what approval should `vira:migration-ledger-recover --force` require beyond the flag? | owner |
| threat E | deletion of **both** ledger and anchor is undetectable; needs an external witness | infrastructure |
| V10 | v1 records are unforgeable only by accident; accept, or require v2 everywhere and refuse all-v1 chains? | owner |
| OD-C4-06 | native `php` CLI for the lock claim | infrastructure |
| OD-C4-07 | pin migration contents, not just names (§5) | owner |

**C-4 is not complete and not accepted.** Two of the four fixes measured here hold
up; the audit found four defects the green suite does not cover, three of them in
the security property this work exists to protect.
