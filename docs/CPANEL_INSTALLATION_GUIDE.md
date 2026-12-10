# راهنمای نصب روی cPanel

**نسخهٔ سند:** ۱٫۰ · **تاریخ:** ۲۲ نوامبر ۲۰۲۶
**مخاطب:** کسی که در توسعهٔ این پروژه دخیل نبوده است.
**هدف:** از یک هاست cPanel خالی به یک نصب کارکننده — تنها با خواندن همین سند.

> **قبل از شروع:** اگر یکی از مراحل «توقف» دارد، همان‌جا بایستید. هیچ مرحله‌ای را «بعداً درست می‌کنم» رد نکنید؛ نصب نیمه‌کاره بدتر از نصب‌نشده است، چون خرابی‌اش شبیه خرابی نرم‌افزار به نظر می‌رسد.

---

## ۰. چه چیزی لازم است (فهرست خرید)

| مورد | حداقل | پیشنهاد |
|---|---|---|
| هاست | cPanel با PHP 8.2+ | cPanel 110+ |
| PHP | **8.2** | 8.3 |
| فضای دیسک | ۲ GB | ۱۰ GB |
| MySQL | 5.7 / MariaDB 10.3 | MariaDB 10.6 |
| دسترسی | FTP یا File Manager | SSH (اختیاری) |
| دامنه | یک subdomain | `crm.example.com` |

**اگر هاست‌تان PHP 8.1 یا کمتر دارد، ادامه ندهید.** Laravel 12 روی آن اجرا نمی‌شود و خطا پیام گمراه‌کننده می‌دهد.

---

## ۰٫۵. دستور حقیقت — `vira:install-check`

قبل از هر چیز بدانید این دستور وجود دارد. یک فرمان، ۲۵ بررسی، و یک حکم:

```bash
cd ~/vira-crm
php artisan vira:install-check
```

خروجی برای هر بررسی `PASS` / `WARN` / `FAIL` می‌دهد و در پایان:

```
24 check(s): 1 failed, 7 warned
NOT READY — fix the FAIL lines above before installing.
```

یا:

```
READY — this host can run Vira CRM.
```

**هر خط `FAIL` باید صفر شود. `WARN` را بخوانید و آگاهانه بپذیرید.**

> این سند برای این نوشته شده که *قبل* از `install-check` شما را به جایی برساند که آن فرمان سبز شود. اگر در نصب واقعی چیزی با این سند نخواند، `install-check` را باور کنید — آن از کد می‌خواند.

### نمونهٔ خروجی واقعی

این خروجی از خودِ این مخزن گرفته شده (با `APP_DEBUG=true` عمداً، تا نشان دهد FAIL چطور دیده می‌شود):

```
PASS  Writable: storage/framework/sessions
PASS  Writable: bootstrap/cache
PASS  .env file
WARN  APP_ENV            testing — production is recommended for a live host
FAIL  APP_DEBUG          APP_DEBUG is ON — a stack trace with environment values
                         will be shown to visitors
PASS  APP_KEY            present and valid (32-byte key; value never printed)
WARN  Key: credential_key  absent — the credential vault will refuse to operate
WARN  Key: backup_key      absent — encrypted backups will refuse to operate
WARN  Key: pdf_key         absent — encrypted PDFs will refuse to operate
PASS  Database connection  sqlite connected
PASS  Compiled assets      build/css/app.css and build/js/app.js present
PASS  Persian font         Vazirmatn present
WARN  Storage symlink      absent — run `php artisan storage:link`
```

سه چیز از همین نمونه:

1. **`APP_DEBUG` یک FAIL است، نه WARN** — چون به معنای نمایش رمزها به بازدیدکننده است.
2. سه `WARN` کلید یعنی برنامه **کار می‌کند** ولی بخش‌های رمزنگاری‌شده **امتناع** می‌کنند. این تفاوت مهم است و در §۴ حل می‌شود.
3. `Storage symlink` **WARN** است نه FAIL — چون فقط برای دانلود عمومی پیوست لازم است، و فایل‌های محرمانه از مسیر کنترل‌شده سرو می‌شوند.

### هر ۲۵ بررسی، و اینکه کدام سند حلش می‌کند

| # | بررسی | می‌سنجد | اگر سبز نبود |
|---|---|---|---|
| ۱ | PHP version | ≥ 8.2 | §۱ |
| ۲ | PHP extensions | افزونه‌های اجباری | §۱ |
| ۳ | Database driver | `pdo_mysql` | §۱ |
| ۴ | Extension intl | تاریخ جلالی | §۱ (WARN: به حساب PHP برمی‌گردد) |
| ۵–۱۰ | Writable ×۶ | `storage/*`، `bootstrap/cache` | §۶ |
| ۱۱ | .env file | وجود دارد | §۴ |
| ۱۲ | APP_ENV | `production` | §۴ (WARN) |
| ۱۳ | **APP_DEBUG** | **`false`** | §۴ — **FAIL، نه WARN** |
| ۱۴ | APP_KEY | ۳۲ بایت معتبر | §۴ |
| ۱۵–۱۷ | Key: credential/backup/pdf | سه کلید `VIRA_*` | §۴ (WARN: بخش مربوطه امتناع می‌کند) |
| ۱۸ | Database connection | وصل می‌شود | §۲ |
| ۱۹ | Database version | پشتیبانی‌شده | §۲ |
| ۲۰ | Installation state | تازه یا نصب‌شده | §۸ |
| ۲۱ | Blocked migration | `customer_phones` روی نصب تازه اعمال نشده | — |
| ۲۲ | Compiled assets | `build/css` و `build/js` | §۱۱ |
| ۲۳ | Persian font | Vazirmatn | §۱۱ |
| ۲۴ | Storage symlink | `public/storage` | §۶ (`storage:link`) |

> **چرا `APP_DEBUG` تنها FAIL قابل‌پیش‌بینی است:** سه کلید گمشده فقط یک *بخش* را از کار می‌اندازند و آن بخش **امتناع** می‌کند (بکاپ نمی‌نویسد، PDF نمی‌سازد) — که ایمن است. اما `APP_DEBUG=true` رمز دیتابیس و کلیدها را در صفحهٔ خطا **به بازدیدکننده نشان می‌دهد**. تفاوت بین «کاری انجام نمی‌شود» و «رازی فاش می‌شود».

### اگر `ALREADY INSTALLED` دیدید

```
WARN  Installation state  ALREADY INSTALLED — 21 migration(s) applied, 1 user(s).
      Do NOT run `db:seed` again on this database: it creates a second owner.
```

یعنی نصب قبلاً انجام شده. **`db:seed` را دوباره اجرا نکنید** — یک مالک دوم می‌سازد. برای ارتقا فقط `php artisan migrate` (که اگر کاری نباشد no-op است).

---

## ۱. ساخت PHP با نسخهٔ درست

cPanel → **MultiPHP Manager**.

1. دامنه یا subdomain را انتخاب کنید.
2. از منوی کشویی، **PHP 8.3** (یا 8.2) را انتخاب کنید.
3. **Apply** بزنید.

### افزونه‌های اجباری

cPanel → **Select PHP Version** → تب **Extensions**:

| افزونه | اجباری؟ | چرا |
|---|---|---|
| `pdo_mysql` | **بله** | بدون آن هیچ صفحه‌ای باز نمی‌شود |
| `mbstring` | **بله** | متن فارسی |
| `openssl` | **بله** | رمزنگاری فایل‌های محرمانه و بکاپ |
| `fileinfo` | **بله** | تشخیص نوع فایل آپلودی |
| `ctype`, `json`, `tokenizer` | **بله** | خود Laravel |
| `zip` | **بله** | خروجی Excel و بکاپ |
| `gd` یا `imagick` | خیر | پیش‌نمایش تصویر |
| `intl` | **بله** | تاریخ جلالی |

### بررسی — «توقف» اول

cPanel → **Terminal** (یا SSH) و این را اجرا کنید:

```bash
php -v
php -m | grep -E 'pdo_mysql|mbstring|openssl|fileinfo|zip|intl'
```

**باید** `PHP 8.2.x` یا بالاتر ببینید و **هر شش** افزونه را. اگر یکی نیست، در Select PHP Version تیک بزنید و دوباره اجرا کنید. **تا اینجا سبز نشود، مرحلهٔ ۲ را شروع نکنید.**

---

## ۲. ساخت دیتابیس

cPanel → **MySQL® Databases**.

1. **Create New Database:** نامی مثل `vira_crm`. cPanel پیشوند حساب را اضافه می‌کند: `myuser_vira_crm`.
2. **Add New User:** نام و **رمز قوی** (حداقل ۲۰ کاراکتر). رمز را همین حالا در جای امن بنویسید.
3. **Add User To Database** → کاربر را به دیتابیس وصل کنید → **ALL PRIVILEGES**.

### آنچه باید بنویسید

```
DB_HOST     = localhost
DB_NAME     = myuser_vira_crm      ← پیشوند را از cPanel کپی کنید
DB_USER     = myuser_virauser
DB_PASSWORD = (رمز مرحله ۲)
```

> **دام رایج:** نام دیتابیس در cPanel **همیشه** پیشوند حساب را دارد. اگر `vira_crm` بنویسید، خطای `Access denied` می‌گیرید که شبیه رمز اشتباه است.

Checklist: ☐ دیتابیس ساخته شد ☐ کاربر ساخته شد ☐ کاربر به دیتابیس وصل شد ☐ ALL PRIVILEGES داده شد

---

## ۳. بارگذاری فایل‌ها

فایل نصب (`vira-crm-<version>.zip`) را از cPanel → **File Manager** آپلود کنید، در:

```
/home/myuser/
```

> **نه** در `public_html`. دلیلش در مرحلهٔ ۵ می‌آید و امنیتی است.

سپس Extract کنید. نتیجه باید این باشد:

```
/home/myuser/vira-crm/
├── app/  bootstrap/  config/  database/  public/  resources/
├── routes/  storage/  vendor/  artisan  composer.json  .env.example
```

### ⚠️ قبل از Extract: آیا `vendor/` در آرشیو هست؟

آرشیو پیش‌فرض **`vendor/` ندارد** — عمداً. `tools/release/build-package.mjs` آن را «ورودی ساخت، نه محصول» می‌داند و فقط با `--vendor` می‌گنجاند.

```bash
unzip -l vira-crm-1.0.0-*.zip | grep -c "^.*vendor/" || echo "vendor NOT bundled"
```

**اگر صفر بود، دو راه دارید — یکی را انتخاب کنید، نه هیچ‌کدام:**

| راه | چه کسی | چطور |
|---|---|---|
| **الف: Composer روی هاست** | هاست با SSH و حافظهٔ کافی | در §7 |
| **ب: آرشیو با vendor** | هاست اشتراکی بدون SSH | سازنده: `node tools/release/build-package.mjs --vendor` |

**نام فایل تحویل:** برای ساختن آرشیوی با نام استاندارد انتشار (تا دو دانلود
مختلف با هم اشتباه نشوند):

```bash
node tools/release/build-package.mjs --vendor --release-name ViraCRM-v1.0.0-Release.zip
```

فایل تحویل **بایت‌به‌بایت** کپی آرشیو آزمون‌شده است (هش پس از کپی دوباره
بررسی می‌شود) و `.sha256` کنارش نوشته می‌شود. روی هاست بررسی کنید:

```bash
sha256sum -c ViraCRM-v1.0.0-Release.zip.sha256
```

> **این نکته را از دست ندهید:** بیشتر هاست‌های cPanel مشترک، `composer install` را وسط کار با «memory exhausted» می‌کشند. اگر SSH و حافظهٔ کافی ندارید، **راه ب** را انتخاب کنید و آرشیو با `--vendor` بگیرید. حدس نزنید؛ `php -i | grep memory_limit` را چک کنید.

### بررسی — «توقف» دوم

```bash
cd ~/vira-crm
ls artisan composer.lock
ls vendor/autoload.php 2>/dev/null && echo "vendor OK" || echo "vendor ABSENT — see above"
```

**باید** `artisan` و `composer.lock` را ببینید. `vendor/` ممکن است نباشد — در این صورت یکی از دو راه بالا.

Checklist: ☐ ZIP آپلود شد ☐ Extract شد ☐ `artisan` هست ☐ `vendor/autoload.php` هست ☐ `composer.lock` هست

---

## ۴. فایل `.env`

در File Manager، کنار `.env.example` → **Copy** → نام جدید: `.env`

سپس `.env` را ویرایش کنید. **این‌ها را حتماً عوض کنید:**

```dotenv
APP_NAME="VIRA CRM"
APP_ENV=production
APP_DEBUG=false            ← هرگز true در production
APP_URL=https://crm.example.com

DB_CONNECTION=mysql
DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=myuser_vira_crm
DB_USERNAME=myuser_virauser
DB_PASSWORD=(رمز مرحله ۲)

SESSION_DRIVER=database
SESSION_SECURE_COOKIE=true  ← چون HTTPS داریم
LOG_LEVEL=warning
```

### کلیدهای برنامه

```bash
cd ~/vira-crm
php artisan key:generate
```

باید بگوید `Application key set successfully`.

### کلیدهای رمزنگاری — **حیاتی**

سه کلید زیر **باید** جدا ساخته شوند. بدون آن‌ها:

- بکاپ **گرفته نمی‌شود** (فرمان از نوشتن بکاپ رمزنشده خودداری می‌کند)
- فایل‌های محرمانه ذخیره نمی‌شوند
- PDF محرمانه صادر نمی‌شود (۴۰۹ می‌دهد)

```bash
php artisan vira:backup-key
```

خروجی یک رشتهٔ base64 است. **سه بار اجرا کنید** و سه مقدار را در `.env` بگذارید:

```dotenv
VIRA_BACKUP_KEY=
VIRA_CREDENTIAL_KEY=
VIRA_PDF_KEY=
```

> ⛔ **این سه کلید را گم نکنید.** با گم‌شدن `VIRA_BACKUP_KEY`، بکاپ‌های قبلی **قابل بازگردانی نیستند** — رمزگشایی ممکن نیست. آن‌ها را در جایی بیرون از سرور (مدیر رمز) نگه دارید.

Checklist: ☐ `.env` ساخته شد ☐ `APP_DEBUG=false` ☐ `key:generate` اجرا شد ☐ سه کلید `VIRA_*` پر شد ☐ رمزها در جای امن ذخیره شد

---

## ۵. Document Root — مهم‌ترین مرحلهٔ امنیتی

cPanel → **Domains** → دامنهٔ مورد نظر → **Manage** → Document Root را تغییر دهید به:

```
/home/myuser/vira-crm/public
```

> **چرا نه `public_html`؟** اگر ریشه را `vira-crm` بگذارید، `https://crm.example.com/.env` **قابل دانلود است** — رمز دیتابیس و همهٔ کلیدها. این شایع‌ترین اشتباه نصب Laravel است و پیامدش کامل است.
>
> `public/` تنها پوشه‌ای است که باید از بیرون دیده شود. `app/`، `config/`، `.env` و `storage/` باید **۴۰۳ یا ۴۰۴** بدهند.

### بررسی — «توقف» سوم، امنیتی

این چهار آدرس را در مرورگر باز کنید. **همه باید ۴۰۴ بدهند** (نه ۲۰۰، نه دانلود):

```
https://crm.example.com/.env
https://crm.example.com/composer.json
https://crm.example.com/storage/logs/laravel.log
https://crm.example.com/database/database.sqlite
```

اگر هر کدام دانلود شد یا محتوا نشان داد، **همین حالا متوقف شوید** و Document Root را درست کنید. تا درست نشود، نصب را ادامه ندهید.

Checklist: ☐ Document Root روی `vira-crm/public` ☐ هر چهار آدرس ۴۰۴ می‌دهند

---

## ۶. مجوزهای فایل

```bash
cd ~/vira-crm
find . -type f -exec chmod 644 {} \;
find . -type d -exec chmod 755 {} \;
chmod -R 775 storage bootstrap/cache
```

**هیچ‌وقت `chmod -R 777` نزنید.** روی هاست مشترک، ۷۷۷ یعنی هر حساب دیگری روی همان سرور می‌تواند فایل‌های شما را تغییر دهد.

| مسیر | مجوز | چرا |
|---|---|---|
| `storage/` | 775 | برنامه می‌نویسد: لاگ، نشست، فایل محرمانه، بکاپ |
| `bootstrap/cache/` | 775 | کش config و route |
| بقیهٔ فایل‌ها | 644 | فقط خواندن |

Checklist: ☐ `storage` و `bootstrap/cache` با 775 ☐ بقیه 644/755 ☐ هیچ 777 نیست

### symlink برای پیوست‌ها

```bash
cd ~/vira-crm
php artisan storage:link
```

اگر `install-check` گفت `Storage symlink  WARN  absent`، این را اجرا کنید. بدون آن فایل‌های عمومی از وب قابل دانلود نیستند. **فایل‌های محرمانه از این مسیر سرو نمی‌شوند** — آن‌ها از کنترلر با بررسی مجوز عبور می‌کنند، پس نبودن symlink، لو رفتن اطلاعات نیست؛ فقط پیوست عمومی کار نمی‌کند.

---

## ۷. وابستگی‌ها، سپس مهاجرت دیتابیس

### ۷-الف. اگر `vendor/` در آرشیو نبود

```bash
cd ~/vira-crm

# راه الف — Composer روی هاست (نیازمند SSH و حافظهٔ کافی):
php -i | grep memory_limit          # باید حداقل 512M باشد، وگرنه راه ب
composer install --no-dev --no-scripts --optimize-autoloader --no-interaction

# در پایان باید ببینید:
ls vendor/autoload.php && echo "vendor present"
```

> **`--no-scripts` عمدی است.** اسکریپت‌های Composer در این پروژه کاری جز پیام چاپ‌کردن نمی‌کنند، و اجرای اسکریپت دلخواه در محیطی که تازه نصب می‌شود، سطح حملهٔ بی‌دلیلی است.
>
> **`composer.lock` را حذف یا بازتولید نکنید.** نسخه‌ها همان‌هایی هستند که ۱۰۸ سوئیت روی آن‌ها اجرا شده‌اند.

**اگر Composer شکست خورد** (حافظه، افزونهٔ gd، یا شبکه)، به سازنده بگویید آرشیو را با `--vendor` بسازد. **`composer update` را امتحان نکنید** — نسخه‌ها را جابه‌جا می‌کند و آن‌وقت هیچ‌کدام از آزمون‌های ثبت‌شده در `RELEASE_NOTES_1.0.0.md` دیگر معنا ندارند.

### ۷-الف. آرشیو با `vendor/` — **معادل Composer Install نیست**

این تمایز را جدی بگیرید، چون آسان است که یکی گرفته شود:

| | `composer install` واقعی | آرشیو با `--vendor` |
|---|---|---|
| نسخه‌ها از `composer.lock` | ✅ | ✅ (بازسازی از همان lock) |
| صحت shasum هر آرشیو | ✅ Composer بررسی می‌کند | ✅ سازنده بررسی می‌کند |
| **resolution وابستگی‌ها** | ✅ Composer انجام می‌دهد | ❌ **انجام نمی‌شود** |
| `composer.json` پکیج‌ها اعتبارسنجی می‌شود | ✅ | ⚠️ محدود |
| autoloader را Composer می‌سازد | ✅ | ❌ از پیش ساخته و بازنویسی‌شده |
| خروجی `composer validate` | ✅ | ❌ اجرا نشده |

> **جمله دقیق:** آرشیو با `--vendor` مسیر **جایگزین** برای هاستی است که Composer
> ندارد، و اثبات می‌کند «این بایت‌های مشخص از lock به‌دست‌آمدنی‌اند». اثبات
> **نمی‌کند** که resolver وابستگی‌ها را درست حل می‌کند — چون resolver اجرا
> نشده است. **آن را «Composer Install موفق» گزارش نکنید.** در گزارش پذیرش،
> این دو ردیف جدا ثبت می‌شوند.

**نکتهٔ سازگاری:** autoloader داخل آرشیو به شکل `__DIR__`-نسبی بازنویسی شده
تا هر جا استخراج شود کار کند. اگر بعداً روی هاست `composer install` یا
`composer dump-autoload` اجرا کنید، Composer نسخهٔ خودش را می‌سازد — که درست
است، و بازنویسی ما فقط برای آرشیو آماده‌ی‌استفاده است.

### ۷-ب. مهاجرت

```bash
cd ~/vira-crm
php artisan migrate --force
```

`--force` لازم است چون `APP_ENV=production` است و Laravel بدون آن تأیید می‌خواهد.

خروجی درست: فهرستی از `DONE` برای هر migration، بدون `FAIL`.

### اگر شکست خورد

| خطا | معنا | راه‌حل |
|---|---|---|
| `Access denied for user` | نام/رمز دیتابیس | پیشوند cPanel را چک کنید (§۲) |
| `could not find driver` | `pdo_mysql` نیست | §۱ را دوباره انجام دهید |
| `Specified key was too long` | MySQL قدیمی با `utf8mb4` | `Schema::defaultStringLength(191)` یا MySQL ≥5.7 |

### بررسی

```bash
php artisan migrate:status
```

همهٔ ردیف‌ها باید `Ran` باشند.

Checklist: ☐ `migrate --force` بدون FAIL ☐ `migrate:status` همه Ran

---

## ۸. دادهٔ اولیه و کاربر مدیر

**اول بپرسید آیا لازم است:**

```bash
php artisan vira:install-check | grep "Installation state"
```

اگر `ALREADY INSTALLED` گفت، **این مرحله را رد کنید.** `db:seed` دوباره، یک **مالک دوم** می‌سازد — و دو مالک داشتن، یعنی دو نفر با دسترسی کامل.

برای نصب تازه، **مسیر امن** این است — رمز را خودتان از پیش تعیین می‌کنید،
پس هیچ رمزی روی ترمینال چاپ نمی‌شود و در تاریخچهٔ shell نمی‌ماند:

```bash
# ۱. رمز را در یک فایل بنویسید (۱۲ نویسه یا بیشتر)
umask 077
printf '%s' 'یک-رمز-قوی-که-خودتان-انتخاب-کرده‌اید' > ~/.vira-admin-secret

# ۲. seeder را با آن اجرا کنید
SEED_ADMIN_PASSWORD_FILE="$HOME/.vira-admin-secret" \
  php artisan db:seed --class=DatabaseSeeder --force
```

فایل **بلافاصله پس از مصرف خودکار حذف می‌شود** (`UserSeeder` خودش `unlink`
می‌کند)، تا نسخهٔ جامانده به یک اعتبار دائمی تبدیل نشود.

### چطور seeder رمز مدیر را تعیین می‌کند — سه حالت

| حالت | منبع رمز | مناسب برای |
|---|---|---|
| `SEED_ADMIN_PASSWORD_FILE=/path` | محتوای فایل | ✅ **توصیه‌شده** — بدون ثبت در `ps` و تاریخچه |
| `SEED_ADMIN_PASSWORD='…'` | متغیر محیطی | ⚠️ در `ps` و تاریخچه دیده می‌شود |
| هیچ‌کدام | **۲۴ نویسه تصادفی** (`random_bytes(18)`) | فقط نصب موقت؛ **یک بار** چاپ می‌شود و بازیابی ندارد |

> ⛔ **هیچ «رمز پیش‌فرض»ی وجود ندارد.** نسخهٔ قبلی این سند نوشته بود رمز پیش‌فرض
> در `RELEASE_NOTES` است — **نادرست بود** و حذف شد. `UserSeeder` هیچ رمز ثابتی
> نمی‌شناسد؛ یا از فایل/محیط می‌گیرد، یا تصادفی می‌سازد. اگر جایی رمز ثابتی
> دیدید که ادعا می‌کند پیش‌فرض است، آن را باور نکنید.
>
> **در هر سه حالت `must_change_password = true` است**: اولین ورود، پیش از هر
> صفحهٔ دیگری، به تغییر رمز هدایت می‌شود.

### داده نمونه — به‌طور پیش‌فرض **نیست**

`DatabaseSeeder` **عمداً** `DemoDataSeeder` را صدا **نمی‌زند`. آنچه می‌سازد
«داده نمونه» نیست، «پیکربندی لازم» است:

| Seeder | چه می‌سازد | چرا در نصب لازم است |
|---|---|---|
| `PermissionSeeder` / `RoleSeeder` | ۵۹ permission + نقش‌ها | بدون آن هیچ کاربری به هیچ صفحه‌ای دسترسی ندارد |
| `ContractTypeSeeder` / `ProjectDictionarySeeder` / `CredentialTypeSeeder` | واژه‌نامه‌ها | فهرست‌های کشویی فرم‌ها خالی می‌مانند |
| `SettingsSeeder` | تنظیمات پیش‌فرض | |
| `UserSeeder` | **یک** مدیر | |
| `ChartOfAccountsSeeder` / `FiscalPeriodSeeder` | دفتر حساب + دوره مالی | **بدون دوره باز، هیچ رویداد مالی ثبت نمی‌شود** |
| `PayrollRuleSeeder` | روش تأییدشدهٔ حقوق | ماه باید با روش نام‌دار محاسبه شود |
| `FileWorkspaceSeeder` | یک workspace | مسیر ساخت workspace در UI است و وجود ندارد |

**اگر داده نمونه برای دمو می‌خواهید**، آگاهانه و جداگانه:

```bash
php artisan db:seed --class=DemoDataSeeder --force
```

> ⛔ روی نصب واقعی این را اجرا نکنید. `DemoDataSeeder` رکورد جعلی می‌سازد و
> سند پروژه صریحاً «داده نمونه‌ای که به‌عنوان محصول واقعی ارائه شود» را منع کرده.

### بررسی — «توقف» چهارم

```bash
php artisan vira:install-check | grep "Installation state"
# انتظار: ALREADY INSTALLED — 21 migration(s) applied, 1 user(s)
```

برای شمردن کاربران، **`tinker` نصب نیست** (وابستگی dev است و با `--no-dev`
غایب می‌شود). از یک اسکریپت یک‌خطی استفاده کنید:

```bash
php -r 'require "vendor/autoload.php"; $a=require "bootstrap/app.php"; \
  $a->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); \
  echo App\Models\User::count(), PHP_EOL;'
# انتظار: 1  (نه بیشتر — دو مالک یعنی دو نفر با دسترسی کامل)
```

Checklist: ☐ seeder اجرا شد ☐ رمز از فایل تعیین شد ☐ تعداد کاربر = ۱ ☐ اولین ورود را خودتان انجام دادید و رمز عوض شد

---

## ۹. کش تولید

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

> **قبل از هر تغییر در `.env` بعداً، `php artisan config:clear` بزنید.** با `config:cache` فعال، فایل `.env` **خوانده نمی‌شود** و تغییراتش بی‌اثر است. این شایع‌ترین «چرا کار نمی‌کند» بعد از نصب است.

Checklist: ☐ سه cache ساخته شد ☐ می‌دانم برای تغییر `.env` اول `config:clear`

---

## ۱۰. HTTPS

cPanel → **SSL/TLS Status** → دامنه را انتخاب → **Run AutoSSL**.

بعد از صدور گواهی:

1. cPanel → **Domains** → **Force HTTPS Redirect** را روشن کنید.
2. در `.env`: `SESSION_SECURE_COOKIE=true` و `APP_URL=https://…`
3. `php artisan config:cache` را دوباره اجرا کنید.

### بررسی

```bash
curl -I http://crm.example.com
```

باید `301` یا `302` به `https://` بدهد. `curl -I https://crm.example.com` باید `200` بدهد.

Checklist: ☐ AutoSSL گواهی داد ☐ redirect اجباری شد ☐ `SESSION_SECURE_COOKIE=true`

---

## ۱۱. Static assets

```bash
ls public/build
```

باید فایل CSS/JS ساخته‌شده را ببینید. اگر پوشه خالی یا نبود:

```bash
npm ci && npm run build
```

> اگر Node روی هاست نیست، assets باید **در ZIP** باشند. اگر نیستند، ZIP را از سازنده بگیرید — روی هاست مشترک `npm` معمولاً در دسترس نیست.

Checklist: ☐ `public/build` پر است

---

## ۱۲. Cron

به `docs/CRON_SETUP.md` مراجعه کنید. حداقل یک ورودی:

```
* * * * * cd /home/myuser/vira-crm && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

Checklist: ☐ cron ساخته شد ☐ یک‌بار دستی اجرا و لاگ چک شد

---

## ۱۳. اولین ورود

1. `https://crm.example.com` را باز کنید.
2. با حساب مدیر وارد شوید.
3. **فوراً** رمز را عوض کنید.

### بررسی نهایی — `install-check` را دوباره اجرا کنید

```bash
cd ~/vira-crm && php artisan vira:install-check
```

باید برسید به:

```
READY — this host can run Vira CRM.
```

اگر `FAIL` مانده، همان خط را در بالا جستجو کنید. **تا `READY` نشود، §۱۳ را ادامه ندهید.**

### بررسی نهایی — «همه‌چیز کار می‌کند؟»

سپس این شش کار را در مرورگر انجام دهید. اگر یکی شکست خورد، همان بخش را در بالا چک کنید:

| # | کار | اگر شکست خورد |
|---|---|---|
| ۱ | ورود و دیدن داشبورد | §۴ (کلید)، §۷ (دیتابیس) |
| ۲ | ساخت یک مشتری | §۷ |
| ۳ | ساخت یک قرارداد | §۷ |
| ۴ | آپلود یک فایل روی قرارداد | `storage` 775، `fileinfo` |
| ۵ | گرفتن بکاپ (`php artisan vira:backup`) | `VIRA_BACKUP_KEY`، `zip` |
| ۶ | خروجی Excel | `zip`، `pdo_mysql` |

---

## ۱۴. وقتی گیر کردید

| نشانه | علت محتمل | جای بررسی |
|---|---|---|
| صفحهٔ سفید | خطای PHP با `APP_DEBUG=false` پنهان شده | `storage/logs/laravel.log` |
| `500` روی همهٔ صفحات | کلید برنامه، مجوز `storage`، یا دیتابیس | همان لاگ، خط اول |
| `419 Page Expired` | session یا CSRF | `SESSION_DRIVER`، مجوز `storage/framework/sessions` |
| `404` روی همهٔ مسیرها جز `/` | `mod_rewrite` یا `.htaccess` | §۵، `public/.htaccess` هست؟ |
| CSS لود نمی‌شود | `APP_URL` یا `public/build` | §۱۰، §۱۱ |
| تغییر `.env` اثر ندارد | `config:cache` | `php artisan config:clear` |

**همیشه اول `storage/logs/laravel.log` را بخوانید.** حدس زدن از روی پیام مرورگر، در Laravel، تقریباً همیشه وقت تلف‌کردن است.

---

## پیوست: دستور یک‌جا

برای کسی که راحت است، به‌ترتیب:

```bash
cd ~/vira-crm
php -v && php -m | grep -E 'pdo_mysql|mbstring|openssl|fileinfo|zip|intl'
cp .env.example .env
# .env را ویرایش کنید (§۴)
php artisan key:generate
php artisan vira:backup-key     # سه بار؛ مقادیر را در .env بگذارید
find . -type f -exec chmod 644 {} \; && find . -type d -exec chmod 755 {} \;
chmod -R 775 storage bootstrap/cache
php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan storage:link
php artisan vira:install-check      # باید READY بدهد
```

سپس §۵ (Document Root) و §۱۰ (HTTPS) — این دو دستی و در پنل هستند.

---

## چه چیزی این سند اثبات نمی‌کند

این راهنما **نوشته و بازبینی شده**، ولی **روی یک cPanel واقعی اجرا نشده است** — در این محیط cPanel وجود ندارد. مسیرهای پنل cPanel ممکن است بین نسخه‌ها کمی جابه‌جا شوند. اگر در نصب واقعی جایی با این سند نخواند، آن را ثبت کنید؛ همان بازخورد، سند را معتبر می‌کند. وضعیت دروازهٔ G-6 در `docs/GATES.md` همین را می‌گوید: **BLOCKED**، نه PASS.
