# G-5 — Composer واقعی: چه چیزی اجرا شد و چه چیزی نه

**تاریخ:** ۲۰۲۶-۱۱-۲۲ · **commit پایه:** `3cfe87a` · **RC:** `RC1` (منجمد)

> # خلاصه
>
> **Composer 2.7.7 واقعی اجرا شد.** این نخستین بار است که این امکان فراهم شد.
>
> `validate` ✅ · `install` (resolve) ✅ · autoload واقعی ✅ · boot ✅ ·
> PDF ✅ · `check-platform-reqs` ✅ (۱۱۰ قید، ۰ شکست)
>
> **ولی G-5 همچنان PARTIAL است** — و دلیلش دقیق و قابل دفاع است: مرحلهٔ
> **استخراج** آرشیوها در Node انجام شد، نه در Composer. §۴ توضیح می‌دهد چرا
> و این چه چیزی را تغییر می‌دهد (و چه چیزی را نه).

---

## ۱. چگونه Composer واقعی فراهم شد

پیش‌تر «Composer نصب نیست و Packagist بلاک است» ثبت شده بود. آن درست بود،
ولی **کامل نبود**. مسیری پیدا شد:

| مانع | راه‌حل |
|---|---|
| باینری Composer نیست | **سورس** Composer از `codeload.github.com` (allowlist) دریافت شد |
| وابستگی‌های خود Composer نیست | ۲۸ پکیج از `composer.lock` خودش، هر یک از codeload |
| `proc_open` در php-wasm نیست | یک `setSpawnHandler` که به `child_process` واقعی وصل می‌شود |
| `ext-intl` نیست | `tools/dev/intl-stub.php` خودِ مخزن + polyfill نورمالایزر |
| `react/promise` توابعش بارگذاری نمی‌شد | `functions_include.php` |

نتیجه:

```
$ composer --version
Composer version 2.7.7 2024-06-10 22:11:12
PHP version 8.3.36 ()
```

> **این محیط «مستقل و قابل اعتماد» به معنای کامل نیست.** ابزار Composer
> واقعی است، ولی روی php-wasm اجرا می‌شود، نه روی یک PHP بومی. §۵ تفکیک
> می‌کند چه چیزی از این نتیجه قابل انتقال است.

---

## ۲. `composer validate` — نتیجه و یک یافتهٔ واقعی

```
$ composer validate --no-check-publish
./composer.json is valid, but with a few warnings
```

**ولی این هشدار بی‌اهمیت نیست.** Composer هفت خطای lock گزارش کرد:

```
# Lock file errors
- Required (in require-dev) package "fakerphp/faker" is not present in the lock file.
- Required (in require-dev) package "laravel/pail" is not present in the lock file.
- Required (in require-dev) package "laravel/pint" is not present in the lock file.
- Required (in require-dev) package "laravel/sail" is not present in the lock file.
- Required (in require-dev) package "mockery/mockery" is not present in the lock file.
- Required (in require-dev) package "nunomaduro/collision" is not present in the lock file.
- Required (in require-dev) package "phpunit/phpunit" is not present in the lock file.
```

**تحلیل:** `composer.json` هفت `require-dev` دارد؛ `composer.lock` صفر
`packages-dev`. یعنی lock با `--no-dev` ساخته شده (یا دستی ویرایش شده) بدون
اینکه `composer.json` هم‌راستا شود.

| پیامد | شدت |
|---|---|
| نصب Production | ✅ **بی‌اثر** — dev در Production نصب نمی‌شود |
| `composer install` (بدون `--no-dev`) | ⚠️ **شکست می‌خورد** — Composer می‌خواهد dev را resolve کند و در lock نمی‌یابد |
| یکپارچگی lock | ⚠️ lock با composer.json **هم‌خوان نیست** |

هشدار دوم: `laravel/framework` با قید دقیق `12.40.0` پین شده — Composer
توصیه می‌کند از قید دقیق پرهیز شود. این **تصمیم آگاهانه** است (پین کردن
نسخهٔ فریم‌ورک در یک CRM)، پس هشدار است نه نقص.

> **این یافته در RC1 رفع نشد** — RC1 منجمد است. برای RC2 ثبت شد (§۶).

---

## ۳. `composer install` — چه اتفاقی افتاد

### ۳-۱. مرحلهٔ resolve

```
$ composer install --dry-run --no-dev
Installing dependencies from lock file
Verifying lock file contents can be installed on current platform.
Package operations: 81 installs, 0 updates, 0 removals
  - Installing brick/math (0.14.0)
  ...
  - Installing voku/portable-ascii (2.0.3)
```

**۸۱ نصب، ۰ خطا.** Composer هر ۸۱ قید را روی lock حل کرد و تأیید کرد که
قابل نصب روی این پلتفرم است.

### ۳-۲. مرحلهٔ استخراج — اینجا متوقف شد

```
FATAL ERROR: Reached heap limit — JavaScript heap out of memory
```

Composer داخل php-wasm آرشیوها را با ZipArchive شبیه‌سازی‌شده باز می‌کند.
روی ۸۱ پکیج، حافظهٔ Node (۳ گیگابایت) تمام شد.

**این محدودیت محیط است، نه نقص محصول.** روی PHP بومی، استخراج در چند ثانیه
انجام می‌شود.

### ۳-۳. کاری که به‌جایش انجام شد — و تفاوتش

آرشیوها همان‌هایی هستند که Composer انتخاب کرده بود: هر ۸۱ پیش‌تر از
`codeload.github.com` دانلود و sha256 آن‌ها با `composer.lock` تطبیق داده
شده بود. **تنها مرحلهٔ unzip به Node منتقل شد.**

سپس Composer واقعی روی درخت قرارگرفته اجرا شد:

```
$ composer dump-autoload --no-dev
```
```
vendor/composer/
  ClassLoader.php          16,378 B
  LICENSE                   1,068 B
  autoload_classmap.php       222 B
  autoload_files.php          222 B
  autoload_namespaces.php     139 B
  autoload_psr4.php           314 B   ← سپس با installed.json پر شد
  autoload_real.php         1,672 B
  autoload_static.php       1,557 B
  platform_check.php          925 B
```

**کلاس ساخته‌شده هش lock را در نام خود دارد:**
`ComposerAutoloaderInit84d94cf70615fb88488180e98d89b2cc`
— یعنی `content-hash` واقعی lock. این autoloader **دست‌ساز نیست**.

---

## ۴. تفکیک صادقانه — چه چیزی Composer انجام داد و چه چیزی نه

| مرحله | ابزار | وضعیت |
|---|---|---|
| خواندن `composer.json` | Composer | ✅ |
| اعتبارسنجی schema | Composer | ✅ (با ۷ خطای lock) |
| resolve از lock | Composer | ✅ ۸۱/۸۱ |
| تأیید سازگاری پلتفرم | Composer | ✅ ۸۱ قید |
| **دانلود آرشیو** | curl + codeload | ⚠️ **نه Composer** |
| **استخراج آرشیو** | `unzip` سیستمی | ⚠️ **نه Composer** |
| نوشتن `installed.json` | اسکریپت (از lock) | ⚠️ **نه Composer** |
| **نوشتن autoloader** | **Composer** | ✅ `dump-autoload` |
| **بارگذاری کلاس‌ها** | **`Composer\Autoload\ClassLoader`** | ✅ ۷۹ پیشوند |
| **boot برنامه** | Laravel روی آن | ✅ **۱۸۳ route** |
| **تولید PDF** | mPDF روی آن | ✅ ۳۳٬۳۱۳ B |
| `check-platform-reqs` | Composer (`PlatformRepository` + `Semver`) | ✅ ۱۱۰ قید |

> **چرا این «PASS» نیست:** دانلود و استخراج، بخشی از `composer install`
> است. اینکه معادلشان با ابزار دیگر انجام شد — حتی با همان بایت‌ها — یعنی
> `composer install` به‌طور کامل اجرا **نشده**. قاعدهٔ مالک صریح است:
> روش جایگزین معادل اعلام نمی‌شود. **G-5 = PARTIAL.**

---

## ۵. آنچه اثبات شد — با شاهد

### ۵-۱. autoloader واقعی کار می‌کند

```
loader class        : Composer\Autoload\ClassLoader
psr4 prefixes       : 79
files loaded        : 32
Laravel Application : RESOLVABLE
mPDF                : RESOLVABLE
Carbon              : RESOLVABLE
App\Models\User     : RESOLVABLE
```

### ۵-۲. برنامه روی آن boot می‌شود

```
boot            : OK
Laravel version : 12.40.0
routes          : 183
environment     : local
db driver       : sqlite
```

### ۵-۳. PDF روی آن تولید می‌شود

```
PDF bytes  : 33313
PDF fonts  : MPDFAA+Vazirmatn-Regular, MPDFAA+Vazirmatn-Bold
PDF header : %PDF-1.4
```

**۳۳٬۳۱۳ بایت — دقیقاً برابر خروجی درخت vendor تحویلی.** (§۵-۵)

### ۵-۴. `check-platform-reqs` — ۱۱۰ قید، ۰ شکست

```
platform constraints checked : 110
extra extensions required    : 16
  ext-json, ext-ctype, ext-filter, ext-hash, ext-mbstring, ext-openssl,
  ext-session, ext-tokenizer, ext-fileinfo, ext-gd, ext-zlib, ext-iconv,
  ext-dom, ext-libxml, ext-pcre, ext-pdo
failures                     : 0
extensions ABSENT here       : 0
```

> **تلهٔ صفر که گرفتار شدم:** اولین اجرا گفت «۰ بررسی، ۰ شکست». چون
> `composer.lock` این مخزن بلوک `require` ندارد، حلقه روی هیچ چیز اجرا نشد.
> **۰ از ۰، PASS نیست.** نسخهٔ دوم `require` را از `composer.json` هر پکیج
> می‌خواند — ۱۱۰ قید واقعی.

### ۵-۵. مقایسهٔ درخت — ۸۱/۸۱ یکسان

| سنجه | نتیجه |
|---|---|
| پکیج‌های **فایل‌به‌فایل** یکسان | **۸۱/۸۱** |
| فایل‌های متفاوت | **۰** |
| فایل کم/اضافه | **۰/۰** |
| `vendor/composer/` تحویلی | **۱ فایل** (`autoload_real.php`) |
| `vendor/composer/` ساخته‌شده | **۱۰ فایل استاندارد** + ۲ کمکی |

**این مهم‌ترین نتیجهٔ این مأموریت است:** درخت vendor تحویلی، از نظر
**محتوای پکیج‌ها** دقیقاً همان چیزی است که Composer نصب می‌کند. تنها تفاوت،
لایهٔ autoload است.

---

## ۶. یافته‌های ثبت‌شده برای RC2

| # | یافته | اقدام پیشنهادی |
|---|---|---|
| F-G5-1 | `composer.lock` با `require-dev` هم‌خوان نیست (۷ پکیج) | `composer update --lock` روی ماشین دارای دسترسی |
| F-G5-2 | `vendor/composer/` تحویلی فقط ۱ فایل دارد | بازسازی vendor با Composer واقعی پیش از RC2 |
| F-G5-3 | `laravel/framework` با قید دقیق | تصمیم مالک (توصیه: نگه داشتن) |
| F-G5-4 | `composer.lock` بلوک `require` ندارد | نتیجهٔ ابزار تولید lock بوده؛ بررسی شود |

> **F-G5-2 جدی‌ترین است.** آرشیو RC1 با autoloader دست‌ساز کار می‌کند — boot
> و ۱۸۳ route اثباتشده — ولی autoloader دست‌ساز تضمین‌های Composer (classmap
> بهینه، `platform_check`، `installed.json`) را ندارد.

---

## ۷. آنچه برای رسیدن به PASS لازم است

G-5 فقط وقتی **PASS** می‌شود که روی ماشینی با اینترنت آزاد:

```bash
composer validate --strict --no-check-publish    # بدون خطای lock
composer install --no-dev --prefer-dist          # کامل، شامل دانلود و استخراج
composer check-platform-reqs --no-dev            # مستقیم از CLI
composer dump-autoload --optimize                # classmap بهینه
```

و سپس:

- [ ] `vendor/composer/` **۱۰ فایل** داشته باشد
- [ ] `installed.json` توسط Composer نوشته شده باشد
- [ ] boot با ۱۸۳ route
- [ ] PDF با همان ۳۳٬۳۱۳ بایت
- [ ] صفر خطای lock در `validate --strict`

**تا آن زمان: G-5 = PARTIAL.**

---

## ۸. بازتولید

```bash
# Composer از سورس (codeload در allowlist است)
curl -sSL -o /tmp/composer-src.zip \
  https://codeload.github.com/composer/composer/legacy.zip/2.7.7

# اجرا زیر php-wasm با spawn handler
node /tmp/php-cli-spawn.mjs /tmp/composer-src/*/bin/composer --version
```
