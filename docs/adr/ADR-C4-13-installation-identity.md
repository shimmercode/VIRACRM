# ADR-C4-13 — INSTALLATION IDENTITY FOR THE MIGRATION GRANT LEDGER

**Status:** PROPOSED — not implemented. **Owner decision required.**
**Supersedes:** nothing. **Extends:** OD-C4-12 (option B), which this document
turns into a specification.
**Date:** 2026-11-22 · **Baseline:** `dffbf771063c3164ce7614d80ac3ff3692c7f05f`

---

## 1. Context — what is actually measured

The grant ledger's integrity rests on three witnesses. All three are derived from
the same two inputs — `APP_KEY` and `base_path()` — and all three live in the same
directory, writable by the same account.

| Witness | Where | Keyed by |
|---|---|---|
| `anchor.mac` | `storage/…/anchor.json` | `HMAC(APP_KEY-subkey, anchor payload)` |
| `anchor.inst` | inside the anchor payload | `HMAC(APP_KEY-subkey, "install:" + base_path())` |
| `migration-grants.v2` marker | same directory | `HMAC(APP_KEY-subkey, marker payload)` |

Measured on this baseline (`/tmp/c4adv/f8threat.php`):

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

Two installations built from the same image, deployed to the same path, sharing an
`.env` are **indistinguishable**. Copying a staging anchor into production is
accepted as `HEALTHY` with exit 0. This is the ordinary staging/production pair,
not an exotic configuration.

And `inst` cannot serve as an identity for a second reason: it **moves when the key
rotates**, so the value that is supposed to name the installation changes during a
routine key operation.

## 2. Decision

Introduce an **installation identity that is independent of `APP_KEY` and of the
deploy path**, and bind every witness to it.

Rejected alternatives, and why:

| Alternative | Why rejected |
|---|---|
| Leave as-is (OD-C4-12 option A) | The staging→production transplant is undetected in the ordinary configuration. Documenting it does not stop it. |
| Derive from `/etc/machine-id` (option C) | No new secret, but containers get a fresh id on every rebuild and a machine-id change locks the host out with no recovery path. It trades a silent hole for a silent outage. |
| Derive from hostname / MAC address | Mutable, cloneable, and already wrong in every container platform. |
| Bind witnesses to the anchor's `inst` only | `inst` is what is broken. |

## 3. The identity

### 3.1 Two values, not one

| Name | Size | Purpose |
|---|---|---|
| `VIRACRM_INSTALL_ID` | 16 bytes, random | **names** the installation |
| `VIRACRM_INSTALL_SECRET` | 32 bytes, random | **authenticates** the installation to itself |

They are separate on purpose. The id is not secret — it may appear in the anchor,
in logs, in error messages, and in a support ticket. The secret is never written
outside its file and never enters a payload. Collapsing them into one value forces
a choice between a readable anchor field and a secret that leaks, and the correct
answer is to have both.

### 3.2 Derivation

```
install_key  = HKDF-SHA256(IKM = INSTALL_SECRET, salt = INSTALL_ID,
                           info = "vira:migration-ledger:install:v1", L = 32)
anchor_mac   = HMAC-SHA256(install_key, canonical_anchor_payload)
anchor.inst  = INSTALL_ID                      (plain text, 32 hex chars)
```

`APP_KEY` stays in the chain, but its role narrows to **encrypting application
data**. The ledger's authenticity stops depending on it. That is deliberate: the
two have different lifecycles — an operator rotates `APP_KEY` for cryptographic
hygiene without touching the ledger, and the ledger's evidence must survive that.

### 3.3 Storage

| Property | Requirement |
|---|---|
| Location | `storage/app/.vira-install-id` and `storage/app/.vira-install-secret` — **outside the repository**, inside the deploy's writable state |
| Mode | `0600`, owner-only. Directory `0700`. |
| Never in | git, `.env`, the database, a log line, an exception message, an HTTP response |
| Read | Once per process, cached; a failed read is fatal for any grant operation |
| Missing | **Refuse every grant operation.** Never generate on demand. |

**Never generate on demand** is the load-bearing rule. A host that silently creates
an identity when the file is missing turns "someone deleted the witness" into "a
fresh installation", which is precisely the failure the anchor exists to prevent.

### 3.4 Provisioning

```
php artisan vira:install-identity --generate     # first install only
php artisan vira:install-identity --show         # prints the id, never the secret
php artisan vira:install-identity --verify       # checks the files parse and match
```

`--generate` refuses if either file already exists. There is no `--force` on this
command; replacing an identity is a separate, owner-authorised procedure (§6).

## 4. Anchor format v4

```json
{
  "fmt": 4,
  "inst": "<32 hex chars — the id, in the clear>",
  "count": 3,
  "head": "<sha256 of the last record>",
  "ts": "2026-11-22T12:00:00+00:00",
  "kid": "<8 hex — first 8 of SHA256(install_key)>",
  "mac": "<HMAC-SHA256(install_key, canonical payload)>"
}
```

`kid` exists so a rotation of `INSTALL_SECRET` produces a **diagnosable** mismatch
rather than an anonymous MAC failure: "the anchor was written under key `a1b2c3d4`,
this host holds `9f8e7d6c`" is a sentence an operator can act on.

Validation order, which is also the order the error messages must follow:

1. `fmt` recognised → else `ANCHOR_INVALID`
2. `inst` equals this installation's id → else `ANCHOR_FOREIGN` (new state)
3. `kid` equals this installation's key id → else `ANCHOR_KEY_MISMATCH` (new state)
4. `mac` verifies under `install_key` → else `ANCHOR_INVALID`
5. `count`/`head` agree with the verified chain → else `LEDGER_AHEAD` / `ANCHOR_AHEAD`

Steps 2 and 3 are what today's code cannot do, because both values are functions of
the key rather than of the installation.

## 5. Lifecycle behaviour

### 5.1 Clone (staging copied from production)

The dump includes `storage/app/`, so the clone inherits `INSTALL_ID` and
`INSTALL_SECRET` and its anchors verify. **The design cannot prevent this** — see
§8. What it can do is make the condition *visible*:

- `vira:install-identity --verify` reports `IDENTITY SHARED` when
  `storage/app/.vira-install-id` matches a value already recorded in the
  application's own audit log *from a different hostname or a different database
  UUID*.
- The clone procedure documented in the deploy guide requires
  `--generate-after-clone` as an explicit step, so a clone that skipped it has a
  recorded deviation.
- `vira:migration-ledger-recover --check` reports the id in its output, so two hosts
  can be compared by hand in ten seconds.

This is detection, not prevention, and it must be described that way.

### 5.2 Backup

Both files must be in the backup set. The existing `vira:backup` container already
covers `storage/app/`; the requirement is that it covers these files too and that a
restore test asserts it. **A backup that omits the identity restores a host that
cannot verify its own ledger**, which is a restore failure discovered at the worst
possible moment.

### 5.3 Restore

| Restore source | Expected outcome |
|---|---|
| Same host, same identity | `HEALTHY` |
| Same host, identity file restored from an older backup with the same secret | `HEALTHY` if the ledger is not newer than the anchor; `LEDGER_AHEAD` otherwise, repairable |
| Different host, identity included | verifies — **and this is the clone case**, reported as `IDENTITY SHARED` |
| Different host, identity not included | `INSTALL_IDENTITY_MISSING`, every grant refused, migration blocked |

The last row is a hard stop by design. There is no "assume it is fine".

### 5.4 Server move

A genuine move (old host decommissioned) is a restore on the new host including the
identity files. The id follows the installation, not the machine, which is the whole
point: it survives new hardware, new containers and new paths.

### 5.5 `APP_KEY` rotation

Unchanged behaviour, and now provably so: `install_key` does not depend on
`APP_KEY`, so rotating `APP_KEY` **does not invalidate a single anchor**. The ledger
keeps verifying. This is a real improvement over today, where rotation was
diagnosed as `MARKER_INVALID` and required owner attention.

### 5.6 `INSTALL_SECRET` rotation

A distinct, rarer operation. It changes `kid`, so every existing anchor fails step 3
with `ANCHOR_KEY_MISMATCH`. The procedure is:

1. `--rotate-secret --prepare` writes the new secret as `.vira-install-secret.next`
   and re-signs the **current** anchor under the new key with a `prev_kid` field.
2. The next successful `diagnose` promotes `.next` to the live secret.
3. If the process dies between 1 and 2, both keys are on disk and the anchor's
   `prev_kid` tells the reader which one applies.

This is the only path that rewrites the anchor, it is owner-authorised, and it is
audited. It never runs automatically.

## 6. Migration from the current format

The existing anchor has `fmt: 3` and a MAC keyed from `APP_KEY`. Moving to `fmt: 4`
must not be a silent trust upgrade.

| Step | Action | Failure mode if skipped |
|---|---|---|
| 1 | Generate identity on every host, before any upgrade | grants refuse; no data loss |
| 2 | Run `vira:migration-ledger-migrate-anchor --check` | nothing happens, safe |
| 3 | The command verifies the **current** anchor under `APP_KEY`, then writes an `fmt: 4` anchor carrying the same `count`/`head` under `install_key` | an anchor that does not verify is **not** upgraded |
| 4 | Write the marker with `inst` and `kid` | a v2 marker without identity stays `MARKER_INVALID` |
| 5 | Retire `APP_KEY`'s role in the ledger | `APP_KEY` rotation still invalidates, as today |

**The rule that must not be broken:** an `fmt: 3` anchor that fails MAC validation
is **refused**, never re-signed under the new key. Re-signing an unverified anchor
launders the damage into a trusted witness — the exact attack the anchor exists to
detect. A ledger whose chain is v1 stays `LEGACY_UNVERIFIED` after migration; the
migration changes the *witness format*, never the *trust level of the records*.

## 7. Threat model

### 7.1 Defended against

| Adversary | Capability | Defended by |
|---|---|---|
| Remote attacker, no filesystem access | cannot read or write the ledger | nothing to do: the ledger is a local file |
| Attacker who can write the ledger file **only** | edits records | chain hashes + anchor count/head |
| Attacker who can write the anchor **only** | rewrites the witness | anchor MAC under `install_key` |
| Attacker who copies an anchor **from a host with a different identity** | transplant | `inst` mismatch → `ANCHOR_FOREIGN` |
| Attacker who deletes the anchor | resets evidence | `ANCHOR_MISSING`, never auto-repaired |
| Attacker who otherwise replays a spent nonce | reuses a grant | durable ledger + lock + chain |
| Attacker who steals `APP_KEY` but not the identity files | forge anchors, read data | anchors do not verify: `kid` mismatch |

The last row is the one that changes the security story: today, `APP_KEY` is enough
to forge a complete, verifying ledger. Under this design it is not, because the MAC
key is `HKDF(INSTALL_SECRET)`, which never leaves the host.

### 7.2 NOT defended against

| Adversary | Why it cannot be defeated here |
|---|---|
| **Write access to both the ledger and the identity files** | The MAC key is on the same disk as the data it authenticates. Anyone who can read `INSTALL_SECRET` can compute any MAC and rewrite everything consistently. **No local-file scheme closes this.** |
| Attacker who can read `INSTALL_SECRET` and also **re-sign** the whole history | A complete, self-consistent forgery verifies. The only countermeasure is an external witness (§8). |
| Attacker who copies the **whole** installation, identity included | It **is**, functionally, that installation. Detection is limited to the `IDENTITY SHARED` heuristic, which is advisory. |
| A root-level attacker on the host | Can read and write everything, and can patch the application to skip the check. Nothing in-process can stop this. |
| An attacker who controls the deploy pipeline | Can ship a build that does not verify. Supply-chain integrity is out of scope for this ledger. |

The honest summary: **this design raises the cost from "write one file" to "write
two files and know the derivation"**. It does not make forgery impossible for
someone with access to the state directory. Any claim stronger than that would be
false, and the documentation must say so.

## 8. The external witness (out of scope, named so it is not forgotten)

The only construction that defeats "attacker has write access to every local file"
is a witness outside the host: the anchor's `head` and `count` published somewhere
the attacker does not control — an append-only log, a second host, or a
transparency-style service.

That is a deployment dependency, not a library change, so it is **explicitly out of
scope for C-4**. It is named here because a reader who sees "identity" and
"HMAC with a key that is not APP_KEY" may reasonably conclude the problem is
solved. It is not. It is *reduced*.

## 9. Consequences

| | |
|---|---|
| **Positive** | staging→production transplant detected; `APP_KEY` rotation no longer invalidates the ledger; `APP_KEY` compromise no longer forges the ledger; a deleted identity fails closed and loudly |
| **Negative** | two more files to provision, back up and restore; a lost `INSTALL_SECRET` blocks all migrations until restored — a new stuck-host path, mitigated by a documented recovery but **not** eliminted; every host must be updated before the format changes |
| **Operational** | deploy runbook gains three steps; backup verification must assert the files are present; a clone procedure gains one required command |
| **Migration** | one-way, `fmt: 3` → `fmt: 4`, with a `--check` dry run and a hard refusal to upgrade an unverified anchor |

## 10. What this ADR does not do

It does not implement anything. No code, no command, no migration is added by this
document. `inst` remains `HMAC(APP_KEY-subkey, "install:" + base_path())` on the
current baseline, the transplant in §1 is still accepted as `HEALTHY`, and
`INSTALL_ID`/`INSTALL_SECRET` do not exist.

**`OWNER_ACCEPTED = 0`.** This is a proposal for a decision, and the decision is the
owner's because the cost — two new secrets in the deployment, a new stuck-host path,
and a one-way format migration — is operational, not technical.
