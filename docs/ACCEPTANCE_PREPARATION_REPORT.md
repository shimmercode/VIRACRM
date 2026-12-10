# گزارش آمادگی پذیرش Production

**تاریخ:** ۲۰۲۶-۱۲-۱۰ · **branch:** `arena/3b43de84-viracrm` · **HEAD:** `2063f89`
**آرشیو منجمد:** `dist/ViraCRM-v1.0.0-Release.zip`
`sha256 = 40e1355257e54326795431d4d53b9fb1d35f091189fec9d06b643e93b5326b01`

> # حکم نهایی
>
> ## ⛔ NOT PRODUCTION READY
>
> **مجوز Production صادر نمی‌شود.**
> G-2 (MySQL)، G-3 (TLS)، G-6 (cPanel) هیچ‌کدام اجرا نشده‌اند.
> این گزارش **آمادگی** است، نه پذیرش.

---

## ۱. جدول وضعیت — هر Gate با شاهد

| Gate | موضوع | وضعیت | شاهد |
|---|---|---|---|
| **G-1** | Build و یکپارچگی آرشیو | ✅ **PASS** | ۸۸۵۸ entry · sha ۶۴ کاراکتری · sidecar ✓ · byte-identical با build قبلی |
| **G-2** | MySQL 8 واقعی | ⛔ **BLOCKED** | هیچ سرور MySQL در محیط نیست؛ ۸ مسیر امتحان و رد شد |
| **G-3** | DNS/HTTPS/TLS | ⛔ **BLOCKED** | دامنه و گواهی واقعی ندارد؛ برنامه اثبات شد، زیرساخت نه |
| **G-4** | Backup/Restore | ✅ **PASS** | ۶۶ جدول · ۲۷ فایل · ۲۷/۲۷ hash · tamper ✓ · source-absent ✓ |
| **G-5** | Composer/Build مستقل | ⚠️ **PARTIAL** | محتوا ۸۱/۸۱ اثبات شد؛ `composer install` اجرا نشد |
| **G-6** | cPanel | ⛔ **BLOCKED** | هیچ دسترسی cPanel نیست |

**پنج Gate از شش، مسدود یا جزئی. این تصویر واقعی است.**

---

## ۲. بند ۱ — تثبیت Release در `68633f8`

| ادعا | نتیجه | شاهد |
|---|---|---|
| branch درست | ✅ | `arena/3b43de84-viracrm` |
| working tree پاک | ✅ | ۰ tracked · ۰ untracked (قبل از اسناد این دور) |
| push | ✅ | `68633f8` = `origin/…` |
| sha چک ۶۴ کاراکتری | ✅ | `40e1355257e54326795431d4d53b9fb1d35f091189fec9d06b643e93b5326b01` |
| تطابق با فایل تحویلی | ✅ | `sha256sum -c` → OK |
| اندازه | ✅ | ۱۰۷٬۳۴۱٬۶۴۰ بایت |
| entries | ✅ | ۸٬۸۵۸ |
| زمان ساخت | ✅ | `2026-12-10T18:13:59.225Z` |
| اعتبار builder A | ✅ | ۷٬۸۶۸ entry · ۰ مسیر build · bootable |
| اعتبار builder B | ✅ | ۷٬۸۷۶ entry (پس از fix) · ۰ مسیر build |
| **آرشیو بازسازی شد؟** | **❌ خیر** | طبق قاعدهٔ شما، دست‌نخورده ماند |

**نکتهٔ باقی‌مانده:** آرشیو همچنان `.vendor-cache/` دارد (۸۱ فایل).
fix در `2063f89` است ولی **آرشیو دوباره ساخته نشد** — چون شما گفتید بدون
ضرورت بازسازی نشود. بوت بدون آن اثبات شد.

---

## ۳. بند ۲ — مستندات Backup/Restore

سند: **`docs/BACKUP_RESTORE_EVIDENCE_66.md`**

| پرسش شما | پاسخ | شاهد |
|---|---|---|
| ۶۶ vs ۶۲ | روشن شد: ۶۲ = ۶۶ منهای ۴ جدول نوشتنی در زمان اجرا | جدول در §۱ سند |
| جدول هر ۶۶ جدول قبل/بعد | ✅ | ۶۶/۶۶ row-count match · ۲۹۸/۲۹۸ |
| توضیح ۴ جدول غیرتجاری | ✅ | `audit_logs`, `cache`, `sessions`, `cache_locks` |
| hash فایل قبل/بعد | ✅ **در دو سمت ۲۷/۲۷** | SHA-256 مستقل، نه خروجی ابزار خود محصول |
| اعتبار رمزنگاری | ✅ سه آزمون | plaintext ۰ · tamper REFUSED · wrong key REFUSED |
| کلید کجا | ✅ | فقط env؛ نه در فایل، نه `.env`، نه git |
| Restore بدون DB اصلی | ✅ | منبع فیزیکی حذف شد، restore موفق شد |
| Restore به DB مستقل | ✅ | منبع: ۰ ردیف `restore`، ۲۹۸ ردیف دست‌نخورده |

**تصحیح یک عدد:** گزارش قبلی گفت `audit_logs` یک ردیف بیشتر شده. در این دور
۸ قبل و ۸ بعد بود. آن «۹» از اجرایی بود که روی همان پایگاه انجام شد.
**اختلاف شرایط اجرا بود، نه رفتار.** در سند جدید ثبت شد.

---

## ۴. بند ۳ — Composer

سند: **`docs/COMPOSER_BUILD_PATH.md`**

| ادعا | وضعیت |
|---|---|
| `composer install` واقعی | ⛔ **NOT RUN** — Composer و packagist بلاک |
| محتوای ۸۱ پکیج = dist رسمی | ✅ **PASS — ۶٬۰۶۱ فایل، صفر تفاوت** |
| shasum هر dist | ✅ **۸۱/۸۱** از codeload.github.com |
| `vendor/composer/` استاندارد | ❌ **۱ فایل از ۱۰** — autoloader دست‌ساز |

**کشف مهم:** درخت vendor با `composer install` ساخته نشده؛ با
`tools/dev/restore-vendor.py` بازسازی شده. خود فایل این را می‌گوید.

**ولی** محتوای پکیج‌ها دقیقاً همان نسخه‌های رسمی lock است — اثبات‌شده با
مقایسهٔ بایت‌به‌بایت. آنچه دست‌ساز است فقط لایهٔ autoload است.

**طبق قاعدهٔ شما، این معادل Composer Install موفق اعلام نشد.**

---

## ۵. بند ۴ — G-2 MySQL

سند: **`docs/ACCEPTANCE_PROCEDURE_G2_MYSQL.md`**

**وضعیت: ⛔ BLOCKED.** شاهد:

```
FAIL  connect   could not connect: SQLSTATE[HY000] [2006] MySQL server has gone away
No verdict can be given for any area. Item stays BLOCKED.
```

**۸ مسیر تهیهٔ سرور امتحان و رد شد:**

| مسیر | چرا رد شد |
|---|---|
| `apt` | پکیج نیست |
| docker/podman | در دسترس نیست |
| `mysql-memory-server` | CDN مسدود |
| `mysql-server` npm | XAMPP **ویندوزی** ۲۰۱۶ |
| `pts/portable-mariadb` | **i386** + **MariaDB 5.5.46** — نسخهٔ پشتیبانی‌نشده |
| MariaDB/server releases | ۰ asset لینوکسی |
| mysql/mysql-server | ۰ asset |
| pypi | ۴۰۴ |

> **هشدار:** اگر باینری x86_64 هم پیدا می‌شد، ۵٫۵٫۴۶ بود. محصول
> `MariaDB 10.2.7+` می‌خواهد. استفاده از آن، G-2 را با نسخه‌ای می‌بست که
> محصول پشتیبانی نمی‌کند — یعنی **PASS کاذب**.

**کار انجام‌شده:** harness از ۲۱ به **۲۳ بررسی** رسید:

| بررسی جدید | شکافی که می‌بندد |
|---|---|
| `upgrade-migration` | اثبات اینکه `migrate` دوباره روی schema پر no-op است و داده را نمی‌کوبد |
| `app-crud` | CRUD از طریق **مدل‌های واقعی** با فارسی، نه SQL خام |

هر دو **روی سرور واقعی اجرا نشده‌اند** — فقط آماده‌اند.

---

## ۶. بند ۵ — G-3 TLS

سند: **`docs/ACCEPTANCE_PROCEDURE_G3_TLS.md`**

**وضعیت: ⛔ BLOCKED.** شش بند تعریف شد، هیچ‌کدام اجرا نشد:

| بند | وضعیت |
|---|---|
| G-3-1 DNS | ⛔ BLOCKED |
| G-3-2 HTTPS/Handshake | ⛔ BLOCKED |
| G-3-3 Certificate Chain | ⛔ BLOCKED |
| G-3-4 SNI | ⛔ BLOCKED |
| G-3-5 HTTP→HTTPS Redirect | ⛔ BLOCKED |
| G-3-6 اعتبار و تمدید | ⛔ BLOCKED |

**تفکیک مهم:** رفتار *برنامه* زیر TLS اثبات شده (TLS-C واقعی: کوکی Secure،
trusted proxy، بدون HSTS از app). **زیرساخت** اثبات نشده. این دو را نباید
یکی گرفت.

**شکاف‌های سند قبلی که بسته شد:** chain، SNI، و تمدید در
`TLS_PROXY_ACCEPTANCE.md` **صفر** پوشش داشتند.

---

## ۷. بند ۶ — G-6 cPanel

سند: **`docs/ACCEPTANCE_PROCEDURE_G6_CPANEL.md`** (۱۴ بند)

**وضعیت: ⛔ BLOCKED** — هیچ دسترسی cPanel نیست.

**تصحیح نام‌گذاری:** بریف `install.lock` گفت؛ نام واقعی در کد <!-- installer-lock-note -->
**`storage/installer.lock`** است (`Installer::LOCK = 'installer.lock'`).

**مهم‌ترین بند امنیتی:** `/.env` و `composer.json` و `storage/` نباید از وب
قابل دسترس باشند. در چک‌لیست یک تست صریح `curl` گذاشته شد.

**یک سؤال پذیرش که هنوز باز است:** اگر کسی `installer.lock` را حذف کند،
آیا installer دوباره باز می‌شود؟ روی Staging باید آزمایش شود.

---

## ۸. بند ۷ — تحلیل آرشیو

سند: **`docs/RELEASE_ARCHIVE_CONTENT.md`**

| اندازه‌گیری | نتیجه |
|---|---|
| کد واقعی برنامه | **۱٫۷ MB = ۱٪ آرشیو** |
| فونت‌های استوک mPDF | **۸۶٫۸ MB = ۵۰٫۲٪** |
| مستندات (design + evidence + phase-2 + diagrams) | **۴۳ MB = ۲۵٪** |

**آزمون انجام‌شده:** PDF با و بدون ۸۲ فونت استوک تولید شد:

| سنجه | با فونت | بدون فونت |
|---|---|---|
| حجم | ۲۴٬۱۶۹ B | ۲۴٬۱۶۹ B |
| فونت embed | Vazirmatn-Regular/Bold | **همان** |
| تفاوت | — | **۶۶ بایت، فقط `/CreationDate` و `/ModDate`** |

**نتیجه:** فونت‌های استوک در این سند صفر اثر دارند.

**ولی هیچ چیز حذف نشد.** دو دلیل:
۱. `autoScriptToLang` روشن است — fallback برای خطوط تست‌نشده ممکن است لازم شود.
۲. قاعدهٔ شما: بدون بررسی کامل، حذف ممنوع.

**تصمیم با شماست** — سه گزینه در §۴ سند.

---

## ۹. آنچه برای رفع BLOCKED لازم است

| Gate | دقیقاً چه لازم است | چه کسی |
|---|---|---|
| **G-2** | یک **MySQL 8.0.x/8.4.x** با نام دیتابیس `_vira_mysql_probe_*`، کاربر با `CREATE/DROP/ALTER`، دسترسی از میزبان تست | شما یا زیرساخت |
| **G-3** | یک **دامنهٔ Staging** با DNS قابل تغییر + **گواهی واقعی** (Let's Encrypt کافی است) + دسترسی به پنل گواهی | شما |
| **G-6** | یک **حساب cPanel Staging** با PHP ۸٫۲/۸٫۳، MySQL 8، SSH/Terminal، و یک زیردامنه با SSL | شما |
| **G-5** | ماشینی با دسترسی **packagist + getcomposer.org** (اینترنت آزاد) | شما |
| **G-4** | برای MySQL، همان G-2 لازم است | — |

**هیچ‌کدام از این‌ها در این محیط قابل ساخت نیست.** محیط sandbox است:
نه دامنه، نه cPanel، نه MySQL، نه packagist.

---

## ۱۰. قواعدی که رعایت شد

| قاعدهٔ شما | رعایت |
|---|---|
| Production دست‌نخورده | ✅ هیچ اتصالی به Production نبود |
| `.env` بازنویسی نشد | ✅ mtime و محتوا دست‌نخورده |
| Storage حذف نشد | ✅ |
| آرشیو بازسازی نشد | ✅ |
| Vendor حذف نشد | ✅ (۸۲ فونت سر جایشان) |
| هیچ Gate با mock/شبیه‌سازی PASS نشد | ✅ G-2/G-3/G-6 BLOCKED ماندند |
| Vendor rebuild ≠ Composer install | ✅ بند ۳ صریحاً این را می‌گوید |
| هیچ نتیجه بدون شاهد | ✅ هر عدد از اجرای واقعی |
| تغییر کد فقط برای نقص اثبات‌شده | ✅ فقط ۲ بررسی به harness (۸۶ خط، ۰ حذف) |

---

## ۱۱. جمع‌بندی

**آنچه در این دور ساخته شد:**

| سند | چه چیزی را حل می‌کند |
|---|---|
| `BACKUP_RESTORE_EVIDENCE_66.md` | ۶۶ جدول، ۲۷/۲۷ hash، رمزنگاری، کلید، استقلال |
| `COMPOSER_BUILD_PATH.md` | ۸۱/۸۱ اصالت + کشف autoloader دست‌ساز |
| `ACCEPTANCE_PROCEDURE_G2_MYSQL.md` | رویهٔ کامل + ۲ بررسی جدید |
| `ACCEPTANCE_PROCEDURE_G3_TLS.md` | شش بند، سه شکاف بسته شد |
| `ACCEPTANCE_PROCEDURE_G6_CPANEL.md` | ۱۴ بند + تصحیح `installer.lock` |
| `RELEASE_ARCHIVE_CONTENT.md` | ۹۹٪ حجم = vendor/mPDF/docs؛ کد ۱٪ |

**آنچه هنوز نشده:** اجرای واقعی G-2، G-3، G-6. بدون آن‌ها،
**NOT PRODUCTION READY**.
