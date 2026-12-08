# بازسازی محیط آزمون

**نسخهٔ سند:** ۱٫۰ · **تاریخ:** ۲۲ نوامبر ۲۰۲۶
**برای:** کسی که این مخزن را تازه clone می‌کند و می‌خواهد ۱۰۸ سوئیت را اجرا کند.

---

## ۱. چرا این سند لازم است

در این مخزن، سه چیز **gitignore** شده‌اند که برای اجرای آزمون‌ها حیاتی‌اند:

| چیز | چرا ignored | اگر نباشد |
|---|---|---|
| `vendor/` | Composer آن را می‌سازد | هر صفحه fatal |
| `public/build/` | `npm run build` آن را می‌سازد | CSS/font نیست |
| `database/database.sqlite` | پایگاه دادهٔ عملیاتی | سوئیت‌ها بی‌داده‌اند |

پس یک `git clone` تازه، **۱۰۸ سوئیت را اجرا نمی‌کند** — و خطاها شبیه «کد خراب» به نظر می‌رسند. این سند همان فاصله را می‌بندد.

> **این سند فقط برای محیط آزمون است.** نصب واقعی `docs/CPANEL_INSTALLATION_GUIDE.md` است.

---

## ۲. آنچه در این sandbox کم است

| مورد | وضعیت |
|---|---|
| `composer` | **نصب نیست** |
| `php` بومی | **نصب نیست** — فقط php-wasm |
| `intl` در PHP | **نیست** |
| Packagist | **بلاک** |
| GitHub / codeload | ✅ **در دسترس** |

بنابراین `composer install` ممکن نیست. راه‌حل: `tools/dev/restore-vendor.py` که `composer.lock` را مبنا می‌گیرد و بسته‌ها را از `codeload.github.com` می‌آورد — چون **همهٔ** URLهای `dist` در lock به همان دامنه اشاره می‌کنند.

---

## ۳. ترتیب دقیق — این ترتیب مهم است

```bash
cd /home/user/VIRACRM

# ۱. PHP (php-wasm)
mkdir -p /tmp/phpwasm && (cd /tmp/phpwasm && npm i @php-wasm/node@3.1.65)

# ۲. vendor/ از composer.lock
python3 tools/dev/restore-vendor.py

# ۳. .env
cp .env.example .env
#    سپس چهار مقدار را عوض کنید (بخش ۴)

# ۴. assets
node tools/build-assets.mjs

# ۵. پایگاه دادهٔ پایه
printf '<?php\nrequire "/home/user/VIRACRM/vendor/autoload.php";\n$app = require "/home/user/VIRACRM/bootstrap/app.php";\n$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();\nIlluminate\\Support\\Facades\\Artisan::call("migrate", ["--force" => true]);\nIlluminate\\Support\\Facades\\Artisan::call("db:seed", ["--force" => true]);\nIlluminate\\Support\\Facades\\Artisan::call("db:seed", ["--class" => "DemoDataSeeder", "--force" => true]);\n' > /tmp/seed.php
touch /tmp/vira-regression.sqlite
DB_DATABASE=/tmp/vira-regression.sqlite node docs/tools/php-cli.mjs /tmp/seed.php

# ۶. مرورگر
bash tools/dev/provision-chromium.sh
mkdir -p /tmp/browser && (cd /tmp/browser && npm i playwright-core@1.65.1)

# ۷. بررسی
VIRA_BASE_DB=/tmp/vira-regression.sqlite node tools/checks/owner-acceptance.mjs
```

---

## ۴. چهار مقدار در `.env` که متفاوت از `.env.example` هستند

```dotenv
APP_ENV=local                      # ← نه testing
APP_KEY=base64:AAAA...(43 A's)=     # هر ۳۲ بایتی
DB_CONNECTION=sqlite
SESSION_DRIVER=database            # ← نه file
```

### چرا `APP_ENV=local` و نه `testing`

`login-flow` می‌گوید چرا، و این مهم‌ترین نکتهٔ این سند است:

> `VerifyCsrfToken::handle()` روی `runningInConsole() && runningUnitTests()` **short-circuit** می‌کند. پس با `APP_ENV=testing` هیچ‌جا نمی‌شود اعمال CSRF را دید.
>
> `T-AUTH-05` می‌خواهد `POST` بدون توکن **۴۱۹** بدهد. با `testing`، ۳۰۲ می‌دهد و آزمون شکست می‌خورد — **در حالی که CSRF سالم است**. آزمون درست است و تنظیم غلط.

با `APP_ENV=testing`، `login-flow` می‌شود **۸/۹**؛ با `local`، **۹/۹**.

### چرا `SESSION_DRIVER=database`

`flow-harness.mjs` خط ۱۲ می‌گوید:

> نشست‌ها در جدول `sessions` **همان پایگاه داده** ذخیره می‌شوند، تا هر flow بتواند نشست بسوزاند بدون اینکه به flow دیگر دست بزند.

با `file`، هر سوئیت از `storage/framework/sessions` مشترک استفاده می‌کند و جداسازی می‌شکند. با `file`، `owner-acceptance` می‌شود **۴/۲۲**؛ با `database`، **۲۲/۲۲**.

---

## ۵. `intl` — چرا یک stub لازم است

`symfony/string` اعلام می‌کند:

```php
abstract class AbstractUnicodeString extends AbstractString
{
    public const NFC = \Normalizer::NFC;   // ← class constant
```

ثابت کلاس **هنگام بارگذاری کلاس** ارزیابی می‌شود. بدون `ext-intl`:

```
Error: Class "Normalizer" not found
```

و این یعنی **هر** استفاده از `Illuminate\Support\Str` — یعنی هر صفحه — fatal می‌شود.

`symfony/polyfill-intl-normalizer` نصب است، ولی **کمک نمی‌کند**: ثابت‌های خودش هم `\Normalizer::NFC` نوشته شده‌اند و به کلاس global واگذار می‌کنند. فقط توابع `normalizer_*()` را تعریف می‌کند.

راه‌حل: `tools/dev/intl-stub.php` — ثابت‌های UAX #15 را با مقدار **عددی** تعریف می‌کند و `normalize()` را به همان polyfill واگذار می‌کند.

> **این stub بخشی از محصول نیست.** هیچ کد `app/` آن را require نمی‌کند، در آرشیو انتشار نیست، و فقط از `vendor/composer/autoload_real.php` تولیدشده بارگذاری می‌شود. هاست واقعی `ext-intl` دارد (`docs/SERVER_REQUIREMENTS.md` §۳).

### چرا در autoloader تولیدشده و نه دستی

اولین بار دستی به `autoload_real.php` وصله شد، و `restore-vendor.py` بعدی آن را **پاک کرد** — چون فایل را از نو می‌نویسد. نتیجه: ۵۱ سوئیت با `Class "Normalizer" not found` شکست، در حالی که چند دقیقه قبل سبز بودند.

حالا در **مولد** نوشته می‌شود، پس از هر بازسازی زنده می‌ماند.

---

## ۶. مرورگر — symlink که فراموش شده بود

`provision-chromium.sh` یک shim می‌سازد:

- `libnss3.so` یک forwarder است که `NEEDED` آن `libnssX.so` است
- `libnss3_real.so` مقدار `SONAME` آن `libnssX.so` است

این دو با هم سازگارند، **ولی** loader، `NEEDED` را با پیدا کردن **فایلی** به آن نام resolve می‌کند. تطبیق SONAME روی فایلی با نام دیگر کافی نیست.

بدون symlink:

```
chromium: error while loading shared libraries: libnssX.so
```

فایل نشانگر `.shim-built` می‌گفت «ساخته شد»، forwarder وجود داشت، و مرورگر باز نمی‌شد. حالا `ln -sf libnss3_real.so libnssX.so` بخشی از اسکریپت است.

---

## ۷. اجرای roster

```bash
VIRA_BASE_DB=/tmp/vira-regression.sqlite \
  node tools/checks/run-all.mjs --json /tmp/run.json
```

`VIRA_BASE_DB` را **باید** بدهید: بدون آن، گارد جداسازی سراغ `database/database.sqlite` می‌رود که در clone تازه نیست — و در نسخه‌های قبلی کل اجرا قبل از اولین سوئیت می‌مرد. حالا فایل غایب به‌درستی «چیزی برای محافظت نیست» گزارش می‌شود، نه خطا.

---

## ۸. بررسی سلامت — هفت عدد

```
☐ node docs/tools/php-cli.mjs /tmp/v.php       → PHP 8.3.36
☐ Laravel boot                                  → 12.40.0
☐ /tmp/chromium --version                       → Chromium 158
☐ .vendor-cache/*.json | wc -l                  → 81
☐ customers/contracts/projects در DB پایه       → 6 / 5 / 3
☐ owner-acceptance                              → 22/22
☐ login-flow                                    → 9/9   (یعنی APP_ENV=local)
```

اگر `login-flow` ۸/۹ داد، `APP_ENV` را چک کنید. اگر `owner-acceptance` ۴/۲۲ داد، `SESSION_DRIVER` را.

---

## ۹. چه چیزی این سند اثبات نمی‌کند

این سند محیط **آزمون** را بازمی‌سازد، نه محیط **تولید**.

| ادعا | وضعیت |
|---|---|
| «۱۰۸ سوئیت اینجا اجرا می‌شوند» | ✅ با رعایت §۴ |
| «همین روی cPanel کار می‌کند» | ⛔ G-6 BLOCKED |
| «vendor/ تولیدشده قابل انتشار است» | ⛔ **نه** — از GitHub zipball ساخته شده، نه Composer؛ بدون content-hash، بدون scripts |
| «stub intl برای تولید مناسب است» | ⛔ **نه** — فقط آزمون |

`vendor/` تولیدشده با Composer **یکسان نیست** و نباید در آرشیو انتشار برود. آرشیو انتشار با `tools/release/build-package.mjs` ساخته می‌شود و `vendor/` آن از یک نصب واقعی Composer می‌آید.
