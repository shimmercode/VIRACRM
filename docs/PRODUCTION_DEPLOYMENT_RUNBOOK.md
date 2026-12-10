# Runbook استقرار تولید Vira CRM

**نسخه محصول:** ۱٫۰٫۰ · **تاریخ:** ۲۰۲۶-۱۲-۰۹ · **شاخه:** `arena/3b43de84-viracrm`
**سندهای مرتبط:** `CPANEL_INSTALLATION_GUIDE.md` · `SERVER_REQUIREMENTS.md` · `ROLLBACK_GUIDE.md` · `BACKUP_RESTORE_GUIDE.md` · `CRON_SETUP.md`

> این runbook برای کسی نوشته شده که **پشت سرور ایستاده و باید کاری را انجام
> دهد**. هر مرحله: چه کاری، با چه دستوری، و **چطور بفهمیم درست شد**. اگر
> مرحله‌ای به دسترسی‌ای نیاز دارد که نداریم، صریحاً **BLOCKED** علامت خورده.

---

## ۰. خلاصه وضعیت — پیش از هر چیز

| دروازه | وضعیت | یعنی چه |
|---|---|---|
| G-2 (MySQL/MariaDB واقعی) | ⛔ **BLOCKED** | این محیط MySQL ندارد؛ فقط SQLite و تست refusal اجرا شد |
| G-3 (TLS روی دامنه واقعی) | ⛔ **BLOCKED** | گواهی و دامنه وجود ندارد؛ رفتار TLS با شبیه‌سازی تست شد (۱۲/۱۲) اما جانشین نیست |
| G-6 (cPanel واقعی) | ⛔ **BLOCKED** | cPanel در دسترس نیست |
| کد، تست، آرشیو | ✅ سبز | ۱۰۸/۱۰۸ سوئیت · ZIP آزمون‌شده |

**نتیجه:** runbook کامل است، اما **اجرای آن روی هاست واقعی انجام نشده** و
نمی‌تواند انجام شود مگر مالک دسترسی بدهد. این تفاوت را در ادامهٔ هر بخش
نگه داشته‌ام.

---

## ۱. پیش‌نیازهای سرور

| مورد | حداقل | تأیید |
|---|---|---|
| PHP | **۸٫۲** (تست‌شده روی ۸٫۳٫۳۶) | `php -v` |
| افزونه‌ها | `pdo_mysql`، `mbstring`، `openssl`، `tokenizer`، `xml`، `ctype`، `json`، `fileinfo`، `zip`، `gd` یا `imagick` | `php -m` |
| MySQL / MariaDB | **۵٫۷+ / ۱۰٫۳+** | `mysql -V` |
| Apache | ۲٫۴ + `mod_rewrite` (**الزامی**) + `mod_deflate` + `mod_expires` + `mod_headers` (**پیشنهادی**) | `httpd -M` |
| فضای دیسک | **۵۰۰MB** (کد + vendor + آپلودها + بکاپ) | `df -h` |
| حافظه PHP | **≥ ۲۵۶MB** (`memory_limit`) | `php -i \| grep memory_limit` |
| HTTPS | گواهی معتبر (Let's Encrypt کافی است) | `curl -I https://…` |

**بدون `mod_rewrite`، نصب کار نمی‌کند** — همه مسیرها به `index.php` می‌روند.
بدون `mod_deflate`، نصب کار می‌کند ولی ۱۹۶KB بیشتر در هر بازدید اول منتقل می‌شود.

---

## ۲. آماده‌سازی آرشیو

```bash
# روی ماشین ساخت
node tools/release/build-package.mjs --vendor --out dist/
sha256sum dist/ViraCRM-v1.0.0-Release.zip
```

| بررسی | انتظار |
|---|---|
| `.env` داخل ZIP | **نباید باشد** |
| `storage/logs/*` داخل ZIP | **نباید باشد** |
| `vendor/` داخل ZIP | **باید باشد** (با `--vendor`) یا حذف شود و با Composer نصب شود |
| `node_modules/`, `.git/` | **نباید باشد** |
| آپلود کاربران | **نباید باشد** |
| `.env.example` | **باید باشد** و بدون راز |

**تأیید خودکار:** `node tools/checks/zip-install-probe.mjs <zip>` — ۱۱ بررسی.

---

## ۳. گام‌های استقرار

### ۳-۱. آپلود و استخراج

```bash
cd /home/USER/public_html          # یا مسیر document root
unzip /path/to/ViraCRM-v1.0.0-Release.zip
```

> **هشدار دامنه ریشه:** اگر فایل‌ها را در `public_html` گذاشتید، **همه چیز**
> از جمله `.env` و `vendor/` زیر document root است. `.htaccess` ریشه آن‌ها را
> می‌بندد (`htaccess-rules` این را تست می‌کند). راه بهتر: document root را به
> `public/` اشاره دهید. اگر هاست اجازه نمی‌دهد، قاعده‌های `.htaccess` ریشه
> **باید** بمانند و حذف نشوند.

**بررسی:** `curl -I https://domain/.env` ⇒ **۴۰۳** (نه ۲۰۰).

### ۳-۲. نصب وابستگی‌ها (اگر vendor در آرشیو نیست)

```bash
composer install --no-dev --no-scripts --optimize-autoloader --no-interaction
```

| نکته | جزئیات |
|---|---|
| حافظه | اگر `Killed` شد: `COMPOSER_MEMORY_LIMIT=512M composer install …` |
| `--no-scripts` | الزامی — اسکریپت‌های post-install به `.env` نیاز دارند که هنوز نیست |
| `--no-dev` | بدون PHPUnit و ابزار توسعه |
| بدون SSH؟ | آرشیو `--vendor` بسازید؛ راهنمای کامل در `CPANEL_INSTALLATION_GUIDE.md` §۷-الف |

### ۳-۳. محیط

```bash
cp .env.example .env
php artisan key:generate
```

سپس `.env` را ویرایش کنید:

| کلید | مقدار تولید | چرا |
|---|---|---|
| `APP_ENV` | `production` | نه `local` |
| `APP_DEBUG` | `false` | **بحرانی** — با `true` رازها در صفحه خطا لو می‌روند |
| `APP_URL` | `https://domain` | با `https` |
| `DB_CONNECTION` | `mysql` | |
| `DB_HOST` | `localhost` | |
| `DB_DATABASE` | نام دیتابیس | |
| `DB_USERNAME` / `DB_PASSWORD` | کاربر دیتابیس | |
| `SESSION_DRIVER` | `database` | |
| `SESSION_SECURE_COOKIE` | `true` | بدون این، کوکی روی HTTP ارسال می‌شود |
| `TRUSTED_PROXIES` | IP پروکسی/CDN یا خالی | برای تشخیص IP واقعی |

**بررسی:** `php artisan about` باید `APP_ENV=production` و `debug=false` بدهد.

### ۳-۳-۱. HSTS — آگاهانه و **پس از** اطمینان از HTTPS

**اپلیکیشن عمداً هدر HSTS نمی‌فرستد** (سوئیت `tls-proxy` این را اثبات می‌کند:
`TLS-E-NO-HSTS-FROM-APP`). دلیلش درست است: فقط terminate‌کنندهٔ TLS می‌داند
درخواست واقعاً روی TLS آمده یا نه. اگر اپ روی HTTP داخلی و پشت پروکسی TLS
اجرا شود، HSTS از خود اپ می‌تواند سایت را برای کاربر قفل کند.

اما نبودنِ HSTS در اپ، **نبودنش در استقرار** نیست. HSTS روی **terminateکننده**
تنظیم می‌شود و ترتیب کار مهم است:

| مرحله | کار | چرا این ترتیب |
|---|---|---|
| ۱ | HTTPS روی همه مسیرها کار کند و redirect از HTTP درست باشد | اگر جایی HTTP باقی بماند، HSTS آن را برای همیشه غیرقابل استفاده می‌کند |
| ۲ | همهٔ زیردامنه‌ها هم HTTPS باشند | `includeSubDomains` هر زیردامنهٔ HTTP را می‌شکند |
| ۳ | حداقل **یک هفته** با `max-age=86400` (یک روز) اجرا شود | اگر اشتباهی رخ داد، با یک روز قابل بازگشت است |
| ۴ | سپس `max-age=31536000` (یک سال) | |
| ۵ | فقط اگر واقعاً مطمئنید: `includeSubDomains; preload` | **preload برگشت‌ناپذیر است** — حذفش ماه‌ها طول می‌کشد |

> ⛔ **HSTS را با `max-age` طولانی و پیش از اطمینان از HTTPS فعال نکنید.**
> عواقبش این است: مرورگر کاربر دیگر هرگز با HTTP به دامنه وصل نمی‌شود، و اگر
> گواهی بعداً خراب شود، کاربر پیام خطای غیرقابل‌عبور می‌بیند. بازگشتش به
> `max-age` صفر نیاز به یک بار موفقیت در HTTPS دارد — یعنی دقیقاً همان چیزی که
> از دست رفته است.
>
> **قاعده:** `preload` را مستقیماً از سایتهای آموزشی کپی نکنید. تا مرحلهٔ ۳ و ۴
> یک هفته با ترافیک واقعی کار نکرده، به مرحلهٔ ۵ نروید.

### ۳-۴. کلیدهای رمزنگاری

| کلید | کاربرد | نبودش یعنی |
|---|---|---|
| `APP_KEY` | رمزنگاری session و داده حساس | هیچ چیز کار نمی‌کند |
| `VIRA_CREDENTIAL_KEY` | رمزنگاری اعتبارنامه‌های پروژه | صفحه اعتبارنامه ۵۰۰ می‌دهد |
| `VIRA_BACKUP_KEY` | رمزنگاری بکاپ | بکاپ **عمداً refuse می‌شود** (fail-closed، نه نقص) |
| `VIRA_PDF_KEY` | امضای PDF تولیدشده | PDF قابل تأیید نیست |

تولید کلیدها:

```bash
php artisan vira:backup-key        # VIRA_BACKUP_KEY
php artisan vira:pdf-key           # VIRA_PDF_KEY
# VIRA_CREDENTIAL_KEY: یک base64 تصادفی ۳۲ بایتی
php -r 'echo "base64:".base64_encode(random_bytes(32)).PHP_EOL;'
```

> **این چهار کلید باید جدا باشند.** یکی‌بودنشان یعنی یک کلید لو‌رفته، هم
> اعتبارنامه‌ها، هم بکاپ‌ها و هم PDFها را باز می‌کند. سوئیت `key-management`
> (۱۱/۱۱) این تفکیک، غیبت و وضعیت چرخش را الزامی می‌کند.
>
> **چرخش PDF:** `VIRA_PDF_KEY_RETIRED` و `VIRA_PDF_KEY_ACTIVE_SINCE` برای
> چرخش بی‌وقفه‌اند؛ PDFهای قدیمی با کلید بازنشسته قابل تأیید می‌مانند.

**پشتیبان‌گیری:** کلیدها را جای امن و جدا از بکاپ دیتابیس نگه دارید. بکاپ
رمزنگاری‌شده بدون کلید، بازیابی‌ناپذیر است.

### ۳-۵. مهاجرت دیتابیس

```bash
php artisan migrate --force
```

**قبل:** بکاپ کامل. **بررسی:** `php artisan migrate:status` همه را `Ran` نشان دهد.

> **هشدار C-4:** مهاجرت `2026_04_01_000100_create_customer_phones_table` طبق
> تصمیم مالک نباید اجرا شود. `MigrationPolicy` این را در تست‌ها اعمال می‌کند.
> روی تولید، اگر این مهاجرت در فهرست pending ظاهر شد، **اجرا نکنید** و از مالک
> بپرسید.

### ۳-۶. ساخت دارایی‌ها

```bash
node tools/build-assets.mjs      # نیازمند Node.js روی سرور! 
```

> **اگر Node.js روی هاست نیست:** `public/build/` باید **از قبل در آرشیو باشد**.
> بدون آن، `@filemtime()` روی فایل ناموجود خطا می‌دهد و صفحه ۵۰۰ می‌شود.
> این دقیقاً همان حادثه‌ای است که در `docs/audits/PERFORMANCE.md` ثبت شده.

**بررسی:** `curl -I https://domain/build/css/app.css` ⇒ **۲۰۰**.

### ۳-۷. کش پیکربندی

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

| هشدار | |
|---|---|
| **بعد از `config:cache`، `.env` خوانده نمی‌شود.** | هر تغییر `.env` نیازمند `php artisan config:clear` و سپس `config:cache` دوباره است |
| `route:cache` با closure route نمی‌سازد | تست شد؛ این اپ فقط controller route دارد |
| ترتیب | `config:cache` **آخرین** قدم پیش از راه‌اندازی، بعد از نهایی شدن `.env` |

### ۳-۸. دسترسی فایل‌ها

```bash
chmod -R 775 storage bootstrap/cache
chown -R USER:USER storage bootstrap/cache
```

**بررسی:** `php artisan storage:link` بدون خطا.

### ۳-۹. Cron

طبق `docs/CRON_SETUP.md`:

```cron
* * * * * cd /home/USER/public_html && php artisan schedule:run >> /dev/null 2>&1
```

سه کار برنامه‌ریزی‌شده (همه `withoutOverlapping` + `onOneServer`):

| کار | زمان | کارش |
|---|---|---|
| `vira:generate-work-items` | ۰۶:۰۰ | ساخت کارهای دوره‌ای |
| `vira:sync-reminders` | ۰۶:۱۰ | فعال‌سازی یادآورها |
| `vira:prune-file-versions` | شنبه ۰۳:۲۰ | پاک‌سازی نسخه‌های فایل |

**بررسی:** `php artisan schedule:list` باید هر سه را نشان دهد.

### ۳-۱۰. اجرای نصب‌کننده

مرورگر ⇒ `https://domain/install` و ادامهٔ مراحل.

**بررسی:** پس از پایان، `storage/installer.lock` ساخته شود و `/install` دوباره
قابل دسترس **نباشد** (باید به login هدایت کند یا ۴۰۳ بدهد).

---

## ۴. پس از استقرار — چک‌لیست پذیرش

| # | بررسی | دستور / روش | انتظار |
|---|---|---|---|
| ۱ | صفحه ورود | `curl -I https://domain/login` | ۲۰۰ + `Cache-Control: no-store` |
| ۲ | هدرهای امنیتی | `curl -I https://domain/login` | CSP, X-Frame-Options, X-Content-Type-Options |
| ۳ | کوکی امن | ورود و بررسی DevTools | `Secure; HttpOnly; SameSite=Lax` |
| ۴ | `.env` بسته | `curl -I https://domain/.env` | ۴۰۳ |
| ۵ | `vendor/` بسته | `curl -I https://domain/vendor/autoload.php` | ۴۰۳ |
| ۶ | `storage/` بسته | `curl -I https://domain/storage/logs/laravel.log` | ۴۰۳ |
| ۷ | فشرده‌سازی | `curl -I -H 'Accept-Encoding: gzip' https://domain/build/css/app.css` | `Content-Encoding: gzip` |
| ۸ | کش دارایی | همان پاسخ | `Cache-Control: … max-age=31536000, immutable` |
| ۹ | کش HTML | `curl -I https://domain/customers` (با ورود) | `no-store, private` |
| ۱۰ | RTL و فونت | مرورگر صفحه ورود | فارسی راست‌چین، Vazirmatn |
| ۱۱ | دیتابیس | یک مشتری آزمایشی بسازید | ذخیره و در فهرست دیده شود |
| ۱۲ | Cron | `php artisan schedule:list` | سه کار |
| ۱۳ | لاگ بدون خطا | `tail storage/logs/laravel.log` | خالی یا فقط info |

---

## ۵. بازگشت (Rollback)

اگر چیزی در گام ۴ شکست خورد:

```bash
# ۱. کد
git checkout <commit قبلی>      # یا آرشیو قبلی را باز کنید

# ۲. کش
php artisan config:clear
php artisan route:clear
php artisan view:clear

# ۳. دیتابیس (فقط اگر مهاجرت اجرا شده)
php artisan migrate:rollback --step=1
```

**قاعده سخت:** اگر مهاجرت داده را تغییر داده، **اول بکاپ**، بعد rollback.
`ROLLBACK_GUIDE.md` تفصیل دارد.

---

## ۶. آنچه در این سند تأیید نشده (BLOCKED)

| مورد | چرا |
|---|---|
| اجرای واقعی روی MySQL | MySQL در دسترس نیست (G-2) |
| گواهی TLS روی دامنه واقعی | دامنه وجود ندارد (G-3) |
| پنل cPanel و File Manager واقعی | cPanel در دسترس نیست (G-6) |
| `composer install` روی هاست واقعی | نیازمند SSH یا terminal cPanel |
| رفتار `mod_deflate` روی آپاچی واقعی | آپاچی نصب نیست (فقط قاعده‌ها تأیید شده‌اند) |

**این‌ها با شبیه‌سازی PASS نمی‌شوند.** جزئیات و دستورالعمل دستی در
`docs/PHASE6_BLOCKED_GATES_DISPOSITION.md`.
