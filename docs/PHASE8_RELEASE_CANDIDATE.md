# بستهٔ انتشار — PHASE 8

> ## 🗂️ سند تاریخی — آرشیو این سند دیگر آرشیو تحویل نیست
>
> این سند **نامزد انتشار در HEAD `7cc49b8`** را ثبت می‌کند. هش و نام فایل
> داخلش برای آن آرشیو **درست** است و باید بماند؛ بازنویسی‌اش تاریخ را جعل
> می‌کند.
>
> **آرشیو تحویل فعلی:** `ViraCRM-v1.0.0-Release.zip` از commit `ebf5956`.
> مرجع هش آن: `dist/ViraCRM-v1.0.0-Release.zip.sha256` (نه این سند).
>
> خود آرشیو `7cc49b82fcfb` دیگر در `dist/` نیست و بازتولیدش هم ممکن نیست
> (چون مستندات بعدی تغییر کرده‌اند). **این سند سابقه است، نه دستورالعمل نصب.**

**تاریخ:** ۲۲ نوامبر ۲۰۲۶
**نسخه:** `1.0.0`
**HEAD:** `7cc49b8`
**حکم:** ✅ **RELEASE CANDIDATE — قابل تحویل** · ⛔ **PRODUCTION READY: NO**

---

## ۱. آنچه ساخته شد

| مورد | مقدار |
|---|---|
| فایل | `dist/viracrm-1.0.0-7cc49b82fcfb.zip` |
| **sha256** | `41670f8796cadf49f54d7fc6371f87931ef8bdf4db33d10d899440c8259e8619` |
| حجم | **۱۰۲٫۶ MB** |
| ردیف آرشیو | **۸٬۹۱۲** |
| فایل‌های منبع | ۷٬۹۰۶ |
| `vendor/` | **INCLUDED** (`--vendor`) |
| نشت از denylist | **۰** |
| تاریخ ساخت | `2026-12-09T00:42:01Z` |

---

## ۲. دو آرشیو، دو مخاطب

`tools/release/build-package.mjs` به‌طور پیش‌فرض `vendor/` را **حذف** می‌کند («ورودی ساخت، نه محصول»). هر دو ساخته و بررسی شدند:

| آرشیو | حجم | `vendor/` | برای چه کسی |
|---|---|---|---|
| پیش‌فرض | ۵۱٫۸ MB | ❌ | هاست با SSH و Composer |
| **`--vendor`** | **۱۰۲٫۶ MB** | ✅ | **هاست اشتراکی cPanel** |

> **این یافته، راهنمای نصب را تغییر داد.** نسخهٔ اول `CPANEL_INSTALLATION_GUIDE.md` می‌گفت «`vendor` در ZIP هست، `composer install` نزنید». بررسی واقعی آرشیو نشان داد `vendor/` **نیست**. سند اصلاح شد و حالا هر دو راه را با شرط انتخابشان توضیح می‌دهد.

**چرا `--vendor` پیش‌فرض نیست:** `vendor/` ساختهٔ Composer است و بازتولیدپذیری‌اش از `composer.lock` می‌آید، نه از یک کپی. سوزاندن ۵۰ MB در هر آرشیو، آن را از یک حلقهٔ ساخت حذف می‌کند. ولی برای هاست مشترک، عملی‌ترین راه است.

---

## ۳. آزمون «از صفر استخراج کن»

`tools/checks/zip-install-probe.mjs` آرشیو را در پوشه‌ای **بیرون از مخزن** باز می‌کند و برنامه را همان‌جا با همان CLI که هاست استفاده می‌کند بوت می‌کند.

**نتیجه: ۱۱ assertion، ۰ شکست — `ZIP INSTALL PROBE: PASS`**

| # | بررسی | نتیجه |
|---|---|---|
| T-ZIP-01 | ZIP خواندنی با تعداد ردیف مورد انتظار | ✅ |
| T-ZIP-02 | `.env` نیست، `.env.example` هست | ✅ |
| T-ZIP-03 | `vendor/` همراه است | ✅ |
| T-ZIP-04 | `public/build` همراه است | ✅ |
| T-ZIP-05 | مجوز فونت OFL همراه فونت‌هاست | ✅ |
| T-ZIP-06 | هیچ installer token / lock / install id | ✅ |
| T-ZIP-07 | برنامه **بوت می‌شود** از پوشهٔ استخراج‌شده | ✅ `basePath` تطبیق |
| **T-ZIP-07b** | **`install-check` داخل آرشیو اجرا می‌شود** | ✅ **۰ خط FAIL** |
| T-ZIP-08 | ۲۲ migration همه PHP قابل اجرا | ✅ |
| T-ZIP-09 | استراتژی بکاپ `mysql` و `mariadb` resolve می‌شود | ✅ `pgsql` رد |
| T-ZIP-10 | `.htaccess` رازها را می‌بندد و برنامه را سرو می‌کند | ✅ |

### چرا `T-ZIP-07b` تازه بود

بوت‌شدن، **نصب‌شدن** نیست. `T-ZIP-07` فقط می‌گوید autoloader کار می‌کند. `T-ZIP-07b` می‌پرسد آیا فرمانی که راهنمای نصب به فرد غیردخیل می‌گوید اجرا کند، **در آرشیو وجود دارد** و بررسی‌هایش از داخل درخت استخراج‌شده کار می‌کند.

این بررسی به‌خاطر شکافی اضافه شد که هنگام نوشتن راهنما پیدا شد (§۵).

---

## ۴. یک نقص واقعی که در آرشیو پیدا شد

آرشیو `--vendor` فایل `tools/dev/intl-stub.php` را حمل می‌کرد، و `vendor/composer/autoload_real.php` آن را با `require_once` **بی‌قید** بارگذاری می‌کرد:

```php
if (! class_exists('Normalizer', false)) {
    require_once __DIR__ . '/../../tools/dev/intl-stub.php';   // ← fatal اگر tools/ نباشد
}
```

اگر آرشیوی `vendor/` داشت ولی `tools/` را حذف کرده بود، هر درخواست با fatal می‌مرد — یک convenience مخصوص آزمون، نصب تولید را از کار می‌انداخت.

**اصلاح:** `is_file()` قبل از require. حالا نبودن stub بی‌خطر است (روی هاستی با `ext-intl` هرگز لازم نمی‌شود).

---

## ۵. شکاف `ext-zip` — یافتهٔ کنارِ نوشتن مستند

هنگام نوشتن راهنمای نصب **علیه** `vira:install-check`:

- `install-check` هرگز `ext-zip` را بررسی نمی‌کرد
- `BackupBuilder:114` و `XlsxWriter:77` هر دو `new ZipArchive()` **بی‌گارد**
- روی هاست بدون `zip`: اولین بکاپ و اولین خروجی Excel → **fatal**، بعد از نصب، روی سرور مالک

**اصلاح:** بررسی `Extension zip` به‌عنوان **FAIL سخت**، با پیام نام‌بردن از هر دو قابلیت. `install-check` از ۲۴ به **۲۵** بررسی رسید.

> این نمونهٔ خوبی است از اینکه چرا «مستند بنویس» یک کار مهندسی است: نوشتن برای فرد غیردخیل، کدی را رو کرد که ۱۰۸ سوئیت ندیده بودند.

---

## ۶. roster نهایی — ۱۰۸/۱۰۸

```
suites     108 total · 108 executed · 108 passed · 0 failed · 0 skipped
assertions 2522 reported by 101 suites · 2522 passed · 0 failed
           7 suites reported NO COUNT
isolation  shared database untouched (every pass)
REGRESSION SUITE PASSED
```

### حساب مستقل (PHASE 1)

از لاگ، با پارس خطوط `RUN` — نه از حافظه:

| مورد | مقدار |
|---|---|
| خطوط `RUN` پارس‌شده | **۱۰۸** |
| Σ totals | **۲٬۵۲۲** |
| Σ passed | **۲٬۵۲۲** |
| assertion شکست‌خورده | **۰** |
| سوئیت بدون شمارش | **۷** |
| تطبیق با خط خلاصهٔ runner | **YES** |

### بازبینی مستقل roster

`roster-integrity.mjs --run=/tmp/full-run9.log` → **۸/۸**

| بررسی | نتیجه |
|---|---|
| T-RI-04 | اجرا **دقیقاً** roster: ۱۰۸ id، هیچ کم، هیچ اضافه |
| T-RI-05 | هیچ سوئیتی skippable نیست؛ ۰ شکست |
| T-RI-06 | ۷ سوئیت بی‌شمارش **نام‌برده** شده؛ هیچ‌کدام ۰/۰ نیست |

---

## ۷. آنچه این بسته **اثبات نمی‌کند**

| ادعا | وضعیت |
|---|---|
| «روی MySQL نصب می‌شود» | ⛔ **G-2 BLOCKED** |
| «روی HTTPS کار می‌کند» | ⛔ **G-3 BLOCKED** |
| «روی cPanel نصب می‌شود» | ⛔ **G-6 BLOCKED** |
| «cron هر دقیقه اجرا می‌شود» | ⛔ **G-4 BLOCKED** |
| «`vendor/` این آرشیو از Composer است» | ⛔ **نه** — از GitHub zipball بازسازی شد (§۸) |
| «روی مرورگر مالک درست است» | ⚠️ PARTIAL — Chromium 158 فقط |
| «مالک پذیرفته است» | ⏳ امضا نشده |

---

## ۸. هشدار دربارهٔ `vendor/` این آرشیو

**مهم‌ترین هشدار این سند.**

`vendor/` این آرشیو با Composer ساخته **نشده**. این محیط Composer و Packagist ندارد، پس `tools/dev/restore-vendor.py` بسته‌ها را از URLهای `codeload.github.com` در `composer.lock` آورد و یک autoloader تولید کرد.

| تفاوت با Composer | پیامد |
|---|---|
| بدون `content-hash` | کسی نمی‌تواند ثابت کند این vendor با lock می‌خواند |
| بدون اسکریپت‌های Composer | — (این پروژه اسکریپت معنادار ندارد) |
| autoloader دست‌ساز | coverage کمتر از `--optimize-autoloader` |
| بدون بررسی امضا | همان چیزی که Composer هم نمی‌کند |

`composer-integrity` ۱۱/۱۱ می‌دهد و `composer-lock-fresh` OK است — یعنی **نسخه‌ها** با lock می‌خوانند. ولی این **همان** vendor تولیدی نیست.

> **توصیهٔ صریح:** برای نصب واقعی، آرشیو را **بدون** `--vendor` بگیرید و `composer install` را روی هاست (یا یک ماشین با Composer) اجرا کنید. `--vendor` راه نجات هاست مشترک است، نه بهترین راه.

---

## ۹. چکیدهٔ فایل‌ها

| فایل | نقش |
|---|---|
| `dist/*.zip` | آرشیو |
| `dist/*.zip.sha256` | checksum — `sha256sum -c` تأیید شد |
| `dist/*.manifest.json` | نسخه، HEAD، sha256، پیکربندی runtime |
| `docs/RELEASE_NOTES_1.0.0.md` | یادداشت انتشار |
| `docs/CPANEL_INSTALLATION_GUIDE.md` | نصب |
| `docs/SERVER_REQUIREMENTS.md` | نیازمندی‌ها |
| `docs/CRON_SETUP.md` | cron |
| `docs/BACKUP_RESTORE_GUIDE.md` | بکاپ |
| `docs/ROLLBACK_GUIDE.md` | بازگشت |
| `docs/PHASE6_BLOCKED_GATES_DISPOSITION.md` | دروازه‌ها |
| `docs/PHASE7_OWNER_ACCEPTANCE.md` | ۲۲ گام مالک |
| `docs/TEST_ENVIRONMENT_REBUILD.md` | بازسازی محیط آزمون |

---

## ۱۰. حکم

```
PRODUCTION CANDIDATE — OWNER ACCEPTANCE REQUIRED
PRODUCTION READY: NO
```

| پرسش | پاسخ |
|---|---|
| آیا آرشیو کامل و خودبسنده است؟ | **بله** — ۱۱/۱۱، از صفر بوت می‌شود |
| آیا roster سبز است؟ | **بله** — ۱۰۸/۱۰۸، ۲٬۵۲۲ assertion، ۰ شکست |
| آیا checksum درست است؟ | **بله** — `sha256sum -c` = OK |
| آیا روی محیط مقصد نصب شده؟ | **نه** — G-2/G-3/G-6 مسدودند |
| آیا مالک پذیرفته؟ | **نه** — امضا نشده |

**این یک release candidate صادقانه است:** کد آزمون‌شده، آرشیو خودبسنده، مستندات کامل، و سه دروازه که فقط روی محیط مقصد بسته می‌شوند.
