# RC2 — Delivery Report

**Verdict: NOT PRODUCTION READY. RC2 is a Release Candidate and nothing in this
report authorises production.**

Date: 2026-11-22 · Branch `arena/3b43de84-viracrm` · Base commit `430a01710deb`

---

## 1. RC1 — Lost / Historical

| field | value |
|---|---|
| Status | **LOST ON DISK — historical only** |
| Recorded SHA-256 | `40e13552…` |
| Recorded size | 107,341,640 bytes |
| Recorded entries | 8,858 |

The bytes are gone and cannot be reproduced. Two independent reasons:

- `dist/` is not tracked by Git, and the builder embeds a timestamp, so two runs
  of the same code produce two different archives. There is no reproducible
  byte sequence to rebuild.
- The sandbox was reset mid-project and took `dist/` with it.

**The recorded RC1 hash is not attributed to RC2 or to any other archive.** RC2
is a separate build with its own independent hash (§3). The RC1 record is kept
as history, including its loss reconciliation (8,858 = 8,773 + 85, with
`.vendor-cache` accounting for 2,835 of the 8,855 earlier entry count and a
residual of 3 traced to the `68633f8`→`01e295a` delta).

### Preventive measures already in place

- `tools/checks/release-freeze.mjs` now **fails loudly** when a frozen archive is
  absent, printing the recorded hash/size/entries and the reason
  `LOST_ON_DISK`, instead of passing quietly.
- RC2 is stored outside the workspace and was **verified by an executed recovery
  test** (§6), so the RC1 failure mode cannot recur for this release.

---

## 2. RC2 base commit

**`430a01710deb`** on `arena/3b43de84-viracrm`.

This descends from the `.vendor-cache` exclusion fix `2063f89` and therefore
satisfies the requirement that RC2 be built from a commit containing it.

The commit also carries three archive-blocking fixes found *during* RC2
preparation (§4) — none of which existed in RC1's builders.

---

## 3. RC2 identity

| field | value |
|---|---|
| Builder | `tools/build-release-zip.mjs` (Builder A) |
| Archive | `rc2-A.zip` |
| **SHA-256** | `605ba411df5af7e9b83bd871aae197257589a8d2c9a9ce51364ab722a2754ec1` |
| Size | 107,770,553 bytes |
| Entries | 7,879 |

Independently built with the second builder as a cross-check:

| field | Builder B — `tools/release/build-package.mjs` |
|---|---|
| Archive | `viracrm-1.0.0-430a01710deb.zip` |
| SHA-256 | `e8300005e82d5406d191a3d901b932db5d3acd3b2e17059aadd68642338b11fb` |
| Size | 107,400,239 bytes |
| Entries | 8,881 |

The two hashes differ because the builders emit different entry sets (Builder A
lists files only; Builder B adds 999 directory entries and a
`RELEASE-METADATA.json`). **Both were verified functionally identical** (§5).

---

## 4. The two builders — audit and three blocking defects found

Both builders were audited and both were **run**, with the output extracted and
executed. Running them is what found the defects; reading them did not.

### `.vendor-cache` — proven excluded in both paths

| check | Builder A | Builder B |
|---|---|---|
| rule present | yes (line 67 exclude) | yes (`/^\.vendor-cache\//`) |
| rule verified against finished archive | yes | yes |
| `.vendor-cache` entries in output | **0** | **0** |

Both builders already carried the fix; the requirement is satisfied by
measurement on the built archives, not by reading the rule.

### Defect 1 — Builder B pruned a runtime dependency (`myclabs/deep-copy`)

`myclabs` was on the dev-prune list, but `myclabs/deep-copy` is a **runtime**
dependency of `mpdf/mpdf`: `TableOfContents::insertTOC()` does
`new DeepCopy(true)` at `mpdf/src/TableOfContents.php:313`.

Measured on the built archive: boot was fine, every plain PDF was fine, and a
document with a table of contents died with
`Class "DeepCopy\DeepCopy" not found`. Neither size nor entry counts could have
caught this.

### Defect 2 — Builder A shipped an autoloader that could not parse

The generator emits paths fully quoted (`array('/home/u/VIRACRM/vendor/…')`).
The rewrite assumed the path sat inside an already-quoted literal, so it
produced `'__DIR__ . "/../.." . "/vendor/…"'` — a string literal, not an
expression. The archive failed to parse:

```
unexpected identifier "Carbon", expecting ")" in .../autoload_real.php on line 43
```

A second bug hid the first: the early-return guard tested only the second
replacement pass, so when every path was quoted the build printed
"0 absolute build path(s) rewritten", skipped the write, and shipped the
absolute paths. Both fixed; the guard now tests the total.

### Defect 3 — Builder B shipped a per-host runtime lock file

`storage/framework/migration.lock` is created on the host the first time a
guarded migration runs (`MigrationLock::path()` defaults to it) and is
gitignored. Builder B's directory walk included it, so the archive carried a
lock file for a host that never took one. Found by listing the archive's paths
and asking Git which are ignored; it was the only hit that was neither
intentional (`vendor/`, `public/build/`) nor already a policy decision.

### Defect 4 — Builder B pruned a second runtime dependency (`nunomaduro/termwind`)

Same class as Defect 1. `nunomaduro/termwind` is in `laravel/framework`'s
`require`, and `Illuminate\Console` calls `Termwind\renderUsing()` on every
styled artisan command. 10 test cases and `artisan migrate` died with
`Call to undefined function Termwind\renderUsing()`.

The prune list is no longer trusted on its own: each entry is now checked
against `composer.lock`, and a name is pruned only when every package it matches
lives in `packages-dev`. Anything reachable from `require` is kept.

---

## 5. Content checks on both RC2 archives

Run on the **extracted** archive in both cases.

| check | Builder A | Builder B |
|---|---|---|
| `.vendor-cache` | 0 | 0 |
| `tools/` | 0 | 0 |
| `tests/` | 0 | 0 |
| `.env` (`.env.example` present, as intended) | 0 / 1 | 0 / 1 |
| `*.sqlite` / `*.db` | 0 | 0 |
| `migration.lock` | 0 | 0 |
| `node_modules/` | 0 | 0 |
| absolute build paths outside `docs/` | **0** | **0** |
| absolute build paths in `docs/` (prose) | 19 | 19 |
| PHP parse errors | **0** of 5,858 | **0** of 5,858 |
| autoloader parses | yes | yes |
| boots | **183 routes** | **183 routes** |
| Persian PDF via real `PdfEngine` | 23,614 B | 23,614 B |
| TOC PDF (exercises the deep-copy path) | 29,324 B | 29,324 B |
| fonts embedded in output | Vazirmatn ×2 only | Vazirmatn ×2 only |

Both archives are functionally identical. Builder A is the designated artifact.

Vendor completeness inside RC2:

- `composer.lock` ships in the archive (correct — it is how a host reproduces
  the tree).
- **81/81** lock packages present in the shipped vendor.
- **0/7** `require-dev` packages present (intended; see §7).

---

## 6. Durable storage and the executed recovery test

### Where RC2 lives

Google Drive, five objects, all content-restricted **read-only**
(`owner_restricted: true`, `writersCanShare: false`):

| file | bytes |
|---|---|
| `RC2-MANIFEST.md` | 1,756 |
| `rc2-A.zip.part0` | 26,942,639 |
| `rc2-A.zip.part1` | 26,942,639 |
| `rc2-A.zip.part2` | 26,942,639 |
| `rc2-A.zip.part3` | 26,942,636 |

Split into four parts because the Drive upload path refuses files above 100 MB
and the archive is 102.8 MiB. Part ids, part hashes and reassembly instructions
are in `docs/RC2_ARTIFACT_RECORD.md`.

### The recovery test — executed, not planned

1. All four parts were **downloaded back out of Drive** into a clean directory.
2. Each part's SHA-256 recomputed — **4/4 matched**.
3. Concatenated and hashed:
   - original  `605ba411…54ec1`
   - recovered `605ba411…54ec1`
   - `cmp` against the original: **byte-identical**
4. The recovered archive was **extracted and executed**:
   - `unzip -t`: no errors, 7,879 entries
   - autoloader parses, **boots with 183 routes**
   - TOC PDF 29,324 B; Persian PDF 23,614 B, only Vazirmatn embedded

A hash match proves the bytes survived. Step 4 proves the surviving bytes are a
working application.

### Not achieved, stated plainly

**GitHub Releases as the primary store was not possible.** `uploads.github.com`
is blocked in this environment (DNS resolves to 20.29.134.22; every request
returns `000`), and the REST asset endpoint returns 404 from the allowlisted
host, so release assets cannot be uploaded at all. A release *metadata* tag can
be created; an artifact cannot. Release assets were the intended primary path
and this is a platform-side limitation, not a choice.

Write attribution is limited by what Drive's model allows: the objects are
read-only to everyone including the owning account, so an edit requires first
lifting the restriction, which is an attributable act. Google Drive is not
WORM storage and this is not claimed to be.

---

## 7. Vendor, Composer, and the 7 `require-dev` dependencies

### Vendor

Rebuilt earlier and re-verified inside RC2: **6,061 files**, 81/81 packages
matching `composer.lock` shasum and content file-for-file. This is a
script-driven rebuild, **not** a `composer install`.

### Real Composer

Composer **2.7.7**, built from source in the sandbox, was run against the
project:

| step | result |
|---|---|
| `composer validate` | valid, **with 7 lock errors** |
| `composer install --dry-run` | 81 packages, 0 to remove, 0 to add |
| platform requirements | 110 constraints / 0 failures / 16 extensions |
| autoload generation | content-hash matches |

### Composer Scripts — NOT VERIFIED

Still **not** run as real processes, for the same reason as before: php-wasm has
no `PHP_BINARY`, and every script that calls `@php` fails with
`Failed to locate PHP binary to execute`.

| script | status |
|---|---|
| `post-autoload-dump` | **NOT VERIFIED** (`@php artisan …`) |
| `post-update-cmd` | not run (`@php artisan …`) |
| `post-root-package-install` | not run (`@php …`) |
| `post-create-project-cmd` | not run (`@php …`) |
| `dev` | not run |

`php artisan package:discover` was run **independently of Composer** and
succeeded, so the command the scripts invoke works; what remains unverified is
Composer invoking it. That distinction is the whole reason G-5 is PARTIAL.

The earlier "ComposerScripts is not autoloadable" warning was investigated and
rejected as a false positive: the class resolves and `is_callable` returns true
with the project autoloader. It is an artifact of running `run-script`
standalone, not a product defect.

### The 7 `require-dev` dependencies — disposition: omitted

`fakerphp/faker`, `laravel/pail`, `laravel/pint`, `laravel/sail`,
`mockery/mockery`, `nunomaduro/collision`, `phpunit/phpunit`.

- None is required by any of the 81 installed runtime packages (checked by
  walking every `require` block).
- `composer.lock` ships in RC2 with 81 runtime packages and an **empty
  `packages-dev`**, consistent with the vendor tree beside it.
- The cost is not hidden: `composer validate --strict` reports 7 lock errors,
  one per entry. That is a true report of a real inconsistency.
- Closing it needs `composer update --lock`, which needs a standard PHP CLI.
  Deliberately **not** "fixed" by deleting the 7 from `composer.json` or
  hand-writing a `packages-dev` section — either would make the lock lie about
  what was resolved.

Full reasoning: `docs/REQUIRE_DEV_DISPOSITION.md`.

---

## 8. Vendor test suites

### Against the workspace vendor (earlier)

11/11 on `composer-integrity`, plus lock-acceptance and lock-fresh PASS — with a
temporary `APP_KEY` and `VIRA_BASE_DB`. The temporary `.env` was deleted; no real
`.env` exists and none was rewritten.

### Against the vendor inside RC2 (this round)

The suites were copied into the extracted archive and run there. This exposed a
limitation in the check itself that must be stated:

**`T-CMP-02` and `T-CMP-03`/`T-CMP-04` read `.vendor-cache/`, not `vendor/`.**
Against an archive — where `.vendor-cache` is correctly excluded — `T-CMP-02`
fails with "NOT installed" while `T-CMP-03`/`T-CMP-04` pass **vacuously** over an
empty set. So the 11/11 result validates cache metadata, not shipped code. That
does not make it worthless; it means it is not the test it looks like.

The real functional run against RC2's own vendor, using the project's own suite:

| run | result | cause |
|---|---|---|
| RC2 before Termwind fix | 49/59 | 10 failures: `Termwind\renderUsing()` (real, fixed) |
| RC2 after Termwind fix | **48/59** | 11 failures, **all one environmental cause** |

The 11 remaining failures are `Class "Normalizer" not found`.
`extension_loaded('intl')` is false in this PHP build: `ext-intl` is absent from
php-wasm, so `Normalizer` does not exist. This is an environment gap, not an
archive defect — `intl` is declared in `composer.json` and appears in the
platform-requirements check (`16 ext`, 0 failures).

**These failures are not claimed as a pass, and not claimed as a product bug.**
They cannot be resolved here.

### SQLite vs MySQL

Every vendor test above ran on **SQLite only**. **SQLite is not evidence for
MySQL.** G-2 stays BLOCKED.

---

## 9. mPDF fonts

Measured: `vendor/mpdf/mpdf/ttfonts` is **88 MB / 82 files — 68% of the vendor
tree**. The application's own `fontDir` points at `docs/assets/fonts`, and no
PDF template names a stock mPDF font.

Driving the **real** `PdfEngine` with Persian RTL content:

| font set | `ttfonts` | output | fonts embedded |
|---|---|---|---|
| full, 82 files | 88 MB | 26,934 B | Vazirmatn ×2 only |
| minimal, 9 files | 4.6 MB | **26,934 B** | Vazirmatn ×2 only |

Byte-identical output for a saving of ≈83 MB. **RC2 nevertheless ships all 82
fonts**, because:

1. The brief sets stability above size for RC2, and this is a change to the
   release's font dependencies.
2. A first, narrower trim **broke PDF generation** on TOC documents
   (`Cannot find TTF TrueType font file "DejaVuSerifCondensed.ttf"`) while plain
   documents still rendered — a failure mode a single happy-path render misses.
3. `CredentialPdf` has still never been executed: it needs a `Project` with
   `project_credentials` rows and the migrated database has none. Claiming the
   trim is safe for it would be an unfounded claim.

The measurement is recorded in `docs/MPDF_FONT_UTILISATION_RC2.md` so the next
release can act on it with a proper regression test.

---

## 10. Gate status

| gate | status | basis |
|---|---|---|
| **G-1** | ✅ PASS | accepted earlier |
| **G-4** | ✅ PASS | accepted earlier |
| **G-5** | ⚠️ **PARTIAL** | Composer Scripts unverified; `composer update --lock` not run; no standard PHP CLI |
| **G-2** | ⛔ **BLOCKED** | needs a real MySQL 8 — all runs were SQLite |
| **G-3** | ⛔ **BLOCKED** | needs a staging domain with valid TLS |
| **G-6** | ⛔ **BLOCKED** | needs a real cPanel staging host |

**No gate was moved with a mock or a stub.** The only status changes this round
are code fixes to the builders, each proven by building an archive and running
it.

### What is needed from the owner to move G-5

A host with a **standard PHP CLI** (not php-wasm). Then:

```
composer update --lock          # resolve the dev set into the lock
composer validate --strict      # expect valid, no errors
composer install                # from a clean vendor/
composer run-script post-autoload-dump
php artisan package:discover
```

Until that is run and verified, G-5 stays PARTIAL and this report will not claim
otherwise.

---

## 11. Summary

| question | answer |
|---|---|
| RC1 status | **Lost / Historical.** Hash never reattributed. |
| RC2 base commit | `430a01710deb` (includes `.vendor-cache` fix `2063f89`) |
| RC2 SHA-256 | `605ba411df5af7e9b83bd871aae197257589a8d2c9a9ce51364ab722a2754ec1` |
| Size / entries | 107,770,553 bytes / 7,879 |
| Both builders audited | yes — and **4 defects found by running them** |
| `.vendor-cache` excluded, both paths | **proven: 0 entries in both outputs** |
| dev/test tools in archive | 0 (`tools/`, `tests/`, `node_modules/`, `.agents`) |
| PHP lint | 0 parse errors across 5,858 files |
| absolute paths / test artifacts | 0 outside `docs/` |
| Vendor | 6,061 files, 81/81 lock packages, script rebuild — **not** `composer install` |
| Composer Scripts | **NOT VERIFIED** |
| Vendor suites on RC2's vendor | **48/59**, 11 failures all `ext-intl` absent |
| SQLite vs MySQL | SQLite only — **not** evidence for MySQL |
| mPDF fonts | 82 kept; an 83 MB safe trim was measured and **deferred** |
| Durable storage | Google Drive, read-only, 4 parts + manifest |
| Recovery test | **executed** — byte-identical, and the recovered archive boots |
| Gates | G-1 ✅ · G-4 ✅ · G-5 ⚠️ PARTIAL · G-2/G-3/G-6 ⛔ BLOCKED |

**No production authorisation. RC2 is a Release Candidate.**
