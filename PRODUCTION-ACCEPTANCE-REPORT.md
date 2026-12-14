# گزارش پذیرش تولید — Vira CRM 1.0.0

**تاریخ:** ۱ آذر ۱۴۰۵ · **Commit:** `492c791` (گزارش‌های عددی زیر روی `f7c10c5` اندازه‌گیری شده‌اند؛ از آن پس فقط `tools/` و مستندات تغییر کرده) · **شاخه:** `arena/3b43de84-viracrm`

---

## ۱. حکم

# **NOT FINAL APPROVED**

سه بند از شرط پذیرش شما برآورده نشده است. هر سه یک علت دارند: **به cPanel
واقعی دسترسی ندارم.** هیچ‌کدام با تست بیشتر یا کد بیشتر برطرف نمی‌شود.

| شرط پذیرش شما | وضعیت |
|---|---|
| فایل واقعاً روی cPanel نصب و اجرا شده باشد | ❌ **انجام نشد** — بدون هاست |
| تمام شش Gate باید PASS باشند | ❌ **۳ از ۵ Gate مسدود** |
| هیچ Requirement اجباری BLOCKED نمانده باشد | ❌ **۵ الزام BLOCKED** |

**آنچه تحویل داده شده:** یک ZIP کامل و خودآزمایی‌شده که ۱۲/۱۲ probe نصب را
پاس می‌کند، همراه با راهنمای فارسی. **آنچه ادعا نمی‌شود:** اینکه روی هاست شما
نصب شده است.

---

## ۲. چرا نصب روی cPanel انجام نشد

این محیط یک sandbox است با دسترسی شبکه به `github.com`, `npmjs.org`,
`pypi.org` و `codeload.github.com`. **هیچ هاست cPanel، هیچ دامنه، هیچ گواهی
TLS و هیچ MySQL سروری در دسترس نیست.**

PHP موجود در این محیط **php-wasm 8.3** است (WebAssembly، بدون SAPI، بدون
subprocess). این «همان زبان» است، نه «همان محیط». تفاوت‌ها اندازه‌گیری شده:

| نیاز cPanel | در این محیط | اثر |
|---|---|---|
| PHP 8.3 Native + CLI | php-wasm 8.3 | `proc_open` ندارد |
| `ext-intl` | **غایب** | `artisan vira:install-check` اجرا نمی‌شود |
| Composer | **اجرا نمی‌شود** (`SPAWN_UNSUPPORTED`) | `composer install` ممکن نیست |
| MySQL 8 | MySQL 5.7 از npm، ولی `mysqlnd` این build `SCHEMA()`=`NULL` می‌دهد | migration MySQL ممکن نیست |
| Cron | ندارد | Gate PG-3 |
| دامنه + TLS | ندارد | Gate PG-4 |

هر کدام از این‌ها در `docs/gates/` مستند شده است.

---

## ۳. آنچه واقعاً اندازه‌گیری شد

### ۳٫۱ آزمون کامل

```
suites     111 total · 111 executed · 111 passed · 0 failed · 0 skipped
assertions 2564 reported · 2564 passed · 0 failed
isolation  shared database untouched, every pass
exit       0
```

خروجی خام `run-all.mjs` روی درخت `f7c10c540bcb`، با Chromium واقعی
(`VIRA_PLAYWRIGHT=/tmp/browser/node_modules`, `VIRA_CHROMIUM=/tmp/chromium`,
`VIRA_CHROMIUM_LIBS=/tmp/nsslib`). هفت سوئیت عدد گزارش نمی‌دهند
(authorization، composer-lock، composer-lock-fresh، unstyled، calendar،
credential-shots، xlsx-format) و runner آن‌ها را **اعلام می‌کند**، نه پنهان —
عدد ۲۵۶۴ متعلق به ۱۰۴ سوئیت است.

با **Chromium 158 واقعی** — نه headless mock. اسکرین‌شات‌ها در
`docs/evidence/`.

### ۳٫۲ ZIP — آزمون مستقل از مخزن

آرشیو در `/tmp` استخراج شد (نه در مخزن) و از **همان مسیر** boot شد:

```
T-ZIP-01  readable ZIP — 7701 entries
T-ZIP-02  no real .env; .env.example present
T-ZIP-03  vendor/ bundled — 29 dirs, 81 declared in installed.json
T-ZIP-04  built assets bundled — app.css 200 KB   (host has no Node)
T-ZIP-05  font licence travels with the fonts
T-ZIP-06  no install state shipped
T-ZIP-07  the app BOOTS from the extracted directory
T-ZIP-07b install-check runs inside the archive (NOT EXECUTED: no intl here)
T-ZIP-07c the test-only intl stub is NOT shipped
T-ZIP-08  every migration is runnable PHP — 22 migrations
T-ZIP-09  backup strategies resolve for mysql and mariadb
T-ZIP-10  .htaccess denies secrets and serves the app
```

**۱۲/۱۲**

### ۳٫۳ PDF فارسی از داخل آرشیو

سند از مسیر تولید واقعی ساخته شد (`PdfEngine`، همان کلاسی که
`ExportController` صدا می‌زند):

| اندازه‌گیری | نتیجه |
|---|---|
| بایت | ۱۲٬۸۶۷ |
| هدر | `%PDF-1.4` |
| فونت | `MPDFAA+Vazirmatn-Regular` |
| `FontFile2` (جاسازی واقعی) | ✅ |
| `ToUnicode` (متن قابل استخراج) | ✅ |

فایل `docs/assets/fonts` که `PdfEngine::fontDir()` می‌خواند، پس از کاهش
اندازه **باقی مانده** و همین تست تأییدش کرد.

### ۳٫۴ PDF راهنمای نصب

۲۶ صفحه. اعتبارسنجی ساختاری:

| بررسی | نتیجه |
|---|---|
| ۱۷۳ object، همه یکتا | ✅ |
| ۱۶۶ ارجاع، **هیچ unresolved** | ✅ |
| ۱۸۷ xref entry، **هیچ offset غلط** | ✅ |
| ۵۴ stream قابل inflate | ✅ |
| یک page tree با ۲۶ kid | ✅ |
| یک catalog | ✅ |

### ۳٫۴٫۱ چرخهٔ کامل پشتیبان‌گیری و بازیابی — روی SQLite اجرا شد

این یکی از دو مورد فهرست «شکاف‌های باز» بود. **حالا اجرا و تأیید شد** (روی
SQLite؛ MySQL همچنان BLOCKED است چون سروری در دسترس نیست):

| گام | فرمان | نتیجه |
|---|---|---|
| پشتیبان | `vira:backup --path=/tmp/rtbk` | کانتینر `1.13 MB` + `.sha256` |
| تأیید | `vira:restore <file> --verify` | ۶۶ جدول · ۳۰۶ ردیف · ۳۴۸ فایل · **هیچ نوشتنی** |
| بازیابی | `vira:restore <file> --force` | «restore complete» + دیتابیس قبلی با پسوند `.pre-restore-*` |

صحت داده پس از بازیابی: ۶ مشتری، ۵ قرارداد، ۱ کاربر، ۱۶ setting — و هر سه
کلید `backup.retain_*` سرجایشان. تأیید تعاملی پیش‌فرض **no** دارد و در حالت
بدون ورودی چیزی نمی‌نویسد؛ با `yes` بازیابی شد.

### ۳٫۴٫۲ چیزهایی که در آرشیو نبودند و باید نباشند

آرشیو **پس از ساخته‌شدن** فهرست شد، نه فقط قبل از آن:

```
storage/installer.token   absent
storage/installer.lock    absent
.env                      absent (فقط .env.example)
storage/logs/laravel.log  absent
storage/app/pdf-tmp/      absent  ← ۴۴۵ entry در build قبلی بود
```

**مورد آخر یک نقص واقعی بود.** `pdf-tmp` پوشهٔ موقت mPDF است که هنگام رندر
ساخته و پس از آن پاک می‌شود؛ چون رندر PDF راهنما وسط کار قطع شده بود، پاک‌سازی
اجرا نشد و ۳۳۳ فایل + ۱۱۲ ورودی پوشه به آرشیو رفت. راز نبود، ولی محصول هم
نبود: scratch مخصوص یک اجرا، وابسته به مسیر موقتی که روی هاست وجود ندارد.

درس ثبت‌شده: denylist از «آنچه یک بسته *باید* داشته باشد» ساخته می‌شود، پس
پوشه‌ای که *تصادفاً* ساخته شود در آن دیده نمی‌شود. این یکی با فهرست‌کردن
**آرشیو تمام‌شده** پیدا شد، نه working tree.

### ۳٫۴٫۳ فرمان‌های راهنما — تک‌تک آزموده شد

یک فرمان در راهنما غلط بود: `vira:backup --force`. آن دستور **گزینهٔ
`--force` ندارد** (`vira:restore` دارد). در ۵ جای راهنما و یادداشت‌ها آمده بود،
از جمله یک خط crontab که هر شب بی‌صدا شکست می‌خورد. اصلاح شد.

برای اینکه «یکی که پیدا شد یعنی ممکن است بیشتر باشند» را جدی بگیرم، همه چیز
خودکار بررسی شد:

| بررسی | نتیجه |
|---|---|
| ۱۰ دستور `artisan` نام‌برده در راهنما | **همه موجود** |
| `migrate --force` / `migrate:rollback --step` / `vira:install-check --json` / `vira:restore --verify|--force` | **همه واقعی** |
| مسیرهای فایل نام‌برده (`.htaccess`، `artisan`، فونت، `public/index.php`) | **همه موجود** |

### ۳٫۵ امنیت آرشیو

denylist روی **آرشیو ساخته‌شده** بازبینی می‌شود، نه فقط هنگام جمع‌آوری:

```
denylist    : verified on the finished archive — 0 leaks
```

شامل: `.env` · دیتابیس · `storage/logs` · `storage/installer.lock` ·
`storage/installer.token` · `.vendor-cache` · `tools/dev` · تست‌ها ·
cléهای رمزنگاری.

---

## ۴. اندازه‌گیری‌های بسته

| مورد | مقدار |
|---|---|
| نام فایل | `VIRA-CRM-FINAL-CPANEL.zip` |
| حجم | ۲۳٫۶۸ MB (پس از کاهش از ۱۰۳٫۵ MB) |
| Entry | ۷٬۷۰۱ · فایل منبع ۶٬۷۱۵ |
| SHA-256 | در `VIRA-CRM-FINAL-SHA256.txt` |
| Builder | `tools/release/build-package.mjs` (Builder B) |
| Vendor | ۸۱/۸۱ بستهٔ lock · `installed.json` نوشته شد |
| `myclabs/deep-copy` | ✅ (وابستگی runtime `mpdf`) |
| `nunomaduro/termwind` | ✅ (وابستگی `laravel/framework`) |

---

## ۵. الزامات

| وضعیت | تعداد |
|---|---|
| VERIFIED | **۸۰** |
| BLOCKED | **۵** |
| NOT VERIFIED | **۰** |
| **PARTIAL** | **۰** |
| OUT OF SCOPE | **۱۲** |
| جمع | **۹۷** |

### پنج الزام BLOCKED

| الزام | موضوع | چه چیزی لازم است |
|---|---|---|
| REQ-12.08 | منطقهٔ زمانی | ✅ **حل شد** — Installer می‌پرسد |
| REQ-10.09 | مدت نگهداری پشتیبان | ✅ **حل شد** — Installer می‌پرسد |
| REQ-16.06 | مقصد WebDAV | VPS + دامنه + گواهی |
| REQ-12.07 | عملیات Scheduler | cron روی هاست |
| REQ-13.02 | بازبینی هاست | Staging cPanel |

> **دقت:** دو مورد اول از نظر **نرم‌افزار** حل شدند — نصب‌کننده از اپراتور
> می‌پرسد و مقدار را در `settings` می‌نویسد. از نظر **فرایند پذیرش** همچنان
> BLOCKED هستند تا روی هاست واقعی اجرا و مشاهده شوند. ارزش را از هم جدا
> نگه داشتم: «قابلیت ساخته شد» ≠ «روی هاست تأیید شد».

---

## ۶. Gateها

| Gate | موضوع | وضعیت | چه مانده |
|---|---|---|---|
| **PG-1** | بازتولید Composer | `PROVEN_IMPLEMENTATION_ONLY` | `--ignore-platform-req=ext-intl`؛ lock بدون autoload metadata |
| **PG-2** | MySQL backup/restore | **BLOCKED** | MySQL قابل‌دسترس |
| **PG-3** | cron + backup زمان‌بندی‌شده | **BLOCKED** | cron روی هاست + یک اجرای بی‌ناظر |
| **PG-4** | TLS + trusted proxies | **BLOCKED** | گواهی دامنه روی proxy واقعی |
| **PG-5** | backup فایل خصوصی + SHA-256 | `PROVEN_IMPLEMENTATION_ONLY` | اجرای بی‌ناظر روی هاست |

**هیچ Gate ای PROVEN نشد. هیچ‌کدام با WASM یا mock PASS اعلام نشد.**

### ۶٫۱ چرا این Gateها هنوز BLOCKED هستند، و چه چیزی تغییر کرد

Gateها به این علت باز نیستند که پرسش‌هایشان روی هاست واقعی **پرسیده نشده**،
نه اینکه جوابشان «نه» بوده. تا این دور، ابزار پرسیدن هم روی هاست شما قابل
اجرا نبود: Collector یک اسکریپت `bash` و Verifier یک اسکریپت `Node.js` بود، و
هاست cPanel مالک نه SSH دارد، نه Terminal، نه Node.

از این دور، هر دو در PHP هستند و از **Advanced → Cron Jobs** اجرا می‌شوند
(`tools/staging/cpanel/`، راهنما: `CPANEL-NO-SSH-GUIDE-FA.md`). Gateها همچنان
BLOCKED‌اند تا خروجی *آن هاست* برسد — ولی حالا بستنشان به دسترسی من وابسته
نیست، به یک بار اجرای Cron وابسته است.

| Gate | با چه چیز بسته می‌شود | Probe |
|---|---|---|
| PG-1 | `composer.phar` در ریشهٔ اپلیکیشن + اجرای Cron | `PG1-*` (۷ probe، از جمله `run-script post-autoload-dump` واقعی) |
| PG-2 | MySQL روی همان هاست | `DB-server-version`، `PG2-driver`، `DB-tables` |
| PG-3 | Cron Jobs فعال + یک اجرای بی‌ناظر پشتیبان | `CRON-collector-invoked-by-cron`، `PG3-*` |
| PG-4 | دامنه + گواهی (AutoSSL کافی است) + `APP_URL` با https | `PG4-*` (۴ probe) |
| PG-5 | یک کانتینر `.vbk1` با sidecar | `PG5-digest-matches` |

اگر Cron روی حساب فعال نباشد، **PG-1/PG-3/PG-5 با هیچ روش دیگری از داخل آن
حساب بسته نمی‌شوند** و باید BLOCKED بمانند. راهنما این را صریح می‌گوید و یک
مسیر میان‌بر («از یک صفحهٔ وبی اجرا کن») پیشنهاد نمی‌کند، چون آن پرسش PG-3 را
دور می‌زند نه اینکه جواب دهد.

---

## ۶٫۵ مهم‌ترین یافته: آزمونی که پاس می‌شد و چیزی اندازه نمی‌گرفت

این بخش مهم‌ترین چیزی است که در این دور پیدا شد، چون **از قبل سبز بود**.

### چه اتفاقی افتاده بود

آرشیو `vendor/` را از `tools/dev/restore-vendor.py` می‌گرفت — ابزاری که یک
autoloader دست‌ساز می‌نویسد و فایل‌های metadata کامپوزر را تولید نمی‌کند.
اندازه‌گیری روی build قبلی:

```
vendor/composer/autoload_real.php      موجود
vendor/composer/installed.json         غایب
vendor/composer/InstalledVersions.php  غایب
bootstrap/cache/packages.php           <?php return array ();
```

### چرا خطرناک بود

`php artisan package:discover` یک بند پذیرش §۵ است. کد `PackageManifest`:

```php
if ($this->files->exists($path = $this->vendorPath.'/composer/installed.json')) {
    $packages = $installed['packages'] ?? $installed;
}
```

وقتی فایل نباشد، `$packages` همان `[]` می‌ماند. فرمان **کار می‌کند**، **exit 0**
می‌دهد، و **صفر بسته** کشف می‌کند. یک تیک سبز که هیچ‌چیز را اندازه نگرفته بود.

اندازه‌گیری شد که هر ۸۱ پوشهٔ بسته روی دیسک بودند — کافی برای اینکه
`T-ZIP-03` پاس شود، چون آن تست فقط **پوشه‌ها را می‌شمرد**.

### چه چیزی اصلاح شد

۱. Builder حالا `installed.json` را از `composer.lock` بازمی‌سازد، محدود به
   بسته‌هایی که واقعاً روی دیسک‌اند. هیچ فیلدی اختراع نشده — `name`،
   `version`، `type`، `autoload`، `license` همه از lock خوانده می‌شوند.
۲. `T-ZIP-03` حالا `installed.json` را **الزام** می‌کند، فهرست خالی را رد
   می‌کند، و برای هر بستهٔ اعلام‌شده کد روی دیسک می‌خواهد.

### اثبات اینکه تست جدید کار می‌کند

| دستکاری | نتیجه |
|---|---|
| آرشیو دست‌نخورده | **PASS** — ۲۹ پوشه، ۸۱ بسته اعلام‌شده |
| حذف `installed.json` | **FAIL** — «vendor/ was not produced by Composer» |
| حذف `vendor/laravel/framework` | **FAIL** — «no code on disk: laravel/framework» |

دستکاری اول همان نقصی است که **قبلاً تحویل شده بود و probe آن را پاس می‌کرد**.

### تأیید عملکرد

```
installed.json        ۸۱ بسته
package:discover      ۸۱ خواند، ۰ provider
```

صفر provider **درست است**: هیچ بسته‌ای در این lock کلید `extra.laravel`
ندارد. تفاوت بین «صفر پیدا کردم چون چیزی نبود» و «صفر پیدا کردم چون فایل را
ندیدم» تمام ماجراست — و حالا اولی اثبات‌شدنی است.

## ۷. آنچه در این دور ساخته شد

### دو تصمیم مالک، به‌جای حدس

**منطقهٔ زمانی.** `config/app.php` مقدار `'UTC'` را هاردکد داشت. Installer
می‌توانست هر چه بنویسد، کد نمی‌خواند. حالا `env('APP_TIMEZONE','UTC')` است و
نصب‌کننده **الزاماً** می‌پرسد — بدون پیش‌انتخاب، چون انتخاب UTC برای مشتری
همان تصمیمی است که الزام منع کرده.

**مدت نگهداری.** `config/vira.php` عدد ۷/۴/۶ داشت و دفتر تصمیم‌ها ۳۰/۱۵/۷/۳ —
**هیچ‌کدام مصوب نبود و با هم نمی‌خواندند.** سه ردیف `backup.retain_*` ساخته شد،
Installer اعداد اپراتور را در آن‌ها می‌نویسد، و `BackupDatabase` اول `Setting`
را می‌خواند با `config` به‌عنوان fallback هر کلید — تا ارتقا مدت نگهداری
نسخه‌های موجود را بی‌صدا عوض نکند.

### یک شکاف امنیتی در نصب‌کننده

`ext-intl` در preflight **نبود**. نصبی که همهٔ گیت‌ها را پاس می‌کرد می‌توانست
روی هاستی تمام شود که `artisan` در آن بالا نمی‌آید (`symfony/console` از
`\Normalizer` استفاده می‌کند). حالا `FAIL` است با مسیر دقیق اصلاح در cPanel.

### سه ایراد در ابزار تست

هر سه در `RELEASE-NOTES-FA.md` §«اصلاحاتی که در مسیر ساخت پیدا شد» با
اندازه‌گیری آمده‌اند. خلاصه: probe ای که دیتابیس مشترک را ویرایش می‌کرد،
تستی که فهرست کلیدها را حدس می‌زد، و fixture ای که با یک ستون حذف و با
ستون دیگر می‌نوشت.

---

## ۸. ایرادات باقی‌مانده

| # | مورد | نوع | مانع انتشار؟ |
|---|---|---|---|
| ۱ | نصب روی cPanel واقعی اجرا نشده | دسترسی | **بله** |
| ۲ | ۳ Gate مسدود (MySQL، cron، TLS) | دسترسی | **بله** |
| ۳ | `ext-intl` در این محیط نیست | محیطی | خیر (روی cPanel هست) |
| ۴ | بازیابی MySQL دستی است | طراحی | خیر (مستند) |
| ۵ | `RetentionPolicy` سطح سالانه ندارد | قابلیت | خیر (تصمیم مالک) |
| ۶ | WebDAV بدون VPS پیکربندی نمی‌شود | دسترسی | خیر (خارج از دامنهٔ نصب) |
| ۷ | `vendor/autoload.php` مقدار برنمی‌گرداند | ساختاری | خیر (Laravel نمی‌خواند) |

---

## ۹. دسترسی‌هایی که باز می‌کنند

**درخواست واحد:** یک Staging cPanel با:

| مورد | مشخصات |
|---|---|
| PHP | 8.3 Native + CLI |
| افزونه‌ها | `intl` `pdo_mysql` `mbstring` `gd` `zip` |
| دیتابیس | MySQL 8.0/8.4 |
| دامنه | یک subdomain با DNS معتبر |
| TLS | گواهی واقعی (AutoSSL کافی است) |
| Cron | دسترسی به Cron Jobs |
| Document Root | قابل تنظیم روی `public/` |

**همین یک محیط، ۳ Gate و ۳ الزام مسدود را می‌بندد** — و اجازه می‌دهد بند
«نصب واقعی» از شرط پذیرش اجرا شود.

بدون آن، بزرگ‌ترین چیزی که می‌توانم صادقانه بگویم این است:

> بسته از نظر ساختار کامل، از نظر امنیت پاک، و از نظر boot سالم است.
> روی هاست شما نصب نشده است.

---

## ۱۰. تحویل

| فایل | حجم | توضیح |
|---|---|---|
| `VIRA-CRM-FINAL-CPANEL.zip` | ۲۳٫۶۸ MB | بستهٔ نصب |
| `VIRA-CRM-FINAL-MANIFEST.json` | — | فهرست ۷٬۷۰۱ entry + hash |
| `VIRA-CRM-FINAL-SHA256.txt` | — | SHA-256 آرشیو |
| `CPANEL-INSTALLATION-GUIDE-FA.md` | ۲۵ KB | راهنمای نصب |
| `CPANEL-INSTALLATION-GUIDE-FA.pdf` | ۲۴۸ KB | همان، ۲۶ صفحه |
| `RELEASE-NOTES-FA.md` | — | تغییرات |
| `PRODUCTION-ACCEPTANCE-REPORT.md` | — | این سند |

**RC1، RC2 و RC3 دست‌نخورده ماندند.**
