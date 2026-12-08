# PHASE 9 — اعتبارسنجی محیط Production

**تاریخ:** ۷ دسامبر ۲۰۲۶

---

## خلاصه

این sandbox همان محیط مشتری نیست و هرگز نخواهد بود. این سند تعیین می‌کند: **چه چیزی در اینجا قابل اعتبارسنجی است، چه چیزی نیست، و برای هر «نیست» چه شاهدی لازم است.**

مهم‌ترین وظیفهٔ این فاز، جلوگیری از یک خطای خاص است: **گزارش «فعال» برای چیزی که فقط «شبیه‌سازی‌شده» بوده.**

---

## ۱. محیط واقعی این sandbox

| مؤلفه | وضعیت |
|---|---|
| Node | **22.22.3** |
| PHP | **8.3.36** — اما **php-wasm**، نه native |
| Laravel | 12.40.0 |
| دیتابیس | SQLite (فایل) |
| MySQL / MariaDB | ❌ **غایب** |
| Apache / nginx | ❌ **غایب** |
| composer | ❌ غایب (vendor دستی بازسازی شده) |
| cron | ❌ غایب |
| TLS / HTTPS | ❌ غایب |
| Chromium | ✅ **158.0.8127.0** (PHASE 3) |

---

## ۲. افزونه‌های PHP — اندازه‌گیری شده

```
pdo_mysql    YES        zip         YES
pdo_sqlite   YES        gd          YES
mbstring     YES        bcmath      YES
openssl      YES        fileinfo    YES
tokenizer    YES        xml         YES
json         YES        curl        YES
dom          YES
intl         NO
```

### دربارهٔ `intl` — یک یافتهٔ **مثبت**

`intl` غایب است. برای یک CRM فارسی با تقویم جلالی، این می‌توانست حیاتی باشد. **نیست:**

- محصول **هیچ** استفاده‌ای از `IntlDateFormatter`، `NumberFormatter`، `Collator` یا `Transliterator` نمی‌کند (grep روی کل `app/` و `resources/views/` — صفر نتیجه).
- تقویم جلالی در `app/Support/JalaliDate.php` با محاسبهٔ مستقیم پیاده‌سازی شده (`toJalali`، `fromJalali`).
- `composer.json` فقط `ext-ctype، ext-fileinfo، ext-json، ext-mbstring، ext-openssl، ext-pdo، ext-tokenizer` را اعلام می‌کند — `intl` در آن نیست.
- `docs/DEPLOYMENT_CHECKLIST.md` از قبل می‌گوید: «`intl` نیاز نیست و در runtime توسعه هم غایب است».

**یعنی محیط توسعه و الزامات production هم‌راستا هستند.** این تصادفی نیست — یک تصمیم است که مستند شده.

### افزونه‌هایی که تولید به آن‌ها وابسته است ولی اینجا نیستند

| افزونه | برای چه | آیا اینجا تست شد |
|---|---|---|
| `pdo_mysql` | دیتابیس production | ✅ موجود — ولی به MySQL واقعی وصل نشده |
| `openssl` | `BackupCipher` (AES-256-GCM) | ✅ موجود و تست شده (`pure-backup` 26/26) |
| `gd` | تولید PDF (mpdf) | ✅ موجود و تست شده (`pdf-flow` 44/44) |

---

## ۳. چه چیزی در اینجا **واقعاً** اعتبارسنجی شد

| حوزه | شاهد | نتیجه |
|---|---|---|
| منطق دامنه (PHP) | `pure-core`، `pure-backup` | 42/42، 26/26 |
| مدل‌ها، سرویس‌ها، policyها | `php-feature` (۵۴ کلاس) | 2298 assertion، 54/54 |
| مسیرهای HTTP | ۱۷ سوئیت `*-flow` | سبز |
| مرورگر واقعی | ۱۷ سوئیت مرورگری | سبز روی Chromium 158 |
| امنیت (هدر، throttle، IDOR، authz) | ۴ سوئیت | 55/55 |
| پشتیبان‌گیری + رمزنگاری | `backup-*` (۳ سوئیت) | 55/55 |
| PDF فارسی/RTL/جلالی | `pdf-flow` | 44/44 |
| Excel | `xlsx-flow`، `xlsx-format` | 32/32 |
| زمان‌بند | `scheduler-flow` | 6/6 |

## ۴. چه چیزی **اعتبارسنجی نشد** — و چه شاهدی لازم است

هر ردیف یک شکاف است. شکاف‌ها پنهان نمی‌شوند:

| شکاف | چرا اینجا ممکن نیست | شاهد لازم |
|---|---|---|
| **نصب روی cPanel** | cPanel وجود ندارد | اجرای `docs/INSTALLATION_GUIDE_FA.md` روی هاست مشتری |
| **MySQL / MariaDB** | فقط SQLite | `php artisan migrate` + suite کامل روی MySQL |
| **Apache + `.htaccess`** | بدون Apache | `docs/APACHE_HARDENING.md` + `ApacheExposureTest` روی Apache واقعی |
| **HTTPS / TLS** | بدو TLS | `tls-proxy` روی گواهی واقعی |
| **cron واقعی** | cron نیست | اجرای زمان‌بند در زمان واقعی (نه `scheduler-flow`) |
| **PHP native (نه WASM)** | php-wasm | اجرای suite با `php` واقعی روی PHP 8.2/8.3 |
| **حجم production** | داده‌های کوچک | `query-performance` روی دادهٔ واقعی |
| **Concurrency** | تک‌پروسه | تست با کاربران هم‌زمان |
| **بازیابی از فاجعه** | فقط backup مصنوعی | تمرین واقعی restore |
| **مرورگر مشتری** | فقط Chromium | Chrome/Edge/Firefox/Safari |

### یک هشدار مهم دربارهٔ `BCRYPT_ROUNDS`

هارنس تست از `BCRYPT_ROUNDS=4` استفاده می‌کرد «برای سرعت» و آن مقدار php-wasm را می‌کشت. الان ۱۲ است. **این عدد برای تست است، نه برای production** — production مقدار `.env` خود را دارد. اگر کسی این را در `.env` کپی کند، login کندتر می‌شود (که درست است) ولی روی WASM کرش می‌کند (که در production بی‌ربط است).

---

## ۵. دربارهٔ `.env.example` — یک اصلاح امنیتی

الگو با `APP_DEBUG=true` عرضه می‌شد. این فایل **کپی می‌شود** به `.env` روی هاست تازه. نتیجهٔ آن کپی: هر کسی که بتواند خطایی ایجاد کند، stack trace و dump پیکربندی می‌بیند.

تغییر: `APP_DEBUG=false` با دلیل inline و ارجاع به `docs/CUTOVER_RUNBOOK.md` که از قبل `false` را الزام می‌کرد.

این باگ نیست که کسی با آن برخورد کرده باشد — یک **دام** بود که منتظر باز شدن بود.

---

## ۶. حکم این فاز

| پرسش | پاسخ |
|---|---|
| آیا محصول در محیط production اجرا می‌شود؟ | **اثبات نشده** |
| آیا Logic محصول در محیط موجود درست است؟ | **اثبات شده** — 107 سوئیت |
| آیا محیط توسعه، الزامات production را منعکس می‌کند؟ | **تا حدی** — افزونه‌ها بله، OS/سرور/دیتابیس نه |
| آیا این فاز آمادگی production را اثبات می‌کند؟ | **خیر** — و نباید ادعا شود |

`PRODUCTION READY: NO` تا زمانی که شکاف‌های جدول §۴ بسته شوند.
