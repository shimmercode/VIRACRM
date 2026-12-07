# فهرست شواهد آزمون — Vira CRM 1.0.0

**نسخهٔ سند:** ۱٫۰ · **HEAD:** `dffbf77` · **تاریخ اجرا:** ۵ دسامبر ۲۰۲۶

> این سند **فهرست مدرک** است، نه ادعا. هر ردیف: چه آزمونی، چند assertion، کجا، با چه خروجی. اگر آزمونی در این جدول نیست، در ادعاهای محصول هم نباید باشد.

---

## ۱. نتیجهٔ suite کامل

```
$ php tests/run.php
──────────────────────────────────────────────────────────────
tests: 43 | passed: 43 | failed: 0 | assertions: 2006 | 96272 ms
```

**اجرا‌شده در این دور، از HEAD `dffbf77`.** زمان ۹۶ ثانیه. صفر شکست.

> **به‌روزرسانی ۲۰۲۶-۱۱-۲۲:** اعداد قبلی این بخش `42 / 2003 / 95546 ms` بود. آزمون ۴۳
> (`BladeDirectiveInAttributeTest`) در دور «FINAL BLOCKER CLOSURE» اضافه شد و پس از آن اجرای کامل
> **`43 / 2006 / 96272 ms`** است. ردیف ۴۳ و §۵.۱ گزارش پایانی دلیلش را ثبت کرده‌اند.

> **دربارهٔ اجراکننده:** `tests/run.php` یک harness اختصاصی پروژه است، نه PHPUnit، چون Composer/Packagist در این محیط قابل دسترس نیست. بدنهٔ آزمون‌ها با assertionهای سازگار با PHPUnit نوشته شده‌اند. این تفاوت مهم است و در `KNOWN_LIMITATIONS.md` و بخش ۸ آمده: **آزمون‌ها با php-wasm و SQLite اجرا می‌شوند، نه PHP بومی و MySQL.** پس این اعداد صحت منطق را نشان می‌دهند، نه سازگاری محیط را.

---

## ۲. فهرست کامل ۴۱ آزمون

| # | آزمون | assertion | چه چیزی را ثابت می‌کند |
|---|---|---|---|
| ۱ | `AuditRedactionTest` | ۳۶ | لاگ حسابرسی مقادیر حساس را حذف می‌کند |
| ۲ | `EnvelopeEncrypterTest` | ۲۶ | رمزنگاری پاکت (AES-256-GCM) درست کار می‌کند |
| ۳ | `JalaliDateTest` | ۵۶ | تبدیل تاریخ شمسی/میلادی، سال کبیسه، مرزها |
| ۴ | `MoneyTest` | ۵۲ | محاسبهٔ پول بدون خطای اعشاری |
| ۵ | `ReminderScheduleTest` | ۴۳ | زمان‌بندی یادآور |
| ۶ | `AccountingLedgerTest` | ۷۴ | دفتر حسابداری، دوطرفه بودن |
| ۷ | `AttachmentStorageTest` | ۳۹ | ذخیره و بازیابی پیوست |
| ۸ | `AuthorizationTest` | **۱۵۶** | RBAC: هر نقش/مجوز، رد دسترسی غیرمجاز |
| ۹ | `BackupDriverMatrixTest` | ۳۸ | پشتیبان با درایورهای مختلف |
| ۱۰ | `BackupRestoreTest` | **۱۲۰** | چرخهٔ پشتیبان/بازیابی، گیت‌ها، امتناع |
| ۱۱ | `C4CommandWiringTest` | ۲۶ | نگاشت State→exit یکسان در Command و diagnose |
| ۱۲ | `C4CriticalRemediationTest` | ۷۱ | رفع‌های بحرانی C-4 |
| ۱۳ | `C4InstallFromZeroTest` | **۹۶** | **نصب از صفر روی DB خالی + idempotent** |
| ۱۴ | `C4KeyPolicyTest` | ۵۹ | APP_KEY غایب/نامعتبر/چرخیده → fail-closed |
| ۱۵ | `C4LedgerSecurityTest` | ۶۸ | امنیت Ledger: replay، forge، symlink، TOCTOU |
| ۱۶ | `C4ManifestScenarioTest` | ۴۲ | Manifest fail-closed |
| ۱۷ | `C4MigrationCycleTest` | **۱۴۵** | چرخهٔ کامل مهاجرت با guard |
| ۱۸ | `C4MigrationGuardTest` | ۵۹ | Guard روی همهٔ مسیرها (migrate/rollback/fresh/…) |
| ۱۹ | `C4PreflightTargetsTest` | ۱۹ | preflight کل مجموعهٔ مهاجرت‌ها |
| ۲۰ | `C4RecoveryIntegrityTest` | ۵۸ | Recovery اتمیک، قفل‌شده، ممیزی‌شده |
| ۲۱ | `C4RemediationRound1Test` | ۳۷ | دور اول رفع |
| ۲۲ | `C4WebSecurityTest` | ۳۶ | **CSRF، هدرها، HttpOnly، authz، XSS، mass-assign** |
| ۲۳ | `ContractRendererTest` | ۳۷ | رندر قرارداد |
| ۲۴ | `CredentialVaultTest` | ۱۴ | مخزن اعتبارنامه |
| ۲۵ | `CustomerDedupAndSearchTest` | ۱۳ | جست‌وجو و یافتن تکراری |
| ۲۶ | `CustomerDeduplicationTest` | ۴۶ | تشخیص و ادغام تکراری |
| ۲۷ | `CustomerDossierTest` | ۲۸ | پروندهٔ مشتری |
| ۲۸ | `DatabaseSchemaTest` | ۸۵ | طرح‌واره: FK، ایندکس، unique، nullability |
| ۲۹ | `DomainConstraintsTest` | ۲۰ | قیدهای دامنه |
| ۳۰ | `FinalizationGateTest` | ۲۰ | گیت نهایی‌سازی |
| ۳۱ | `PayrollTest` | ۲۷ | حقوق و دستمزد |
| ۳۲ | `PdfDocumentTest` | ۴۹ | تولید PDF |
| ۳۳ | `PdfProtectionTest` | ۵۶ | PDF رمزدار |
| ۳۴ | `ProjectDateToReminderChainTest` | ۱۹ | زنجیرهٔ تاریخ پروژه → یادآور |
| ۳۵ | `ReminderCycleTest` | ۲۲ | چرخهٔ یادآور |
| ۳۶ | `ReminderFlowProbeTest` | ۳۲ | جریان کامل یادآور |
| ۳۷ | `ReminderWindowTest` | ۲۴ | پنجرهٔ زمانی یادآور |
| ۳۸ | `SeoWorkItemGenerationTest` | ۸۲ | تولید آیتم کاری از برنامهٔ SEO |
| ۳۹ | `StaticReferenceIntegrityTest` | ۵ | یکپارچگی ارجاع ایستا |
| ۴۰ | `WorkItemAndNoteLifecycleTest` | ۳۶ | چرخهٔ عمر آیتم کاری و یادداشت |
| ۴۱ | `WorkItemDetailHttpTest` | ۱۹ | HTTP: صفحهٔ جزئیات آیتم کاری |
| ۴۲ | `C4InstallKeyTrapTest` | **۱۳** | **تلهٔ `APP_KEY` تکراری: ۳ حالت، شامل خطای «Unsupported cipher» با `/up` سبز** |
| ۴۳ | `BladeDirectiveInAttributeTest` | ۳ | **ممیزی ۱۲۵ فایل blade: هیچ `@if`/`@foreach`/`@php` داخل مقدار attribute نباشد** |

**جمع:** ۲۰۰۶ assertion (۴۳ آزمون).

> **ردیف ۴۳ — چرا اضافه شد:** بارگذاری واقعی صفحهٔ جزئیات مشتری در مرورگر نشان داد متن خام
> `@if($canEdit) … @endif` به کاربر نمایش داده می‌شود. Blade دستورها را در متن markup کامپایل می‌کند،
> نه داخل یک مقدار attribute. این آزمون همان کلاس خطا را برای همیشه قفل می‌کند.
> **اثبات دوطرفه:** با برگرداندن باگ ⇒ FAIL (`customers/show.blade.php: directive @if inside an attribute value` ×۲)؛
> با فیکس ⇒ PASS. جزئیات: `docs/FINAL_BLOCKER_CLOSURE_REPORT.md` §۵.۱.

---

## ۳. شواهد اجرایی خارج از suite (این دور)

این‌ها آزمون خودکار نیستند؛ **دستورهای واقعی با خروجی واقعی** هستند و در `docs/` مستند شده‌اند.

| شناسه | شاهد | نتیجه | مدرک |
|---|---|---|---|
| E-01 | `vira:backup` روی DB واقعی | ۵۹ جدول، ۲۴۱ ردیف، ۲۱ فایل، SHA-256 | `BACKUP_RESTORE_GUIDE_FA.md` §۴ |
| E-02 | **حذف کامل فایل DB** | `source_db_exists_after_delete = no` | همان |
| E-03 | `vira:restore --force --no-interaction` | **هر ۷ گیت پاس**، `restore complete` | همان |
| E-04 | `PRAGMA integrity_check` روی DB بازگردانده | `ok` | همان |
| E-05 | `PRAGMA foreign_key_check` | **۰ نقض** | همان |
| E-06 | بازیابی با **کلید غلط** | `REFUSED at gate 3`، هیچ چیز نوشته نشد | همان |
| E-07 | `vira:install-check` روی DB خالی | `NOT INSTALLED`، exit=1 فقط به‌خاطر `.env` | `INSTALLATION_GUIDE_FA.md` §۱ |
| E-08 | `vira:install-check` روی DB نصب‌شده | `ALREADY INSTALLED — 18 migrations, 1 user` | همان |
| E-09 | **نصب از داخل ZIP استخراج‌شده** | `migrate=0 tables=59 seed=0 users=1` | §۴ همین سند |
| E-10 | رمز seed | هیچ‌یک از `password/admin123/admin/12345678/secret/vira/ViraCRM` مطابق نبود | §۴ |
| E-11 | `customer_phones` بعد از نصب | غایب | §۴ |
| E-12 | `RetentionPolicy` با ۵ ظرف/۵ روز | `keep=3 remove=2` — دقیقاً درست | `BACKUP_RESTORE_GUIDE_FA.md` §۲ |
| E-15 | **تلهٔ `APP_KEY` دوتایی** | `.env` با دو خط `APP_KEY` ⇒ `/up` = ۲۰۰ ولی `/login` = **۵۰۰** (`Unsupported cipher`). `install-check` تشخیص می‌دهد | §۸ |
| E-16 | **نصب کامل ۱۵ مرحله‌ای از بستهٔ نهایی** | install-check READY → migrate ۱۸ → seed → `/login` ۲۰۰ → caches ساخته شدند → `/up` ۲۰۰ | §۸ |
| E-14 | **نصب از بستهٔ هرس‌شده (نهایی)** | `migrate=0 tables=59 seed=0 users=1` · `vendor: 83 entries` · صفر پکیج dev · `customer_phones=absent` | §۴ |
| E-13 | **بستهٔ release: نشت اسرار** | بستهٔ اول شامل یک **دیتابیس پشتیبان** بود ⇒ کشف، اصلاح، بستهٔ نهایی **۰ نشت** | §۵ |

---

## ۴. شاهد نصب از داخل ZIP (E-09…E-11)

بستهٔ `viracrm-1.0.0-dffbf771063c.zip` (در آن لحظه SHA-256 `4dbc0b37…fb054b`؛ بستهٔ نهایی پس از هرس dev-dependencyها `d262a358…6d12fc` است) در `/tmp/vendtest` استخراج و نصب شد، و **پس از هرس دوباره** روی `/tmp/pruned` تکرار شد با همان نتیجه:

```
migrate_exit=0 tables=59 seed_exit=0 users=1
owner_username=admin
must_change_password=true
customer_phones_table=absent
no weak password matched: yes
```

**تفسیر:** بستهٔ منتشرشده **قابل نصب است** — نه فقط سورس روی دیسک توسعه‌دهنده. این آزمون با `vendor/` همراه بسته انجام شد، چون روی هاست cPanel بدون Composer، بستهٔ بدون vendor نصب‌شدنی نیست (← `KNOWN_LIMITATIONS.md` L-01/L-02).

---

## ۵. شاهد پاک‌سازی بسته (E-13)

**این مهم‌ترین یافتهٔ این دور است، چون یک نقص واقعی بود.**

بستهٔ اول (۶۳٫۲۴ مگابایت، ۱۹٬۲۲۹ entry) ساخته شد و سپس **مستقل از کد سازنده** بازرسی شد:

```
$ unzip -Z1 viracrm-….zip | grep -E '\.sqlite'
viracrm-1.0.0/.arena/phase4-backup/target.sqlite.pre-restore-20261203094350
```

**یک کپی کامل از دیتابیس عملیاتی، داخل بستهٔ منتشرشده.** به‌علاوهٔ ۸٬۷۸۹ فایل وضعیت workspace و چند دیتابیس دیگر در `.arena/flows/*/database.sqlite`.

پس از اصلاح لیست سیاه و بازسازی:

| مورد | بستهٔ اول | بستهٔ نهایی |
|---|---|---|
| حجم | ۶۳٫۲۴ MB | ۵۱٫۸۱ MB |
| entryها | ۱۹٬۲۲۹ | ۲٬۰۲۰ |
| فایل `*.sqlite` | **۱ (دیتابیس عملیاتی)** | **۰** |
| `.arena` / `.agents` / `.claude` | ۸٬۸۷۰ فایل | ۰ |
| `tests/` داخلی | ۳۶ | ۰ |
| گزارش‌های امنیتی `C4_*` | ۰ | ۰ |
| `.env` | ۰ | ۰ |

بازرسی مستقل بستهٔ نهایی: صفر نشت در ۱۴ الگو.

> **درس:** فیلتر «در حین ساخت» کافی نیست. فیلتر باید **روی آرشیو تمام‌شده** اعمال شود، وگرنه یک پوشهٔ ناشناخته که هیچ‌کس به آن نگاه نکرده، دیتابیس را منتشر می‌کند. `tools/release/build-package.mjs` اکنون هر دو را انجام می‌دهد و در صورت یافتن نشت، آرشیو را **حذف** می‌کند و با کد غیرصفر خارج می‌شود.

---

## ۶. آزمون‌هایی که **وجود ندارند** (و نباید ادعا شوند)

| دسته | وضعیت | دلیل |
|---|---|---|
| مرورگر / اسکرین‌شات / کنسول / overflow | ❌ **BLOCKED** | دانلود Chromium ناموفق: `Download failure, code=1` |
| Accessibility با ابزار واقعی (axe، Lighthouse) | ❌ **BLOCKED** | همان — فقط تحلیل ایستا ممکن است |
| MySQL | ❌ **BLOCKED** | `mysql` روی سیستم نیست؛ همه چیز SQLite |
| HTTPS | ❌ **BLOCKED** | سرور آزمون فقط HTTP |
| Performance / بار | ❌ **BLOCKED** | WASM عدد معتبر نمی‌دهد |
| Concurrency روی MySQL | ⚠️ **PARTIAL** | ۱۳/۱۳ روی SQLite؛ قفل InnoDB آزموده نشده |
| نصب روی cPanel واقعی | ⚠️ **PARTIAL** | مسیر نصب روی Linux با SQLite آزموده شد، نه cPanel/MySQL |
| مرورگر واقعی با JavaScript | ❌ **BLOCKED** | هیچ موتور JS مرورگری موجود نیست |

**این جدول بخشی از محصول است، نه اعتراف.** اگر ادعایی در ماتریس الزامات به یکی از این‌ها تکیه دارد، آن ادعا باید `BLOCKED` باشد.

---

## ۷. بازتولید

```bash
# suite کامل
export APP_KEY="base64:$(node -e "console.log(require('crypto').randomBytes(32).toString('base64'))")"
node docs/tools/php-cli.mjs tests/run.php

# چرخهٔ پشتیبان/بازیابی (روی یک DB آزمایشی — نه عملیاتی)
export VIRA_BACKUP_KEY="$(node -e "console.log(Buffer.alloc(32,7).toString('base64'))")"
DB_CONNECTION=sqlite DB_DATABASE=/tmp/t.sqlite node docs/tools/php-cli.mjs artisan vira:backup
DB_CONNECTION=sqlite DB_DATABASE=/tmp/t.sqlite node docs/tools/php-cli.mjs artisan vira:restore <file> --force --no-interaction

# ساخت بسته (با بازرسی خودکار)
node tools/release/build-package.mjs --vendor
```

> **هشدار بازتولید:** `VIRA_BACKUP_KEY` در دستور بالا یک کلید **آزمایشی ثابت** است. هرگز روی یک نصب واقعی استفاده نشود. برای نصب واقعی: `php artisan vira:backup-key`.

---

## ۸. تلهٔ `APP_KEY` — یافتهٔ بحرانی هنگام تأیید بستهٔ نهایی

**این یافته در حین آزمون نصب از آرشیو نهایی پیدا شد و نصب را شکست.**

### ۸.۱. نشانه

`/tmp/rc` (استخراج تازه از بستهٔ `5aa00fba…`):

```
/up                  => 200  1865B      <- health green
/login               => 500  1606B      <- every real page dead
/customers           => 500  1606B
/nonexistent-xyz     => 404  1768B
```

لاگ:

```
production.ERROR: Unsupported cipher or incorrect key length.
Supported ciphers are: aes-128-cbc, aes-256-cbc, aes-128-gcm, aes-256-gcm.
```

### ۸.۲. علت

من `.env` را از `.env.example` ساختم (که خط ۷ آن `APP_KEY=` خالی است، عمداً) و بعد یک `APP_KEY=base64:...` **به انتهای فایل اضافه کردم**. نتیجه:

| # | خط | مقدار |
|---|---|---|
| ۷ | `APP_KEY=` | خالی |
| ۱۶۱ | `APP_KEY=base64:...` | معتبر |

**PHP اولین را می‌خواند** ⇒ کلید مؤثر خالی ⇒ هر صفحه ۵۰۰. و `/up` سالم می‌ماند چون مسیر سلامت به رمزنگار دست نمی‌زند.

### ۸.۳. چرا این یک باگ محصول است، نه فقط خطای من

راهنمای نصب پیش از این می‌گفت «`php artisan key:generate` بزنید» — که **درست است** و خط را جایگزین می‌کند، نه اضافه. ولی:

1. هیچ‌جا هشدار نداده بود که **دستی اضافه نکنید**
2. `vira:install-check` فقط «غایب بودن» را می‌گرفت، نه «نامعتبر بودن» را
3. پیام خطا در مرورگر (در `APP_DEBUG=false`) چیزی نمی‌گوید؛ فقط ۵۰۰
4. `/up` سبز است، پس پایش معمول آن را نمی‌بیند

### ۸.۴. رفع — سه لایه

**لایه ۱ — `install-check` اکنون سه حالت را تشخیص می‌دهد:**

| حالت | پیام |
|---|---|
| کلید دوبار | `FAIL APP_KEY duplicates — the .env file declares APP_KEY 2 times. PHP keeps the FIRST occurrence; if that line is empty every page fails with "Unsupported cipher or incorrect key length" while /up still answers 200.` |
| کلید با طول غلط | `FAIL APP_KEY — present but INVALID: decodes to 5 bytes, expected 16 or 32.` |
| کلید معتبر | `PASS APP_KEY — present and valid (32-byte key; value never printed)` |

شاهد اجرایی هر سه حالت:

```
TEST 1 (دو خط)     : 25 check(s): 2 failed  -> FAIL duplicates + FAIL missing
TEST 2 (۵ بایتی)   : 24 check(s): 1 failed  -> "decodes to 5 bytes, expected 16 or 32"
TEST 3 (۳۲ بایتی)  : 24 check(s): 0 failed  -> READY, with notes
```

**لایه ۲ — راهنمای نصب هشدار صریح دارد** (`INSTALLATION_GUIDE_FA.md` §۲.۵)، با متن خطای واقعی و توضیح اینکه چرا `/up` گمراه‌کننده است.

**لایه ۳ — تست دائمی:** `C4InstallKeyTrapTest` (۱۳ assertion) قاعده را قفل می‌کند تا refactor بعدی نتواند بی‌صدا حذفش کند.

### ۸.۵. پس از رفع، نصب کامل ۱۵ مرحله‌ای

| مرحله | نتیجه |
|---|---|
| `install-check` قبل از `.env` | ۱ FAIL (`.env` غایب) — درست |
| `install-check` بعد از `.env` | **۰ FAIL · READY** |
| `migrate --force` | ۱۸ مهاجرت |
| `db:seed --force` | ۱ کاربر، `customer_phones` **ساخته نشد** |
| رمز seed | bcrypt cost 12، هیچ رمز ضعیفی مطابق نبود |
| `/up` | **۲۰۰** |
| `/login` | **۲۰۰** (۴۳۶۵ B) |
| `/customers` ناشناس | **۳۰۲ → /login** |
| `/nonexistent` | **۴۰۴** تمیز |
| `storage:link` | ساخته شد |
| `config:cache` / `route:cache` / `view:cache` | ۳ فایل کش ساخته شد |
| پس از کش‌ها، همهٔ صفحات | همان نتایج ✅ |
| `install-check` نهایی | `ALREADY INSTALLED — 18 migrations, 1 user` |

> **این کامل‌ترین آزمون نصب این پروژه است:** از یک فایل zip، روی دایرکتوری خالی، بدون هیچ فایل از پیش موجود، تا سرو کردن صفحات با کش تولید.

### ۸.۶. نکتهٔ دوم که با آزمون کشف شد: `key:generate` تله را رفع نمی‌کند

تلاش بعدی: `rm .env` و ساخت دوباره از `.env.example`، و سپس **یک `APP_KEY=...` دستی اضافه کردم و بعد `key:generate` زدم.** نتیجه:

```
KEY lines before: 1  (empty, from .env.example)
added manual line -> 2 lines
key:generate      -> still 2 lines, 1 empty
```

`key:generate` **خط آخر را پر می‌کند** و خط خالی خط ۷ را دست‌نخورده می‌گذارد. یعنی «`key:generate` بزنید» به‌تنهایی کافی نیست اگر کاربر قبلاً خط اضافه کرده باشد.

**مسیر مطمئن (تأییدشده با اجرا):**

```
cp .env.example .env        -> APP_KEY lines: 1 (empty)
php artisan key:generate    -> APP_KEY lines: 1 (filled), empty lines: 0
install-check               -> PASS APP_KEY · 0 failed · READY
```

پس راهنمای نصب اکنون دو چیز می‌گوید: (۱) هرگز دستی اضافه نکنید، (۲) اگر اضافه کرده‌اید، همهٔ خطوط `APP_KEY` را پاک کنید و یکی بگذارید.

### ۸.۷. نصب نهایی روی آرشیو `50dff9ef…`

| مرحله | نتیجه |
|---|---|
| `install-check` (پس از `key:generate`) | **۰ FAIL · READY** |
| `migrate --force` | ۱۸ مهاجرت |
| `db:seed --force` | ۱۰ seeder |
| `storage:link` / `config:cache` / `route:cache` / `view:cache` | همه موفق |
| بازرسی نهایی | `migrations=18 tables=59 users=1` · `customer_phones=absent` · `must_change=TRUE` |
| `/up` · `/login` · `/customers` · `/404` | **۲۰۰ · ۲۰۰ · ۳۰۲ · ۴۰۴** |
