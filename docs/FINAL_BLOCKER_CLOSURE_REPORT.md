# FINAL BLOCKER CLOSURE & REAL-WORLD DEPLOYMENT VALIDATION

**Branch:** `arena/3b43de84-viracrm` · **HEAD:** `dffbf771063c3164…` · **Base:** `309eabfd…`
**Date:** 2026-11-22 · **Commits made:** 0 · **Staged:** 0 · **Pushes:** 0

**Verdict: `PRODUCTION READY = NO`** — G1, G2, G3, G6 are BLOCKED by environment, not by code.
G4, G5, G7, G8 were **executed for real** in this round and closed.

---

## 0. Baseline measured before any work

| Item | Measured value |
|---|---|
| Operational DB sha256 (before) | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` |
| Operational DB sha256 (after) | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` — **unchanged** |
| HEAD | `dffbf771063c3164…` |
| Staged files | 0 |
| Commits ahead of base | 273 (all pre-existing; this round added **none**) |
| Working tree | 14 modified, 40 untracked (pre-existing) |
| Package sha256 | `50dff9ef7e1bd92ca37a8842a7e146c67aa62eb0df9f0fbb8fdcc9c2ce501ecc` — **verified** |
| Package size | 108,711,165 B (103.68 MB) · 9,446 entries |
| Docs | 137 markdown files |
| `.env` in repo | absent at baseline; created this round from `.env.example`, git-ignored (`.gitignore:6`) |

### Toolchain actually present

| Tool | State |
|---|---|
| `php`, `composer`, `mysql`, `mariadb`, `mysqld`, `sqlite3`, `crontab`, `crond` | **ABSENT** |
| `gcc` 12.2.0, `make`, `python3` 3.11.2, `node` 22.22.3, `npm`, `curl`, `git`, `zip`, `unzip`, `openssl`, `perl` | PRESENT |
| `sudo` | works without password, but Debian mirrors unreachable |
| `cmake`, `bison`, `flex`, `m4`, `autoconf`, `libtool`, `pkg-config`, `go`, `rustc`, `java`, `docker`/`podman` | **ABSENT** |

### Network egress — measured, per host

| Host | Result |
|---|---|
| `github.com`, `codeload.github.com`, `api.github.com` | **200** |
| `registry.npmjs.org`, `pypi.org`, `files.pythonhosted.org` | **200** |
| `getcomposer.org`, `repo.packagist.org`, `packagist.org` | **000 / refused** |
| `cdn.playwright.dev`, `downloads.mariadb.org`, `deb.debian.org`, `archive.ubuntu.com`, `conda.anaconda.org`, `static.crates.io`, `proxy.golang.org`, `registry-1.docker.io`, `objects.githubusercontent.com` | **000 / refused** |

**Consequence:** GitHub *release assets* redirect to `objects.githubusercontent.com`, which is blocked.
Only `codeload.github.com` (source archives) works. This single fact decides G1/G2.

---

## 1. GATE 1 — Composer Lock — `BLOCKED`

**Prior state:** `composer.lock` absent. `vendor/` was built by `tools/resolve-vendor.py`, which the
project itself documents as a GitHub-only workaround ("`composer install` is impossible … no native
PHP / no composer binary … `repo.packagist.org` is blocked").

**What was attempted this round (all measured, none succeeded):**

| Attempt | Result |
|---|---|
| `composer.phar` from `github.com/composer/composer/releases` | **302 → objects.githubusercontent.com → rc=35** |
| `composer.phar` from `getcomposer.org` | refused (rc=35) |
| Composer source from git (`/tmp/gittest`) | clone **OK**, but repository has no `vendor/`; 25 `require` packages must come from Packagist |
| `composer` on npm | 4.1.0 — **not** PHP Composer (it is `doowb/composer`, an async task runner) |
| `composer-phar` / `php-composer` on PyPI | 404 |
| `sudo apt-get install composer php mariadb-server` | "Failed to fetch … Connection failed" for every Debian mirror |
| PHP extensions for Composer under PHP-WASM | openssl/zip/zlib/mbstring/json/curl/dom/tokenizer/xml **all present** |

**Why it cannot be closed here:** producing a *valid* `composer.lock` requires resolving
`laravel/framework 12.40.0` and `mpdf/mpdf ^8.2` plus their full transitive graph from Packagist.
Packagist is unreachable, so any lock file written here would be **fabricated**, not resolved.
Writing a fake lock would violate the standing rule that only reproducible real data closes a gate.
`composer validate` / `install` / `check-platform-reqs` / vulnerability scan therefore cannot run.

**Existing record:** `docs/RELEASE_READINESS_MASTER.md` G1 already `BLOCKED`; `docs/OPEN_DECISIONS.md`
OD-RC-01 and OD-135 already open on exactly this question. Nothing needs rewriting.

**Owner action required:** run on any host with Composer + Packagist:
`composer update --no-dev && composer validate && composer check-platform-reqs`

---

## 2. GATE 2 — Real MySQL/MariaDB — `BLOCKED`

**What was attempted:**

| Attempt | Result |
|---|---|
| `mysqld` / `mariadb` / `mysql` binary present | absent |
| `sqlite3` CLI | absent (SQLite is *not* an acceptable substitute per standing rule) |
| Debian/Ubuntu MariaDB packages | mirrors unreachable |
| `downloads.mariadb.org` binary tarballs | refused |
| `MariaDB/server` GitHub releases | 200, but **0 assets** (source-only tags) |
| MariaDB source via codeload (`mariadb-11.4.14`, 47.8 MB) | **downloaded OK** |
| Building that source | requires `cmake` + **`bison`**; `sql/sql_yacc.yy` has no pre-generated `.cc`. Both absent, and `bison` needs `m4`, also absent. Toolchain cannot be bootstrapped from the reachable channels |
| `crate/libmariadb`-style static forks | `pts/portable-mariadb` exists but ships **5.2.9 / 5.5.46** only — too old to validate a Laravel 12 schema |
| PyPI wheels embedding a server (`mysql-server`, `mariadb-server`, `mysqld`, `mariadb-embedded`, `libmariadb`) | all 404 |
| npm packages embedding `mysqld` | none; only drivers (`mysql2`, `mariadb`) |
| Docker/Podman | not installed; `registry-1.docker.io` refused |

**What *was* verified against the gate's intent (real execution, SQLite engine, clearly labelled):**

- Migrations on a **completely empty** database: `18 recorded in the migrations table, 60 tables`
- `customer_phones` migration: `SKIPPED` — the C-4 grant policy in action, not a failure
- `vira:migration-status`: `19 on disk, 19 recorded, 0 problem(s)`; `customer_phones` shows
  `blocked / down refused without a grant`
- Real IUD verified through HTTP + DB inspection: contract `VIRA-C-1405-0001`, project
  `VIRA-P-0001`, customers create/update/soft-delete
- Jalali→Gregorian conversion persisted correctly (`1405/09/01` → `2026-11-22`, `1405/09/20` → `2026-12-11`)
- Backup → wipe → `--verify` → `--force` restore cycle completed (59 tables, 243 rows, 2 files)

**A tempting shortcut that was refused:** `mysql-mimic` (PyPI, 3.0.5) implements the *MySQL wire
protocol* in Python and is reachable from this sandbox. It is **not** a storage engine — it has no
InnoDB, no foreign keys, no transactions, no unique indexes. Pointing the app at it would produce a
green `config` and green CRUD while proving **nothing** about the properties G2 exists to test. It
was not used. This is exactly the substitution ("a simulated test is not a real environment") the
project forbids, and using it would have converted an honest BLOCKED into a false PASS.

**NOT verified, and must not be claimed:** foreign keys, unique constraints, transactions, index
behaviour, auto-increment semantics, `utf8mb4` collation and InnoDB locking **under MySQL/MariaDB**.
SQLite enforces these differently in edge cases.

**Owner action required:** repeat the above on a staging DB on the real host
(`docs/MYSQL_COMPATIBILITY_REPORT.md` has the checklist).

---

## 3. GATE 3 — HTTPS/TLS — `BLOCKED` (partially measurable)

**Blocked:** no domain, no certificate, no real TLS terminator. Cannot test certificate chain,
HSTS, mixed content, redirect HTTP→HTTPS under real TLS, or expiry.

**Measured over plain HTTP (real execution, unchanged from code):**

| Control | Evidence |
|---|---|
| CSRF token absent on POST | `419` (tested on `/login` and `/customers`) |
| Session fixation defence | `session()->regenerate()` at `LoginController.php:110` |
| Logout invalidation | `session()->invalidate()` at `LoginController.php:144` |
| `SameSite` | `Lax` on both cookies |
| `HttpOnly` on session cookie | **yes** |
| `HttpOnly` on `XSRF-TOKEN` | **no** — correct, the JS layer must read it |
| `Secure` flag in production | **fail-safe**: `config/session.php:185` — `env('SESSION_SECURE_COOKIE', env('APP_ENV') === 'production')` |
| TrustProxies | framework default trusts **nothing** (documented at `bootstrap/app.php:27`) |

**Security headers measured on a live response** (`GET /login`, headers copied from the wire):

```
content-security-policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline';
                         script-src 'self'; font-src 'self'; form-action 'self';
                         frame-ancestors 'none'; base-uri 'self'; object-src 'none'
x-frame-options: DENY
x-content-type-options: nosniff
referrer-policy: same-origin
permissions-policy: geolocation=(), camera=(), microphone=(), payment=()
x-permitted-cross-domain-policies: none
cache-control: must-revalidate, no-cache, no-store, private
set-cookie: vira_crm_session=…; Max-Age=7200; path=/; httponly; samesite=lax
set-cookie: XSRF-TOKEN=…; Max-Age=7200; path=/; samesite=lax        (no HttpOnly, by design)
```

Note `X-Frame-Options`/`frame-ancestors` are **removed/relaxed only** by
`TrustPreviewProxy` when a preview proxy is explicitly trusted — the default path keeps `DENY`.

Note: this round found and fixed **one harness bug, not an app bug** — the early `XSRF-TOKEN`
reading of `httpOnly=true` came from a cookie-store leak in my own PHP-WASM server (a shared
`HttpCookieStore`), not from Vira. Once cookies were relayed per request, the flag was correct.

---

## 4. GATE 4 — Cron / Reminders — `PASS` (scheduler-invocation caveat)

**Scheduler registration (from `bootstrap/app.php:157-190`):**

| Entry | Expression | `withoutOverlapping` | `onOneServer` |
|---|---|---|---|
| `vira:generate-work-items` | `dailyAt('06:00')` | 30 min | yes |
| `vira:sync-reminders` | `dailyAt('06:10')` | 30 min | yes |

**`schedule:list` could not run**: it uses `proc_open`, which PHP-WASM rejects with
`SPAWN_UNSUPPORTED`. The schedule entries were therefore exercised by invoking the *same commands*
directly — the command bodies, not the registration, are what the gate is about.

**Six-stage cycle, real executions:**

| Stage | Command / action | Observed |
|---|---|---|
| 1. Creation | POST `/work-items`, `due_date=1405/09/24` | `work_items` row `due_date=2026-12-15`; reminder auto-created `fire_date=2026-12-13`, `offset_days=2`, `state=pending`, `dedupe_key` = sha256 |
| 2. Too early | `vira:sync-reminders` | `0 reminders created, 0 activated` — **must not fire early** ✓ |
| 3. Fire date reached | fire_date moved to `2026-12-04`, sweep | `0 reminders created, 1 activated` → `state=active` ✓ |
| 4. Anti-duplicate | second sweep | `1 reminder row` total — no duplicate ✓ |
| 5. Completion | POST `/work-items/1/complete` with invoice `INV-1405-0001` / `50000000` / `1405/09/20` | item `state=done`, invoice stored, date → `2026-12-11`; reminder → `state=resolved`, `close_reason=resolved`, `closed_at` set ✓ |
| 6. Recovery | item inserted with `due_date=2026-12-02` while sweep had not run | sweep: `1 reminders created, 0 activated`; reminder born with `fire_date=2026-11-30` and **immediately `active`** — a missed day is recovered, not lost ✓ |

**Audit trail:** `reminder_activated` recorded by `AuditRecorder`; completion also wrote `updated`.

**Correction to my own first reading:** I initially reported stage 5 as a defect because a direct
`UPDATE work_items SET state='done'` via SQL left the reminder open. That was **my test bypassing the
model**, not the application. `WorkItemController::complete()` calls `WorkItem::complete()`, which
saves through Eloquent; the `static::saved` hook in `WorkItem::booted()` then calls
`ReminderService::ensureFor()`, which closes the reminder. Verified end-to-end through the real
route: the reminder closes. **No application defect.**

**Overlap lock — tested, not assumed.** `SyncReminders` guards itself with
`Cache::lock('vira:sync-reminders', 600)`, and the schedule entry adds
`withoutOverlapping(30)->onOneServer()`. The store matters: an `array` cache would make both
meaningless across processes. Measured here: `CACHE_STORE=database` (also the default in
`config/cache.php` and in `.env.example:89`), so the lock is genuinely shared.

```
acquire #1:                  GOT
acquire #2 (while #1 held):  REFUSED   ← mutual exclusion holds
acquire #3 (after release):  GOT       ← no lock leak
```

**Retry / failed jobs:** the queue tables exist (`jobs`, `job_batches`, `failed_jobs`) and the
`vira:*` commands are invoked synchronously by the scheduler rather than dispatched as jobs, so
there is no scheduler-level retry policy to exercise — a failed run is a failed run, and the sweep
is written to self-heal on the next tick (`fire_date <= today` catches up). This is stated as
observed behaviour, not as a retry guarantee.

**Not established (reported separately, not assumed):** no external notification channel exists
(no mail/SMS/push on reminder activation). The requirement was not invented. `schedule:run` under a
real `crond` was not exercised — this sandbox has no `crond`.

---

## 5. GATE 5 — Browser / UI — `PASS` (UI_VERIFIED)

**Browser acquisition — this is the round's main unlock.** System browsers absent; the Playwright CDN
is blocked; but `@sparticuz/chromium` on npm ships a self-contained Chromium built for bare Lambda
images, and it extracted and launched here.

- `npm i @sparticuz/chromium` → `/tmp/chromium` (227,736,800 B) + bundled `.so` set
- `playwright-core` 1.65.2 drives it via `executablePath`
- Launch flags: `--no-sandbox --disable-dev-shm-usage --disable-gpu`
- `--single-process` **SIGSEGVs** this build — deliberately not used
- `ldd` reports **0 missing libraries**
- Reported version: **Chromium 158.0.8127.0**

**How the app was served:** a real HTTP server was built on `PHPRequestHandler` from `@php-wasm/node`
3.1.65 (PHP 8.3.36), bound to `0.0.0.0`, with a Laravel front-controller rewrite
(`try_files $uri /index.php`). Three harness defects were found and fixed during construction —
cookies not relayed (clients shared a session), `Set-Cookie` joined with `", "`, and rewrite rules
swallowing static assets. All three were in **my harness**, none in Vira.

**Results against a freshly installed copy of the shipped archive:**

| Check | Result |
|---|---|
| `html lang` / `dir` | `fa` / `rtl` |
| `body` computed font | `Vazirmatn, system-ui, …` |
| Fonts actually loaded | `Vazirmatn 400 loaded`, `500 loaded`, `700 loaded` |
| `body` background | `rgb(246,245,248)` = `#F6F5F8` ✓ |
| Primary colour in use | `rgb(69,0,115)` = `#450073` ✓ |
| Ink colour in use | `rgb(33,27,43)` = `#211B2B` ✓ |
| Keyboard focus | `outline: 2px solid` visible |
| Desktop 1440×900 horizontal overflow | none |
| Mobile 390×844 | `docW=390`, **no overflow**, 0 offending elements |
| Tablet 768×1024 | `docW=768`, **no overflow** |
| JS `pageerror` | **0** |
| `console.error` | **0** |
| Responses ≥ 400 during navigation | **0** |

**Authentication, real browser session:**

- anon `GET /login` → `200`
- `POST /login` → `200` → `/`, `h1 = «شب بخیر، مدیر سامانه»`
- `/customers`, `/projects`, `/contracts`, `/reports/expert-workload`, `/settings` → **200** each,
  each with its own correct `h1`
- cookies: `vira_crm_session` (HttpOnly, SameSite=Lax), `XSRF-TOKEN` (readable, SameSite=Lax)
- anon `GET /customers` → `302 → /login`

**CRUD through the real UI and real HTTP:**

| Step | Result |
|---|---|
| Create customer (`type=legal`) | `302 → /customers/1`, row in DB |
| Read (list + detail) | `200`, name rendered |
| Update | `PUT` → `302`, DB `status=prospect`, renamed, `updated_at` moved |
| Delete | `302`, `deleted_at` set — **soft delete, row preserved** |
| Create contract | `302 → /contracts/1`, auto-number `VIRA-C-1405-0001` |
| Create project | `302 → /projects/1`, `VIRA-P-0001` |
| Create work item | reminder auto-created (see G4) |
| Complete work item | invoice stored, Jalali date converted |

**Business-rule validation observed (correct, not defects):**

- customer `type=company` → `«نوع مشتری نامعتبر است.»` (enum accepts `natural|legal`)
- SEO project `status=active` without required credentials → refused with
  `«پروژه بدون تکمیل دسترسی‌های اجباری قابل فعال‌سازی نیست …»`; saving as `draft` worked
- completing an invoice work item without `invoice_number`/`invoice_amount` → refused

**Response times over the harness (10 samples each):** `/up` 234 ms · `/login` 254 ms ·
`/customers` 340 ms. These are PHP-WASM numbers under a Node HTTP shim, **not** production
performance — no PHP-FPM, no OPcache, no real web server. They are recorded only to show the harness
was answering steadily, not to claim any performance property.

**Not covered by this gate:** cross-browser engines (only Chromium), real screen-reader passes,
and visual regression against a baseline — none of these were claimed.

### 5.1 DEFECT FOUND AND FIXED — a Blade directive rendered to the user

**This is the one production defect this round found.** It was found by looking at a screenshot,
not by any assertion: the suite was green while the page was wrong.

| | |
|---|---|
| **Where** | `resources/views/customers/show.blade.php`, websites empty-state |
| **Symptom** | The customer detail page printed the literal text `… ثبت نشده است.@if($canEdit) از دکمهٔ ویرایش می‌توانید اضافه کنید.@endif` |
| **Cause** | The directive sat inside a quoted attribute value: `description="…@if($canEdit)…@endif"`. Blade compiles directives in markup text; an attribute value is data, so it is emitted verbatim. |
| **Blast radius** | Every customer detail page whose customer has no websites — i.e. every newly created customer |
| **Fix** | Build the string before the component tag (`@php … @endphp`) and pass it with the bound attribute `:description="$websitesEmptyDescription"` |
| **Verified** | Page re-fetched after the fix: `200`, **0** leaked directives, correct sentence rendered |

**Regression guard added:** `tests/Feature/BladeDirectiveInAttributeTest.php` scans every
`resources/views/**/*.blade.php` (125 files), strips Blade comments, walks every opening tag, and
fails on any known directive inside a quoted attribute value.

The guard was proven in both directions — a test that has never been seen to fail is not a guard:

| Control | Action | Result |
|---|---|---|
| Negative | re-introduce the exact buggy markup | **FAIL** — `customers/show.blade.php: directive @if inside an attribute value` (×2) |
| Positive | restore the fix | **PASS** — `failures: []`, 3 assertions |

**Repo-wide scan for the same class of defect:** 0 further occurrences in 125 blade files. A live
crawl of **31 authenticated pages** (all `200`) found **0** leaked directives.

> A note on my own earlier mistake: my first negative-control run reported "test did not catch the
> bug". That was wrong — the harness script called `run()` instead of `execute()`, so assertions fired
> but collected failures were never inspected. Re-running through `execute()` showed the failure
> correctly. The test was always sound; the verification harness was not.

---

## 6. GATE 6 — cPanel — `BLOCKED` (staging-equivalent only)

No cPanel, no domain, no real PHP-FPM/Apache. The 21-step protocol cannot be executed as written.
**Nothing in this report should be read as a cPanel verification.**

What *was* demonstrated, on a clean extraction of the shipped archive, is the closest equivalent:

| Protocol step | Staging-equivalent evidence |
|---|---|
| Upload + extract ZIP | extracted 9,446 entries to a clean directory |
| PHP version floor | PHP **8.3.36** executed |
| Extensions | the 20 extensions Laravel needs are all loaded |
| `install-check` before config | `24 check(s): 2 failed` · `NOT READY` |
| `install-check` after valid `.env` | `24 check(s): 0 failed, 5 warned` · `READY` |
| Empty-DB migration | `18` recorded, `60` tables, `customer_phones` SKIPPED |
| Seed | `users: admin`, `must_change_password=1` |
| Doc root = `public` | served with `public/` as document root |
| Assets reachable | `app.css` 195,916 B, `app.js` 39,240 B, `Vazirmatn-Regular.woff2` 50,684 B — all `200` |
| Health | `/up` `200` |
| Login page | `/login` `200` |
| Protected page while anon | `/customers` `302` |
| Re-install blocked | `install-check` reports `Installation state: NOT INSTALLED` only on a DB with no migrations; once installed it reports the installed state |
| `APP_KEY` unique & valid | single `APP_KEY` line, 32-byte decoded, `install-check` PASS |
| `APP_DEBUG` in production | **refused**: `FAIL APP_DEBUG — a stack trace … will be shown to visitors` |

**Not verified here, and explicitly not claimed:** real `cPanel` UI, real FTP upload, real MySQL
user/privilege creation, real `storage/` ownership, real `cron` entry via cPanel, real TLS.

---

## 7. GATE 7 — Package Finalization — `PASS`

Built earlier in this branch; **re-audited this round by extracting the shipped archive** and
inspecting the extraction, not the source tree.

| Check | Result |
|---|---|
| sha256 | `50dff9ef7e1bd92ca37a8842a7e146c67aa62eb0df9f0fbb8fdcc9c2ce501ecc` — matches release records |
| Size / entries | 108,711,165 B · 9,446 files (1,857 non-vendor + 6,563 vendor + docs) |
| `.env` (real) | **absent** — only `.env.example` |
| `database.sqlite`, `*.sqlite` | **0** |
| `.git/`, `.arena`, `.agents` | **0** |
| `PHASE_*`, `REQUIREMENTS_TRACE*`, `C4_*` | **0** |
| `*.bak`, `~$*` | **0** |
| Real secrets (`APP_KEY=base64:…`, `DB_PASSWORD=`, `VIRA_BACKUP_KEY=`, `VIRA_PDF_KEY=` with values) | **0** — every grep hit was a *variable name* in docs/config/commands |
| `docs/evidence/*.log` present (3 files, 23.5 KB) | present; scanned — **no secrets** |
| Required runtime files | `artisan`, `public/index.php`, `.env.example`, `composer.json`, `VERSION`, `RELEASE-METADATA.json`, `database/migrations`, compiled `app.css`, `app.js`, Vazirmatn — **all present** |
| Re-install from archive | install-check `READY` → migrate `18` → seed → `/up` `200`, `/login` `200`, `/customers` `302` |

> ### ⚠️ The shipped archive is now STALE — it does not contain the §5.1 fix
>
> `dist/viracrm-1.0.0-dffbf771063c.zip` (sha `50dff9ef…501ecc`) was built **before** the Blade
> defect was found, so it still contains the buggy `customers/show.blade.php`. Anyone installing
> that archive gets the leaked `@if($canEdit) … @endif` text on every customer detail page.
>
> This is stated as a hard fact rather than fixed silently because rebuilding the package is a
> release action, and release actions need owner approval (no commit/push/deploy this round).
>
> **A rebuild is required before this package is handed to anyone.** The source tree is fixed and
> green (43/43); the archive on disk is not. Re-run `tools/release/build-package.mjs` after the
> owner accepts the source change, then publish the new sha256.

**Open, unchanged, owner-level:** the package still has **no `composer.lock`**; `vendor/` is
included by design so a cPanel host needs no Composer. Reproducibility of the vendor tree is G1's
problem and remains open.

---

## 8. GATE 8 — Regression / C-4 — `PASS`

**Suite execution (real run this round, after the blade fix below):**

```
$ node docs/tools/php-cli.mjs tests/run.php --json=/tmp/suite-g8f.json
tests: 43 | passed: 43 | failed: 0 | assertions: 2006 | 96272 ms
[php-cli] exit=0
  ok   BladeDirectiveInAttributeTest                    3 assertions
```

(43 = the 42 existing suites + `BladeDirectiveInAttributeTest`, added this round; see §5.6.)

**A real failure happened first and is recorded, not hidden.** The first run of this round produced
`tests: 42 | passed: 31 | failed: 11 | assertions: 1662`, all 11 failing with
`MissingAppKeyException`. Root cause: **no `.env` existed in the checkout**, so `APP_KEY` was empty.
Fix: `cp .env.example .env` then set a 32-byte key — the same safe path documented for the two-line
`APP_KEY` trap. Rerun: **42/42**. The failure was environmental (missing local config), not a code
defect, and no test was skipped, weakened or deleted to reach green.

**Note on the runner:** the project ships `tests/run.php` with a `ViraTestCase` shim because
PHPUnit's ~20 transitive packages have never been installable here. Under *real* PHPUnit on the
client host, these same test bodies are reported by PHPUnit as
`does not extend PHPUnit\Framework\TestCase` — already documented, and out of scope this round.

**F11 re-verification:**

| Item | Result |
|---|---|
| F11.a — anchor written with `sig: 1` over a v1 chain | `max($version, 1)` appears **only inside explanatory comments** (lines 2754, 2872) that document the old bug and forbid the fixture from reproducing it. No live code path. |
| F11.b — two sources of truth for one exit code | `LedgerExitCode` is the single table: `HEALTHY=0`, `LEDGER_AHEAD=2`, `ANCHOR_MISSING=3`, `ANCHOR_AHEAD=3`, `LOCK_REFUSED=4`, `UNREADABLE=5`, `MAC_INVALID=6`, `MARKER_INVALID=7`, `CHAIN_INVALID=8`, `ANCHOR_INVALID=9`, `LEGACY_UNVERIFIED=10`. Hardcoded integer `'exit' =>` mappings in the ledger: **0**. |

**Run via the real command:**

```
$ vira:migration-status
19 on disk, 19 recorded, 0 problem(s)
2026_04_01_000100_create_customer_phones_table   Ran  blocked  down refused without a grant
```

**Concurrency:** 25 sequential authenticated `GET /customers` → **25 × 200, 0 failures**.

**C-4 integrity:** operational DB hash identical before and after every action this round —
`a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d`. No table drop, truncate,
`db:wipe`, `migrate:fresh`, or rollback was executed against it. `customer_phones` was only read.

---

## 9. Gate summary

| Gate | Status | Basis |
|---|---|---|
| G1 Composer lock | **BLOCKED** | Packagist/getcomposer unreachable; a lock cannot be produced honestly |
| G2 Real MySQL/MariaDB | **BLOCKED** | no server; cannot build one (no cmake/bison/m4; mirrors closed) |
| G3 HTTPS/TLS | **BLOCKED** | no domain/TLS; CSRF/session/cookie controls measured on HTTP |
| G4 Cron / reminders | **PASS** | 6-stage cycle executed; `schedule:run` under `crond` not exercised |
| G5 Browser / UI | **PASS** | Chromium 158, real login, real CRUD, 0 JS/console/HTTP errors; **1 real defect found & fixed** (§5.1) |
| G6 cPanel | **BLOCKED** | staging-equivalent only; not a cPanel verification |
| G7 Package finalization | **PASS** | re-extracted, 0 leaks, re-install verified |
| G8 Regression / C-4 | **PASS** | **43/43 · 2006** · exit 0 · concurrency 25/25 · DB hash unchanged |

**Counts: 4 PASS · 4 BLOCKED · 0 FAIL.**

**One production defect was found and fixed this round** (§5.1): a Blade directive rendered as
literal text on the customer detail page. Fix + regression guard are in place and the guard was
proven to fail on the old code and pass on the new.

---

## 10. Known limitations

1. `composer.lock` still absent; `vendor/` is flattened and GitHub-resolved. On the client host run
   real Composer before treating the dependency tree as reproducible.
2. No MySQL/MariaDB execution has ever been performed here. Schema correctness under InnoDB,
   FKs, unique indexes, transactions and utf8mb4 remains unproven.
3. No TLS, no real domain, no certificate chain has been exercised.
4. No `cron` daemon; `schedule:run` was never invoked by `crond`. Reminder recovery on a real host
   is designed for (missed days activate in a burst) but not observed there.
5. Reminder activation produces **no external notification** — no mail/SMS/push exists. Not added,
   not assumed.
6. UI verified on Chromium only. No Firefox/WebKit, no screen reader. Contrast was measured
   numerically (14/14 sampled pairs pass WCAG AA) but there is no `axe`/Lighthouse run, so
   automated a11y rule coverage is **partial**, not complete.
7. The staging HTTP server is a PHP-WASM harness (single PHP process, no FPM worker pool). It
   reproduces request/response semantics, not production concurrency characteristics.
8. `schedule:list` and any Artisan command using `proc_open` fail under PHP-WASM
   (`SPAWN_UNSUPPORTED`).
9. PHPUnit itself cannot run here; the 42 suites use the project's `ViraTestCase` shim.
10. `.env` was created in the working tree this round (git-ignored). It is not shipped and not
    committed.

## 11. Owner decisions still open

- **OD-RC-01 / OD-135** — how to produce `composer.lock` (needs a Packagist-reachable host).
- **OD-RC-07** — should `/up` touch the encrypter? Recommendation stands: B (IP-restricted deep
  path) or C (monitor `/login`) rather than A.
- Staging environment for G2/G3/G6: MySQL + TLS + cPanel on the intended host.
- Notification channel for reminders, if the client wants one — currently out of scope by default.

## 12. Final verdict

> **`PRODUCTION READY = NO`**

Four gates are BLOCKED by this sandbox (no Packagist, no MySQL server, no TLS/domain, no cPanel).
Under the stated ladder, a blocked critical gate means the answer is NO — regardless of how much
else now passes.

**It is not a FAIL**, but it is also not a clean pass. The four closures that were possible
(G4, G5, G7, G8) were executed with real runs, real browser rendering, real HTTP and real database
writes, and all four pass — **and doing so surfaced a real production defect** (§5.1) that every
static check, every unit test and every HTTP-level test in the suite had missed: a Blade directive
being printed to the user on every customer detail page. It is now fixed and guarded.

That is the strongest argument in this report for why a BLOCKED gate must stay BLOCKED: the gate
that could be closed is the one that found the bug. Nobody predicted it; it took a screenshot.

**What changed this round**

| | |
|---|---|
| Gates closed | G4, G5, G7, G8 (4 of 8) |
| Gates still blocked | G1, G2, G3, G6 — all environmental, none code-related |
| Production defects found | 1 (Blade directive leaked to UI) — **fixed + guarded** |
| Tests added | `BladeDirectiveInAttributeTest` (43rd suite) |
| Suite | 42/42 → **43/43**, 2003 → **2006** assertions |
| Files changed | `resources/views/customers/show.blade.php`, `tests/Feature/BladeDirectiveInAttributeTest.php`, `docs/RELEASE_READINESS_MASTER.md`, `docs/FINAL_BLOCKER_CLOSURE_REPORT.md` |
| Operational DB | hash unchanged `a49bc201…2c3d` |
| Commits / pushes | 0 / 0 |

The fastest honest path to `PRODUCTION CANDIDATE` is a host with Composer+Packagist, MySQL, a
domain with TLS, and cPanel — i.e. the intended cPanel host — where G1, G2, G3 and G6 can be run
as written rather than approximated. Given that the one gate this sandbox *could* close found a
user-visible defect on the first screenshot, the remaining four gates should be assumed to have
similar surprises in them until they are actually run.

