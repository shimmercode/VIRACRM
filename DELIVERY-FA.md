# تحویل نهایی — Vira CRM 1.0.0

**Commit:** `492c791` · **شاخه:** `arena/3b43de84-viracrm` · **تاریخ:** ۱ آذر ۱۴۰۵

---

## حکم

# NOT FINAL APPROVED

**دلیل واحد:** نصب روی cPanel واقعی انجام نشده است («هیچ هاست cPanel در
دسترس نیست»). سه Gate از پنج Gate هم به همان علت BLOCKED مانده‌اند.
صادقانه، دلیلی برای «خاتمه‌یافته» وجود ندارد.

**تغییر این نسل:** ابزارهای پذیرش از Bash/Node به PHP بازنویسی شدند، چون
هاست تحویل SSH و Terminal ندارد — ابزار قبلی آپلود می‌شد و هرگز اجرا نمی‌شد.
هر دو بستهٔ زیر از نو ساخته و آزموده شده‌اند؛ جزئیات در
`tools/staging/cpanel/CPANEL-NO-SSH-GUIDE-FA.md` و در گزارش پذیرش.

---

## هفت فایل تحویل

| # | فایل | حجم | تطبیق |
|---|---|---|---|
| ۰ | [VIRA-CRM-STAGING-TOOLS-cpanel.zip](#۰) — **ابزار پذیرش + راهنمای فارسی** | ۴۲ KB | `VIRA-CRM-STAGING-TOOLS-cpanel.zip.sha256` |
| ۱ | [VIRA-CRM-FINAL-CPANEL.zip](#۱) — خود برنامه | ۲۳٫۷۳ MB | `VIRA-CRM-FINAL-SHA256.txt` |
| ۲ | [VIRA-CRM-FINAL-MANIFEST.json](#۲) | ۴۹۰ B | ۷٬۷۱۱ entry |
| ۳ | [VIRA-CRM-FINAL-SHA256.txt](#۳) | ۹۲ B | — |
| ۴ | [CPANEL-INSTALLATION-GUIDE-FA.pdf](#۴) | ۲۶۴ KB | ۲۶ صفحه |
| ۵ | [CPANEL-INSTALLATION-GUIDE-FA.md](#۵) | ۲۸ KB | — |
| ۶ | [RELEASE-NOTES-FA.md](#۶) | ۷٫۵ KB | — |
| ۷ | [PRODUCTION-ACCEPTANCE-REPORT.md](#۷) | ۱۹ KB | — |

> لینک‌های Drive پس از آپلود در همین بخش جایگزین می‌شوند. تا آن لحظه،
> نام فایل‌ها مرجع است و sidecar هر بسته هش را می‌گوید.

**SHA-256:** در `VIRA-CRM-FINAL-SHA256.txt` — و **به‌عمد در این سند تکرار نشده**.
این فایل داخل همان آرشیوی است که توصیف می‌کند؛ هر عددی که اینجا نوشته شود
خودارجاع می‌شود و در بهترین حالت کهنه است. فایل sidecar مرجع است.

---

## اثبات چرخهٔ آپلود

**این نسل هنوز آپلود نشده است.** جدول زیر مربوط به نسل قبل
(`89c6b74e…`) است و عمداً مانده تا سابقه پاک نشود؛ بعد از آپلود این نسل،
جدول با اعداد جدید جایگزین می‌شود. تا آن لحظه، «آپلود‌شده» یعنی نسل قبل، و
هش این نسل فقط در `VIRA-CRM-FINAL-SHA256.txt` است.

| گام | نسل قبل (`89c6b74e…`) |
|---|---|
| آپلود به Drive | `success` — ۲۴٬۸۴۷٬۳۷۵ بایت |
| re-download | ۲۴٬۸۴۷٬۳۷۵ بایت، هش یکسان |
| extract + boot از نسخهٔ دانلودشده | ۱۸۳ route · ۸۱ بسته |
| probe نصب روی نسخهٔ دانلودشده | **۱۲/۱۲ PASS** |

این نسل (`70cf0d3c…`) در همین محیط استخراج و اجرا شد: `artisan --version`
بدون `ext-intl`، و اجرای کامل Collector/Verifier از داخل خود آرشیو
(جدول زیر). آپلود و بازدانلود بعد از این مرحله انجام می‌شود.

| آزمون روی آرشیو استخراج‌شدهٔ این نسل | نتیجه |
|---|---|
| `artisan --version` (PHP بدون intl) | `Laravel Framework 12.40.0` |
| `selftest.php` | ۱۴/۱۴ |
| `collect-evidence.php` | ۷۸ probe، یک بار، بدون اجرای دوم |
| `verify-evidence.php` | `NOT ACCEPTED` — ۰ PASS · ۲ FAIL · ۳ UNKNOWN |
| `simulate-cpanel-host.php` → allpass | `ACCEPTED`, exit 0 |
| همان، یک probe کم | `NOT ACCEPTED`, exit 1 (PG-4, SECURITY-headers = UNKNOWN) |
| بدون sidecar | `REFUSED`, exit 2 |
| نشت مقدار راز در گزارش | هیچ (فقط SET/UNSET و طول) |

---

## اعداد تأییدشده

| مورد | مقدار |
|---|---|
| Version | ۱٫۰٫۰ |
| Commit | `492c791` (بسته از همین درخت ساخته شد) |
| SHA-256 | در `VIRA-CRM-FINAL-SHA256.txt` — عمداً اینجا تکرار نشده |
| Size | ۲۳٫۷۳ MB (از ۱۰۳٫۵ MB کاهش یافت) |
| Entries | ۷٬۷۱۱ (۶٬۷۲۲ فایل) |
| Builder | `tools/release/build-package.mjs` |
| PHP (اثبات) | ۸٫۳٫۳۷ — php-wasm |
| MySQL | ۵٫۷٫۲۹ فقط — **۸ اثبات نشد** |
| Composer | اجرا نمی‌شود در این محیط — §۵ PARTIAL |
| سوئیت | **۱۱۱/۱۱۱** |
| Assertion | **۲٬۵۶۴/۲٬۵۶۴** |
| Skip | **۰** |
| ZIP probe | **۱۲/۱۲** (نسل قبل؛ این نسل جدول بالا را دارد) |
| Requirements | ۸۰ VERIFIED · ۵ BLOCKED · ۱۲ OUT_OF_SCOPE · **۰ PARTIAL** |

---

## آنچه مسدود است و با این بسته باز نمی‌شود

| # | مورد | لازم است |
|---|---|---|
| ۱ | نصب واقعی روی cPanel | هاست با PHP 8.3 + intl + MySQL 8 |
| ۲ | Gate PG-2 (MySQL backup/restore) | MySQL قابل‌دسترس |
| ۳ | Gate PG-3 (cron) | cron روی هاست |
| ۴ | Gate PG-4 (TLS/proxy) | دامنه + گواهی |
| ۵ | REQ-16.06 (WebDAV) | VPS جدا |

**یک Staging cPanel هر پنج مورد را می‌بندد.** مشخصات دقیق در
`PRODUCTION-ACCEPTANCE-REPORT.md` §۹.

---

## پنج یافتهٔ این دور (همه اندازه‌گیری‌شده)

1. **آرشیو metadata کامپوزر نداشت** و `T-ZIP-03` فقط پوشه می‌شمرد —
   `package:discover` فایل نمی‌دید، صفر کشف می‌کرد و `exit 0` می‌داد.
   Builder حالا `installed.json` را از `composer.lock` می‌سازد و تست نبودنش را
   FAIL می‌کند (هر دو جهت mutation-test شد).
2. **`vira:backup --force` وجود ندارد** — در ۵ جا، از جمله یک خط crontab.
   اصلاح شد و هر ۱۰ دستور و همهٔ گزینه‌های راهنما خودکار بررسی شدند.
3. **`storage/app/pdf-tmp` وارد بسته شده بود** — ۴۴۵ entry. denylist شد:
   ۸٬۱۴۶ ← ۷٬۷۰۱.
4. **probe ای که دیتابیس مشترک را ویرایش می‌کرد** — `T-PDF-31` روی fixture
   مشترک setting حذف می‌کرد. حالا `DB_DATABASE` صریح است.
5. **تستی که فهرست کلیدها را حدس می‌زد** — هشت چک محصول را متهم کرد در حالی
   که سرور درست بود. حالا از DB خوانده می‌شود.

جزئیات هر پنج مورد در `RELEASE-NOTES-FA.md`.
