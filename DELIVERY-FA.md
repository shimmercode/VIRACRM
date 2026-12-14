# تحویل نهایی — Vira CRM 1.0.0

**Commit:** `11c07fd6a5c8` · **شاخه:** `arena/3b43de84-viracrm` · **تاریخ:** ۲ آذر ۱۴۰۵

---

## حکم

# NOT FINAL APPROVED

**دلیل واحد:** نصب روی cPanel واقعی انجام نشده است («هیچ هاست cPanel در
دسترس نیست»). سه Gate از پنج Gate هم به همان علت BLOCKED مانده‌اند.
صادقانه، دلیلی برای «خاتمه‌یافته» وجود ندارد.

آنچه **انجام شد:** بسته‌ای که ۱۲/۱۲ probe نصب را پاس می‌کند، ۱۱۱/۱۱۱ سوئیت و
۲٬۵۶۴/۲٬۵۶۴ assertion، و روی نسخهٔ re-downloaded از Drive هم boot می‌کند.

---

## هفت فایل تحویل

| # | فایل | حجم | تطبیق |
|---|---|---|---|
| ۰ | [STAGING-PROCEDURE-FA.md](https://docs.google.com/document/d/1JtDsvXGG3S3kVVAlPylZYjfDwQGsFUfi/edit) — **راهنمای بستن ۵ Gate** | داخل ZIP | `tools/staging/` |
| ۱ | [VIRA-CRM-FINAL-CPANEL.zip](https://drive.google.com/file/d/1uBckflaFMV5X-LQJ8mis8tJXGjM0a_2P/view) | ۲۳٫۷۰ MB | `VIRA-CRM-FINAL-SHA256.txt` |
| ۲ | [VIRA-CRM-FINAL-MANIFEST.json](https://drive.google.com/file/d/1lZeEJsKw0xbfxUUU-x5sqs-CTK4EsHFc/view) | ۴۵۱ B | ۷٬۷۰۷ entry |
| ۳ | [VIRA-CRM-FINAL-SHA256.txt](https://drive.google.com/file/d/1SpEz0LptKkyHLk7eP_-1CEZvA49cWy4u/view) | ۹۲ B | — |
| ۴ | [CPANEL-INSTALLATION-GUIDE-FA.pdf](https://drive.google.com/file/d/15CeWoYBp0jzQOLUc4Q1gKcVDwkd_wXg3/view) | ۲۴۸ KB | ۲۶ صفحه |
| ۵ | [CPANEL-INSTALLATION-GUIDE-FA.md](https://docs.google.com/document/d/1JtDsvXGG3S3kVVAlPylZYjfDwQGsFUfi/edit) | ۲۵ KB | — |
| ۶ | [RELEASE-NOTES-FA.md](https://docs.google.com/document/d/1xc9R05mOySgG-J6iQ86j35tQAKFGzvQF/edit) | ۷٫۴ KB | — |
| ۷ | [PRODUCTION-ACCEPTANCE-REPORT.md](https://docs.google.com/document/d/1iyXuMyiYr3g6ey-0_BddmNX0h1SI2AyK/edit) | ۱۸ KB | — |

**SHA-256:** در `VIRA-CRM-FINAL-SHA256.txt` — و **به‌عمد در این سند تکرار نشده**.
این فایل داخل همان آرشیوی است که توصیف می‌کند؛ هر عددی که اینجا نوشته شود
خودارجاع می‌شود و در بهترین حالت کهنه است. فایل sidecar مرجع است.

---

## اثبات چرخهٔ آپلود

| گام | نتیجه |
|---|---|
| آپلود به Drive | `success` — ۲۴٬۸۴۷٬۳۷۵ بایت |
| re-download | ۲۴٬۸۴۷٬۳۷۵ بایت |
| SHA-256 آپلودشده | مطابق sidecar |
| SHA-256 محلی | مطابق sidecar |
| **تطبیق** | **یکسان** |
| extract + boot از نسخهٔ دانلودشده | ۱۸۳ route · ۳۵ provider · ۸۱ بسته · ۳ فونت |
| probe نصب روی نسخهٔ دانلودشده | **۱۲/۱۲ PASS** |

قطعه‌بندی لازم نبود: ۲۳٫۷۰ MB < سقف ۱۰۰ MB. آپلود تک‌قطعه بود.

---

## اعداد تأییدشده

| مورد | مقدار |
|---|---|
| Version | ۱٫۰٫۰ |
| Commit | `11c07fd6a5c8` |
| SHA-256 | `…) ← در `VIRA-CRM-FINAL-SHA256.txt` (` |
| Size | ۲۳٫۷۰ MB (از ۱۰۳٫۵ MB کاهش یافت) |
| Entries | ۷٬۷۰۷ (۶٬۷۱۹ فایل) |
| Builder | `tools/release/build-package.mjs` |
| PHP (اثبات) | ۸٫۳٫۳۷ — php-wasm |
| MySQL | ۵٫۷٫۲۹ فقط — **۸ اثبات نشد** |
| Composer | اجرا نمی‌شود در این محیط — §۵ PARTIAL |
| سوئیت | **۱۱۱/۱۱۱** |
| Assertion | **۲٬۵۶۴/۲٬۵۶۴** |
| Skip | **۰** |
| ZIP probe | **۱۲/۱۲** |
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
