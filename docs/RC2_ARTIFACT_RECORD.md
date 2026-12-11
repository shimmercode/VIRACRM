# RC2 — Artifact Record

> **⚠ SUPERSEDED — THIS FILE DESCRIBES A BUILDER A ARCHIVE, NOT RC2.**
>
> The archive below was built by `tools/build-release-zip.mjs` (Builder A) at
> commit `430a017`. The owner's designated builder is
> `tools/release/build-package.mjs` (**Builder B**), and the official RC2 is the
> Builder B archive recorded in `docs/ACCEPTANCE_REPORT_RC2_BUILDER_B.md`.
>
> The Builder A artifact is retained deliberately as an independent
> experimental artifact for comparison. **It is not RC2.** Its files in Drive are
> content-restricted read-only, so they cannot be renamed to say so; this banner
> is the authoritative label.
>
> Official RC2: SHA-256
> `4d191cf17ba00d256ea06e915cbf3e4c6b6f7250f784a8b9940b6caf527a3611`,
> 107,415,069 bytes, 8,885 entries, base commit `99e3939bfdd6`.


**STATUS: RELEASE CANDIDATE — NOT PRODUCTION APPROVED**

This file records *where RC2 lives* and *what it hashes to*. It is not the
artifact and must not be treated as one. Requirement: a hash written into Git
proves intent, not custody — custody is the Google Drive copies below, and the
executed recovery test is what makes that claim checkable.

---

## 1. Identity

| field | value |
|---|---|
| Release | **RC2** |
| Status | Release Candidate — no production approval |
| Base commit | `430a01710deb` |
| Branch | `arena/3b43de84-viracrm` |
| Builder | `tools/build-release-zip.mjs` (Builder A) |
| Archive name | `rc2-A.zip` |
| **SHA-256 (whole archive)** | `605ba411df5af7e9b83bd871aae197257589a8d2c9a9ce51364ab722a2754ec1` |
| Size | 107,770,553 bytes |
| Entries | 7,879 |
| SHA-256 includes `.vendor-cache` fix | yes — `2063f89` |

The previous release, **RC1, is LOST ON DISK**. Its recorded hash
`40e13552…` belongs to an archive that no longer exists anywhere and must never
be attributed to this or any other archive. RC2 is a separate build with its own
independent hash; it is not a reproduction of RC1.

---

## 2. Where RC2 is stored

Primary custody: **Google Drive**, five files, all marked read-only
(content-restricted, owner-restricted, and `writersCanShare=false`) so the bytes
cannot be edited out from under the recorded hash.

| file | Drive id | bytes |
|---|---|---|
| `RC2-MANIFEST.md` | `1_DgstQsvzTdrqhJIHp86OOx0y1bdE-hz` | 1,756 |
| `rc2-A.zip.part0` | `1BnECPLZVtgxjBrRLqdWjFC1KLNR4BEil` | 26,942,639 |
| `rc2-A.zip.part1` | `1giSbwUwox4lgUUSRxE5Fh8a6-9_18f_q` | 26,942,639 |
| `rc2-A.zip.part2` | `1PNAZjiZ9fo9FSRAJ6ZWCfi2jnHKgFoKk` | 26,942,639 |
| `rc2-A.zip.part3` | `1OeOVclYN6vzQGLnQaFbfVa2_medDNN8M` | 26,942,636 |

The archive is split into four parts because the Drive connector's upload path
refuses files above 100 MB and the archive is 102.8 MiB.

### Reassembly

```
cat rc2-A.zip.part0 rc2-A.zip.part1 rc2-A.zip.part2 rc2-A.zip.part3 > rc2-A.zip
sha256sum rc2-A.zip
```

Expected: `605ba411df5af7e9b83bd871aae197257589a8d2c9a9ce51364ab722a2754ec1`

### Part hashes (SHA-256)

| part | sha256 |
|---|---|
| part0 | `51c46cf68bb1445618364303f410e195a3d1b94675e3c9b47cfee551cd480120` |
| part1 | `a1965b75be4a18e5dcd9fee240904dba38f1993264d732390edeb2a85f0ffdf2` |
| part2 | `caba95adbd6e772b87e190e3672a1558609d9646cc86c4b9dff77455f0e4b972` |
| part3 | `e37b7a0483d524ff2260760f10d6c5eb41b066789b718a4bec66cc8f1ac8c744` |

---

## 3. Recovery test — actually executed

Not a plan. The following was run and the outputs are the evidence:

1. All four parts were **downloaded back out of Drive** into a clean directory.
2. Each part's SHA-256 was recomputed — **4/4 matched** the table above.
3. The parts were concatenated and the whole archive hashed:
   - original:  `605ba411df5af7e9b83bd871aae197257589a8d2c9a9ce51364ab722a2754ec1`
   - recovered: `605ba411df5af7e9b83bd871aae197257589a8d2c9a9ce51364ab722a2754ec1`
   - `cmp` against the original: **byte-identical**.
4. The recovered archive was **extracted and executed** — not merely hashed:
   - `unzip -t`: no errors, 7,879 entries
   - autoloader parses
   - boots with **183 routes**
   - TOC PDF renders, 29,324 bytes
   - Persian PDF renders, 23,614 bytes, embedding only Vazirmatn

A hash match proves the bytes survived. Step 4 is what proves the surviving
bytes are a working application.

---

## 4. Write access

All five Drive objects are content-restricted read-only with
`owner_restricted: true`, and `writersCanShare` is false. Anyone holding a
credential that can edit Drive content still cannot silently rewrite a part
while leaving the recorded SHA-256 in place — an edit requires first lifting the
restriction, which is an attributable act.

**Rule:** any change to this artifact means a **new version and a new hash**.
The recorded hash is never carried over to a rebuilt archive. RC1 is the
precedent — a rebuilt archive is a new release, not the old one.

---

## 5. What is still not done

This record is about custody. It does not advance any gate:

| gate | status |
|---|---|
| G-1 | PASS |
| G-4 | PASS |
| G-5 | **PARTIAL** — Composer Scripts unverified; needs standard PHP CLI, not php-wasm |
| G-2 | BLOCKED — needs a real MySQL 8 |
| G-3 | BLOCKED — needs a staging domain with valid TLS |
| G-6 | BLOCKED — needs a real cPanel staging host |

RC2 is a release candidate. Nothing here authorises production.
