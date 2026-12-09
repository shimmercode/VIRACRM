# نیازمندی‌های سرور

**نسخهٔ سند:** ۱٫۰ · **تاریخ:** ۲۲ نوامبر ۲۰۲۶
**منبع اعداد:** `composer.json`، `composer.lock`، کد برنامه — نه تخمین.

---

## ۱. خلاصه

| مورد | حداقل مطلق | پیشنهاد | چرا |
|---|---|---|---|
| PHP | **8.2** | 8.3 | `composer.json` → `"php": "^8.2"` |
| MySQL / MariaDB | 5.7 / 10.3 | MariaDB 10.6 | `utf8mb4` با ایندکس‌های بلند |
| حافظهٔ PHP | 256 MB | 512 MB | migration + PDF |
| فضای دیسک | 2 GB | 10 GB | فایل محرمانه + بکاپ |
| Node.js | n/a در تولید | — | فقط برای build؛ assets در ZIP |
| Composer | n/a در تولید | — | `vendor/` در ZIP هست |

---

## ۲. PHP — نسخه

`composer.json`:

```json
"php": "^8.2"
```

یعنی **8.2 یا بالاتر، زیر 9.0**. PHP 8.1 رد می‌شود. PHP 8.4 تست نشده است — اگر cPanel آن را پیشنهاد داد، 8.3 را انتخاب کنید.

### بررسی

```bash
php -r 'echo PHP_VERSION, PHP_EOL;'
```

---

## ۳. افزونه‌های PHP

### اجباری — از `composer.json` (`require`)

| افزونه | چرا |
|---|---|
| `ext-ctype` | اعتبارسنجی ورودی |
| `ext-fileinfo` | تشخیص نوع فایل آپلودی |
| `ext-json` | همه‌جا |
| `ext-mbstring` | متن فارسی، طول رشته |
| `ext-openssl` | رمزنگاری فایل محرمانه و بکاپ |
| `ext-pdo` | لایهٔ دیتابیس |
| `ext-tokenizer` | خود Laravel |

### اجباری — از تحلیل کد

| افزونه | کجا لازم می‌شود | اگر نباشد |
|---|---|---|
| `pdo_mysql` | هر صفحه‌ای که دیتابیس بخواند | **هیچ صفحه‌ای باز نمی‌شود** |
| `zip` | خروجی Excel، بکاپ | Excel و بکاپ شکست می‌خورند |
| `intl` | تاریخ جلالی، اعداد فارسی | تاریخ‌ها و فرمت‌ها |
| `openssl` (با `aes-256-gcm`) | بکاپ رمزنگاری‌شده | `vira:backup` **از نوشتن بکاپ رمزنشده خودداری می‌کند** |

### اختیاری

| افزونه | برای |
|---|---|
| `gd` یا `imagick` | پیش‌نمایش تصویر |
| `bcmath` | محاسبهٔ مبالغ با دقت بالا (اگر نصب باشد استفاده می‌شود) |

### بررسی — همه با هم

```bash
php -m | grep -E 'pdo_mysql|mbstring|openssl|fileinfo|zip|intl|ctype|json|tokenizer'
```

باید **۹ خط** بدهد.

### بررسی `aes-256-gcm`

`app/Services/Backup/BackupCipher.php` صریحاً می‌گوید بکاپ بدون این cipher نوشته نمی‌شود:

```bash
php -r 'var_dump(in_array("aes-256-gcm", openssl_get_cipher_methods()));'
```

**باید `bool(true)`** باشد. اگر `false` است، OpenSSL هاست قدیمی است و **بکاپ کار نخواهد کرد** — با پشتیبانی هاست تماس بگیرید.

---

## ۴. دیتابیس

| مورد | حداقل | یادداشت |
|---|---|---|
| MySQL | 5.7 | `utf8mb4` و `innodb_large_prefix` |
| MariaDB | 10.3 | پیشنهاد 10.6 |
| Charset | `utf8mb4` | `utf8` سه‌بایتی، ایموجی و بعضی حروف فارسی را می‌شکند |
| Collation | `utf8mb4_unicode_ci` | |
| موتور | InnoDB | FOREIGN KEY لازم است |

### تنظیمات مهم

```ini
[mysqld]
character-set-server  = utf8mb4
collation-server      = utf8mb4_unicode_ci
max_allowed_packet    = 64M
innodb_buffer_pool_size = 256M
```

`max_allowed_packet` برای restore بکاپ مهم است؛ بکاپ بزرگ با پیش‌فرض ۴M شکست می‌خورد.

### بررسی

```sql
SELECT VERSION();
SHOW VARIABLES LIKE 'character_set_server';
```

---

## ۵. وب‌سرور

### Apache (رایج‌ترین روی cPanel)

| مورد | وضعیت لازم |
|---|---|
| `mod_rewrite` | **فعال** (الزامی) |
| `AllowOverride All` | **برای `.htaccess`** (الزامی) |
| `mod_headers` | برای هدرهای امنیتی |
| `mod_deflate` | **برای فشرده‌سازی** — بدون آن ۱۹۶KB بیشتر در هر بازدید اول |
| `mod_expires` | برای کش دارایی‌های نسخه‌دار |
| `mod_mime` | برای ثبت `font/woff2` (Apache قدیمی نمی‌شناسد) |
| Document Root | `<project>/public` |

`public/.htaccess` در پروژه هست و بدون `AllowOverride All` نادیده گرفته می‌شود — نتیجه: **۴۰۴ روی همهٔ مسیرها جز `/`**.

#### فشرده‌سازی و کش (از نسخهٔ ۱٫۰٫۰)

`public/.htaccess` سه گروه قاعده دارد: rewrite، فشرده‌سازی، کش. همه داخل
`<IfModule>` هستند، پس روی هاست بدون ماژول صفحه ۵۰۰ نمی‌شود — فقط فشرده‌سازی
غیرفعال می‌ماند.

| منبع | خام | با gzip |
|---|---:|---:|
| `build/css/app.css` | ۲۰۴٬۳۹۹ B | ۴۱٬۹۷۱ B (۷۹٪−) |
| `build/js/app.js` | ۴۷٬۲۶۲ B | ۱۳٬۶۴۹ B (۷۱٪−) |

**کش HTML عمداً تعریف نشده است.** هر صفحه نمای فیلترشده با مجوز از داده مشتری
است؛ کش اشتراکی آن یعنی نشت داده به کاربر بعدی. `SecurityHeaders` روی پاسخ‌های
فریم‌ورک `no-store, private` می‌فرستد و هیچ قاعده‌ای در `.htaccess` با آن
تناقض ندارد. فقط درخت `build/` که نام فایلش نسخه‌دار است،
`max-age=31536000, immutable` می‌گیرد.

#### بررسی

```bash
curl -I -H 'Accept-Encoding: gzip' https://domain/build/css/app.css
# انتظار: Content-Encoding: gzip  و  Cache-Control: ... max-age=31536000, immutable

curl -I https://domain/login
# انتظار: Cache-Control: no-store, private   (و NOT max-age)
```

### بررسی

```bash
apache2ctl -M 2>/dev/null | grep rewrite
# یا در cPanel: پشتیبانی هاست
```

### Nginx (اگر cPanel ندارد)

```nginx
root /home/myuser/vira-crm/public;
index index.php;

location / {
    try_files $uri $uri/ /index.php?$query_string;
}

location ~ \.php$ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    fastcgi_pass unix:/run/php/php8.3-fpm.sock;
}
```

> ریشه **باید** `public/` باشد. اگر `root` را بالاتر بگذارید، `.env` قابل دانلود است.

---

## ۶. PHP-FPM / php.ini

```ini
memory_limit        = 512M
upload_max_filesize = 10M
post_max_size       = 12M
max_execution_time  = 120
max_input_vars      = 3000
opcache.enable      = 1
opcache.validate_timestamps = 0
```

| تنظیم | چرا این عدد |
|---|---|
| `upload_max_filesize = 10M` | `AttachmentService::MAX_BYTES = 10 × 1024 × 1024` |
| `post_max_size` | ۲۰٪ بیشتر از آپلود، برای فیلدهای فرم |
| `max_input_vars = 3000` | فرم‌های پروژه با آرایهٔ دسترسی‌ها از ۱۰۰۰ پیش‌فرض می‌گذرند |
| `opcache.validate_timestamps = 0` | در تولید سرعت می‌دهد؛ **بعد از هر استقرار `opcache_reset` لازم است** |

> **دام:** با `validate_timestamps=0`، فایل جدید تا ری‌استارت PHP-FPM دیده نمی‌شود. اگر بعد از استقرار «کد قدیمی» می‌بینید، همین است.

---

## ۷. زمان و منطقهٔ زمانی

```ini
date.timezone = Asia/Tehran
```

برنامه با تاریخ جلالی کار می‌کند و `AJALI`/تنظیمات منطقه در `.env` هم هست. اختلاف `UTC` با `Asia/Tehran` در محاسبهٔ «۲ روز قبل» یادآورها اثر می‌گذارد.

### بررسی

```bash
php -r 'echo date_default_timezone_get(), PHP_EOL;'
timedatectl | grep "Time zone"
```

---

## ۸. فضای دیسک — چه چیزی رشد می‌کند

| مسیر | محتوا | رشد |
|---|---|---|
| `storage/app/private/` | فایل‌های آپلودی محرمانه | با هر آپلود |
| `storage/backups/` | بکاپ‌های `.vbk1` | هر بکاپ؛ prune دارد |
| `storage/logs/` | لاگ | روزانه |
| `storage/framework/sessions/` | نشست‌ها | ثابت (پاک‌سازی خودکار) |

با ۱۰ GB و آپلود متوسط، سال‌ها کافی است — ولی **`storage/backups` را پایش کنید**؛ بزرگ‌ترین مصرف‌کننده است.

---

## ۹. چیزهایی که لازم **نیست**

| مورد | چرا نه |
|---|---|
| Node.js روی سرور | assets در ZIP هستند |
| Composer روی سرور | `vendor/` در ZIP هست |
| Redis | `SESSION_DRIVER=database` |
| Queue worker | کوئو در این نسخه استفاده نمی‌شود |
| دسترسی root | cPanel مشترک کافی است |

> اگر کسی گفت «Composer را روی هاست اجرا کن»، به این جدول ارجاع دهید. سقف حافظهٔ هاست مشترک معمولاً وسط `composer install` می‌شکند.

---

## ۱۰. فهرست بررسی نهایی

```
☐ php -v            → 8.2 یا بالاتر
☐ php -m            → ۹ افزونهٔ اجباری
☐ aes-256-gcm       → bool(true)        ← بدون آن بکاپ کار نمی‌کند
☐ MySQL             → 5.7+ / MariaDB 10.3+
☐ charset           → utf8mb4
☐ mod_rewrite       → فعال
☐ Document Root     → .../public
☐ upload_max_filesize → 10M
☐ max_input_vars    → 3000
☐ date.timezone     → Asia/Tehran
☐ دیسک             → حداقل 2 GB آزاد
```

هر ردیف که تیک نمی‌خورد، در `docs/CPANEL_INSTALLATION_GUIDE.md` بخش مربوطه‌اش را ببینید.

---

## چه چیزی این سند اثبات نمی‌کند

اعداد از `composer.json` و کد آمده‌اند و **قابل بازبینی** هستند. اما **روی یک هاست cPanel واقعی اندازه‌گیری نشده‌اند**: این محیط نه cPanel دارد، نه MySQL، نه Apache. مقادیر `php.ini` توصیه‌های مبتنی بر کد هستند، نه نتیجهٔ بنچمارک. دروازهٔ G-6 در `docs/GATES.md` به همین دلیل **BLOCKED** است.
