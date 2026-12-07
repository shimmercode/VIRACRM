# QA BASELINE — measured before anything was changed

**فاز ۰ مأموریت EXTREME QA.** این سند وضعیت سیستم را در نقطهٔ شروع ثبت می‌کند، نه وضعیت
پس از اصلاح. هر عدد در اینجا با دستور بازتولیدپذیر همراه است و در محیط همین سند
اندازه‌گیری شده است.

| مورد | مقدار اندازه‌گیری‌شده |
|---|---|
| Commit مبنا | `d0d0230` (branch `arena/3b43de84-viracrm`) |
| Working tree در شروع | پاک (`git status --porcelain` خروجی نداشت) |
| تاریخ اندازه‌گیری | 2026-11-22 |
| PHP | **8.3.36** (`php-wasm`؛ نسخه با `echo PHP_VERSION` خوانده شد، نه با `php -v` بیرونی) |
| Laravel | **12.40.0** |
| قید PHP در manifest | `^8.2` |
| پکیج‌های `composer.lock` | **81** |
| فایل‌های PHP در `app/` | **195** (۳۵٬۶۹۱ خط) |
| کلاس‌های تست | **54** در `tests/` (پیش از افزودن کلاس رگرسیون این دور) |
| کلاس‌های `app/` | **188** |
| Migrationها | **20** فایل → **67** جدول |
| OpenSSL | 3.0.20 |
| افزونه‌های حاضر | `pdo_mysql`, `pdo_sqlite`, `gd`, `zip`, `bcmath`, `curl`, `dom`, `xml`, `mbstring`, `openssl`, `ctype`, `fileinfo`, `tokenizer`, `json` |
| افزونه‌های **غایب** | **`intl`** |

> نکتهٔ روش: `php -v` در این sandbox باینری مستقل PHP نیست؛ همهٔ اجراها از
> `node docs/tools/php-cli.mjs` عبور می‌کنند. برای همین نسخه از `echo PHP_VERSION`
> خوانده شده و «نسخهٔ چاپ‌شده توسط php-wasm» به‌عنوان شاهد php-wasm ثبت شده است.

---

## ۱. ابزارهای محیط — چه هست، چه نیست

این جدول تعیین می‌کند کدام فازها می‌توانند **واقعاً** اجرا شوند و کدام
`BLOCKED_ENVIRONMENT` ثبت می‌شوند. عدد ساختگی در این سند وجود ندارد.

| ابزار | وضعیت | consequence برای مأموریت |
|---|---|---|
| `mysql` / `mysqld` | **غایب** | PHASE 2 (integrity روی MySQL)، PHASE 9 (استقرار MySQL) مسدود |
| `apache2` / `httpd` | **غایب** | PHASE 9 (DocumentRoot، HTTPS، سرو static) مسدود |
| `composer` (باینری) | **غایب** | PG-1 با نصب‌کنندهٔ جایگزین اثبات شده، نه با composer |
| `crontab` / `cron` | **غایب** | PHASE 3.3 (زمان‌بندی واقعی) و PG-3 مسدود |
| `docker` | **غایب** | PHASE 9 (محیط ایزولهٔ هدف) مسدود |
| `rsync` | **غایب** | مسیر انتقال backup در PHASE 10 باید جایگزین شود |
| `openssl` | **حاضر** 3.0.20 | تست‌های رمزنگاری واقعی‌اند |
| `k6` / `ab` | **غایب** | PHASE 7 سقف واقعی محیط را ثبت می‌کند، عدد بار ساختگی نمی‌سازد |
| `php` (باینری مستقل) | **غایب** | همه‌چیز از php-wasm عبور می‌کند |
| دسترسی شبکه به packagist | **مسدود** | `composer install` واقعی ممکن نیست |

---

## ۲. وضعیت تست در مبنا

دستور (یک کلاس در هر پروسه — کل suite در یک پروسه heap را می‌ترکاند):

```bash
bash scripts/sweep-classes.sh
```

| اجرا | کلاس | Pass | Fail | no-result | assertion |
|---|---|---|---|---|---|
| مبنا، پیش از تغییرات این دور | 54 | 54 | 0 | 0 | **2422** |
| پس از افزودن رگرسیون این دور | **55** | **55** | 0 | 0 | **2454** |

`no-result` جداگانه شمرده می‌شود چون خروجی «بدون نتیجه» در php-wasm شبیه موفقیت
به نظر می‌رسد. صفر بودن این ستون یعنی هر ۵۵ کلاس واقعاً خلاصهٔ خود را چاپ کرده‌اند.

Unit-only مبنا: `classes=5 passed=5 assertions=213`.

### دو کلاسی که پیش‌تر «crash» گزارش شده بودند

`C4WebSecurityTest` (۳۹ assertion) و `C4InstallFromZeroTest` (۹۶) هر دو **پاس**
می‌شوند. علت ادعای قبلی: stderr در php-wasm روی `trap` دور ریخته می‌شود، پس پیام
خطا دیده نمی‌شد و اجرای موفق به‌عنوان شکست خوانده می‌شد. این سند آن ادعا را اصلاح
می‌کند.

---

## ۳. خطاهای اولیه (pre-existing) در نقطهٔ مبنا

این‌ها **پیش از** هر اصلاحی اندازه‌گیری شده‌اند و به‌عنوان نقطهٔ شروع ثبت می‌شوند.

### ۳.۱ `composer.json` هیچ افزونهٔ PHP را اعلام نمی‌کرد

`InstallCheckCommand::checkExtensions()` هفت افزونه را **الزامی** می‌داند و
گم‌شدن هر یک را FAIL سخت می‌کند، با این استدلال که «app در زمان اجرا fatal
می‌شود، نه در زمان نصب». اما `composer.json` **صفر** `ext-*` داشت.

نتیجه در عمل: روی میزبان بدون `mbstring`، `composer install` موفق می‌شود و اولین
رشتهٔ فارسی همه‌چیز را می‌اندازد. دو فهرست هیچ دلیلی برای هماهنگ ماندن نداشتند،
چون هیچ‌چیز آن‌ها را مقایسه نمی‌کرد.

**اصلاح:** هر هفت افزونه در `require` اعلام شد؛ `pdo_mysql`/`intl`/`gd`/`zip` در
`suggest` با دلیل. افزونهٔ چک `tools/checks/ext-declarations.mjs` (T-EXT-01..04)
به سوئیت اضافه شد تا drift دوباره ممکن نباشد.

### ۳.۲ شکست اتمی در «قالب پیش‌فرض قرارداد»

`ContractTemplateController::store()` دو نوشتن خودکار-کامیت داشت: اول
`is_default = false` روی قالب‌های قبلی، بعد `create()` قالب جدید. اگر نوشتن دوم
رخ نمی‌داد، نوع قرارداد **بدون هیچ پیش‌فرضی** می‌ماند — همان مشکلی که کامنت بالای
کد برای دو-پیش‌فرض توصیف کرده بود، با علامت متفاوت.

علاوه بر آن `where('contract_type_id', null)` در SQL به `= NULL` ترجمه می‌شود و
هرگز مطابق نمی‌شود، پس قالب‌های بدون نوع هرگز demote نمی‌شدند.

**اندازه‌گیری:** سناریوی CT-05b با حذف موقت تراکنش **۰ پیش‌فرض** را نشان داد
(assertion شکست خورد)، و با تراکنش **۱**. یعنی رفتار، نه ادعا.

**اصلاح:** تراکنش روی کل واحد کار + `whereNull` برای گروه بدون نوع + index یکتای
جزئی در migration `2026_07_01_000100_enforce_one_default_contract_template`.

### ۳.۳ `composer.lock` در برابر خرابی مصون نبود

پس از افزودن `ext-*`، `content-hash` کهنه شد و `composer install` بی‌صدا شروع به
resolve مجدد می‌کرد — همان چیزی که PG-1 برای منع آن وجود دارد. hash با الگوریتم
خود Composer بازمحاسبه شد (`84d94cf7…`)، و اثبات نصب تمیز **از نو اجرا شد**:
۸۱ پکیج، ۸۱/۸۱ shasum، Laravel 12.40.0 از همان درخت، ۱۸۳ route، ۲۱ migration
(۶۷ جدول)، ۴ کلاس تست.

### ۳.۴ شمارش نادرست «۶۷ migration» در شاهد PG-1

متن شاهد عدد **۶۷** را «migration applied» می‌نامید، در حالی که ۶۷ تعداد **جدول**
است و تعداد فایل‌های migration ۲۰ (۲۱ پس از migration این دور) است. عدد درست بود،
برچسب غلط. اکنون `migrations_applied` و `tables_created` جدا ثبت و از همان فایل
خوانده می‌شوند.

---

## ۴. آنچه در این محیط **قابل اثبات نیست** — و صادقانه ثبت می‌شود

| حوزه | وضعیت | چرا |
|---|---|---|
| MySQL 8 / MariaDB واقعی | `BLOCKED_ENVIRONMENT` | باینری نصب نیست |
| Apache + HTTPS + DocumentRoot | `BLOCKED_ENVIRONMENT` | باینری نصب نیست |
| cron واقعی | `BLOCKED_ENVIRONMENT` | crontab نیست |
| `composer install` واقعی | `BLOCKED_ENVIRONMENT` | بایناری نیست، packagist مسدود |
| تست بار ۱۰–۱۰۰ کاربر | `BLOCKED_ENVIRONMENT` | k6/ab نیست؛ سقف واقعی ثبت می‌شود |
| WebDAV (REQ-16.06) | `NOT_IMPLEMENTED` | صفر کد؛ grep در `app/` خالی |
| DNS / ساب‌دامین واقعی | `BLOCKED_EXTERNAL` | نیازمند دسترسی مالک |

هیچ‌یک از این‌ها در گزارش به‌عنوان موفقیت شبیه‌سازی‌شده روایت نمی‌شود.

---

## ۵. بازتولید کامل این سند

```bash
# نسخه‌ها
echo '<?php echo PHP_VERSION;' > /tmp/v.php && node docs/tools/php-cli.mjs /tmp/v.php
grep -c '"name"' composer.lock
ls database/migrations/*.php | wc -l
find app -name '*.php' | wc -l

# نحو تمام فایل‌ها (بدون spawn — php-wasm اجازهٔ shell_exec نمی‌دهد)
node docs/tools/php-cli.mjs /tmp/lintall2.php     # checked=311 syntax_errors=0

# وابستگی چرخه‌ای
node docs/tools/php-cli.mjs /tmp/deps.php         # circular_dependencies=0

# تست
bash scripts/sweep-classes.sh
node tools/checks/ext-declarations.mjs
node tools/generate-gates.mjs && node tools/checks/gates.mjs
node tools/checks/docs-integrity.mjs
```
