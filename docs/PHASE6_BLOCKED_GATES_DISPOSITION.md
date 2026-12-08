# تعیین تکلیف دروازه‌های مسدود — PHASE 6

**تاریخ:** ۲۲ نوامبر ۲۰۲۶
**دروازه‌ها:** G-2 (MySQL) · G-3 (TLS/HTTPS) · G-6 (cPanel)
**حکم:** هر سه **BLOCKED** می‌مانند. **هیچ‌کدام PASS اعلام نمی‌شود.**

---

## ۱. قاعده‌ای که این سند را می‌سازد

فاز ۶ می‌گوید: «بدون دسترسی: تست + runbook کامل، Gate را BLOCKED نگه دار، اطلاعات دقیق لازم از مالک را بنویس، از اعلام PASS خودداری کن.»

و قاعدهٔ پروژه از پیش موجود:

> **گیت مسدود ≠ PASS.** حتی یک گیت بحرانی مسدود کافی است تا `PRODUCTION READY = NO` بماند.

این سند کاری که **می‌توان** کرد را انجام می‌دهد (تست آماده، runbook، سؤال دقیق) و کاری که **نمی‌توان** را نمی‌کند (اعلام PASS).

---

## ۲. G-2 — MySQL

### وضعیت

| مورد | مقدار |
|---|---|
| MySQL/MariaDB روی این سیستم | **غایب** |
| کلاینت `mysql` | **غایب** |
| تمام آزمون‌ها روی | **SQLite** |
| `pdo_mysql` (درایور PHP) | **موجود** — یعنی کد می‌تواند، سرور نیست |

### چه چیزی **آماده** است

| شاهد | فایل |
|---|---|
| استراتژی بکاپ MySQL/MariaDB نوشته و resolve می‌شود | `T-ZIP-09` |
| `config/database.php` هر دو درایور را دارد | `mysql` و `mariadb` |
| بررسی هشدار عدم تطابق collation | `install-check` |
| `T-DS-*` رفتار راست‌چین/فارسی مستقل از درایور | docs-integrity |

### چه چیزی **اثبات نشده** و فقط MySQL ثابت می‌کند

1. **`utf8mb4` با دادهٔ واقعی فارسی** — SQLite همیشه UTF-8 است، پس خودِ کد را نمی‌سنجد. MySQL با charset اشتباه، حروف فارسی را می‌شکند و SQLite هرگز این را نشان نمی‌دهد.
2. **`max_allowed_packet` در restore** — بکاپ بزرگ‌تر از پیش‌فرض ۴M روی MySQL شکست می‌خورد و SQLite چنین محدودیتی ندارد.
3. **`ONLY_FULL_GROUP_BY`** — کوئری‌های `GROUP BY` که روی SQLite کار می‌کنند، روی MySQL 8 با این حالت `sql_mode` شکست می‌خورند.
4. **قفل و همزمانی** — `withoutOverlapping` و `onOneServer` روی InnoDB رفتار متفاوتی از SQLite دارند.
5. **`VARCHAR(191)` vs 255** — ایندکس‌های `utf8mb4` با MySQL قدیمی روی ۲۵۵ بایت سرریز می‌کنند.

> این پنج مورد **تخمینی نیستند**: هر پنج، کلاس‌های خطای شناخته‌شدهٔ «روی SQLite سبز، روی MySQL قرمز» هستند.

### runbook — وقتی MySQL در دسترس شد

```bash
# ۱. اتصال را در .env بگذارید
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=vira_crm_test
DB_USERNAME=…
DB_PASSWORD=…

# ۲. schema را بسازید
php artisan config:clear
php artisan migrate:fresh --force

# ۳. کل regression را روی MySQL اجرا کنید
#    (VIRA_BASE_DB به دیتابیس MySQL اشاره نمی‌کند؛ هر سوئیت کپی SQLite خودش را دارد.
#     برای MySQL باید suites با DB_CONNECTION=mysql اجرا شوند — این خودش کار است.)

# ۴. بکاپ و بازگردانی
php artisan vira:backup
php artisan vira:restore storage/backups/<file>.vbk1 --verify
php artisan vira:restore storage/backups/<file>.vbk1 --force

# ۵. دادهٔ فارسی — نه ASCII
#    یک مشتری با نام فارسی و یک قرارداد با مبلغ بسازید و در دیتابیس بخوانید.

# ۶. install-check
php artisan vira:install-check
```

### ❓ آنچه از مالک لازم است

| # | سؤال | چرا دقیقاً این |
|---|---|---|
| ۱ | نسخهٔ دقیق MySQL یا MariaDB روی هاست؟ (`SELECT VERSION();`) | MySQL 5.7 / 8.0 / MariaDB 10.3 / 10.6 رفتار `sql_mode` و ایندکس متفاوت دارند |
| ۲ | `sql_mode` سرور؟ (`SELECT @@sql_mode;`) | `ONLY_FULL_GROUP_BY` و `STRICT_TRANS_TABLES` می‌توانند کوئری‌های سالم را رد کنند |
| ۳ | آیا می‌توان `DB_CONNECTION=mysql` را روی یک **کپی** از محیط مقصد تست کرد؟ | G-2 فقط با اجرا بسته می‌شود، نه با مطالعه |
| ۴ | `max_allowed_packet`؟ | restore بکاپ بزرگ |

**بدون پاسخ ۱ و ۳، G-2 بسته نمی‌شود.**

---

## ۳. G-3 — TLS / HTTPS

### وضعیت

| مورد | مقدار |
|---|---|
| گواهی TLS | **هیچ** |
| درخواست HTTPS در این محیط | **هیچ‌وقت** |
| `tls-proxy` suite | سبز — ولی روی **terminator شبیه‌سازی‌شده** |
| `TRUSTED_PROXIES` | قابل تست نبود |

### چه چیزی **آماده** است

| شاهد | فایل |
|---|---|
| رفتار terminator و هدرها | `tls-proxy` suite |
| `SESSION_SECURE_COOKIE` در `.env.example` | `.env.example` |
| redirect اجباری در مستند نصب | `CPANEL_INSTALLATION_GUIDE` §۱۰ |
| بررسی HTTPS در runbook | همان |

### چه چیزی **اثبات نشده**

1. **`Secure` cookie روی HTTPS واقعی** — سوئیت می‌تواند هدر را ببیند، ولی اینکه مرورگر واقعاً cookie را فقط روی HTTPS بفرستد، فقط با گواهی واقعی دیده می‌شود.
2. **HSTS روی دامنهٔ واقعی** — یک هدر است، ولی اثرش پس از اولین بازدید و در مرورگر ظاهر می‌شود.
3. **زنجیرهٔ گواهی** — AutoSSL گاهی زنجیرهٔ ناقص می‌دهد و بعضی کلاینت‌ها رد می‌کنند.
4. **`X-Forwarded-*` از پروکسی واقعی cPanel** — `TRUSTED_PROXIES` قابل تست نبود؛ اگر اشتباه تنظیم شود، IP کاربر جعلی می‌شود و قفل ورود دور زده می‌شود.
5. **Mixed content** — صفحه‌ای که asset را از `http://` بار می‌کند، روی HTTPS بلاک می‌شود؛ فقط در مرورگر واقعی دیده می‌شود.

### runbook — وقتی دامنه و گواهی در دسترس شد

```bash
# ۱. صدور گواهی: cPanel → SSL/TLS Status → Run AutoSSL

# ۲. بررسی زنجیره
openssl s_client -connect crm.example.com:443 -servername crm.example.com </dev/null \
  | openssl x509 -noout -dates -issuer -subject

# ۳. redirect
curl -sI http://crm.example.com | head -3        # باید 301/302 به https
curl -sI https://crm.example.com | head -3       # باید 200

# ۴. هدرها
curl -sI https://crm.example.com | grep -iE "strict-transport|content-security|x-content-type"

# ۵. cookie
curl -sI https://crm.example.com/login | grep -i set-cookie
#    باید Secure; HttpOnly; SameSite را ببینید

# ۶. در مرورگر واقعی
#    - Console: هیچ mixed-content
#    - Network: هیچ درخواست http://
#    - Application → Cookies: Secure تیک‌خورده
```

### ❓ آنچه از مالک لازم است

| # | سؤال | چرا |
|---|---|---|
| ۱ | دامنه یا subdomain نهایی چیست؟ | `APP_URL` و redirect و کوکی به آن وابسته‌اند |
| ۲ | گواهی از AutoSSL است یا خریداری‌شده؟ | زنجیرهٔ AutoSSL گاهی ناقص است |
| ۳ | آیا cPanel پشت پروکسی/CDN است (Cloudflare و مانند آن)؟ | `TRUSTED_PROXIES` باید درست تنظیم شود وگرنه IP جعلی |
| ۴ | آیا `http://` باید کاملاً بسته شود یا redirect کافی است؟ | تصمیم مالک |

**بدون پاسخ ۱ و ۳، G-3 بسته نمی‌شود.**

---

## ۴. G-6 — cPanel

### وضعیت

| مورد | مقدار |
|---|---|
| cPanel واقعی | **غایب** |
| حداکثر آنچه هست | معادل staging (شبیه‌سازی ساختاری) |
| مستند نصب | ✅ نوشته شد (`CPANEL_INSTALLATION_GUIDE`) |
| `vira:install-check` | ✅ **۲۵ بررسی** — و یکی تازه پیدا شد (§۵) |

### چه چیزی **آماده** است

| شاهد | چه چیزی را پوشش می‌دهد |
|---|---|
| `zip-install-probe` (T-ZIP-01..10) | آرشیو کامل، خودبسنده، و **بوت‌شدنی** است |
| `T-ZIP-07b` (جدید) | `install-check` **داخل آرشیو** اجرا می‌شود |
| `install-check` ۲۵ بررسی | PHP، افزونه‌ها، مجوزها، `.env`، کلیدها، دیتابیس، asset، فونت، symlink |
| پنج سند نصب | برای فرد غیردخیل در توسعه |

### چه چیزی **اثبات نشده**

1. **نصب واقعی روی cPanel** — هیچ cPanel ای وجود ندارد.
2. **مسیرهای پنل cPanel** — ممکن است بین نسخه‌ها جابه‌جا شده باشند.
3. **Apache `mod_rewrite` + `AllowOverride All`** — `.htaccess` تست نشد.
4. **مجوزهای فایل روی هاست مشترک** — `775` ممکن است به `750` نیاز داشته باشد.
5. **AutoSSL و Document Root** — دستی در پنل.

### ❓ آنچه از مالک لازم است

| # | سؤال | چرا |
|---|---|---|
| ۱ | نسخهٔ cPanel و PHP پیشنهادی هاست؟ | مسیرها و نسخهٔ PHP |
| ۲ | آیا SSH در دسترس است؟ | بدون SSH، نصب از File Manager و دستورهای artisan دشوارتر است |
| ۳ | Document Root قابل تغییر به `.../public` است؟ | **اگر نه، نصب امن ممکن نیست** (§۵ راهنما) |
| ۴ | آیا `exec`/`proc_open` برای artisan باز است؟ | بعضی هاست‌ها بسته‌اند |
| ۵ | cron در دسترس است؟ | بدون آن کارتابل و یادآور کار نمی‌کند |
| ۶ | **آیا یک subdomain آزمایشی برای تمرین نصب می‌دهید؟** | این تنها راه بستن G-6 است |

**بدون پاسخ ۳ و ۶، G-6 بسته نمی‌شود.** پاسخ ۳ حتی مهم‌تر است: اگر Document Root قابل تغییر نباشد، `.env` قابل دانلود است و **این یک مشکل امنیتی است، نه یک ناراحتی**.

---

## ۵. یافتهٔ واقعی این فاز

هنگام نوشتن راهنمای نصب **علیه** `install-check`، یک شکاف پیدا شد:

`install-check` هرگز `ext-zip` را بررسی نمی‌کرد، در حالی که:

- `app/Services/Backup/BackupBuilder.php:114` → `new ZipArchive()`
- `app/Services/Export/XlsxWriter.php:77` → `new ZipArchive()`

هیچ‌کدام گارد ندارند. روی هاستی بدون `zip`، اولین بکاپ یا اولین خروجی Excel یک **fatal error** می‌دهد — بعد از نصب، روی سرور مالک، بدون سرنخ.

**چرا پیدا نشد:** محیط توسعه `zip` را دارد، پس شکاف دیده نمی‌شد.

**اصلاح:** `install-check` حالا ۲۵ بررسی دارد و `Extension zip` یک **FAIL** سخت است با پیام نام‌بردن از دو قابلیتی که می‌شکنند. `T-ZIP-07b` هم `install-check` را داخل آرشیو منتشرشده اجرا می‌کند تا این کلاس از شکاف دیگر بی‌صدا نماند.

> این نمونهٔ خوبی است از اینکه چرا فاز ۶ («تست + runbook بنویس») بی‌فایده نیست: نوشتن مستند برای فرد غیردخیل، کدی را رو کرد که ۱۰۷ سوئیت ندیده بودند.

---

## ۶. خلاصهٔ دروازه‌ها

| دروازه | وضعیت | بسته‌شدن با |
|---|---|---|
| **G-2** MySQL | ⛔ **BLOCKED** | دسترسی به MySQL + پاسخ ۴ سؤال §۲ |
| **G-3** TLS | ⛔ **BLOCKED** | دامنه + گواهی + پاسخ ۴ سؤال §۳ |
| **G-6** cPanel | ⛔ **BLOCKED** | subdomain آزمایشی + پاسخ ۶ سؤال §۴ |
| G-1 Composer | ⛔ BLOCKED | `composer.lock` بازتولیدپذیر |
| G-4 cron/backup | ⛔ BLOCKED | cron روی میزبان |
| G-12 browser | ⚠️ PARTIAL | مرورگر مشتری |

### حکم

```
PRODUCTION READY: NO
PRODUCTION CANDIDATE — OWNER ACCEPTANCE REQUIRED
```

هیچ دروازه‌ای در این سند به PASS ارتقا نیافت. آنچه ارتقا یافت، **آمادگی برای بستن** است: runbookها نوشته شدند، آزمون‌ها آماده‌اند، و سؤال‌ها دقیق‌اند.

---

## چه چیزی این سند اثبات نمی‌کند

این سند **تعهد** است، نه **شاهد**. هیچ‌کدام از سه دروازه با خواندن این سند بسته نمی‌شود.

آنچه اثبات شد:

- `install-check` ۲۵ بررسی را **واقعاً** اجرا کرد (خروجی در `CPANEL_INSTALLATION_GUIDE` §۰٫۵)
- `vira:backup` روی SQLite **واقعاً** بکاپ ساخت و verify کرد (`T-OA-20`)
- `vira:restore` فایل سالم را پذیرفت و تغییرکرده را رد کرد (`T-OA-21`)
- `zip-install-probe` ثابت می‌کند آرشیو خودبسنده است

آنچه اثبات نشد: همان سه دروازه. و تا اثبات نشوند، `NO` می‌ماند.
