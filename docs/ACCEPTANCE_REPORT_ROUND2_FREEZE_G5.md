# گزارش پذیرش — دور ۲: Freeze و G-5

**تاریخ:** ۲۰۲۶-۱۱-۲۲
**Branch:** `arena/3b43de84-viracrm` · **Commit:** `3cfe87a`

---

## حکم

> ## ⛔ NOT PRODUCTION READY
>
> **مجوز Production صادر نمی‌شود.**
> G-2 · G-3 · G-6 همچنان **BLOCKED**. G-5 همچنان **PARTIAL** (هرچند بسیار
> پیشرفت کرد). **RC1 منجمد است و تغییر نکرده.**

---

## ۱. Commit و Branch

| مورد | مقدار |
|---|---|
| Branch | `arena/3b43de84-viracrm` |
| Commit پایه (این گزارش روی آن نوشته شد) | `3cfe87a` |
| Commitهای بعدی | این دور یک commit جدید با اسناد و گاردها |
| Working tree | پاک پس از commit |

---

## ۲. Hash کامل Release فعلی

```
sha256  40e1355257e54326795431d4d53b9fb1d35f091189fec9d06b643e93b5326b01
bytes   107,341,640
entries 8,858  (7,858 فایل + 1,000 پوشه)
بازشده  181,228,313 B
mtime   2026-12-10T18:14:06.909Z
ساخت    2026-12-10T18:13:59.225Z · commit 68633f8
```

---

## ۳. وضعیت Freeze

**✅ FROZEN — و اکنون با گارد اجرایی، نه فقط یک یادداشت.**

| اقدام | نتیجه |
|---|---|
| `docs/RELEASE_FREEZE_RC1.json` | ثبت رسمی با ۱۳ فیلد اندازه‌گیری‌شده |
| `tools/checks/release-freeze.mjs` | ابزار تأیید با ۶ بررسی |
| اجرای فعلی | **۶/۶ PASS** |
| آزمون دست‌کاری | بایت اضافه شد ⇒ **۳ FAIL** (size/sha/mtime) ✅ |
| بازیابی | بازگردانده شد ⇒ **۶/۶ PASS** ✅ |
| `cmp` با نسخهٔ تکراری | **byte-identical** ✅ |

**چرا این مهم بود:** `dist/` در `.gitignore` است. Git نمی‌تواند تغییر آرشیو
را ببیند. یک «فریز» که فقط در یک سند نوشته شده باشد، فریز نیست.

**هر تغییر بعدی = RC2 با هش جدید.**

---

## ۴. نتیجه Composer واقعی

**Composer 2.7.7 واقعاً اجرا شد** — نخستین بار در این پروژه.

| گام | ابزار | نتیجه |
|---|---|---|
| `validate` | **Composer** | ✅ valid، **ولی ۷ خطای lock** |
| `install` (resolve) | **Composer** | ✅ ۸۱/۸۱، «Verifying lock file contents can be installed» |
| دانلود آرشیو | curl (نه Composer) | ⚠️ ۸۱/۸۱، sha256 تأییدشده |
| استخراج | `unzip` (نه Composer) | ⚠️ **OOM در wasm**، در Node انجام شد |
| `installed.json` | اسکریپت (نه Composer) | ⚠️ |
| **autoloader** | **Composer** | ✅ `ComposerAutoloaderInit84d94cf…` |
| **بارگذاری** | **`Composer\Autoload\ClassLoader`** | ✅ ۷۹ پیشوند، ۳۲ فایل |
| **boot** | Laravel روی آن | ✅ **۱۸۳ route**، v12.40.0 |
| **PDF** | mPDF روی آن | ✅ **۳۳٬۳۱۳ B** — برابر درخت تحویلی |
| `check-platform-reqs` | Composer API | ✅ **۱۱۰ قید، ۰ شکست** |
| **مقایسه درخت** | — | ✅ **۸۱/۸۱ پکیج فایل‌به‌فایل یکسان** |

**یافتهٔ واقعی:** `composer.json` هفت `require-dev` دارد، `composer.lock`
صفر `packages-dev`. نصب Production بی‌اثر است، ولی `composer install` بدون
`--no-dev` شکست می‌خورد.

**یافتهٔ دوم:** `vendor/composer/` تحویلی فقط **۱ فایل از ۱۰** را دارد.

**حکم G-5:** ⚠️ **PARTIAL** — چون دانلود و استخراج بخشی از `composer install`
است و آن‌ها با ابزار دیگر انجام شدند. طبق قاعده، معادل اعلام نمی‌شود.

**۸۱ پکیج معتبر و ۶٬۰۶۱ فایل یکسان، معادل Composer Install موفق اعلام نشد.**

---

## ۵. نتیجه MySQL واقعی

**⛔ BLOCKED — هیچ تغییری نکرد.**

```
FAIL  connect   could not connect: SQLSTATE[HY000] [2006] MySQL server has gone away
No verdict can be given for any area. Item stays BLOCKED.
```

harness اکنون **۲۳ بررسی** دارد (دو بررسی در دور قبل اضافه شد:
`upgrade-migration` و `app-crud`). همه آماده‌اند، هیچ‌کدام اجرا نشد.

**۸ مسیر تهیهٔ سرور قبلاً رد شد** (apt، docker، npm، pypi، MariaDB 5.5.46…).

---

## ۶. نتیجه TLS واقعی

**⛔ BLOCKED — هیچ تغییری نکرد.** نه دامنه، نه گواهی.

شش بند تعریف‌شده (`ACCEPTANCE_PROCEDURE_G3_TLS.md`): DNS · Handshake ·
Chain · SNI · Redirect · Renewal. **هیچ‌کدام اجرا نشد.**

آنچه اثبات شده فقط **رفتار برنامه** زیر TLS است (TLS-C)، نه **زیرساخت**.

---

## ۷. نتیجه نصب cPanel

**⛔ BLOCKED — هیچ تغییری نکرد.** ۱۴ بند آماده، صفر اجرا.

**در این دور یک تصحیح مستندسازی انجام شد** (بند ۶ بریف شما): سه مرجع به
مسیر غلط `install.lock` اصلاح شد: <!-- installer-lock-note -->

| فایل | خط | قبل | بعد |
|---|---|---|---|
| `docs/STAGING_ACCEPTANCE_REPORT.md` | ۹۴ | `install.lock` | `storage/installer.lock` | <!-- installer-lock-note -->
| `docs/STAGING_ACCEPTANCE_REPORT.md` | ۴۲۷ | `install.lock` | `storage/installer.lock` | <!-- installer-lock-note -->
| `docs/phase-1/18-environment-configuration.md` | ۱۶۸ | `install.lock` | `storage/installer.lock` | <!-- installer-lock-note -->

و **یک گارد** اضافه شد تا تکرار نشود: `T-DOC-installer-lock-path` در
`tools/checks/docs-integrity.mjs`. مسیر درست را از خودِ `Installer::LOCK`
می‌خواند، نه از یک رشتهٔ hard-code.

| آزمون گارد | نتیجه |
|---|---|
| وضعیت فعلی | ✅ PASS — «every reference names installer.lock» |
| تزریق مسیر غلط در یک سند | ✅ **FAIL** تشخیص داد |
| پاک کردن تزریق | ✅ PASS دوباره |

---

## ۸. وضعیت Backup/Restore

**✅ PASS — بدون تغییر از دور قبل.**

| سنجه | نتیجه |
|---|---|
| جداول | ۶۶/۶۶ row-count match |
| ردیف‌ها | ۲۹۸/۲۹۸ |
| فایل‌ها | ۲۷/۲۷ hash در **دو سمت** |
| رمزنگاری | صفر plaintext · tamper ✗ · کلید غلط ✗ |
| Restore بدون DB اصلی | ✅ منبع فیزیکاً حذف شد، موفق |
| منبع دست‌نخورده | ✅ صفر ردیف `restore` |

**دامنه:** SQLite. **روی MySQL: NOT TESTED** (منتظر G-2).

---

## ۹. تصمیم پیشنهادی درباره فونت‌های mPDF

**پیشنهاد: حذف در RC2، نه در RC1.**

**شاهد — ۱۸ سند، سه مجموعه، همه از کد واقعی:**

| آزمون | نتیجه |
|---|---|
| ۶ خط نوشتاری (فارسی/عربی/لاتین/مختلط/ارقام/نشانه) | حجم **بایت‌یکسان** با/بدون فونت‌ها |
| ۳ سند واقعی (قرارداد، فیش، پروژه) | همان دو فونت، تفاوت فقط تاریخ |
| ۹ خط که **وزیرمتن پوشش نمی‌دهد** (چینی، تایلندی، عبری، هندی…) | **۹/۹ یکسان** — `autoScriptToLang` هیچ fallback نیاورد |
| **هرگز فونت استوک embed شد؟** | **۰ از ۱۸** |

**ولی حذف نمی‌شود، به سه دلیل:**

1. **`CredentialPdf` اجرا نشد** (دادهٔ نمونه credential ندارد) — NOT TESTED
2. آزمون یک سند را نشان می‌دهد، محصول ۵ نوع سند و ۴ قالب دارد
3. **RC1 منجمد است** — حذف یعنی آرشیو جدید

**نکتهٔ مهم:** محصول امروز خطوط غیرفارسی را هم درست رندر نمی‌کند (با یا
بدون فونت‌ها). حذف، رفتاری را که وجود ندارد از بین نمی‌برد.

**تصمیم نهایی مالک است** — شش شرط لازم در `docs/MPDF_FONT_UTILISATION_REPORT.md` §۶.
صرفه‌جویی تخمینی: **~۵۰ MB** در آرشیو فشرده.

---

## ۱۰. فهرست موارد باقی‌مانده

| # | مورد | مسدودکننده | نیاز |
|---|---|---|---|
| ۱ | **G-2** MySQL 8 | ۸ مسیر رد شد | MySQL 8.0.x/8.4.x + DB `_vira_mysql_probe_*` |
| ۲ | **G-3** TLS | بدون دامنه | دامنهٔ Staging + گواهی واقعی |
| ۳ | **G-6** cPanel | بدون دسترسی | حساب cPanel + SSH + PHP 8.2/8.3 |
| ۴ | **G-5** Composer کامل | استخراج OOM در wasm | ماشین با packagist + PHP بومی |
| ۵ | **F-G5-1** lock با require-dev ناهم‌خوان | — | `composer update --lock` |
| ۶ | **F-G5-2** `vendor/composer/` یک‌فایلی | — | بازسازی vendor پیش از RC2 |
| ۷ | **فونت‌ها** | تصمیم مالک | تست `CredentialPdf` + تصمیم |
| ۸ | **`installer.lock`** بازگشایی | تست Staging | حذف قفل و مشاهدهٔ رفتار |
| ۹ | **۸ pointer آویزان** در ۲۱ سند | تصمیم محتوا | رفع یا پذیرش |
| ۱۰ | **Backup/Restore روی MySQL** | منتظر G-2 | — |

---

## ۱۱. قواعد رعایت‌شده

| قاعده | رعایت |
|---|---|
| آرشیو بازسازی نشد | ✅ sha و mtime دست‌نخورده، `cmp` تأیید |
| هیچ Gate مسدود با Mock PASS نشد | ✅ G-2/G-3/G-6 BLOCKED · G-5 PARTIAL |
| ۸۱ پکیج ≠ Composer Install موفق | ✅ صریحاً در §۴ |
| فونت‌ها حذف نشدند | ✅ ۸۲ فایل سر جایشان |
| `.env` بازنویسی نشد | ✅ |
| Storage حذف نشد | ✅ |
| هیچ داده واقعی مشتری | ✅ فقط دادهٔ نمونهٔ بازیابی‌شده |
| تغییر کد فقط برای نقص اثبات‌شده | ✅ ۳ تصحیح مسیر + ۲ گارد |
| بدون شاهد، بدون ادعا | ✅ هر عدد از اجرا |

---

## ۱۲. جمع‌بندی

**این دور چه چیزی را تغییر داد:**

نخستین بار **Composer واقعی** اجرا شد. نتیجه: درخت vendor تحویلی
**فایل‌به‌فایل** با آنچه Composer نصب می‌کند یکسان است (۸۱/۸۱)، روی آن
boot می‌شود (۱۸۳ route) و PDF تولید می‌کند (۳۳٬۳۱۳ B). **این اطمینان واقعی
می‌دهد.** ولی G-5 PARTIAL می‌ماند، چون `composer install` به‌تمام‌معنا اجرا نشد.

Release اکنون **فریز شده با گارد اجرایی** است، نه با یک یادداشت.

**آنچه تغییر نکرد:** G-2، G-3، G-6 همچنان BLOCKED — چون محیط ندارند.
**حکم: NOT PRODUCTION READY.**
