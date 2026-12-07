# تغییرات انتشار — Vira CRM

**سند:** `RELEASE_CHANGELOG` · **نسخهٔ جاری:** 1.0.0 · **HEAD:** `dffbf77`

---

## 1.0.0 — نامزد انتشار (Release Candidate)

**تاریخ بسته‌بندی:** ۵ دسامبر ۲۰۲۶ · **وضعیت:** `PRODUCTION CANDIDATE — OWNER ACCEPTANCE REQUIRED`

> این نسخه **تصمیم انتشار نیست**. آماده‌سازی، بسته‌بندی و شواهد کامل است؛ تایید مالک و محیط عملیاتی نیست. ← `KNOWN_LIMITATIONS.md` و `OPEN_DECISIONS.md`.

### بستهٔ تحویل

| قلم | مقدار |
|---|---|
| فایل | `viracrm-1.0.0-dffbf771063c.zip` |
| SHA-256 | `50dff9ef7e1bd92ca37a8842a7e146c67aa62eb0df9f0fbb8fdcc9c2ce501ecc` |
| حجم | ۱۰۳٫۶۹ مگابایت (با vendor) |
| entry | ۹٬۴۴۸ |
| vendor | همراه (چون host معمولاً Composer ندارد) |

نسخهٔ سبک‌تر بدون vendor: ۵۱٫۸۱ مگابایت، ۲٬۰۲۰ entry — نیازمند `composer install` روی host.

---

### آنچه در این نسخه ساخته شد

#### هستهٔ CRM

- **مشتریان** — CRUD، جست‌وجو، فیلتر، صفحه‌بندی، پرونده، تشخیص و ادغام تکراری
- **پروژه‌ها، قراردادها، آیتم‌های کاری** — چرخهٔ کامل عمر، تاریخ شمسی
- **یادآورها** — زمان‌بندی، پنجره، اجرای خودکار با cron
- **گزارش‌ها** — سه گزارش صفحه‌ای (بار کاری کارشناس، قراردادها، آیتم‌های کاری) + سه خروجی
- **یادداشت‌ها و فعالیت‌ها** — جدول `notes` و `audit_logs`
- **حسابداری و حقوق** — دفتر دوطرفه، محاسبهٔ پول بدون خطای اعشاری
- **پیوست‌ها** — ذخیره، بازیابی، حذف نرم
- **قراردادهای PDF** — تولید و رمزگذاری
- **مخزن اعتبارنامه** — رمزنگاری پاکت AES-256-GCM
- **تنظیمات، احراز هویت، مجوزها (RBAC)** — ۱۵۶ assertion مجوز

#### امنیت

- **هدرهای امنیتی** — `X-Frame-Options: DENY`، `X-Content-Type-Options: nosniff`، CSP (`default-src 'self'; img-src 'self' data:`)، `Referrer-Policy: same-origin`
- **CSRF** — درخواست بدون توکن ⇒ `419`
- **کوکی نشست** — `HttpOnly`، `SameSite`
- **محافظت از mass assignment**
- **فرار XSS** — `<script>` ⇒ `&lt;script&gt;`
- **محافظت از SQL injection** — آزمون دودی
- **مخفیکاری مقادیر حساس در لاگ** — ۳۶ assertion
- **fail-closed روی APP_KEY** — غایب، نامعتبر، یا چرخیده ⇒ هیچ مسیر بدون امضا ساخته نمی‌شود

#### محافظت از دادهٔ مهاجرت (C-4 / F11)

- **Ledger v2** — HMAC، domain separation، مقایسهٔ زمان‌ثابت
- **۱۸ سناریوی تست** برای هر بردار حمله (حذف/جایگزینی Ledger، replay، جعل، marker، symlink، TOCTOU)
- **v1 فقط خواندنی** — `LEGACY_UNVERIFIED=10`، هرگز «تأییدشده» معرفی نمی‌شود
- **بازیابی اتمیک/قفل‌شده/ممیزی‌شده**
- **Single source** برای نگاشت State→exit (۱۳×۲ ماتریس)
- **Guard یکسان** روی `migrate`/`--force`/`--pretend`/`rollback`/`reset`/`refresh`/`fresh`/`db:wipe`/`preview-migrate`/`Artisan::call`/`Migrator` مستقیم/HTTP/Installer
- **preflight کل مجموعه** پیش از اجرا

#### نصب و عملیات

- **`vira:install-check`** — ۲۴ بررسی، کد خروج ۰/۱/۲، فقط می‌خواند
- **`vira:backup` / `vira:restore`** — ظرف رمزدار `.vbk1`، هفت گیت، بازیابی اتمیک
- **`vira:migration-status`** — خروج با معنای مشخص، `LEGACY_UNVERIFIED=10`
- **`vira:migration-ledger-recover`** — `--check` / `--force`، اتمیک، ممیزی
- **`vira:prune-attachments`** — حذف فقط با flag
- **`vira:reset-admin-password`** — تغییر اجباری در ورود بعدی
- **سیاست نگهداشت** — روزانه/هفتگی/ماهانه بر اساس دوره
- **`tools/release/build-package.mjs`** — بستهٔ release + بازرسی نشت روی آرشیو تمام‌شده

#### رابط کاربری

- **فارسی RTL کامل** — `<html dir="rtl" lang="fa">` در تمام صفحه‌های اندازه‌گیری‌شده
- **Vazirmatn** — woff2 همراه، preload
- **هویت Vira** — توکن‌های `#450073`، `#211B2B`، `#F6F5F8`، `#FFFFFF`، `#D2AB67`
- **Light Mode**, بدون glassmorphism، بدون gradient تزئینی
- **۱۲۵ view**, ۱۸ پوشهٔ controller

---

### آنچه در این نسخه **تأیید نشد**

| مورد | وضعیت | مرجع |
|---|---|---|
| آزمون در مرورگر | **BLOCKED** | `KNOWN_LIMITATIONS.md` L-04 |
| اسکرین‌شات | **BLOCKED** | همان |
| کنسول/شبکه/overflow | **BLOCKED** | همان |
| Accessibility با ابزار | **BLOCKED** | همان |
| MySQL | **BLOCKED** | L-07 |
| PHP بومی | **BLOCKED** | L-08 |
| HTTPS | **BLOCKED** | L-09 |
| Performance با اندازه‌گیری | **BLOCKED** | L-08 |
| صفحهٔ مستقل `/activities` | **NOT_IMPLEMENTED** | L-06 |
| `composer.lock` | **OPEN** | L-01 |
| `VIRA_BACKUP_PATH` مطلق | **OPEN** | L-03 |

---

### آزمون

```
tests: 42 | passed: 42 | failed: 0 | assertions: 2003 | 95546 ms
```

| شاهد | نتیجه |
|---|---|
| نصب از DB خالی | ۵۹ جدول، `customer_phones` اعمال نشد، رمز seed امن |
| نصب از داخل ZIP | `migrate=0 tables=59 seed=0 users=1` |
| چرخهٔ پشتیبان/بازیابی | DB حذف‌شده بازگردانده شد، `integrity=ok`، ۰ نقض FK |
| بازیابی با کلید غلط | `REFUSED at gate 3`، هیچ چیز نوشته نشد |
| F11 recovery | ۲۰/۲۰ اجرای متوالی |
| Concurrency | ۱۳/۱۳ |
| امنیت وب | ۳۶ assertion |

جزئیات: `TEST_EVIDENCE_INDEX.md`

---

### یافته‌های قابل توجه در ساخت این نسخه

**یک نشت دادهٔ واقعی کشف و رفع شد.** بستهٔ اول (۶۳٫۲۴ مگابایت) یک کپی از دیتابیس عملیاتی داخل `.arena/phase4-backup/target.sqlite.pre-restore-*` داشت، به‌علاوهٔ ۸٬۷۸۹ فایل وضعیت workspace. فیلتر «در حین ساخت» این‌ها را ندیده بود. بازرسی **روی آرشیو تمام‌شده** آن را کشف کرد؛ لیست سیاه اصلاح و بسته ۶۳ → ۵۲ مگابایت و ۱۹٬۲۲۹ → ۲٬۰۲۰ entry شد. اکنون سازندهٔ بسته در صورت یافتن نشت، آرشیو را حذف می‌کند. جزئیات: `TEST_EVIDENCE_INDEX.md` §۵.

**اصلاح ادعای نادرست خودم:** در میانهٔ کار ادعا کردم `/reports` وجود ندارد. شمارش واقعی مسیرها ۶ مسیر گزارش (شامل خروجی‌ها) نشان داد. ادعا اصلاح شد و در `KNOWN_LIMITATIONS.md` L-06 با شاهد ثبت گردید.

---

### مهاجرت و سازگاری

- **از نسخهٔ قبلی:** `php artisan migrate --force` (فقط). **`db:seed` هرگز.**
- **طرح‌واره:** ۱۹ فایل مهاجرت روی دیسک؛ ۱۸ اعمال‌شده روی دیتابیس عملیاتی (مهاجرت `customer_phones` عمداً BLOCKED)؛ ۵۹ جدول
- **`customer_phones`:** اعمال‌شده روی دیتابیس عملیاتی، ۰ رکورد، **BLOCKED** طبق تصمیم مالک — نه rollback، نه اجرای مجدد، نه حذف

---

### بازگشت

| لایه | دستور | داده |
|---|---|---|
| کد | بازگرداندن پوشهٔ قبلی | حفظ می‌شود |
| مهاجرت | `migrate:rollback --step=1` | **ممکن است پاک شود** |
| کامل | `vira:restore <file> --force` | بازگردانی کامل |

← `DEPLOYMENT_GUIDE_FA.md` §۳

---

### تصمیم‌های باز مالک

← `OPEN_DECISIONS.md`

| شناسه | موضوع |
|---|---|
| C-4 | `customer_phones` — وضعیت BLOCKED |
| `LEDGER-ANCHOR-EXTERNAL` | آیا anchor باید بیرون از دیتابیس باشد |
| — | فعال‌سازی هر قابلیت متکی به `customer_phones` |
| — | محتوای بستهٔ docs برای مشتری (L-11) |
