# برنامهٔ محیط واقعی — ۱۳ حوزه

**تاریخ:** ۲۰۲۶-۱۲-۰۷ · **شاخه:** `arena/3b43de84-viracrm`

این سند برای هر یک از ۱۳ حوزه‌ای که خواسته شد، دو چیز را جدا می‌گوید:

1. **در همین محیط چه چیزی اندازه‌گیری شد** — با دستور یا فایلی که می‌توان دوباره اجرا کرد.
2. **چه چیزی فقط روی میزبان واقعی اثبات می‌شود** — و دقیقاً چرا در اینجا ممکن نیست.

تفکیک این دو، خودِ هدف است. جمله‌ای مثل «Apache پشتیبانی می‌شود» بدون یکی از این دو،
ادعا است نه شاهد.

---

## خلاصهٔ وضعیت

| # | حوزه | در این محیط | روی میزبان |
|---|---|---|---|
| ۱ | MySQL | پیاده‌سازی + ماتریس درایور؛ سرور نیست | **لازم** |
| ۲ | Apache | `.htaccess` بازرسی شد؛ سرور نیست | **لازم** |
| ۳ | PHP Extensions | ۱۳ افزونه اندازه‌گیری شد؛ `intl` غایب | تأیید لازم |
| ۴ | Composer | lock نصب و boot شد؛ `composer` باینری نیست | **لازم** |
| ۵ | Cron | منطق زمان‌بندی تست شد؛ `crontab` نیست | **لازم** |
| ۶ | WebDAV | ماژول فایل تست شده؛ سرور WebDAV نیست | **لازم** |
| ۷ | Storage | مسیرها، مجوزها، symlink، پاک‌سازی | تأیید لازم |
| ۸ | SSL | گواهی نیست؛ رفتار کوکی اثبات شد | **لازم** |
| ۹ | Auth | سراسری و روی HTTP واقعی تست شد | تأیید کوتاه |
| ۱۰ | Backup/Restore | چرخهٔ کامل روی SQLite | **لازم** (MySQL) |
| ۱۱ | Migration | ۶۷ جدول، گیت‌ها، rollback | تأیید لازم |
| ۱۲ | File Permissions | مالکیت POSIX وجود ندارد | **لازم** |
| ۱۳ | Document Root | منطق مسیرها تست شد؛ سرور نیست | **لازم** |

---

## ۱. MySQL

**اندازه‌گیری‌شده در این محیط**

```
$ command -v mysqld mariadbd mysql  →  هر سه MISSING
$ php -r 'print_r(PDO::getAvailableDrivers())'  →  mysql, sqlite
$ new PDO('mysql:host=127.0.0.1;...')  →  PDOException: [2006] MySQL server has gone away
```

نکتهٔ مهم: `pdo_mysql` **بارگذاری شده است**. یعنی نبودِ سرور، نه نبودِ درایور. این تفکیک
لازم است چون «درایور هست» به‌تنهایی هیچ چیزی دربارهٔ اتصال اثبات نمی‌کند — و دقیقاً همین
اشتباه در گزارش‌های قبلی وجود داشت.

آنچه تست شده و به MySQL مربوط است: `BackupDriverMatrixTest` (۳۸ assertion) انتخاب
درایور و رد کردن موتور اشتباه. این تست **منطق** را می‌سنجد، نه یک `mysqldump` واقعی.

**روی میزبان لازم است**

| کار | چرا اینجا ممکن نیست |
|---|---|
| `php artisan migrate` روی MySQL | سروری نیست که migrate روی آن اجرا شود |
| `mysqldump` واقعی و restore آن | باینری `mysqldump` نیست |
| سازگاری collation و `utf8mb4` با دادهٔ فارسی | فقط یک MySQL واقعی جواب می‌دهد |
| کلیدهای خارجی و `ON DELETE` در MySQL | SQLite رفتار متفاوتی دارد |

---

## ۲. Apache

**اندازه‌گیری‌شده در این محیط**

`.htaccess` بازرسی شد (`ApacheExposureTest`، ۵۰ assertion؛ `ApacheExposureTest` وجود
فایل‌های حساس را از مسیر وب رد می‌کند، نه رفتار Apache را). هیچ `apache2` یا `httpd` نصب
نیست، پس هیچ درخواستی هرگز از Apache عبور نکرده است.

نکتهٔ عملی که از اندازه‌گیری درآمد: درخواست `GET /build/css/app.css` از **PHP** با
`404` برمی‌گردد. این یعنی در استقرار واقعی، Apache باید این مسیر را به‌صورت ایستا سرو کند
(`Alias` یا `DocumentRoot` روی پوشهٔ `public/`). اگر این تنظیم نباشد، ظاهر صفحه بدون CSS
بارگذاری می‌شود — نقصی که هیچ تست PHP نمی‌بیند.

**روی میزبان لازم است**

| کار | چرا اینجا ممکن نیست |
|---|---|
| اجرای `.htaccess` واقعی | Apache نیست |
| سرو ایستای `build/`، `storage/app/public` | وب‌سرور نیست |
| بازنویسی URL و `index.php` fallback | `mod_rewrite` نیست |
| سرصفحه‌های امنیتی که Apache اضافه می‌کند | لایهٔ سرور غایب است |

---

## ۳. PHP Extensions

**اندازه‌گیری‌شده در این محیط** (`php-wasm 8.3.36`)

| افزونه | وضعیت | پیامد |
|---|---|---|
| pdo, mbstring, openssl, json, ctype, tokenizer, fileinfo | ✅ | پایهٔ کار |
| gd | ✅ | رندر PDF |
| zip | ✅ | بستهٔ backup |
| bcmath | ✅ | محاسبات پول |
| curl, dom, xml | ✅ | تست‌ها و PDF |
| **intl** | ❌ **غایب** | قالب‌بندی تاریخ جلالی به حساب PHP برمی‌گردد |

غیبت `intl` یک نقص کشنده نیست، چون `InstallCheckCommand` آن را «توصیه‌شده» می‌داند نه
«الزامی» و fallback دارد. اما **باید روی میزبان بررسی شود**: اگر cPanel نسخهٔ PHP بدون
`intl` بدهد، تاریخ‌ها با مسیر جایگزین رندر می‌شوند — درست، ولی آزمایش‌نشده با دادهٔ واقعی.

نکتهٔ دوم: `composer.json` هیچ `ext-*` را declare نکرده است. یعنی اگر میزبانی `mbstring`
نداشته باشد، `composer install` **موفق می‌شود** و خطا در زمان اجرا ظاهر می‌شود. این یک
ریسک واقعی است و در بخش ریسک‌ها ثبت شد.

---

## ۴. Composer

**اندازه‌گیری‌شده در این محیط**

نصب تمیز از lock در `/tmp/clean-vendor` انجام شد: ۸۱ از ۸۱ پکیج، همهٔ `dist.shasum`ها
مطابق. سپس Laravel 12.40.0 **از همان tree** بالا آمد، ۶۷ migration اجرا شد، seeder یک
کاربر ساخت، ۱۸۳ route ثبت شد و ۸ کلاس تست روی همان tree پاس شدند.
جزئیات: `docs/requirements/evidence/pg1-clean-install.json`.

نکتهٔ تعیین‌کننده: `content-hash` فایل lock با الگوریتم خود Composer محاسبه شده و مطابق
است. اگر مطابق نبود، `composer install` می‌گفت «lock file is not up to date» و **دوباره
resolve می‌کرد** — همان چیزی که PG-1 می‌خواست رد کند.

**روی میزبان لازم است**

`composer` باینری در این محیط وجود ندارد (redirect دانلودش به میزبان مسدود می‌خورد). پس
یک نصب‌کنندهٔ جایگزین نوشته شد که **از lock تنها** نصب می‌کند. این کار tree را اثبات می‌کند
ولی `composer install` را نه. روی میزبان:

```
composer install --no-dev --no-scripts --prefer-dist
# باید «Installing dependencies from lock file» بدهد و هیچ «Updating dependencies» نه
git diff --exit-code composer.lock   # lock نباید تغییر کند
```

---

## ۵. Cron

**اندازه‌گیری‌شده در این محیط**

`crontab` و `cron` هر دو MISSING. منطق زمان‌بندی با تست‌های PHP پوشش داده شده:
`ReminderScheduleTest` (۴۳ assertion)، `ReminderCycleTest` (۲۲)، `ReminderWindowTest` (۲۴)،
`SyncReminders` بررسی شد. این‌ها **محاسبهٔ زمان** را می‌سنجند، نه اجرای زمان‌بندی‌شده.

**روی میزبان لازم است**

```
* * * * * cd /home/USER/vira && php artisan schedule:run >> /dev/null 2>&1
```

تنها شاهد قابل قبول: یک ورودی `schedule:run` که واقعاً اجرا شده و اثرش (یادآوری ساخته‌شده)
در لاگ دیده شود. هیچ جایگزینی برای این وجود ندارد.

---

## ۶. WebDAV

**اندازه‌گیری‌شده در این محیط**

ماژول فایل (Vira Drive) با ۵۹ assertion در `FileWorkspaceTest` و ۴۱ در `AttachmentStorageTest`
پوشش دارد، شامل نسخه‌بندی و بازیابی. اما **REQ-16.06 هیچ تستی ندارد** و هیچ سرور WebDAV
در این محیط نیست. این نیازمندی P0 هنوز `IMPLEMENTED_UNTESTED` است و تنها P0 باقی‌مانده که
نه به میزبان وابسته است و نه تست دارد.

**روی میزبان لازم است**

| کار | چرا اینجا ممکن نیست |
|---|---|
| اجرای واقعی WebDAV (SabreDAV یا معادل) | سرور نیست |
| احراز هویت از طریق CRM به‌عنوان مرجع مجوز | نیاز به سرویس دهندهٔ جداگانه |
| mount شدن روی کلاینت واقعی | کلاینت دسکتاپ لازم است |

---

## ۷. Storage

**اندازه‌گیری‌شده در این محیط**

مسیر `storage/app/private` روی دیسک `local` است. پاک‌سازی باگ داشت (فایل‌های workspace
را orphan می‌دید) و رفع شد؛ شاهد در `docs/requirements/evidence/prune-attachments-safety.json`:
یک اجرای واقعی `--delete-orphans` در sandbox فایل workspace دارای رکورد را نگه داشت و
فقط orphan واقعی را حذف کرد.

`vira:install-check` این را گزارش کرد:

```
PASS  Writable: storage/framework/cache
PASS  Writable: storage/framework/sessions
PASS  Writable: storage/framework/views
PASS  Writable: storage/logs
PASS  Writable: storage/app
PASS  Writable: bootstrap/cache
WARN  Storage symlink   absent — run `php artisan storage:link`
```

**روی میزبان لازم است:** `storage:link`، مجوز پوشه‌ها با مالکیت واقعی (نه ۰۶۶۶)، و
بررسی اینکه `open_basedir` یا `disable_functions` در cPanel مانع نوشتن نشود.

---

## ۸. SSL

**اندازه‌گیری‌شده در این محیط**

گواهی‌ای برای دامنهٔ واقعی وجود ندارد، پس PG-4 `BLOCKED` است و می‌ماند. اما رفتار
وابسته به TLS قابل اندازه‌گیری بود و اندازه‌گیری شد:

| ورودی | کوکی `vira_crm_session` | نتیجه |
|---|---|---|
| `APP_ENV=local` | `HttpOnly; SameSite=Lax` | بدون `Secure` |
| `APP_ENV=production` | `HttpOnly; SameSite=Lax; Secure` | **با `Secure`** |
| `X-Forwarded-Proto: https` بدون `TRUSTED_PROXIES` | بدون `Secure` | پروکسی اعتماد نشد |

ردیف سوم عمداً درست است: پروکسی ناشناس نباید بتواند با یک هدر، امنیت را ادعا کند.

**روی میزبان لازم است:** گواهی واقعی برای دامنه، و `APP_ENV=production` — چون همین
متغیر است که پرچم `Secure` را روشن می‌کند، نه وجود HTTPS. این یک الزام عملیاتی است که
اگر از قلم بیفتد، کوکی نشست روی هاست TLS بدون `Secure` صادر می‌شود.

---

## ۹. Auth

**اندازه‌گیری‌شده در این محیط**

`AuthorizationTest` با **۱۶۰ assertion** پاس می‌شود — بزرگ‌ترین کلاس سوییت. علاوه بر آن:

* `C4WebSecurityTest` (۳۹ assertion) سرصفحه‌های امنیتی، HttpOnly، ۴۰۴ بدون stack trace،
  escape کردن `<script>` و رد رمز اشتباه را می‌سنجد.
* `login-flow.mjs` روی HTTP واقعی: CSRF بدون توکن → **۴۱۹**، با توکن → ۳۰۲.
* ورود با رمز اشتباه → ۳۰۲ و بدون نشست.

**روی میزبان لازم است:** تأیید کوتاه. بیشتر رفتار auth مستقل از میزبان است. آنچه اضافه
می‌شود: رفتار نشست زیر Apache، و اینکه `php.ini` مقدار `session.gc_maxlifetime` را
متفاوت تنظیم نکند.

---

## ۱۰. Backup / Restore

**اندازه‌گیری‌شده در این محیط**

چرخهٔ کامل اجرا شد (SQLite):

| گام | نتیجه |
|---|---|
| `vira:backup` | ۶۶٬۱۳۹ بایت، ۶۶ جدول، ۲۹۹ ردیف، ۲۷۷ فایل، سه sha256 |
| `vira:restore --verify` | هر هفت گیت پاس، **هیچ چیزی نوشته نشد** |
| `vira:restore --force` | ۶۶ جدول، ۲۷۷ فایل، همهٔ شمارش‌ها مطابق |
| مانیفست storage قبل/بعد | `aba94784…` — یکسان |
| دیتابیس قبلی | به کنار منتقل شد، بازنویسی نشد |

**روی میزبان لازم است:** همین چرخه روی MySQL. `vira:backup` در حالت MySQL به
`mysqldump` تکیه می‌کند که در اینجا نیست. تا آن اجرا، PG-2 `BLOCKED` است.

---

## ۱۱. Migration

**اندازه‌گیری‌شده در این محیط**

۶۷ جدول از صفر ساخته شد (روی tree نصب‌شده از lock). `C4MigrationCycleTest` با ۱۵۳
assertion، `C4MigrationGuardTest` با ۶۰، و `vira:install-check` که مایگریشن مسدود
`customer_phones` را به‌درستی «اعمال‌نشده» گزارش می‌کند.

**روی میزبان لازم است:** migrate روی MySQL (نوع ستون‌ها و index limit در MySQL متفاوت
است — مثلاً `varchar(255)` با `utf8mb4` روی index طولانی)، و آزمون rollback واقعی.

---

## ۱۲. File Permissions

**اندازه‌گیری‌شده در این محیط**

`C4CriticalRemediationTest` خودش ثبت می‌کند که مالکیت POSIX در php-wasm قابل سنجش
نیست: `chown()` مقدار `true` برمی‌گرداند و **هیچ چیزی را تغییر نمی‌دهد**؛ umask نادیده
گرفته می‌شود. پس هر ادعایی دربارهٔ مجوز فایل در این محیط بی‌پایه است.

**روی میزبان لازم است**

```
find . -type d -exec chmod 755 {} \;
find . -type f -exec chmod 644 {} \;
chmod -R 775 storage bootstrap/cache
# و مالکیت واقعی: chown -R USER:USER
```

شاهد قابل قبول: `stat` روی هاست که مالک و mode واقعی را نشان دهد.

---

## ۱۳. Document Root

**اندازه‌گیری‌شده در این محیط**

منطق «فایل حساس نباید از وب قابل خواندن باشد» تست شده (`ApacheExposureTest`، ۵۰ assertion)
— اما این تست مسیرها را در فایل‌سیستم می‌سنجد، نه پاسخ Apache. `REQ-01.03` به همین دلیل
`BLOCKED_EXTERNAL` است و می‌ماند.

**روی میزبان لازم است:** Document Root روی `public/` تنظیم شود (نه ریشهٔ پروژه)، و سپس
`GET /.env` و `GET /storage/app/private/...` باید ۴۰۳/۴۰۴ بدهند. شاهد قابل قبول: خروجی
`curl` روی دامنهٔ واقعی.

---

## دستور بازتولید اندازه‌گیری‌ها

```bash
# ۳. افزونه‌ها و نسخهٔ PHP
node docs/tools/php-cli.mjs /tmp/mod.php

# ۴. نصب تمیز از lock
python3 tools/dev/install-from-lock.py
python3 tools/dev/autoload-from-packages.py /tmp/clean-vendor "$PWD"
node docs/tools/php-cli.mjs /tmp/boot-clean.php

# ۷ و ۹ و ۱۱. بازرسی میزبان از داخل خود برنامه
node docs/tools/php-cli.mjs /tmp/install-check.php | python3 -m json.tool

# ۸. پرچم Secure بر اساس APP_ENV
node docs/tools/php-cli.mjs tools/http-render.php /tmp/req-prod.json   # APP_ENV=production
node docs/tools/php-cli.mjs tools/http-render.php /tmp/req-notls.json  # APP_ENV=local

# ۹. CSRF روی HTTP واقعی
node tools/checks/login-flow.mjs

# ۱۰. چرخهٔ backup/restore
node docs/tools/php-cli.mjs /tmp/prune-sandbox/backup.php
```

---

## چه چیزی این سند ادعا نمی‌کند

این سند نمی‌گوید محصول روی cPanel کار می‌کند. می‌گوید کدام بخش‌ها با شاهد اجراشده
پشتیبانی می‌شوند و کدام‌ها بدون میزبان **قابل اثبات نیستند**. تفاوت این دو جمله همان
تفاوتی است که حکم `NOT_RELEASE_READY` به آن اشاره دارد.
