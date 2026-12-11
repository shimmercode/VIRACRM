# راهنمای نصب Vira CRM

**نسخهٔ سند:** ۱٫۰ · **محصول:** Vira CRM 1.0.0 · **زبان:** فارسی (راست‌به‌چپ)

> این راهنما **از یک نصب واقعی استخراج شده است**، نه از فرض. هر دستوری که در ادامه می‌خوانید حداقل یک‌بار روی یک نصب تازه اجرا شده و خروجی‌اش ثبت شده است. جاهایی که رفتار روی cPanel با محیط آزمایش فرق می‌کند، صریح علامت‌گذاری شده‌اند.

---

## ۰. دو راه نصب — یکی را انتخاب کنید

این محصول **دو** مسیر نصب دارد. هر دو به همان نتیجه می‌رسند؛ انتخاب بر اساس دسترسی شماست.

| | راه الف: ویزارد وب | راه ب: ترمینال |
|---|---|---|
| نیاز به SSH | **ندارد** | دارد |
| زمان | ۵ دقیقه | ۳ دقیقه |
| مناسب برای | هاست cPanel بدون Terminal | سرور با SSH یا Terminal در cPanel |
| امنیت | توکن فایل‌محور + قفل پس از نصب | بدون سطح حملهٔ وب |

### ۰.۱. راه الف — ویزارد وب (پیشنهادی برای cPanel بدون SSH)

سه ویژگی این ویزارد را از اسکریپت‌های نصب معمولی جدا می‌کند:

1. **توکن فایل‌محور.** برای شروع باید محتوای فایل `storage/installer.token` را وارد کنید.
   این توکن **در صفحه نمایش داده نمی‌شود** — آن را از File Manager می‌خوانید. یعنی کسی که
   فقط به وب دسترسی دارد نمی‌تواند نصب را شروع کند و حساب مدیر را برباید.
2. **قفل بیرون از Document Root.** پس از نصب موفق، فایل `storage/installer.lock` ساخته
   می‌شود. این فایل از طریق وب قابل حذف نیست و هر درخواست دوباره بررسی‌اش می‌کند. نصب
   دوباره مسدود می‌شود، نه اینکه Migrationها را بازاجرا کند.
3. **هیچ چیز مخربی اجرا نمی‌شود.** Migrationها از همان مسیر GuardedMigrator عبور می‌کنند.
   اگر دیتابیس انتخابی از قبل جدول داشته باشد، ویزارد **متوقف می‌شود** و ادامه نمی‌دهد.

**ترتیب کار:**

1. بسته را طبق بخش ۲٫۲ استخراج کنید (فقط تا این مرحله).
2. مطمئن شوید `storage/` قابل نوشتن است (بخش ۲٫۳).
3. در مرورگر `https://دامنه‌شما/install` را باز کنید.
4. صفحه پیش‌نیازها را می‌خوانید. اگر همه «برقرار» بود، از File Manager فایل
   `storage/installer.token` را باز کنید و مقدارش را در فرم بگذارید.
5. اطلاعات دیتابیس را وارد کنید. اتصال آزمایش می‌شود و **قبل از هر نوشتن** تأیید می‌شود.
   دیتابیس باید **خالی** باشد.
6. نام کاربری و رمز مدیر را انتخاب کنید (رمز حداقل ۱۲ نویسه).
7. تمام. ویزارد خودش قفل می‌شود و به صفحهٔ ورود می‌فرستد.

> **بعد از نصب، این سه کار را انجام دهید:** بخش ۷ را ببینید — Cron، `APP_DEBUG=false`
> و اولین پشتیبان. ویزارد `APP_DEBUG=false` را خودش تنظیم می‌کند، اما Cron را نمی‌تواند.

### ۰.۲. راه ب — ترمینال

اگر SSH یا Terminal در cPanel دارید، این مسیر ساده‌تر است: هیچ صفحهٔ وب اضافه‌ای باز
نمی‌شود. از بخش ۲٫۵ به بعد را دنبال کنید و بخش ۲٫۴ تا ۲٫۶ را با دستورات جایگزین کنید.

> **چرا اصلاً ویزارد وب اضافه شد؟** نسخهٔ قبلی این راهنما می‌گفت «این محصول با ویزارد
> وب نصب نمی‌شود» و دلیلش درست بود: یک اسکریپت نصب بدون احراز هویت، دائمی روی
> اینترنت است. اما نتیجه‌اش این بود که محصول برای مخاطبی که ساخته شده — مدیر هاست
> cPanel — قابل نصب نبود. ویزارد با توکن فایل‌محور و قفل بیرون از وب، همان ریسک را
> برمی‌دارد بدون آنکه نصب را به SSH گره بزند.

---

## ۱. پیش‌نیازها

| مورد | حداقل | توصیه‌شده | چرا |
|---|---|---|---|
| PHP | ۸٫۲ | ۸٫۳ | کد با `declare(strict_types=1)` و امضای `readonly` نوشته شده |
| MySQL / MariaDB | ۵٫۷ / ۱۰٫۲٫۷ | ۸٫۰ / ۱۰٫۶ | `utf8mb4` و محدودیت طول ایندکس |
| افزونه‌ها | `pdo_mysql`، `mbstring`، `openssl`، `json`، `ctype`، `fileinfo`، `tokenizer`، **`intl`** | + `gd` | **`intl` اجباری است** (نه اختیاری) — توضیح در بخش زیر. `gd` برای PDF |
| فضای دیسک | ۲۵۰ مگابایت | ۱ گیگابایت | بستهٔ با vendor ≈ ۱۰۹ مگابایت + پیوست‌ها |
| HTTPS | لازم در محیط عملیاتی | — | کوکی نشست با `Secure` تنظیم می‌شود |

> **`intl` اختیاری نیست — اجباری است.**
>
> نسخه‌های پیشین این راهنما `intl` را اختیاری می‌دانستند و می‌گفتند در نبودش
> «تاریخ شمسی به حساب PHP برمی‌گردد». این ادعا **غلط** بود و اندازه‌گیری شد:
> `symfony/string` مقدار `public const NFC = \Normalizer::NFC;` را به‌صورت
> ثابتِ کلاس اعلام می‌کند، و PHP آن را همان لحظهٔ بارگذاری کلاس ارزیابی می‌کند.
> پس روی PHP بدون `intl` هر خروجی Symfony Console با فریاد می‌میرد:
>
> ```
> PHP Fatal error:  Uncaught Error: Class "Normalizer" not found
> ```
>
> و این یعنی **هر دستور `artisan`** از کار می‌افتد — از جمله همان دستورهایی که
> همین راهنما تجویز می‌کند:
>
> | دستور | روی PHP بدون `intl` |
> |---|---|
> | `php artisan key:generate` | FATAL |
> | `php artisan vira:install-check` | FATAL |
> | `php artisan migrate --force` | FATAL |
>
> درخواست‌های وب و تولید PDF سالم کار می‌کنند؛ خرابی فقط در مسیر CLI است. ولی
> نصب بدون `key:generate` و `migrate` ممکن نیست، پس عملاً **نصب‌ناپذیر** می‌شود.
>
> `ext-intl` اکنون در `composer.json` به‌صورت `require` اعلام شده است. اگر
> `composer install` را اجرا می‌کنید و `intl` نیست، Composer همان اول جلوی شما را
> می‌گیرد — که دقیقاً همان چیزی است که باید اتفاق بیفتد.

### بررسی خودکار

پس از استخراج بسته، در ریشهٔ پروژه اجرا کنید:

```bash
php artisan vira:install-check
```

این دستور **فقط نگاه می‌کند**: نه فایلی می‌نویسد، نه مهاجرتی اجرا می‌کند، نه داده‌ای می‌خواند. ۲۴ بررسی انجام می‌دهد (۲۵ اگر `.env` کلید تکراری داشته باشد) و کد خروج می‌دهد:

| کد خروج | معنا | کار |
|---|---|---|
| `0` | همه چیز درست | ادامه بدهید |
| `1` | حداقل یک `FAIL` | **نصب نکنید**؛ خطوط قرمز را رفع کنید |
| `2` | فقط `WARN` | نصب امکان‌پذیر است؛ یادداشت‌ها را بخوانید |

نمونهٔ خروجی واقعی روی یک هاست آماده:

```
  Vira CRM — host readiness
  version 1.0.0   ·   PHP 8.3.36   ·   mysql

  PASS  PHP version                        8.3.36 (>= 8.2)
  PASS  PHP extensions                     pdo, mbstring, openssl, json, ctype, fileinfo, tokenizer all loaded
  PASS  Writable: storage/framework/cache  /home/site/storage/framework/cache
  PASS  APP_DEBUG                          off
  PASS  Extension intl                     intl loaded
  PASS  Installation state                 NOT INSTALLED — the migrations table is empty
  PASS  Compiled assets                    build/css/app.css and build/js/app.js present
  PASS  Persian font                       Vazirmatn present
```

> **`Installation state` را جدی بگیرید.** اگر نوشت `ALREADY INSTALLED`، **هرگز `db:seed` را دوباره اجرا نکنید**؛ یک مالک دوم ساخته می‌شود. برای ارتقا فقط `php artisan migrate` (که در نبود مهاجرت جدید هیچ کاری نمی‌کند).

---

## ۲. مسیر نصب روی cPanel

### ۲.۱. Document Root را به `public/` تغییر دهید

این **مهم‌ترین** تنظیم کل نصب است. اگر اشتباه باشد، `.env`، `composer.json` و پوشهٔ `storage/` از اینترنت قابل دانلود می‌شوند.

در cPanel → **Domains** → دامنهٔ مورد نظر → **Manage** → فیلد **Document Root**:

```
/home/<کاربر>/viracrm/public
```

اگر هاست شما اجازهٔ تغییر Document Root نمی‌دهد، بسته را مستقیم در `public_html` مستقر **نکنید**. راه‌حل: بسته را در `/home/<کاربر>/viracrm` بگذارید و محتوای `public/` را به `public_html` منتقل کنید، سپس در `public_html/index.php` مسیرها را اصلاح کنید:

```php
require __DIR__.'/../viracrm/vendor/autoload.php';
$app = require_once __DIR__.'/../viracrm/bootstrap/app.php';
```

همین سه خط را برای `public_html/.htaccess` هم در نظر بگیرید (`public/.htaccess` را کپی کنید).

### ۲.۲. بسته را استخراج کنید

از Terminal داخل cPanel:

```bash
cd ~
mkdir -p viracrm && cd viracrm
unzip ~/viracrm-1.0.0-<sha>.zip --strip-components=1
```

`--strip-components=1` پوشهٔ سطح‌بالا (`viracrm-1.0.0/`) را حذف می‌کند تا فایل‌ها مستقیم در `~/viracrm` بنشینند.

### ۲.۳. مجوزهای پوشه

```bash
find . -type d -exec chmod 755 {} \;
find . -type f -exec chmod 644 {} \;
chmod -R 775 storage bootstrap/cache
```

> **چرا `775` و نه `777`:** `777` اجازهٔ نوشتن را به *همهٔ* کاربران سرور می‌دهد. روی هاست اشتراکی، این یعنی هر سایت دیگری روی همان سرور می‌تواند در فایل‌های شما بنویسد. `775` با گروه صحیح کافی است.

### ۲.۴. ساخت دیتابیس و کاربر

در cPanel → **MySQL Databases**:

1. یک دیتابیس بسازید: `viracrm`
2. یک کاربر بسازید با **رمز تصادفی قوی** (حداقل ۲۰ کاراکتر)
3. کاربر را به دیتابیس اضافه کنید با دسترسی **ALL PRIVILEGES**
4. **Character Set را روی `utf8mb4` بگذارید** — این اختیاری نیست؛ متن فارسی و ایموجی در `utf8` بریده می‌شوند

نام کامل دیتابیس روی cPanel پیشوند کاربر را دارد: `myuser_viracrm`.

### ۲.۵. فایل `.env` را بسازید

```bash
cp .env.example .env
php artisan key:generate
```

> ⚠️ **هرگز `APP_KEY` را دستی به `.env` اضافه نکنید — از `key:generate` استفاده کنید.**
>
> اگر خط `APP_KEY=` (خالی) را در `.env.example` بگذارید و یک `APP_KEY=...` دیگر پایین فایل اضافه کنید، **PHP اولین مقدار را می‌خواند** — یعنی خالی. نتیجه:
>
> ```
> Unsupported cipher or incorrect key length.
> ```
>
> روی **همهٔ صفحات** — در حالی که `/up` همچنان `200` می‌دهد، چون مسیر سلامت به رمزنگار دست نمی‌زند. اگر فقط `/up` را پایش کنید، سایت را سالم می‌بینید که حتی نمی‌تواند یک صفحه رندر کند.
>
> `vira:install-check` این را می‌گیرد (نسخهٔ ۱٫۰٫۰ این بررسی را دارد):
>
> ```
> FAIL  APP_KEY duplicates   the .env file declares APP_KEY 2 times. PHP keeps the FIRST
>                            occurrence; if that line is empty every page fails with
>                            "Unsupported cipher or incorrect key length" while /up still answers 200.
> FAIL  APP_KEY              missing — run `php artisan key:generate`.
> ```
>
> **`key:generate` فقط وقتی امن است که خط دوم نساخته باشید.**
>
> اندازه‌گیری‌شده: اگر از قبل یک `APP_KEY=...` دستی اضافه کرده باشید، `key:generate` **خط آخر را پر می‌کند** و خط خالی خط ۷ را دست‌نخورده می‌گذارد — پس هنوز دو خط دارید و هنوز شکسته است.
>
> **مسیر مطمئن (تأییدشده با اجرا):**
>
> ```bash
> cp .env.example .env        # دقیقاً ۱ خط APP_KEY (خالی)
> php artisan key:generate    # همان ۱ خط را پر می‌کند
> ```
>
> نتیجهٔ سنجیده:
>
> ```
> APP_KEY lines before: 1
> APP_KEY lines after:  1
> empty lines: 0
> PASS  APP_KEY   present and valid (32-byte key; value never printed)
> READY, with notes — review the WARN lines.
> ```
>
> **هرگز خط `APP_KEY=` را دستی اضافه نکنید.** اگر قبلاً اضافه کرده‌اید، همهٔ خطوط `APP_KEY` را پاک کنید، یکی بگذارید، بعد `key:generate`.

`key:generate` مقدار `APP_KEY` را می‌سازد. **این کلید را گم نکنید و عوض نکنید.** تمام داده‌های حساس (مخزن اعتبارنامه، پشتیبان‌های رمزنگاری‌شده، PDFهای رمزدار) با آن رمزگشایی می‌شوند. اگر کلید عوض شود، آن داده‌ها برای همیشه از دست می‌روند — و سیستم عمداً به‌جای نمایش دادهٔ آشغال، از کار می‌افتد.

سپس `.env` را ویرایش کنید:

```dotenv
APP_NAME="Vira CRM"
APP_ENV=production
APP_DEBUG=false
APP_URL=https://crm.example.com

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=myuser_viracrm
DB_USERNAME=myuser_viracrm
DB_PASSWORD=<رمز تصادفی که در ۲.۴ ساختید>
```

**سه کلید اختیاری** — اگر ماژول مربوطه را می‌خواهید:

```bash
php artisan vira:backup-key
php artisan vira:pdf-key
```

اگر این‌ها را تنظیم نکنید، ماژول مربوطه **از کار می‌افتد و خطا می‌دهد** — عمداً. جایگزینش «ذخیرهٔ بدون رمزنگاری» نیست.

### ۲.۶. مهاجرت و ساخت مالک

```bash
php artisan migrate --force
php artisan db:seed --force
```

`--force` در محیط `production` الزامی است؛ بدون آن Artisan تأیید تعاملی می‌خواهد و در اسکریپت متوقف می‌شود.

خروجی مورد انتظار (اندازه‌گیری‌شده روی نصب تازه):

```
   INFO  Running migrations.
   ... ۱۸ مهاجرت ...
   INFO  Seeding database.
```

Malک اولیه با نام کاربری `admin` ساخته می‌شود و یک **رمز تصادفی** می‌گیرد که در خروجی `db:seed` چاپ می‌شود. آن را بردارید. در نخستین ورود، سیستم **الزاماً** از شما می‌خواهد رمز را عوض کنید (`must_change_password`).

### ۲.۷. لینک ذخیره‌سازی (اگر پیوست می‌خواهید)

```bash
php artisan storage:link
```

### ۲.۸. کش تولید

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

> پس از هر تغییر در `.env` باید `php artisan config:clear` بزنید و مجدداً cache کنید، وگرنه مقدار قدیمی خوانده می‌شود. این شایع‌ترین علت «تنظیماتم اعمال نمی‌شود» است.

### ۲.۹. تأیید نهایی

```bash
php artisan vira:install-check
```

انتظار: `Installation state → ALREADY INSTALLED`، `.env` → PASS، `APP_DEBUG` → PASS، `Database connection` → PASS. سپس `https://crm.example.com/up` را باز کنید؛ باید `200` با بدنهٔ خالی بدهد.

---

## ۳. زمان‌بند (Cron)

بدون این، یادآورها اجرا نمی‌شوند.

در cPanel → **Cron Jobs** → *Once per minute*:

```
* * * * * cd /home/<کاربر>/viracrm && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

مسیر `php` را با `which php` پیدا کنید؛ روی بسیاری از هاست‌ها `/usr/local/bin/php` است ولی همیشه نه. **از `php` بدون مسیر مطلق استفاده نکنید** — cron محیط پوستهٔ شما را ندارد و ممکن است نسخهٔ قدیمی PHP اجرا شود.

---

## ۴. صف (Queue)

اگر فقط `QUEUE_CONNECTION=sync` را می‌خواهید (پیش‌فرض)، هیچ کاری لازم نیست: کارها در همان درخواست اجرا می‌شوند. برای حجم بالا:

```dotenv
QUEUE_CONNECTION=database
```

و یک cron دیگر:

```
* * * * * cd /home/<کاربر>/viracrm && /usr/local/bin/php artisan queue:work --stop-when-empty --max-time=55 >> storage/logs/queue.log 2>&1
```

`--max-time=55` عمدی است: هر دقیقه یک اجرای تازه، به‌جای یک worker دائمی که ممکن است بی‌صدا بمیرد.

---

## ۵. اگر Terminal ندارید

**دیگر بن‌بست نیست.** ویزارد وب (بخش ۰٫۱) تمام کارهای Migration و ساخت مدیر را انجام
می‌دهد. فقط دو کار را نمی‌تواند انجام دهد و باید از cPanel انجام شوند:

1. **Cron** — بخش ۳. این کار از رابط cPanel انجام می‌شود، نه ترمینال.
2. **پشتیبان‌گیری دوره‌ای** — بخش ۷. از File Manager یا Backup Wizard در cPanel.

اگر به هردلیل ویزارد را نمی‌خواهید، گزینه‌های جایگزین:

1. **Terminal داخل cPanel** — در بخش *Advanced* اکثر هاست‌ها هست.
2. **Cron یک‌باره** — یک cron بسازید که دستور را اجرا کند و بعد پاکش کنید:
   ```
   cd /home/<کاربر>/viracrm && /usr/local/bin/php artisan migrate --force && /usr/local/bin/php artisan db:seed --force
   ```
   خروجی را به `storage/logs/install.log` هدایت کنید. **بعد از موفقیت cron را حذف کنید.**
3. **انتقال از هاست دیگر** — دیتابیس را منتقل کنید.

> **نکتهٔ مهم دربارهٔ نگهداری:** ویزارد نصب را آسان می‌کند، اما **به‌روزرسانی** همچنان به
> یک مسیر اجرایی نیاز دارد که در بخش ۸ توضیح داده شده است.

---

## ۵٫۱. Document Root: امن‌ترین حالت و حالت جایگزین

**حالت درست:** Document Root دامنه را روی `.../viracrm/public` بگذارید. در این حالت
هیچ فایلی بیرون از `public/` به وب راه ندارد و کار تمام است.

**اگر هاست اجازهٔ تغییر Document Root نمی‌دهد** (رایج در برخی پلن‌های اشتراکی)، فایل
`.htaccess` در ریشهٔ پروژه این کار را انجام می‌دهد:

- درخواست‌های واقعی را به `public/index.php` هدایت می‌کند.
- درخواست به `app/`, `vendor/`, `storage/`, `database/`, `tests/`, `.env` و `*.sqlite` را
  با **403** رد می‌کند.

**آزمایش اجباری بعد از نصب:** این سه آدرس را در مرورگر باز کنید و مطمئن شوید **403**
می‌گیرید، نه ۲۰۰:

```
https://دامنه‌شما/.env
https://دامنه‌شما/composer.json
https://دامنه‌شما/database/database.sqlite
```

اگر هر کدام ۲۰۰ داد، `.htaccess` اعمال نشده است. در این حالت یا `AllowOverride` را از
هاست بخواهید، یا Document Root را به `public/` منتقل کنید. **تا این سه آدرس 403 ندهند
نصب را کامل‌شده تلقی نکنید.**

---

## ۵٫۲. هویت نصب (مهم برای پشتیبان‌گیری)

از این نسخه، هر نصب یک **هویت** دارد: دو فایل کوچک در `storage/app/`.

```
storage/app/.vira-install-id       شناسهٔ نصب — عمومی، می‌توانید در تیکت بگذارید
storage/app/.vira-install-secret   کلید نصب — محرمانه، هرگز جایی کپی نکنید
```

**چرا وجود دارد:** دفتر مجوزهای Migration یک «شاهد» امضا شده نگه می‌دارد تا معلوم
شود کسی آن را دستکاری نکرده. قبلاً امضای این شاهد به `APP_KEY` گره خورده بود؛ یعنی
هر بار که `APP_KEY` را (مثلاً برای بهداشت رمزنگاری) عوض می‌کردید، شاهد بی‌اعتبار
می‌شد و نصب قفل می‌کرد. حالا امضا به هویت نصب گره خورده، نه به `APP_KEY`.

**چه کسی می‌سازدش؟**

| روش نصب | ساخت هویت |
|---|---|
| ویزارد وب | **خودکار** — در پایان نصب (بخش ۰٫۱) |
| ترمینال | خودتان: `php artisan vira:install-identity --generate` |

**دستورها:**

```bash
php artisan vira:install-identity --show       # شناسه و kid را نشان می‌دهد، نه کلید را
php artisan vira:install-identity --verify     # سلامت فایل‌ها و مجوز 0600 را بررسی می‌کند
```

`--generate` **یک‌بار** کار می‌کند و اگر فایل‌ها باشند رد می‌کند. `--force` وجود ندارد —
عوض‌کردن هویت یک رویهٔ بازیابی است، نه یک سوییچ، چون هر شاهدی که با هویت قبلی امضا
شده بی‌اعتبار می‌شود.

> **⚠ در پشتیبان‌گیری، این دو فایل را هم بگیرید.**
> اگر `storage/app/.vira-install-*` را از دست بدهید، در بازیابی دیتابیس، شاهدِ امضاشده
> با کلیدی که دیگر ندارید قابل تأیید نیست و سیستم **عمداً** قفل می‌کند (نمی‌پذیرد که
> «هویت گم شده» یعنی «نصب تازه»). پیام خطا دقیقاً می‌گوید کدام فایل را باید برگردانید.
> بخش ۷ و راهنمای پشتیبان‌گیری را ببینید.

**آزمودن پس از نصب:**

```bash
php artisan vira:install-identity --verify
```
باید `ok: true` و وضعیت `OK` بدهد. اگر `ABSENT` داد، یعنی هنوز ساخته نشده (طبیعی روی
نصب ترمینالی که این دستور را اجرا نکرده) و باید `--generate` را اجرا کنید.

---

## ۶. رفع اشکال

| نشانه | علت معمول | راه‌حل |
|---|---|---|
| صفحهٔ سفید | Document Root اشتباه یا `vendor/` غایب | `tail storage/logs/laravel.log` |
| `500 — No application encryption key` | `APP_KEY` خالی | `php artisan key:generate` |
| `SQLSTATE[HY000] [1045] Access denied` | رمز یا نام کاربری دیتابیس | `.env` را با اطلاعات cPanel مقایسه کنید |
| `Specified key was too long` | `utf8` به‌جای `utf8mb4`، یا MariaDB قدیمی | `utf8mb4` و `innodb_large_prefix` |
| متن فارسی `????` می‌شود | charset دیتابیس `utf8` | دیتابیس را با `utf8mb4` بسازید و مجدد مهاجرت کنید |
| `419 Page Expired` | `SESSION_SECURE_COOKIE=true` بدون HTTPS | HTTPS را فعال کنید یا مقدار را `false` بگذارید |
| تنظیمات `.env` اعمال نمی‌شود | کش پیکربندی | `php artisan config:clear` |
| `vira:install-check` می‌گوید `ALREADY INSTALLED` و نمی‌خواهید | دیتابیس قبلاً نصب شده | فقط `migrate`؛ `db:seed` نزنید |

لاگ‌ها: `storage/logs/laravel.log`. اگر آن هم خالی است، لاگ خطای PHP در cPanel (*Errors* یا `error_log` کنار `index.php`) را ببینید.

---

## ۷. پس از نصب: سه کار که نباید فراموش شوند

1. **رمز `admin` را عوض کنید** — سیستم شما را مجبور می‌کند، ولی اگر رد کردید، دوباره وارد شوید تا مجبور شوید.
2. **پشتیبان‌گیری را تنظیم کنید** — `docs/BACKUP_RESTORE_GUIDE_FA.md`. نصب بدون پشتیبان، نصب نیست.
3. **`APP_DEBUG=false` را تأیید کنید** — با `vira:install-check`. یک stack trace با مقادیر محیطی می‌تواند رمز دیتابیس را به بازدیدکننده نشان دهد.

---

## پیوست: چک‌لیست نصب

```
[ ] Document Root = .../public
[ ] بسته استخراج شد (strip-components=1)
[ ] مجوزها: 755/644، storage و bootstrap/cache = 775
[ ] دیتابیس با utf8mb4 ساخته شد، کاربر با ALL PRIVILEGES
[ ] .env از .env.example ساخته و ویرایش شد
[ ] APP_KEY ساخته شد و جای امنی نگه داشته شد
[ ] php artisan vira:install-check → exit 0 یا 2 (نه 1)
[ ] migrate --force اجرا شد
[ ] db:seed --force اجرا شد، رمز admin برداشته شد
[ ] storage:link (اگر پیوست لازم است)
[ ] config:cache / route:cache / view:cache
[ ] cron برای schedule:run
[ ] /up پاسخ 200 می‌دهد
[ ] ورود با admin + رمز، تغییر اجباری رمز انجام شد
[ ] پشتیبان اول گرفته شد و بازیابی آن آزمایش شد
```
