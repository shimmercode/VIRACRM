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
| ۰ | `VIRA-CRM-STAGING-TOOLS-cpanel.zip` — **ابزار پذیرش + راهنمای بدون SSH** | ۴۳ KB | `VIRA-CRM-STAGING-TOOLS-cpanel.zip.sha256` |
| ۱ | `VIRA-CRM-FINAL-CPANEL.zip` — خود برنامه | ۲۳٫۶۱ MB | `VIRA-CRM-FINAL-SHA256.txt` |
| ۲ | `VIRA-CRM-FINAL-MANIFEST.json` | ۴۹۰ B | تعداد entry در فایل manifest |
| ۳ | `VIRA-CRM-FINAL-SHA256.txt` | ۹۲ B | — |
| ۴ | `CPANEL-INSTALLATION-GUIDE-FA.pdf` | ۱۰۲ KB | ۳۵ صفحه، Vazirmatn جاسازی‌شده |
| ۵ | `CPANEL-INSTALLATION-GUIDE-FA.md` | ۲۰ KB | — |
| ۶ | `RELEASE-NOTES-FA.md` | ۸٫۵ KB | — |
| ۷ | `PRODUCTION-ACCEPTANCE-REPORT.md` | ۲۰ KB | — |

**چرا در این جدول هش و لینک نیست.** این سند داخل همان آرشیوی است که توصیف
می‌کند. هر هشی که اینجا نوشته شود، یا خودارجاع است یا بعد از اولین بازسازی
کهنه — و هشِ کهنه بدتر از هشِ نبودن است، چون قابل باور است. مرجع، فایل
sidecar کنار هر بسته است:

```
VIRA-CRM-FINAL-SHA256.txt              ← هش زیپ برنامه
VIRA-CRM-STAGING-TOOLS-cpanel.zip.sha256 ← هش زیپ ابزار
```

لینک‌های Drive بیرون از بسته (در پیام تحویل) نگه داشته می‌شوند، نه درون آن.

## اثبات چرخهٔ آپلود

**همین روند، هر بار، بدون استثنا:** ساخت → آپلود → re-download → مقایسهٔ
SHA-256 با sidecar → استخراج و boot از نسخهٔ دانلودشده. جدول نتیجهٔ آخرین
اجرای کامل، برای هر دو بسته:

| گام | زیپ برنامه | زیپ ابزار |
|---|---|---|
| آپلود | `success` | `success` |
| اندازهٔ محلی = اندازهٔ Drive | ✔ | ✔ |
| SHA-256 محلی = SHA-256 re-download | **یکسان** | **یکسان** |
| `sha256sum -c` رویファイル promote‌شده | `OK` | — |
| extract + boot از نسخهٔ دانلودشده | `Laravel Framework 12.40.0` · ۱۸۴ route · ۸۱ بسته | ابزار از داخل آرشیو با همین sidecar اجرا شد |

اعداد دقیق این نسل در پیام تحویل آمده، نه اینجا — همان دلیل بالا.

## اعداد تأییدشده

| مورد | مقدار |
|---|---|
| Version | ۱٫۰٫۰ |
| Commit | `a695fd4` + PDF بازتولیدشده (بسته از همین درخت ساخته شد) |
| SHA-256 | در `VIRA-CRM-FINAL-SHA256.txt` — عمداً اینجا تکرار نشده |
| Size | ۲۳٫۶۱ MB (از ۱۰۳٫۵ MB کاهش یافت) |
| Entries | در `VIRA-CRM-FINAL-MANIFEST.json` (این عدد با هر بازسازی تغییر می‌کند) |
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
