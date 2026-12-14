# راهنمای نصب Vira CRM روی cPanel

**نسخه:** ۱٫۰٫۰ · **تاریخ:** ۲ آذر ۱۴۰۵
**مخاطب:** کسی که در توسعهٔ این پروژه دخیل نبوده است.
**هدف:** از یک هاست cPanel خالی به یک نصب کارکننده — تنها با خواندن همین سند.

> **قبل از شروع:** اگر مرحله‌ای «توقف» دارد، همان‌جا بایستید. نصب نیمه‌کاره بدتر از
> نصب‌نشده است، چون خرابی‌اش شبیه خرابی نرم‌افزار به نظر می‌رسد.

---

## فهرست

1. [چه چیزی لازم است](#۱-چه-چیزی-لازم-است)
2. [ساخت دامنه و Document Root](#۲-ساخت-دامنه-و-document-root)
3. [ساخت دیتابیس و کاربر](#۳-ساخت-دیتابیس-و-کاربر)
4. [تنظیم PHP و افزونه‌ها](#۴-تنظیم-php-و-افزونهها)
5. [بارگذاری و استخراج ZIP](#۵-بارگذاری-و-استخراج-zip)
6. [اجرای Installer](#۶-اجرای-installer)
7. [گام‌های پس از نصب](#۷-گامهای-پس-از-نصب)
8. [SSL و HTTPS](#۸-ssl-و-https)
9. [Cron و پشتیبان‌گیری](#۹-cron-و-پشتیبانگیری)
10. [بررسی صحت نصب](#۱۰-بررسی-صحت-نصب)
11. [ورود و اولین کارها](#۱۱-ورود-و-اولین-کارها)
12. [عیب‌یابی](#۱۲-عیبیابی)
13. [به‌روزرسانی](#۱۳-بهروزرسانی)
14. [بازگردانی (Rollback)](#۱۴-بازگردانی-rollback)
15. [پشتیبان و بازیابی](#۱۵-پشتیبان-و-بازیابی)

> **بدون SSH؟** گام ۱۰٫۱ و پروندهٔ `tools/staging/cpanel/CPANEL-NO-SSH-GUIDE-FA.md`
> برای همین حالت نوشته شده‌اند: همه‌چیز از File Manager و Cron Jobs.

---

## ۱. چه چیزی لازم است

| مورد | حداقل | پیشنهاد | چرا |
|---|---|---|---|
| هاست | cPanel با PHP 8.2 | cPanel 110+ | — |
| **PHP** | **8.2** | **8.3** | Laravel 12 |
| **ext-intl** | **اجباری** | — | بدون آن `artisan` بالا نمی‌آید |
| MySQL | 5.7 / MariaDB 10.3 | MariaDB 10.6 یا MySQL 8 | utf8mb4 |
| فضای دیسک | ۱ GB | ۵ GB | ZIP ۲۳ MB + رشد داده |
| دسترسی | File Manager | SSH (اختیاری) | برای Cron راحت‌تر است |
| دامنه | یک subdomain | `crm.example.com` | — |

### افزونه‌های PHP

**اجباری:** `intl` · `mbstring` · `openssl` · `pdo` · `pdo_mysql` · `json` ·
`fileinfo` · `tokenizer` · `ctype`

**توصیه‌شده:** `gd` (تصویر در PDF) · `zip` (پشتیبان و Excel) · `dom` · `xml`

> **`intl` را جدی بگیرید.** `composer.json` آن را در `require` دارد و
> `symfony/console` از `\Normalizer` استفاده می‌کند. روی هاستی بدون `intl`،
> **هر** فرمان `php artisan` با `Class "Normalizer" not found` می‌میرد — از جمله
> `install-check`. نصب هم بدون آن پیش نمی‌رود.

---

## ۲. ساخت دامنه و Document Root

### ۲٫۱ ساخت subdomain

cPanel → **Domains** → **Create A New Domain**

- **Domain:** `crm.example.com`
- **Document Root:** — به‌طور پیش‌فرض `crm.example.com` را می‌سازد. عوضش کنید به:
  ```
  /home/USERNAME/vira-crm/public
  ```
  که `USERNAME` نام کاربری cPanel شماست.

> **Document Root باید به پوشهٔ `public` اشاره کند، نه ریشهٔ پروژه.**
> اگر ریشه را بدهید، `.env`، `vendor/` و `storage/` از اینترنت قابل خواندن
> می‌شوند. این تنها تصمیم امنیتی این سند است که نمی‌شود جبرانش کرد.

### ۲٫۲ اگر هاست Document Root دلخواه نمی‌پذیرد

برخی هاست‌ها Document Root را قفل کرده‌اند. **راه‌حل امن:**

```
/home/USERNAME/
+-- vira-app/      (the whole application, outside public_html)
|   +-- app/  config/  storage/  vendor/  artisan
|   \-- public/    (copy the CONTENTS of this folder)
\-- public_html/
    +-- index.php   (copied from vira-app/public/index.php)
    +-- .htaccess
    \-- build/      (copied from vira-app/public/build/)
```

سپس در `public_html/index.php` دو مسیر را عوض کنید:

```php
// the two paths that change
require __DIR__.'/../vira-app/vendor/autoload.php';
$app = require_once __DIR__.'/../vira-app/bootstrap/app.php';
```

**هرگز کل پروژه را داخل `public_html` نگذارید.**

---

## ۳. ساخت دیتابیس و کاربر

cPanel → **MySQL® Databases**

1. **Create New Database:** `vira_crm` → نام واقعی می‌شود `USERNAME_vira_crm`
2. **Add New User:**
   - Username: `vira_user` → `USERNAME_vira_user`
   - Password: یک رمز قوی (حداقل ۱۶ نویسه). **جایی امن ذخیره کنید.**
3. **Add User To Database:** کاربر را به دیتابیس اضافه کنید و
   **ALL PRIVILEGES** بدهید.

> **Character Set:** نیازی به تنظیم نیست. Migrationها خودشان `utf8mb4` و
> `utf8mb4_unicode_ci` را ست می‌کنند.

**این سه مقدار را بردارید:**

| مقدار | نمونه |
|---|---|
| Database | `USERNAME_vira_crm` |
| User | `USERNAME_vira_user` |
| Host | `localhost` |
| Port | `3306` |

---

## ۴. تنظیم PHP و افزونه‌ها

### ۴٫۱ نسخهٔ PHP

cPanel → **MultiPHP Manager**

- دامنهٔ `crm.example.com` را انتخاب کنید
- PHP Version: **8.3** (یا 8.2)

### ۴٫۲ افزونه‌ها

cPanel → **MultiPHP INI Editor** یا **Select PHP Version** → **Extensions**

این‌ها را **تیک بزنید و Save کنید:**

```
intl   mbstring   openssl   pdo   pdo_mysql   json
fileinfo   tokenizer   ctype   gd   zip   dom   xml
```

> بعد از تغییر، در File Manager یک فایل `phpinfo.php` با محتوای
> `<?php phpinfo();` بسازید، در مرورگر باز کنید، و مطمئن شوید
> `intl` در بخش `Loaded Extensions` هست — سپس **فایل را حذف کنید.**

---

## ۵. بارگذاری و استخراج ZIP

### ۵٫۱ بارگذاری

cPanel → **File Manager** → پوشهٔ خانه (`/home/USERNAME/`)

- **Upload** → `VIRA-CRM-FINAL-CPANEL.zip`
- اگر فایل بزرگ‌تر از سقف آپلود بود: **همان صفحه → Settings → Upload**
  سقف را بالا ببرید، یا از FTP استفاده کنید.

### ۵٫۲ بررسی SHA-256

**قبل از استخراج:**

```bash
sha256sum VIRA-CRM-FINAL-CPANEL.zip
```

مقدار را با آنچه در `VIRA-CRM-FINAL-SHA256.txt` آمده مقایسه کنید. **اگر یکی
نبود، ادامه ندهید** — فایل در مسیر خراب شده است.

### ۵٫۳ استخراج

روی فایل راست‌کلیک → **Extract**

حاصل یک پوشه است: `viracrm-1.0.0/`

نامش را به `vira-crm` تغییر دهید (یا همان بماند و مسیرها را تطبیق دهید):

```
/home/USERNAME/vira-crm/
+-- app/
+-- bootstrap/
+-- config/
+-- database/
+-- docs/
+-- public/          <- this is the Document Root
+-- resources/
+-- routes/
+-- storage/
+-- vendor/
+-- artisan
+-- composer.json
\-- .env.example
```

### ۵٫۴ مجوزها

cPanel → File Manager → راست‌کلیک:

| مسیر | مجوز |
|---|---|
| `storage/` و همهٔ زیرپوشه‌ها | **775** (یا 755) |
| `bootstrap/cache/` | **775** |
| بقیهٔ فایل‌ها | 644 |
| پوشه‌ها | 755 |

با SSH:

```bash
cd ~/vira-crm
find storage bootstrap/cache -type d -exec chmod 775 {} \;
find storage bootstrap/cache -type f -exec chmod 664 {} \;
chmod 644 artisan
```

> در cPanel گزینهٔ **Set Permissions** روی پوشه، تیک **Recurse into
> subdirectories** را هم بزنید.

### ۵٫۵ پاک‌کردن `storage/installer.lock` (اگر وجود دارد)

```bash
ls -la storage/installer.lock
```

اگر هست، یعنی این ZIP قبلاً نصب شده است. باید **حذف** شود تا Installer اجرا شود:

```bash
rm storage/installer.lock storage/installer.token
```

> **هشدار:** قبل از حذف مطمئن شوید دیتابیس خالی است. Installer روی دیتابیسی
> که جدول دارد عمداً refuse می‌کند.

---

## ۶. اجرای Installer

در مرورگر باز کنید:

```
https://crm.example.com/install
```

### گام ۱ — بررسی پیش‌نیازها و توکن

Installer فهرست ۱۴ بررسی نشان می‌دهد (PHP، افزونه‌ها، درایور دیتابیس،
نوشتن در `storage`، وجود `.env`، وضعیت نصب).

**همهٔ `FAIL`ها باید صفر شوند.** موارد `WARN` را بخوانید و بپذیرید.

سپس یک توکن می‌خواهد. آن را در فایل‌سیستم پیدا کنید:

```bash
cat ~/vira-crm/storage/installer.token
```

این توکن را در فیلد وارد کنید. **در URL یا Log ذخیره نمی‌شود.**

### گام ۲ — دیتابیس و تنظیمات اولیه

| فیلد | مقدار |
|---|---|
| میزبان دیتابیس | `localhost` |
| درگاه | `3306` |
| نام دیتابیس | `USERNAME_vira_crm` |
| نام کاربری | `USERNAME_vira_user` |
| رمز عبور | رمزی که در §۳ ساختید |
| نشانی سایت | `https://crm.example.com` |
| **منطقهٔ زمانی** | از فهرست انتخاب کنید |
| **نگهداری روزانه** | مثلاً `۳۰` |
| **نگهداری هفتگی** | مثلاً `۱۵` |
| **نگهداری ماهانه** | مثلاً `۷` |

**دربارهٔ منطقهٔ زمانی:** هیچ مقدار پیش‌فرضی انتخاب نشده و این عمدی است.
«امروز» در گزارش‌ها، پنجرهٔ یادآوری و ساعت پشتیبان‌گیری به آن وابسته است و
تصمیم آن با شماست، نه با نرم‌افزار. بعد از نصب از **تنظیمات** قابل تغییر است.

**دربارهٔ نگهداری پشتیبان:** `۳۰/۱۵/۷` یعنی ۳۰ نسخهٔ روزانه، ۱۵ هفتگی، ۷ ماهانه.
`۰` یعنی آن سطح نگه داشته نشود. **این اعداد مدت نگهداری دادهٔ شما را تعیین
می‌کنند** و به همین دلیل خالی گذاشته شده‌اند — نرم‌افزار برای شما تصمیم نمی‌گیرد.

روی **«آزمایش اتصال و ادامه»** بزنید.

- اتصال آزمایش می‌شود. اگر برقرار نشد، **هیچ فایلی نوشته نمی‌شود**.
- اگر دیتابیس از قبل جدول دارد، **refuse می‌کند** و تعداد جدول‌ها را می‌گوید.

### گام ۳ — مدیر اصلی

| فیلد | قاعده |
|---|---|
| نام | نام کامل نمایشی |
| نام کاربری | ۳ تا ۳۲ نویسه — حروف کوچک انگلیسی، رقم، `.` `-` `_` |
| رمز عبور | **حداقل ۱۲ نویسه** |
| تکرار رمز | — |

> **هیچ رمز پیش‌فرضی وجود ندارد.** رمز مدیر را خودتان تعیین می‌کنید و
> هیچ‌جا ذخیره نمی‌شود (نه در URL، نه در Log، نه در Screenshot).

روی **«پایان نصب»** بزنید. Installer:

1. Migrationها را اجرا می‌کند (۲۲ فایل)
2. دادهٔ پایه را seed می‌کند (نقش‌ها، مجوزها، تنظیمات)
3. اعداد نگهداری پشتیبان را در `settings` ثبت می‌کند
4. مدیر را می‌سازد
5. Cacheها را گرم می‌کند
6. `storage/installer.lock` را می‌سازد

اگر هر مرحله شکست بخورد، **پیام دقیق** می‌دهد و Installer قابل تکرار است.

---

## ۷. گام‌های پس از نصب

### ۷٫۱ قفل‌کردن Installer

بعد از `installer.lock`، همهٔ مسیرهای `/install` خودکار refuse می‌شوند. برای
اطمینان مضاعف، آن را از وب هم ببندید:

در `public/.htaccess` (اگر از قبل نیست) این را اضافه کنید:

```apache
# Installer only serves the locked/forbidden view after installation.
<IfModule mod_rewrite.c>
    RewriteRule ^install - [R=404,L]
</IfModule>
```

> **دقت:** این قاعده را فقط **بعد از** نصب موفق اضافه کنید. اگر قبلش اضافه کنید،
> Installer از دسترس خارج می‌شود.

### ۷٫۲ ساخت کلیدهای رمزنگاری

سه کلید مستقل لازم است. **بدون آن‌ها** بخش‌های رمزنگاری‌شده **امتناع**
می‌کنند (که رفتار درستی است — نباید با کلید حدسی کار کنند).

با SSH:

```bash
cd ~/vira-crm

# each: 32 random bytes, base64 — run once per key
php -r 'echo "CREDENTIAL_KEY=base64:".base64_encode(random_bytes(32))."\n";'
php -r 'echo "BACKUP_KEY=base64:".base64_encode(random_bytes(32))."\n";'
php -r 'echo "PDF_KEY=base64:".base64_encode(random_bytes(32))."\n";'
```

خروجی را به `.env` اضافه کنید:

```bash
nano .env
```

```dotenv
CREDENTIAL_KEY=base64:...
BACKUP_KEY=base64:...
PDF_KEY=base64:...
```

> **این سه کلید را جدا از دیتابیس پشتیبان بگیرید.** اگر گم شوند، اطلاعات
> رمزنگاری‌شده قابل بازیابی نیست — نه با پشتیبان، نه با پشتیبانی.

### ۷٫۳ اتصال storage

```bash
cd ~/vira-crm
php artisan storage:link
```

اگر SSH ندارید: در File Manager یک symlink از `public/storage` به
`../storage/app/public` بسازید (**Symlink**، نه Copy).

### ۷٫۴ پاک‌کردن Cache

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

> بعد از **هر** تغییر `.env`، `php artisan config:clear` و دوباره
> `config:cache` لازم است.

---

## ۸. SSL و HTTPS

cPanel → **SSL/TLS Status** → **Run AutoSSL**

- بعد از صدور، `https://crm.example.com` باید بدون اخطار باز شود.

### ۸٫۱ اجبار HTTPS

اپلیکیشن خودش با `VIRA_FORCE_HTTPS` این کار را می‌کند. در `.env`:

```dotenv
VIRA_FORCE_HTTPS=true
```

**همچنین** در `public/.htaccess`:

```apache
<IfModule mod_rewrite.c>
    RewriteCond %{HTTPS} !=on
    RewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]
</IfModule>
```

### ۸٫۲ HSTS — فقط وقتی HTTPS کامل کار می‌کند

```apache
<IfModule mod_headers.c>
    Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains" env=HTTPS
</IfModule>
```

> **HSTS را قبل از اطمینان از SSL فعال نکنید.** اگر بعداً گواهی خراب شود،
> مرورگر برای یک سال اجازهٔ دور زدن اخطار را نمی‌دهد.

---

## ۹. Cron و پشتیبان‌گیری

cPanel → **Cron Jobs** → **Add New Cron Job**

### ۹٫۱ پشتیبان روزانه — ساعت ۲ بامداد

```
0 2 * * * /usr/local/bin/php /home/USERNAME/vira-crm/artisan vira:backup >> /home/USERNAME/vira-crm/storage/logs/cron-backup.log 2>&1
```

> **مسیر `php` را بررسی کنید.** در اکثر هاست‌های cPanel:
> `/usr/local/bin/php` یا `/opt/cpanel/ea-php83/root/usr/bin/php`
>
> **بدون SSH:** cPanel → **MultiPHP Manager** نسخهٔ فعال را نشان می‌دهد؛
> مسیر CLI همان نسخه `/opt/cpanel/ea-phpNN/root/usr/bin/php` است (مثلاً برای
> ۸٫۳: `ea-php83`). اگر `php -v` را جایی ندیده‌اید، همین مسیر را در دستور
> بگذارید — راهنمای `tools/staging/cpanel/CPANEL-NO-SSH-GUIDE-FA.md` یک
> تست یک‌خطی برای پیدا کردنش دارد.

### ۹.۲ Scheduler — هر دقیقه

```
* * * * * /usr/local/bin/php /home/USERNAME/vira-crm/artisan schedule:run >> /home/USERNAME/vira-crm/storage/logs/cron-schedule.log 2>&1
```

### ۹٫۳ بررسی

بعد از ۲۴ ساعت:

```bash
tail -20 ~/vira-crm/storage/logs/cron-backup.log
ls -lh ~/vira-crm/storage/app/backups/
```

باید فایل `.vbk1` باشد. **اگر نبود، Gate پشتیبان‌گیری روزانه (PG-3) برقرار
نشده است.**

### ۹٫۴ مقصد خارج از هاست (توصیه‌شده)

پشتیبان روی همان هاست، در برابر خرابی دیسک محافظت نمی‌کند. یکی را انتخاب کنید:

- **cPanel → Backup Wizard** برای پشتیبان کامل هفتگی
- دانلود دستی `.vbk1` و نگهداری خارج از هاست
- WebDAV روی یک VPS جدا (نیازمند پیکربندی — به `docs/WEBDAV_VPS_ARCHITECTURE.md` مراجعه کنید)

---

## ۱۰. بررسی صحت نصب

```bash
cd ~/vira-crm
php artisan vira:install-check
```

**۲۵ بررسی.** نمونهٔ خروجی سالم:

```
PASS  PHP version                8.3.x (>= 8.2)
PASS  PHP extensions             pdo, mbstring, openssl, ...
PASS  Extension intl             loaded (ICU ...)
PASS  Extension zip              ZipArchive available
PASS  Database driver            mysql requires pdo_mysql — loaded
PASS  Writable: storage/framework/cache
PASS  Writable: storage/framework/sessions
PASS  Writable: storage/framework/views
PASS  Writable: storage/logs
PASS  Writable: storage/app
PASS  Writable: bootstrap/cache
PASS  .env file
PASS  APP_ENV                    production
PASS  APP_DEBUG                  off
PASS  APP_KEY                    present and valid
PASS  Key: credential_key        present
PASS  Key: backup_key            present
PASS  Key: pdf_key               present
PASS  Database connection        mysql connected
PASS  Database version           utf8mb4
PASS  Installation state         installed (installer.lock)
PASS  Blocked migration
PASS  Compiled assets            build/css/app.css and build/js/app.js
PASS  Persian font               Vazirmatn present
PASS  Storage symlink            present
```

پایان:

```
25 check(s): 0 failed, 0 warned
READY — every check passed.
```

**هر `FAIL` باید صفر شود.**

### ۱۰٫۱ بدون SSH: همان بررسی، از Cron

`php artisan` دستور خط فرمان می‌خواهد و شما Terminal ندارید. Collector پذیرش
همان بررسی‌ها را به‌صورت Probe می‌پرسد و یک JSON می‌نویسد. دو گام تفاوت دارد:

* **گام ۵** فرم Cron با دستور `collect-evidence.php`
* **گام ۶** فرم Cron با دستور `verify-evidence.php`

هر دو در `tools/staging/cpanel/CPANEL-NO-SSH-GUIDE-FA.md` با دستور کامل و
مسیر واقعی PHP آمده‌اند. خروجی این دو، جای `install-check` را در مستندسازی
می‌گیرد و برای بستن PG-2 تا PG-5 مدرک است.

> اگر Cron روی حساب شما نیست، همان سند می‌گوید کدام Gate باید BLOCKED ثبت
> شود. اجرای دستی از یک صفحهٔ وبی جانشین Cron نیست.

---

## ۱۱. ورود و اولین کارها

1. `https://crm.example.com/login`
2. با نام کاربری و رمزی که در گام ۳ ساختید وارد شوید.
3. **اولین کار:** از **تنظیمات** نام شرکت را ست کنید.
4. **دومین کار:** از **کاربران، نقش‌ها و دسترسی‌ها** کاربران تیم را بسازید.
5. **سومین کار:** یک مشتری آزمایشی بسازید و یک قرارداد ببندید تا کل زنجیره
   (مشتری ← قرارداد ← پروژه ← یادداشت ← یادآوری ← فاکتور) را ببینید.

### ماژول‌های موجود

Dashboard · Customers · Contracts · Contract Templates · Projects ·
SEO Projects · Website Design Projects · Project Credentials · Notes ·
Reminders · Employees · Payroll · Payslip · Reports · Settings ·
Users/Roles/Permissions · Search and Filtering · PDF · Backup and Restore

> هیچ صفحهٔ «Coming Soon» یا دکمهٔ غیرعملیاتی در این ماژول‌ها وجود ندارد.
> اگر دکمه‌ای کار نکرد، ایراد است — به §۱۲ مراجعه کنید.

---

## ۱۲. عیب‌یابی

### `Class "Normalizer" not found`

`intl` نصب نیست. → §۴٫۲

### صفحهٔ سفید یا 500

```bash
tail -50 ~/vira-crm/storage/logs/laravel.log
```

موارد رایج:

| پیام | علت | راه‌حل |
|---|---|---|
| `Permission denied` در `storage` | مجوز | §۵٫۴ |
| `No application encryption key` | `APP_KEY` خالی | `php artisan key:generate` |
| `SQLSTATE[HY000] [1045]` | رمز دیتابیس | `.env` را اصلاح کنید |
| `View [x] not found` | `storage/framework/views` نوشتنی نیست | §۵٫۴ |

### `The stream or file "storage/logs/laravel.log" could not be opened`

```bash
chmod -R 775 ~/vira-crm/storage
```

### Installer می‌گوید «قبلاً نصب شده»

```bash
rm ~/vira-crm/storage/installer.lock
```

**فقط** اگر دیتابیس خالی است.

### PDF فارسی مربع‌مربع است

فونت Vazirmatn نیست:

```bash
ls ~/vira-crm/docs/assets/fonts/Vazirmatn-Regular.ttf
```

اگر نبود، ZIP ناقص استخراج شده — دوباره §۵ را انجام دهید.

### فایل‌ها ۴۰۴ می‌دهند ولی صفحه می‌آید

Document Root به `public` اشاره نمی‌کند. → §۲٫۲

### Cron اجرا نمی‌شود

```bash
# is the php path correct?
ls -l /usr/local/bin/php

# run it by hand
/usr/local/bin/php ~/vira-crm/artisan vira:backup
```

اگر دستی کار کرد ولی Cron نه: مسیر را کامل بنویسید (Cron مسیر کوتاه ندارد).

---

## ۱۳. به‌روزرسانی

### ۱۳٫۱ قبل از هر چیز — پشتیبان

```bash
cd ~/vira-crm
php artisan vira:backup
```

شمارهٔ فایل را یادداشت کنید و **آن را از هاست دانلود کنید.**

### ۱۳٫۲ نصب نسخهٔ جدید

```bash
cd ~
# 1. move the current folder aside (do not delete)
mv vira-crm vira-crm.old

# 2. extract the new ZIP and rename it
# (via File Manager)
mv viracrm-X.Y.Z vira-crm

# 3. restore .env and storage from the previous version
cp vira-crm.old/.env vira-crm/.env
cp -r vira-crm.old/storage/app/* vira-crm/storage/app/
```

> **`.env` را هرگز از ZIP جدید برندارید** — آن `APP_KEY` و رمزهای شما را ندارد.

### ۱۳٫۳ Migration و Cache

```bash
cd ~/vira-crm
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

### ۱۳٫۴ بررسی

```bash
php artisan vira:install-check
```

### ۱۳٫۵ اگر بد شد — بازگردانی

```bash
cd ~
rm -rf vira-crm
mv vira-crm.old vira-crm
cd vira-crm && php artisan config:cache
```

> Migrationها برگشت‌پذیر نیستند مگر با `migrate:rollback`. برای همین پشتیبان
> §۱۳٫۱ اجباری است.

---

## ۱۴. بازگردانی (Rollback)

اگر نسخهٔ جدید شکست خورد **و** Migration اجرا شده بود:

```bash
cd ~/vira-crm
php artisan migrate:rollback --step=N   # N = how many migrations the new version added
```

سپس پوشهٔ قبلی را برگردانید (§۱۳٫۵) و اگر لازم شد دیتابیس را از `.vbk1` بازیابی کنید:

```bash
php artisan vira:restore ~/backups/vira-YYYYMMDD-HHMMSS.vbk1
```

> **توجه:** بازیابی از `.vbk1` روی MySQL **دستی** است. فرمان، فایل را کامل
> **تأیید** می‌کند (۷ gate) و بعد پیام می‌دهد که باید با `mysql` کلاینت
> اجرا شود. این عمدی است: بازنویسی یک دیتابیس زنده بدون سرور برای تأیید،
> ریسکی است که این فرمان نمی‌پذیرد.
>
> ```bash
> # فایل را از container استخراج کنید (مسیر در خروجی چاپ می‌شود)
> mysql -u USERNAME_vira_user -p USERNAME_vira_crm < extracted.sql
> ```

---

## ۱۵. پشتیبان و بازیابی

### ۱۵٫۱ گرفتن پشتیبان

```bash
cd ~/vira-crm
php artisan vira:backup
```

خروجی محل فایل را می‌گوید (پیش‌فرض `storage/app/backups/`).

محتویات: دیتابیس + فایل‌های خصوصی، رمزنگاری‌شده با `BACKUP_KEY`، و SHA-256
برای هر عضو.

### ۱۵٫۲ بررسی یک پشتیبان بدون بازیابی

```bash
php artisan vira:restore ~/backups/file.vbk1 --verify-only
```

هفت gate اجرا می‌شود و **هیچ چیزی نوشته نمی‌شود.** این را ماهی یک بار انجام دهید.

### ۱۵٫۳ نگهداری خودکار

اعدادی که در Installer دادید در `settings` هستند:
**تنظیمات** → **پشتیبان‌گیری**. تغییرشان از آنجا تاریخچه و audit ثبت می‌کند.

پاک‌کردن **فقط بعد از** پشتیبان موفق اجرا می‌شود — پشتیبان شکست‌خورده هرگز
دلیل حذف آخرین نسخهٔ سالم نمی‌شود.

### ۱۵٫۴ بازیابی

به §۱۴ مراجعه کنید.

---

## پیوست الف — چک‌لیست کوتاه

- [ ] PHP 8.3 انتخاب شد
- [ ] ext-intl تیک خورد (و در phpinfo دیده شد)
- [ ] MySQL database + user ساخته شد
- [ ] Document Root = .../public
- [ ] ZIP آپلود و SHA-256 تطبیق داده شد
- [ ] استخراج شد، نام vira-crm
- [ ] storage و bootstrap/cache = 775
- [ ] /install باز شد، همهٔ FAILها صفر
- [ ] توکن از storage/installer.token
- [ ] دیتابیس + timezone + retention وارد شد
- [ ] مدیر ساخته شد (رمز ≥ ۱۲ نویسه)
- [ ] سه کلید رمزنگاری در .env
- [ ] storage:link
- [ ] config:cache / route:cache / view:cache
- [ ] AutoSSL و https کار می‌کند
- [ ] HSTS بعد از تأیید HTTPS
- [ ] دو Cron Job
- [ ] vira:install-check -> 0 failed
- [ ] ورود موفق


---

## پیوست ب — فایل‌هایی که نباید در دسترس وب باشند

اگر `https://crm.example.com/.env` باز شد، **نصب ناامن است.** این‌ها باید ۴۰۳ یا
۴۰۴ بدهند:

```
/.env
/vendor/
/storage/
/composer.json
/artisan
/docs/
```

تست سریع:

```bash
for p in .env vendor/ storage/ composer.json artisan; do
  echo -n "$p -> "; curl -s -o /dev/null -w "%{http_code}\n" "https://crm.example.com/$p"
done
```

همه باید `403` یا `404` باشند. اگر `200` دیدید، Document Root اشتباه است → §۲٫۲
