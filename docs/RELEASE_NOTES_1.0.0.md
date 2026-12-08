# یادداشت‌های انتشار — VIRA CRM 1.0.0

**تاریخ:** ۲۲ نوامبر ۲۰۲۶
**وضعیت:** `PRODUCTION CANDIDATE` — **نه** `PRODUCTION READY`
**دلیل:** G-2 (MySQL)، G-3 (TLS)، G-6 (cPanel) مسدودند — `docs/PHASE6_BLOCKED_GATES_DISPOSITION.md`

---

## ۱. در این نسخه چه چیزی هست

| مورد | مقدار |
|---|---|
| نسخه | `1.0.0` (`VERSION`) |
| Laravel | `12.40.0` |
| PHP | `^8.2` · هدف `8.3` |
| سوئیت‌های regression | **۱۰۸** |
| مرورگر | Chromium `158` — ۱۷ سوئیت |

---

## ۲. آنچه این نسخه **اثبات‌شده** تحویل می‌دهد

| قابلیت | شاهد |
|---|---|
| مشتری، قرارداد، پروژه، پرسنل، حقوق، حسابداری | ۱۰۸ سوئیت |
| پذیرش مالک — ۲۲ گام روی یک session | `T-OA-01..22` **۲۲/۲۲** |
| بکاپ رمزنگاری‌شده با احراز اصالت | `T-OA-20`، `T-OA-21` |
| فایل محرمانه: رمزنگاری‌شده، کنترل‌شده | `credential-flow`، `attachments-flow` |
| PDF فارسی، Excel | `T-OA-16`، `T-OA-17` |
| RTL و responsive | ۳۳۰ اسکرین‌شات، ۷ عرض |
| ۱۰۷ ← ۱۰۸ سوئیت یکتا، بدون حذف | `roster-integrity` ۸/۸ |

---

## ۳. تغییرات این دور (از `bb7c15a`)

### ابزار تازه

| فایل | نقش |
|---|---|
| `tools/checks/owner-acceptance.mjs` | ۲۲ گام پذیرش مالک، یک session |
| `tools/checks/roster-integrity.mjs` | بازبین مستقل roster (۸ چک) |
| `tools/checks/roster-baseline.json` | baseline ۱۰۸ id — حذف سوئیت را مرئی می‌کند |

### اصلاح واقعی در محصول

`vira:install-check` **`ext-zip` را بررسی نمی‌کرد**.

- `BackupBuilder:114` و `XlsxWriter:77` هر دو `new ZipArchive()` بی‌گارد دارند.
- روی هاستی بدون `zip`: اولین بکاپ و اولین خروجی Excel **fatal error** — بعد از نصب، روی سرور مالک.
- حالا: **FAIL سخت** با نام‌بردن از هر دو قابلیت. `install-check` از **۲۴** به **۲۵** بررسی رسید.
- `T-ZIP-07b` تازه: `install-check` **داخل آرشیو منتشرشده** اجرا می‌شود.

### مستندات تازه

`FINAL_BROWSER_SECURITY_ACCEPTANCE` · `CPANEL_INSTALLATION_GUIDE` · `SERVER_REQUIREMENTS` · `CRON_SETUP` · `BACKUP_RESTORE_GUIDE` · `ROLLBACK_GUIDE` · `PHASE6_BLOCKED_GATES_DISPOSITION` · `PHASE7_OWNER_ACCEPTANCE` · `NO_TEST_DECISIONS_FINAL`

---

## ۴. آنچه این نسخه **اثبات نمی‌کند** — بخش مهم

> اگر این بخش را رد کنید، بقیهٔ سند گمراه‌کننده است.

| ادعا | وضعیت | دروازه |
|---|---|---|
| «روی MySQL کار می‌کند» | ⛔ **BLOCKED** | G-2 |
| «روی HTTPS کار می‌کند» | ⛔ **BLOCKED** | G-3 |
| «روی cPanel نصب می‌شود» | ⛔ **BLOCKED** | G-6 |
| «cron هر دقیقه اجرا می‌شود» | ⛔ **BLOCKED** | G-4 |
| «Composer قابل بازتولید است» | ⛔ **BLOCKED** | G-1 |
| «روی مرورگر مالک درست است» | ⚠️ PARTIAL | G-12 |
| «مالک پذیرفته است» | ⏳ امضا نشده | — |

### دقیقاً چه چیزی باید ثابت شود

**G-2 (MySQL)** — پنج کلاس خطای شناخته‌شده که SQLite هرگز نشان نمی‌دهد:

1. `utf8mb4` با دادهٔ واقعی فارسی
2. `max_allowed_packet` در restore بکاپ بزرگ
3. `ONLY_FULL_GROUP_BY`
4. قفل و همزمانی (`withoutOverlapping`، `onOneServer`)
5. ایندکس `VARCHAR(191)` vs 255

**G-3 (TLS)** — پنج چیز که فقط با گواهی واقعی دیده می‌شود:

1. `Secure` cookie در عمل
2. HSTS پس از اولین بازدید
3. زنجیرهٔ گواهی کامل
4. `X-Forwarded-*` از پروکسی cPanel — **اگر اشتباه، IP جعلی و قفل ورود دور زده می‌شود**
5. mixed content

**G-6 (cPanel)** — نصب واقعی، `mod_rewrite`، مجوزها، Document Root.

---

## ۵. پیش از استقرار، از مالک بخواهید

| # | اطلاعات |
|---|---|
| ۱ | نسخهٔ MySQL/MariaDB و `sql_mode` |
| ۲ | دامنه/subdomain نهایی و وضعیت گواهی |
| ۳ | آیا پشت CDN/پروکسی است؟ |
| ۴ | نسخهٔ cPanel و PHP |
| ۵ | Document Root قابل تغییر به `.../public`؟ **اگر نه، نصب امن ممکن نیست** |
| ۶ | subdomain آزمایشی برای تمرین نصب |

فهرست کامل با دلیل هرکدام: `docs/PHASE6_BLOCKED_GATES_DISPOSITION.md`.

---

## ۶. نصب

`docs/CPANEL_INSTALLATION_GUIDE.md` — برای فردی که در توسعه دخیل نبوده.

اولین دستور پس از استخراج آرشیو:

```bash
php artisan vira:install-check
```

۲۵ بررسی، و در پایان `READY` یا `NOT READY`.

---

## ۷. حکم

```
PRODUCTION READY: NO
PRODUCTION CANDIDATE — OWNER ACCEPTANCE REQUIRED
```

این نسخه **صادقانه** یک release candidate است: کد آزمون‌شده، آرشیو خودبسنده، مستندات کامل. و سه دروازه که فقط روی محیط مقصد بسته می‌شوند.
