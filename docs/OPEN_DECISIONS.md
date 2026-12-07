# تصمیم‌های باز — نیازمند تصمیم کارفرما

**آخرین به‌روزرسانی:** ۲ آذر ۱۴۰۵ · **۸۱ تصمیم** (۴۵ قبلی + ۳۶ ماژول فایل)

> این سند **فشرده و یکجا** است. سوابق تفصیلی در `docs/phase-3/16-open-decisions.md`
> و `docs/phase-1/21-open-decisions-register.md` باقی می‌مانند.
>
> **اصل:** هر جا ابهام بود، حدس زده نشد — پرسیده شد.

---

## 🔴 مسدودکننده (۴) — بدون تصمیم، پیاده‌سازی متوقف است

| ID | سؤال | پیشنهاد | اثر |
|----|------|---------|-----|
| **OD-16** | فرمول پورسانت/حقوق چیست؟ | **حقوق ثابت + اقلام دستی** (تصمیم کارفرما) | M7 |
| **OD-32** | mPDF تأیید نهایی؟ | تأیید مشروط — نیاز تست هاست | PDF |
| **OD-29** | از دست رفتن `VIRA_CREDENTIAL_KEY` پذیرفته؟ | بله، امضا | M4 |
| **OD-41** | کدینگ حساب‌های حسابداری؟ | ۴ سطحی پیشنهادی | حسابداری |

---

## 🟡 جزئی (۵)

| ID | سؤال | پیشنهاد |
|----|------|---------|
| OD-07 | ساعت یادآوری؟ | ۰۸:۰۰ تهران |
| OD-34 | ۱۲ placeholder قرارداد؟ | پیشنهاد فهرست |
| OD-35 | نگهداری بکاپ؟ | ۳۰/۱۵/۷/۳ |
| OD-26 | بازشناسایی قبل افشا؟ | ۱۵ دقیقه |
| OD-42 | دورهٔ مالی؟ | شمسی (فروردین–اسفند) |

---

## 🟢 ساختار اطلاعات (۴)

| ID | سؤال | پیشنهاد |
|----|------|---------|
| OD-22…25 | منوی ۹ آیتمی درست است؟ | بله |

---

## ⚪ نمایش و قالب (۳۲)

| گروه | IDs |
|------|-----|
| نمایش تومان/ریال | OD-27 |
| ایمیل صندوق ورودی | OD-11 |
| سایر | OD-31, 33, 37–40, 43–47 |

---

## تصمیم‌های حسابداری (جدید، ۷)

| ID | سؤال | پیشنهاد |
|----|------|---------|
| OD-41 | کدینگ حساب | ۴ سطحی |
| OD-42 | دورهٔ مالی | شمسی |
| OD-43 | چند صندوق/بانک؟ | بله |
| OD-44 | مالیات در Scope؟ | **خیر** |
| OD-45 | صورت‌حساب مشتری؟ | PDF |
| OD-46 | هزینه‌یابی پروژه؟ | مستقیم |
| OD-47 | بستن دوره؟ | دستی |

---

## 📁 ماژول فایل — Vira Drive (۳۶ تصمیم، بازهٔ OD-101…OD-136)

> **این بازه از OD-101 شروع شده تا با OD-01…47 برخورد نکند.** جزئیات کامل هر مورد
> (گزینه‌ها، اثر، مسدودکننده بودن) در `docs/FILE_WORKSPACE_OPEN_DECISIONS.md` است؛
> این جدول خلاصهٔ ثبت‌شده در سند مرجع است.

**۱۶ مورد مسدودکنندهٔ F1** با 🔴 علامت‌گذاری شده‌اند.

> **تصحیح:** نسخهٔ قبلی این سند «۱۳» می‌گفت. شمارش واقعی ردیف‌ها **۳۶ تصمیم / ۱۶ مسدودکننده** است.
> قاعدهٔ تعیین مسدودکننده و بازمحاسبهٔ کامل در `FILE_WORKSPACE_DECISION_REGISTER.md` §۰ ثبت شده است.
> عدد ۱۳ از هیچ محاسبه‌ای بیرون نیامده بود و **حذف شد**.

| ID | سؤال | پیشنهاد | صاحب | مسدودکننده |
|----|------|---------|------|:-----------:|
| **OD-101** | معماری نهایی فایل: Build/Integrate/Hybrid | Hybrid (امتیاز ۹.۱/۱۰) | کارفرما | 🔴 |
| **OD-102** | Storage بایت‌ها کجا | Object Storage سازگار S3 | کارفرما | 🔴 |
| **OD-103** | دامنهٔ WebDAV | `dav.<domain>` مستقل | کارفرما | 🔴 |
| **OD-104** | منبع حقیقت دپارتمان | جدول `departments` | کارفرما | 🔴 |
| **OD-105** | گروه لازم است؟ تفاوت با Role | گروه + Role، هر دو | کارفرما | 🔴 |
| **OD-106** | ماتریس پیش‌فرض نقش × ناحیه | جدول §3.4 سند مجوز | کارفرما | 🔴 |
| **OD-107** | TTL کش مجوز WebDAV | ۳۰ ثانیه | فنی | 🔴 |
| **OD-108** | جدول `file_shares` در F1؟ | بساز، بدون مسیر | فنی | — |
| **OD-109** | `file_activity` جدا یا ادغام با `audit_logs` | جدا | فنی | — |
| **OD-110** | سرنوشت `attachments` موجود | موازی در F1، مهاجرت F2 | فنی+کارفرما | 🔴 |
| **OD-111** | سقف عمق درخت | ۳۲ | فنی | — |
| **OD-112** | هشدار «محتوای یکسان» | بله، غیربلاک | فنی | — |
| **OD-113** | جدول قفل WebDAV کجا | همان `file_locks` CRM | فنی | 🔴 |
| **OD-114** | `max_versions` پیش‌فرض | ۱۰ | فنی | — |
| **OD-115** | قفل خودکار هنگام باز کردن در مرورگر | خیر، فقط `expected_version` | فنی | — |
| **OD-116** | جایگزین ویندوز در صورت مشکل | WebDAV + کلاینت سوم‌شخص | کارفرما | — |
| **OD-117** | پوشه >۵۰۰ آیتم در WebDAV | هشدار در UI | فنی | — |
| **OD-118** | چرخش Secret | ۹۰ روز | فنی+امنیت | — |
| **OD-119** | ارائه‌دهنده و منطقهٔ VPS | ۳ استعلام ایرانی + ۱ خارجی | کارفرما | — |
| **OD-120** | Basic یا App-Token پیش‌فرض | Basic (سازگاری ویندوز) | فنی+کارفرما | 🔴 |
| **OD-121** | mTLS اجباری یا توصیه | اجباری | فنی+امنیت | 🔴 |
| **OD-122** | توزیع `shared_secret` | دستی، دو `.env`، Runbook | فنی+امنیت | 🔴 |
| **OD-123** | ONLYOFFICE یا Collabora (F3) | پس از تعیین کاربران هم‌زمان | کارفرما | — |
| **OD-124** | سیاست `forcesave` (F3) | هر ۵ دقیقه اگر تغییر | فنی | — |
| **OD-125** | F3 روی VPS فعلی یا جدید | جدید | کارفرما | — |
| **OD-126** | 2FA برای ادمین | توصیه، خارج از F1 | کارفرما | — |
| **OD-127** | اسکن بدافزار: چه ابزاری | ClamAV روی VPS اگر منابع اجازه دهد | کارفرما | 🔴 |
| **OD-128** | اعداد رشد ذخیره‌سازی واقعی است؟ | کارفرما تأیید کند | کارفرما | 🔴 |
| **OD-129** | آرشیو سالانهٔ `file_activity` | بله، از سال ۲ | فنی | — |
| **OD-130** | تخمین ~۵۰ روز مهندسی F1 | تأیید یا بازبینی | کارفرما | — |
| **OD-131** | RPO/RTO نهایی | RPO ۲۴h · RTO ۴–۸h | کارفرما | 🔴 |
| **OD-132** | Versioning یا Replication برای Storage | هر دو | فنی | — |
| **OD-133** | محل بکاپ L3 | خارج از سایت | کارفرما | — |
| **OD-134** | چه کسی بازیابی را اجرا می‌کند | ادمین + Runbook | کارفرما | — |
| **OD-135** | افزودن `composer.lock` | بله، پیش از F1 | فنی | 🔴 |
| **OD-136** | Hard delete فایل: چه کسی | فقط `file_admin` + دلیل + Audit | کارفرما | — |

**خلاصه:** ۳۶ تصمیم از OD-101 تا OD-136 (شماره‌های ۱۰۱…۱۳۶ پیوسته نیستند؛ هر شناسه یکتا و بدون برخورد است).

---

## 🗂️ بازآرایی ۳۶ تصمیم فایل در شش دسته (Decision Closure)

> **منبع حقیقت:** `FILE_WORKSPACE_DECISION_MATRIX.md` (تولیدشده، ماشینی آزموده‌شده).
> جدول زیر خلاصهٔ همان منبع است و اگر با آن ناسازگار شود، `docs-integrity` شکست می‌دهد.
>
> **قاعدهٔ تغییرناپذیر:** هر شناسه **دقیقاً در یک** دسته. هیچ شناسه‌ای حذف، ادغام یا
> شماره‌گذاری مجدد نشده. **وضعیت هیچ تصمیمی تغییر نکرد:** همه `NEEDS APPROVAL`.
>
> **اصلاحیهٔ عددی:** ادعای قبلی «۸ کارفرما · ۲۳ Arena · ۵ زیرساخت · ۹ مسدودکنندهٔ Arena»
> با محتوای واقعی بستهٔ کارفرما نمی‌خواند (بسته **۹** مورد داشت، نه ۸) و «۹ مسدودکنندهٔ Arena»
> شامل چهار شناسهٔ **غیرمسدودکننده** بود (OD-112/114/115/118). اعداد اصلاح‌شده:
> **۹ کارفرما · ۲۱ Arena · ۶ زیرساخت · ۱۶ مسدودکننده (۷+۲+۷)**.

| دسته | تعداد | مسدودکنندهٔ F1 |
|------|------:|:--------------:|
| Client Decision Required | 9 | 7 |
| Technical Decision — Arena Responsible | 21 | 7 |
| Infrastructure Decision | 6 | 2 |
| Blocked by External Environment | 0 | 0 |
| Approved | 0 | 0 |
| Closed | 0 | 0 |
| **جمع** | **36** | **16** |

### Client Decision Required — 9 مورد

تصمیمی که Arena نمی‌تواند با شواهد فنی ببندد: سیاست، دادهٔ پایه نزد کارفرما، پذیرش ریسک، یا دسترسی.

| ID | مسدودکنندهٔ F1 | وضعیت |
|----|:--------------:|--------|
| **OD-101** | 🔴 | `NEEDS APPROVAL` |
| **OD-104** | 🔴 | `NEEDS APPROVAL` |
| **OD-105** | 🔴 | `NEEDS APPROVAL` |
| **OD-106** | 🔴 | `NEEDS APPROVAL` |
| **OD-126** | — | `NEEDS APPROVAL` |
| **OD-127** | 🔴 | `NEEDS APPROVAL` |
| **OD-128** | 🔴 | `NEEDS APPROVAL` |
| **OD-131** | 🔴 | `NEEDS APPROVAL` |
| **OD-134** | — | `NEEDS APPROVAL` |

### Technical Decision — Arena Responsible — 21 مورد

Arena با شواهد موجود در مخزن می‌بندد و **قبل از F1 گزارش می‌دهد**. به کارفرما ارجاع نمی‌شود.

| ID | مسدودکنندهٔ F1 | وضعیت |
|----|:--------------:|--------|
| **OD-107** | 🔴 | `NEEDS APPROVAL` |
| **OD-108** | — | `NEEDS APPROVAL` |
| **OD-109** | — | `NEEDS APPROVAL` |
| **OD-110** | 🔴 | `NEEDS APPROVAL` |
| **OD-111** | — | `NEEDS APPROVAL` |
| **OD-112** | — | `NEEDS APPROVAL` |
| **OD-113** | 🔴 | `NEEDS APPROVAL` |
| **OD-114** | — | `NEEDS APPROVAL` |
| **OD-115** | — | `NEEDS APPROVAL` |
| **OD-116** | — | `NEEDS APPROVAL` |
| **OD-117** | — | `NEEDS APPROVAL` |
| **OD-118** | — | `NEEDS APPROVAL` |
| **OD-120** | 🔴 | `NEEDS APPROVAL` |
| **OD-121** | 🔴 | `NEEDS APPROVAL` |
| **OD-122** | 🔴 | `NEEDS APPROVAL` |
| **OD-124** | — | `NEEDS APPROVAL` |
| **OD-129** | — | `NEEDS APPROVAL` |
| **OD-130** | — | `NEEDS APPROVAL` |
| **OD-132** | — | `NEEDS APPROVAL` |
| **OD-135** | 🔴 | `NEEDS APPROVAL` |
| **OD-136** | — | `NEEDS APPROVAL` |

### Infrastructure Decision — 6 مورد

خرید، تأمین‌کننده، منابع سرور یا دسترسی بیرونی. Arena تصمیم فنی می‌گیرد، ولی خرید نمی‌کند.

| ID | مسدودکنندهٔ F1 | وضعیت |
|----|:--------------:|--------|
| **OD-102** | 🔴 | `NEEDS APPROVAL` |
| **OD-103** | 🔴 | `NEEDS APPROVAL` |
| **OD-119** | — | `NEEDS APPROVAL` |
| **OD-123** | — | `NEEDS APPROVAL` |
| **OD-125** | — | `NEEDS APPROVAL` |
| **OD-133** | — | `NEEDS APPROVAL` |

### Blocked by External Environment — ۰ مورد

هیچ تصمیم فایلی در این دسته نیست. وابستگی‌های محیطی (ویندوز، VPS) **بخشی از** تصمیم‌های دیگرند.

### Approved — ۰ مورد

**صفر.** هیچ تصمیمی از `OD-101…OD-136` تصویب نشده — نه توسط کارفرما و نه Arena. تصویب فقط با ثبت تاریخ در همین سند.

### Closed — ۰ مورد

**صفر.** «بسته» یعنی تصمیم گرفته و اجرا شده. هیچ‌کدام اجرا نشده، پس بسته هم نیست.

---

## ⚠️ حل تعارض شماره‌گذاری

دو سند OD مستقل وجود دارد:
- `docs/phase-3/16-open-decisions.md` — از OD-01 شروع می‌کند
- `docs/phase-1/21-open-decisions-register.md` — از OD-01 شروع می‌کند

**این تعارض واقعی است.** OD-11 در دو سند دو چیز مختلف است.

**پیشنهاد:** این سند مرجع باشد؛ اسناد قدیمی به‌عنوان سابقه بمانند (طبق قاعدهٔ
«عدم بازنویسی گذشته»). شماره‌های جدیذ از **OD-41** شروع شده‌اند تا تعارضی نباشد.

---

## چه چیزی *بدون* تصمیم انجام شد

| مورد | چرا مجاز بود |
|------|-------------|
| قفل رگرسیون | الزام فنی دستور §14 |
| عرض ۵۷۶ | الزام دستور §15 |
| فعال‌سازی ۲ سوییت | بهبود زیرساخت تست |
| طراحی حسابداری | دستور §8 صریحاً «طراحی، بدون پیاده‌سازی» |

**هیچ تصمیم کسب‌وکاری بدون تأیید گرفته نشد.**

---

# C-4 — Migration Safety: Open Items

**Date recorded:** 2026-12-04
**Status:** OPEN — none of these is closed, and none is closed by silence.

Silence from the owner is not acceptance. Each row below has a named decision
reference and states what is blocked until it is answered.

## OD-C4-01 — `customer_phones` and the contaminated development database

| | |
|---|---|
| **The table** | `customer_phones` |
| **Migration** | `2026_04_01_000100_create_customer_phones_table` |
| **Policy state** | `BLOCKED`, decision `C-4` |
| **On the development database** | **present, and in the ledger** (61 tables, 19 ledger rows, sha `19028c83…d3cec`) |
| **On a clean host** | absent; `migrate` records it as `Skipped` and writes no ledger row |

### What the table does when it exists

`app/Models/Customer.php::extraPhonesAvailable()` probes for the table and every
caller degrades to the two contact columns (`phone`, `phone_2`) when it is
absent. So the feature has two modes and both are implemented:

| | table present | table absent |
|---|---|---|
| extra phone numbers | stored in `customer_phones` | unavailable; UI shows the two columns |
| migration on a new host | refused unless granted | `Skipped`, no ledger row |
| `db:wipe` / `migrate:fresh` | requires `database_wipe:down` grant | same |

**The capability is neither enabled nor removed by the C-4 work.** It is
gated. On the development database it is present because it ran twice on
2026-12-04 — once through `tools/preview-migrate.php`, which had no guard at
all. That is recorded as a C-4 violation, not as an approval.

### What the owner must decide

1. **Keep the table on the development database**, or remove it.
   - Removing it means `migrate:rollback` for that one migration, which needs
     `--allow-migration=customer_phones:down --allow-nonce=<hex>` and destroys
     any rows in it. It also leaves the schema as a clean host would have it.
   - Keeping it means the development database differs from every clean host in
     a way `migrate:status` now reports explicitly (`Ran / blocked`).
2. **Whether the feature is wanted at all.** If yes, it moves from `BLOCKED` to
   `AUTHORIZED` and the grant path becomes the supported one. If no, the
   migration file and the model branch are deleted in one commit.

**Until answered: the state stays `BLOCKED`.** No automatic removal, no automatic
enablement, and no silent acceptance.

## OD-C4-02 — `LEDGER-ANCHOR-EXTERNAL`

| | |
|---|---|
| **Problem** | An attacker who can write both `storage/logs/migration-grants.log` and `storage/framework/migration-grants.anchor` can forge a consistent pair. |
| **What the current design does** | Hash chain + independent anchor. Detects deletion, truncation, single-field edits, reordering, record removal, anchor removal and anchor corruption — all proven in `C4LedgerSecurityTest`. |
| **What it cannot do** | Detect a rewrite of both files with matching contents. That is threat-model case **E** in `MigrationGrantLedger`’s docblock, and it is a filesystem property, not a code defect. |
| **The only real fix** | Append the anchor (or the whole ledger head) to storage the migration account cannot rewrite: remote syslog, an object store with WORM retention, or a signed external record. |
| **Blocked on** | Infrastructure decision. This repository cannot provision such a store. |

This is recorded rather than papered over. No code claims tamper-proofness.

## OD-C4-03 — MySQL / MariaDB verification

| | |
|---|---|
| **Status** | **BLOCKED — no server available in this environment** |
| **Evidence** | `mysqld`, `mariadbd`, `mysql` are all absent; `apt-get install mariadb-server` returns `Unable to locate package`; `apt-get update` fails with `Permission denied` on `/var/lib/apt/lists/partial`. |
| **What IS verified** | `pdo_mysql` and `mysqli` are both loaded, so the driver side is present — but a driver without a server proves nothing about DDL behaviour. |
| **What is NOT verified** | Foreign-key ordering during `down()` on MySQL, index-before-column drops, constraint names, and `migrate:fresh` behaviour on a real InnoDB schema. |
| **Consequence** | Every `up → down → up` result in this mission is SQLite-only. The MySQL path must be run on a host with a real server before C-4 can be called complete across drivers. |

The `down()` for `add_organization_dimensions_to_employees` was fixed for SQLite
(`dropIndex` must precede `dropColumn` there); the equivalent MySQL behaviour has
**not** been observed, only reasoned about.

## OD-C4-04 — `flock` on a shared filesystem

If `storage/` is on NFS or another network mount, `flock()` is advisory and
unreliable across hosts. Two hosts could both pass the migration lock. There is
no way to detect this from inside PHP.

**Blocked on:** knowing the deployment topology. If the host mounts `storage/`
over the network, the concurrency guarantee in `C4ConcurrencyTest` holds within
one host only.

## OD-C4-05 — `work_item_reminders` operational role

Not blocked, recorded here because the migration list was being audited.

`2026_05_01_000100_create_work_item_reminders_table` is `UNRESTRICTED` and is
active production functionality (CR-05-25): the D-2 reminder sweep scheduled in
`bootstrap/app.php` (`vira:sync-reminders`, daily 06:10) writes to it, and the
کارتابل reads it. It is not part of the C-4 restriction and must stay available.

It was **missing from every hand-maintained policy list** before this work — the
old `PENDING_MIGRATIONS` array in `flow-harness.mjs` never mentioned it, so every
flow copy was built without the table. That is why the policy is now the single
source and the array is gone.

## OD-C4-06 — native `php` CLI is unavailable, so lock evidence is php-wasm

**Status:** BLOCKED (environment). Recorded so the gap is visible rather than
absorbed into "PASS".

The migration lock is `flock()` on a file. The claim that matters is that two
*operators* running `php artisan migrate` at the same time cannot both proceed.
That claim is about two native PHP processes.

This environment has no native `php` binary. `PHP_BINARY` is an empty string
under php-wasm, and `popen`/`proc_open` raise `SPAWN_UNSUPPORTED`, so a PHP
process here cannot start another PHP process. The concurrency evidence in
`tests/Concurrency/run.mjs` starts **two Node processes, each loading a php-wasm
runtime**. What that does establish:

* two genuinely separate OS processes, separate address spaces, separate
  descriptor tables — a real `flock` contention between them;
* C03 observes the lock file naming an owner (`what=migrate`) *during* a real
  `migrate` command and a probe refusing at that moment, then succeeding after;
* C04 proves a throw inside the guarded region releases it.

What it does **not** establish: that the same holds for two native `php` binaries
under a real deploy, with real scheduling and real crash behaviour. Late in this
phase a real defect was found behind exactly this assumption — an inner
`release()` dropped the outer lock, so a second process could enter during a
migration. It was found because the claim was measured in two processes rather
than one. A native-CLI run remains required before the guarantee is called
complete on a production host.

**Resolved by:** running `tests/Concurrency/run.mjs` on a host with a native
`php` binary (same three scenarios, same assertions).

## OD-C4-07 — the manifest pins names, not contents

`MigrationPolicy` is a list of migration *names*. A migration file that is
declared, and then has its body edited, is not detected: the name still matches,
the policy still calls it authorised or blocked, and nothing compares the
contents against a recorded digest.

**What is covered:** a file with no declaration (M-01), a declaration with no
file (M-02), an invalid state (M-03), and an undeclared name at runtime (M-04).
All refuse before any change.

**What is not covered:** a post-hoc edit to an already-declared migration. For a
BLOCKED migration this is masked by a second mechanism — `up()` is `final` and
asserts — but for the 18 unrestricted migrations an edit would run unremarked.

**Why it is not fixed now:** pinning digests means storing them, which means
deciding where the pinned list lives and how it is regenerated when a migration
legitimately changes. That is a design decision, not a defect fix, and C-4's
scope here is the `customer_phones` restriction.

**Resolved by:** an owner decision on whether migration bodies are to be pinned
(and if so, by what — a signed list, a git hook, or a CI check against `main`).

## OD-C4-08 — file ownership cannot be verified in this environment

**Status:** BLOCKED (environment), with a partial design in place.

C-4's ledger and anchor are protected by mode (`0600`) and by the directory mode
(`0700`). Neither answers the question "is this file owned by the account that is
supposed to own it": a `0600` file owned by *someone else* is still readable and
writable by that someone else, and the guard never compares the owner with the
running process.

This environment cannot close that gap and cannot even measure it:

* `posix_geteuid()` does not exist under php-wasm;
* `fileowner('/tmp')` reports `0` while the process runs as uid `1001`;
* every file the tests create belongs to the same uid as the process, so there is
  no second identity to test against.

**What is in place:** `chmod` + read-back, refusal of group/other bits on read and
write, refusal of symlinks, and refusal of a world-writable directory (sticky bit
honoured, because `1777` restricts rename to the owner).

**What is not:** an owner check. A `fileowner($path) !== <expected uid>` comparison
is the obvious addition and cannot be written honestly without a way to observe a
second uid. Adding it blind, against an API that reports `0` for everything, would
produce a check that passes for the wrong reason.

**Resolved by:** running the permission scenarios on a host with a native `php`
binary and at least two accounts, then adding the owner comparison.

## OD-C4-09 — symlink handling has a residual race

**Status:** OPEN (design limit, documented).

`refuseSymlink()` calls `is_link()` and then the caller calls `fopen()`. Those are
two syscalls, and PHP's `fopen` has no `O_NOFOLLOW`, so an attacker who can write
the containing directory could in principle swap a regular file for a symlink in
between.

**Why the practical risk is small:** the directory is `0700` and is checked
(world-writable without the sticky bit is refused), so the attacker that could win
this race is the same account that already owns the ledger — which is threat E, not
a new exposure.

**Why it is not "fixed":** it cannot be, from PHP userland. `lstat` + `fopen` is
not atomic and there is no flag to make it so. Claiming otherwise would be a false
statement about the guarantee.

## OD-C4-10 — what approval should `vira:migration-ledger-recover --force` require?

**Status:** OPEN — owner decision. The command does NOT decide this; it records the
question here.

Today the only barrier is typing `--force`. There is no prompt, no authentication,
no privilege check, and no second confirmation. Anyone who can run `artisan` on the
host can move the anchor.

The command is deliberately narrow — it repairs only the ledger-ahead state, it
verifies every MAC first, and it writes an audit line — so the blast radius of a
misuse is "an anchor that matches a ledger that already verified". But "narrow" is
not "approved", and the options differ in what they assume about the operator:

| Option | What it means | Cost |
|---|---|---|
| **A. keep `--force` as-is** | shell access is the authorisation | none; assumes the host is single-admin |
| **B. require a typed confirmation** | the operator must re-type the anchor's current count and the target | one prompt, no new infrastructure |
| **C. require a recorded owner grant** | reuse `MigrationGate`: `--allow-migration=migration-ledger:repair --allow-nonce=<hex>`, single-shot, audited | consistent with every other destructive path in C-4 |
| **D. require a second operator** | two distinct humans, two nonces, both audited | needs an identity model this product does not have today |

Option **C** is the one that matches the rest of the subsystem and would be the
natural next step; **A** is defensible on a host with one administrator, which is
how the product is described. This is the owner's call, not the implementer's.

## OD-C4-11 — the v2 version marker is a third file

**Status:** OPEN (accepted trade-off, recorded so it is visible).

Detecting a v2 → v1 downgrade required a fact that survives an attacker rewriting
both the ledger and the anchor. The anchor's `sig` field alone is not enough,
because the anchor is rewritten on every append and a rewrite is an opportunity to
drop a field. Measured: dropping `sig` defeated the first version of the fix.

So `migration-grants.v2` records that this host has written a key-signed record. It
holds no secret and no count; its existence is the fact.

**Cost:** one more file to back up, and one more file whose absence changes the
verdict. An operator restoring a host from a partial backup that omitted it would
see a legitimate v2 ledger refused after an anchor rewrite — a stuck host, not a
silent wrong answer.

**Not solved:** an attacker who deletes the ledger, the anchor AND the marker can
still present a fresh-looking install. That is threat E.

## OD-C4-12 — an anchor transplanted from an installation with the same key and path

**Status:** **CLOSED — option B was taken.** Implemented as F8, see §Resolution below.
The analysis is kept verbatim because it is the record of why the extra secret
exists, and a reader who finds `.vira-install-secret` on disk deserves to know what
it is for.

C-4 critical F4 signed the anchor with an HMAC keyed from `APP_KEY`, and included
an `inst` field so that an anchor copied in from a *different* installation is
refused. `inst` is derived from `base_path()` plus the APP_KEY:

    inst = HMAC(anchor-subkey, "install:" + base_path())

**What that defends:** an installation at a different path, or configured with a
different key. Copying an anchor between those hosts is refused, with a message
that names the reason. Measured and asserted in
`C4CriticalRemediationTest::f4AnchorFromAnotherInstallation`.

**What it does NOT defend:** two installations that share an APP_KEY *and* the same
absolute deployment path — the ordinary staging/production pair built from the same
image, deployed to the same directory, with the same `.env`. Their `inst` values are
identical, so a staging anchor whose MAC is valid verifies in production. That is
exactly the measured behaviour asserted as a KNOWN LIMIT in the same test, so it
cannot be mistaken for coverage.

**Why not fixed here:** closing it needs a per-installation secret that is not
`APP_KEY` and not the path — a new credential with its own generation, storage and
rotation story. That is a new secret in the deployment, which is an owner decision
about operational cost, not an implementation detail.

**Options**

| Option | What it means | Cost |
|---|---|---|
| **A. leave as-is** | path + APP_KEY is the identity; a same-path, same-key clone is out of scope | none; the limit stays documented |
| **B. add an install secret** | generate `VIRACRM_INSTALL_ID` once, store beside `APP_KEY`, include it in `inst` | one more secret to provision and back up; losing it makes every signed anchor unverifiable |
| **C. derive from a stable machine fact** | e.g. `/etc/machine-id` on Linux | no new secret, but fails on containers, and a machine-id change locks the host out — a new stuck-host path |

**Recommendation (technical, not a decision): B**, because it is the only option
whose failure mode is "you lost the secret" (a known, recoverable, well-understood
operation) rather than "the host identity drifted" (a silent, host-dependent
failure). The owner decides.

### OD-C4-12 — Resolution (F8, this phase)

Option **B** was implemented, per ADR-C4-13. What shipped:

| Concern | Resolution |
|---|---|
| Where the secret lives | `storage/app/.vira-install-id` (32 hex, public) and `.vira-install-secret` (64 hex, 0600). Outside the repository, inside the deploy's writable state. |
| Never in | git, `.env`, the database, a log line, an exception message, an HTTP response. Verified: the CLI's `--show` prints the id and `kid`, never the secret; a test asserts the secret does not appear in any command output. |
| How `inst` is derived | `inst = install id` (plain). **It no longer moves when `APP_KEY` rotates** — that was the second half of the defect, and it is asserted by rotating the key and comparing. |
| How the anchor is signed | `install_key = HKDF-SHA256(secret, salt = id, info = "vira:migration-ledger:install:v1", L = 32)`, and the anchor carries `kid = first 8 hex of SHA256(install_key)`, **inside the MAC**. |
| Missing identity | **Refused, never generated on demand.** `ABSENT` is a reported state. A host that mints an identity when the file is missing turns "the witness was deleted" into "this is a fresh installation". |
| Provisioning | `vira:install-identity --generate` (explicit, once, refuses if either file exists, no `--force`); and automatically at **installer lock**, which is the one moment a host is unambiguously new — otherwise a web-installed host with no terminal would run on the legacy path forever. |
| Existing installs | An anchor with **no `kid`** is a pre-F8 anchor and is read through the legacy path, exactly as before. An upgrade therefore invalidates nothing; the next anchor write re-issues under F8. An anchor **with** `kid` on a host whose identity is missing is refused **by name**, with the two file paths to restore. |

**Proof the hole is closed.** `C4CriticalRemediationTest::f4AnchorFromAnotherInstallation`
used to assert the transplant was ACCEPTED and label it a KNOWN LIMIT. It now
asserts it is REFUSED — inverted rather than deleted, so the record of what was
broken survives — and it first asserts that the anchor it transplants carries a
`kid` and an `inst` equal to the installation id, which is what makes the test
about F8 rather than about the legacy path.

**What this cost, recorded honestly.** One new secret to back up. That is why the
restore path is part of the change: a zip cannot carry a file mode and `copy()`
does not preserve one, so a 0600 secret came back as **0666** — refused by the
identity class, which would have turned a successful restore into a host locked
out of its own ledger. `BackupRestorer` now sets 0600 explicitly, and
`testTheInstallationIdentityRoundTripsAndStaysPrivate` was verified by reverting
the fix and watching it fail (`expected 384, got 438`).

### OD-C4-11 addendum — the marker is now signed and inspected as a witness

The C-4 critical remediation changed the marker's role, and this entry would be
misleading without the change recorded.

Before: `v2MarkerExists()` was `is_file()`. A **dangling symlink** at the marker
path reported `false`, so the host looked like one that had never signed, and the
v2 → v1 downgrade the marker existed to catch was ACCEPTED. That was measured.

Now:

- the marker is inspected with `lstat` **before** any `is_file`/`fopen`
  (`markerState()`), so a symlink — live or dangling — is refused rather than
  interpreted;
- a directory, FIFO, empty file, unparseable file or a differently-formatted file
  all throw with their own message instead of collapsing to "absent";
- the marker carries `fmt`, `inst` and its own HMAC under a **third** domain
  separation string (`vira:migration-ledger:marker:v3`), so it cannot be forged by
  anyone who can only write the file;
- a pre-remediation marker (a file containing `v2`) is upgraded **once**, in place,
  and refused thereafter if unsigned;
- when a marker is present, the ledger's newest record may not go below v2 and the
  anchor may not claim `sig: 1` — checked against the marker, not against the
  anchor, which is why rewriting the anchor does not help.

**Still open:** the marker is a third file, with the backup and restore cost this
entry described. **Threat E is unchanged** — deleting all three is still not
defended.

**No longer true:** this entry used to say an attacker "must delete the ledger, the
anchor AND the marker". For the *replay* attack that is wrong: deleting a record,
keeping a decoy and rewriting the anchor needed none of that before F2. The
sentence is corrected here rather than left standing.

---

## تصمیم‌های باز — دور نامزدی انتشار (۵ دسامبر ۲۰۲۶)

> این بخش در دور آماده‌سازی نسخهٔ ۱٫۰٫۰ اضافه شد. هر مورد یک سؤال است، نه یک کار انجام‌شده. هیچ‌کدام به‌جای مالک تصمیم‌گیری نشده.

### OD-RC-01 · مسیر بازتولید وابستگی (`composer.lock`)

**وضعیت:** `OPEN` — **بحرانی**

**سؤال:** `composer.lock` وجود ندارد و `vendor/` دست‌ساز است. بستهٔ انتشار با vendor همراه است (۱۰۸٫۷ مگابایت) چون هاست cPanel معمولاً Composer ندارد. آیا:

| گزینه | نتیجه | ریسک |
|---|---|---|
| **الف** — ساخت lock روی ماشین با Packagist، `composer install --no-dev`، بازسازی بسته | نصب قابل بازتولید، `vendor/` معتبر | نیاز به یک ماشین با شبکه؛ بسته دوباره ساخته می‌شود |
| **ب** — انتشار با `vendor/` دست‌ساز فعلی | منتشر می‌شود | **وابستگی‌ها قابل بازتولید نیستند؛ G1 باز می‌ماند** |
| **ج** — انتشار بدون vendor، الزام `composer install` روی هاست | بسته ۵۲ MB | روی cPanel بدون SSH **نصب‌شدنی نیست** |

**توصیه:** الف. بدون آن، «SHA-256 بسته» فقط یک فایل را تأیید می‌کند، نه محصولی که نصب می‌شود.

---

### OD-RC-02 · فعال‌سازی قابلیت متکی به `customer_phones` (C-4)

**وضعیت:** `OWNER_DECISION_REQUIRED`

**سؤال:** جدول `customer_phones` روی دیتابیس عملیاتی اعمال شده (۰ رکورد) و طبق تصمیم C-4 BLOCKED است. ماتریس الزامات، «شماره‌های تماس» جمع را VERIFIED می‌داند چون مدل یک لیست را پشتیبانی می‌کند. ولی قابلیت فعال نیست.

| گزینه | نتیجه | ریسک |
|---|---|---|
| **الف** — نگه‌داشتن BLOCKED | وضعیت فعلی حفظ می‌شود | الزام «چند شماره» عملاً غیرفعال؛ مقدار `PARTIAL` صادقانه‌تر است |
| **ب** — فعال‌سازی با پشتیبان + برنامهٔ بازگشت | قابلیت کامل | تغییر روی دادهٔ عملیاتی؛ نیازمند تأیید صریح و پنجرهٔ نگهداری |
| **ج** — حذف الزام از دامنه | سند ساده می‌شود | تغییر دامنهٔ پذیرفته‌شده |

**توصیه:** هیچ‌کدام به‌جای مالک. تا تصمیم، ماتریس باید «چند شماره» را `PARTIAL` بشمارد نه `VERIFIED`.

---

### OD-RC-03 · محتوای `docs/` در بستهٔ مشتری

**وضعیت:** `OWNER_DECISION_REQUIRED`

**سؤال:** بستهٔ release گزارش‌های امنیتی داخلی (`C4_*`، `SECURITY_*`، `OPEN_DECISIONS`، `adr/`) را حذف می‌کند — چون این‌ها نقشهٔ راه مهاجم‌اند. ولی راهنماهای عملیاتی (`INSTALLATION_*`, `DEPLOYMENT_*`, `BACKUP_*`, `OPERATIONS_*`) **باید** همراه باشند. مرز کجاست؟

| گزینه | نتیجه |
|---|---|
| **الف** — همان فیلتر فعلی | راهنماها همراه، گزارش‌ها نه |
| **ب** — فقط چهار راهنمای عملیاتی | حداقلی، کم‌ریسک |
| **ج** — همه چیز | **توصیه نمی‌شود**: جزئیات آسیب‌پذیری و تصمیم‌های امنیتی منتشر می‌شود |

**توجه:** برخی اسناد فاز قبلی (`FILE_WORKSPACE_OPEN_DECISIONS.md`) اکنون در بسته هستند. تصمیم برای «چه چیزی مشتری می‌بیند» گرفته نشده.

---

### OD-RC-04 · پشتیبان منظم (P0 BLOCKED)

**وضعیت:** `OWNER_DECISION_REQUIRED` + `BLOCKED` (G4)

**سؤال:** `CR-10-05` (پشتیبان **منظم** از DB و فایل‌ها) تنها الزام P0 است که BLOCKED است، چون cron هاست تنظیم نشده. خودِ چرخهٔ پشتیبان/بازیابی آزموده شد و درست کار می‌کند.

| گزینه | نتیجه |
|---|---|
| **الف** — cron روی هاست واقعی تنظیم و یک اجرای بدون‌ناظر مشاهده شود | G4 بسته می‌شود؛ `CR-10-05` VERIFIED |
| **ب** — پذیرش ریسک با مستندسازی | `CR-10-05` BLOCKED می‌ماند؛ **در یک محصول P0، توصیه نمی‌شود** |

---

### OD-RC-05 · احراز هویت دو مرحله‌ای

**وضعیت:** `PROPOSAL` — **خارج از دامنهٔ سند**

**سؤال:** 2FA وجود ندارد. **این در سند الزامات کارفرما نیست** و بنابراین کمبود محسوب نمی‌شود. ولی برای یک CRM با دادهٔ مشتری، پیشنهاد می‌شود.

طبق قاعدهٔ پروژه، این به‌عنوان **پیشنهاد جدا** ثبت می‌شود و به ماتریس الزامات اضافه نمی‌شود مگر کارفرما آن را بخواهد.

---

### OD-RC-06 · `VIRA_BACKUP_PATH` مطلق

**وضعیت:** `OPEN` — **نیازمند کار کد** (نه تصمیم)

این یک باگ است، نه یک تصمیم. ثبت شده تا گم نشود: مسیر مطلق به‌اشتباه به `storage/app` الحاق می‌شود. ← `KNOWN_LIMITATIONS.md` L-03. یک خط کد رفعش می‌کند.

---

### OD-RC-07 · آیا `/up` باید رمزنگار را لمس کند؟

**وضعیت:** `OPEN` — متوسط

**سؤال:** مسیر سلامت پیش‌فرض Laravel (`bootstrap/app.php:12` → `health: '/up'`) فقط بررسی می‌کند که برنامه بوت می‌شود. **رمزنگار را لمس نمی‌کند.** در آزمون نصب از آرشیو نهایی این باعث شد:

```
/up       200     <- healthy
/login    500     <- Unsupported cipher
```

یعنی یک پایش که فقط `/up` را می‌بیند، سایتی را سالم گزارش می‌کند که حتی یک صفحه رندر نمی‌کند.

| گزینه | نتیجه | ریسک |
|---|---|---|
| **الف** — `/up` یک درخواست کوچک رمزنگاری/رمزگشایی انجام دهد | پایش، خرابی کلید را می‌گیرد | یک مسیر عمومی که هر ۵ ثانیه یک عملیات رمزنگاری اجرا می‌کند — سطح حمله و هزینهٔ CPU |
| **ب** — یک مسیر سلامت داخلی جدا (`/up/deep`) با محدودیت IP | پایش دقیق بدون سطح حملهٔ عمومی | اپراتور باید آن را تنظیم کند؛ اگر نکند، همان مشکل |
| **ج** — مستندسازی: پایش باید `/login` را هم ببیند | صفر کد | نیازمند انضباط عملیاتی؛ اگر اپراتور فقط `/up` را بگذارد، می‌شکند |

**توصیه:** ب یا ج. الف یک عملیات رمزنگاری را به یک نقطهٔ عمومی همیشه‌درخواست تبدیل می‌کند؛ برای یک محصول چند-مستأجری این معاوضه بد است.

---

### OD-RC-08 · دستور Blade داخل مقدار attribute — `FIXED`

**وضعیت:** `CLOSED` — رفع شد و با آزمون قفل شد

**عیب:** در `resources/views/customers/show.blade.php`، توضیح empty-state به این شکل نوشته شده بود:

```blade
description="برای این مشتری هنوز دامنه‌ای ثبت نشده است.@if($canEdit) از دکمهٔ ویرایش می‌توانید اضافه کنید.@endif"
```

Blade دستورها را در **متن markup** کامپایل می‌کند، نه داخل یک مقدار attribute. نتیجه: متن خام
`@if($canEdit) … @endif` در HTML خروجی و روی صفحه به کاربر نمایش داده می‌شد — برای **هر مشتری
تازه‌ای که هیچ وب‌سایتی ندارد**، یعنی عملاً همهٔ مشتریان جدید.

| مورد | جزئیات |
|---|---|
| كشف | بارگذاری واقعی صفحه در Chromium 158 (اسکرین‌شات)، نه هیچ assertion |
| دامنهٔ اثر | صفحهٔ جزئیات هر مشتری بدون وب‌سایت |
| رفع | رشته پیش از تگ کامپوننت ساخته می‌شود (`@php … @endphp`) و با attribute مقید پاس می‌شود (`:description="$websitesEmptyDescription"`) |
| اثبات | صفحه پس از فیکس: `200`، **۰** دستور نشت‌کرده، جملهٔ درست رندر شد |
| قفل | `tests/Feature/BladeDirectiveInAttributeTest.php` — ۱۲۵ فایل blade، مبلغ ۳ assertion |
| اثبات دوطرفه | باگ برگردانده ⇒ **FAIL** (۲ مورد)؛ فیکس ⇒ **PASS** |
| اسکن سراسری | ۰ مورد دیگر در ۱۲۵ فایل؛ خزش ۳۱ صفحهٔ زنده ⇒ ۰ نشت |

**چرا در ماتریس قبلی دیده نشد:** همهٔ آزمون‌های موجود این صفحه را با HTTP می‌زدند و وضعیت
`200` را می‌پذیرفتند. هیچ‌کدام محتوای رندرشده را برای متن قالب بررسی نمی‌کرد. این دقیقاً همان
دلیلی است که گیت «UI در مرورگر» نباید با «تحلیل ایستا» جایگزین شود.
