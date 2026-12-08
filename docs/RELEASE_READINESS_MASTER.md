# آمادگی انتشار — سند اصلی · Vira CRM

**نسخهٔ سند:** ۱٫۱ · **محصول:** Vira CRM 1.0.0 · **HEAD:** `8c45eab` · **تاریخ:** ۵ دسامبر ۲۰۲۶

> **بازبینی نهایی ۲۰۲۶-۱۲-۰۷ — سه روایت پشت سر هم، و هر سه چیز متفاوتی می‌گویند**
>
> این گیت سه بار در یک روز تغییر کرد، و ثبت هر سه عمدی است چون درس اصلی همین است:
>
> 1. **PASS با ۴۲/۴۲.** غلط بود: عدد به roster قدیمیِ ۴۲ سوئیتی تعلق داشت، در حالی که roster ۱۰۷ سوئیت بود.
>    «بینهایت عدد درست در کنار عدد اشتباه، هنوز اشتباه است.»
> 2. **PARTIAL با ۸۷/۱۰۷ و ۲۰ شکست.** عدد درست بود ولی **علت‌یابی غلط**: سند گفت هر ۲۰ شکست محیطی‌اند.
>    در واقع ۱۷ تای‌شان محیطی **نبودند** — مرورگر از npm قابل نصب بود و کسی دوباره امتحان نکرده بود؛
>    و ۱ تای‌شان (php-feature) نقص **هارنس خودمان** بود که `BCRYPT_ROUNDS=4` می‌گذاشت و مفسر را می‌کشت،
>    در نتیجه ۴۷ از ۵۴ کلاس Feature هرگز اجرا نشده بودند.
> 3. **PASS با ۱۰۷/۱۰۷ و ۲۵۰۰ assertion** (roster v5، درخت تمیز، Chromium واقعی). این بار عدد و علت هر دو درست‌اند.
>
> الگوی مشترک ۱ و ۲: **نتیجه‌گیری از روی یک عدد، بدون پرسیدن «چرا این عدد؟»**

---

## حکم

```
╔══════════════════════════════════════════════════════════════════╗
║                                                                  ║
║   PRODUCTION READY :  NO                                         ║
║                                                                  ║
║   بهترین وضعیت قابل ادعا:                                        ║
║   PRODUCTION CANDIDATE — OWNER ACCEPTANCE REQUIRED                ║
║                                                                  ║
╚══════════════════════════════════════════════════════════════════╝
```

**چرا `NO`:** چهار گیت بحرانی `BLOCKED` هستند و هر یک به‌تنهایی کافی است:

| گیت | موضوع | چرا مسدود |
|---|---|---|
| **G-1** | بازتولیدپذیری وابستگی | `composer.lock` وجود ندارد؛ Composer و Packagist در این محیط در دسترس نیستند |
| **G-2** | MySQL | هیچ MySQL روی این سیستم نیست؛ تمام آزمون‌ها SQLite بودند |
| **G-3** | TLS | هیچ گواهی‌ای نیست؛ هیچ درخواستی روی HTTPS اجرا نشد |
| **G-6** | cPanel | هیچ cPanel واقعی نیست؛ حداکثر staging-equivalent |

> **به‌روزرسانی ۲۰۲۶-۱۱-۲۲:** ردیف قبلی این جدول **G-7 (آزمون UI در مرورگر)** بود با دلیل «Chromium دانلود نمی‌شود».
> آن مانع **برداشته شد**: Chromium 158 از کانال npm (`@sparticuz/chromium`) استخراج و اجرا شد و UI با
> ورود و CRUD واقعی تأیید شد. **G-7 دیگر مسدود نیست.** دلیلی که `NO` را نگه می‌دارد اکنون G-6 (cPanel) است.
> شاهد: `docs/FINAL_BLOCKER_CLOSURE_REPORT.md`.

طبق قاعدهٔ پروژه: **گیت مسدود ≠ PASS**. حتی یک گیت بحرانی مسدود یا FAIL کافی است تا `PRODUCTION READY = NO`.

---

## ماتریس گیت‌ها G1–G16

| # | گیت | معیار | وضعیت | شاهد / مانع |
|---|---|---|---|---|
| **G1** | بازتولیدپذیری وابستگی | نصب از lock فایل، همان درخت را بدهد | 🔴 **BLOCKED** | `composer.lock` نیست. `tools/gates.json` → PG-1 به‌طور مستقل همین را می‌گوید |
| **G2** | دیتابیس عملیاتی (MySQL) | پشتیبان/بازیابی روی MySQL واقعی | 🔴 **BLOCKED** | `mysqlBinary: false`؛ همه چیز SQLite |
| **G3** | TLS و پروکسی | سرو روی HTTPS با گواهی واقعی | 🔴 **BLOCKED** | `anyCert: false` |
| **G4** | زمان‌بند هاست | یک اجرای بدون‌ناظر مشاهده شود | 🔴 **BLOCKED** | `cron: false`؛ cron تنظیم نشده |
| **G5** | پشتیبان فایل خصوصی + SHA-256 | آرشیو + بازگردانی با تأیید هش | 🟡 **IMPL_ONLY** | پیاده‌سازی و آزمون واحد هست (۱۲۰ assertion)؛ اجرای واقعی روی هاست وابسته به G4 |
| **G6** | نصب از صفر | نصب روی دیتابیس خالی، idempotent | ✅ **PASS** | `C4InstallFromZeroTest` ۹۶ assertion + **نصب کامل ۱۵ مرحله‌ای از آرشیو نهایی** (کش تولید، `/login` ۲۰۰) |
| **G7** | UI در مرورگر | اسکرین‌شات، کنسول، شبکه، overflow | ✅ **PASS** | **Chromium 158.0.8127.0** روی سرور HTTP واقعی (PHP-WASM `PHPRequestHandler`). ورود واقعی، CRUD واقعی، `lang=fa`/`dir=rtl`، Vazirmatn 400/500/700 **loaded**، `#F6F5F8`/`#450073`/`#211B2B` اندازه‌گیری‌شده، **۰** JS error، **۰** console error، **۰** HTTP≥400؛ موبایل ۳۹۰ و تبلت ۷۶۸ بدون overflow. جزئیات: `docs/FINAL_BLOCKER_CLOSURE_REPORT.md` §۵ |
| **G8** | Accessibility با ابزار | axe/Lighthouse + ناوبری کیبورد | 🟡 **PARTIAL** | ناوبری کیبورد با مرورگر واقعی تأیید شد (`outline: 2px solid`). `axe`/Lighthouse اجرا **نشد** — Chromium این بیلد بدون افزونه/DevTools-audit کامل است |
| **G9** | امنیت وب | CSRF، هدرها، HttpOnly، authz، XSS، mass-assign | ✅ **PASS** | `C4WebSecurityTest` **۳۶ assertion** |
| **G10** | محافظت دادهٔ مهاجرت (C-4/F11) | ۱۸ سناریو، v1 رد شود، بازیابی اتمیک | ✅ **PASS** | F11 ۲۰/۲۰، ماتریس ۱۳×۲، SIGKILL، `C4RecoveryIntegrityTest` ۵۸ assertion |
| **G11** | چرخهٔ پشتیبان/بازیابی واقعی | DB حذف‌شده بازگردانده شود و صحت تأیید شود | ✅ **PASS** | ۷ گیت پاس، `integrity_check=ok`، ۰ نقض FK، امتناع با کلید غلط |
| **G12** | صحت منطق کسب‌وکار | suite کامل بدون شکست | ✅ **PASS** | **۱۰۷/۱۰۷ سوئیت · ۲۵۰۰ assertion · ۲۴۹۹ پاس · صفر شکست** (roster v5، درخت تمیز، Chromium 158). این عدد در سه مرحله به دست آمد، نه یک‌جا: **(۱)** ۱۷ سوئیت مرورگری با `tools/dev/provision-chromium.sh` باز شد (Chromium واقعی از npm — `docs/PLAYWRIGHT_BROWSER_VALIDATION.md`)؛ **(۲)** `php-feature` کشف شد که هارنس خودش `BCRYPT_ROUNDS=4` می‌گذاشت و آن مقدار مفسر php-wasm را می‌کشت — با ۴۷ از ۵۴ کلاس هرگز اجرا نشده (اکنون ۵۴/۵۴، ۲۲۹۸ assertion — `docs/PHASE10_REGRESSION_REPORT.md`)؛ **(۳)** manifest تصاویر شاهد را از شمارش خارج کرد تا سند پس از هر اجرای مرورگری خودبه‌خود کهنه نشود (`docs/STALE_DOCUMENTS_ROOT_CAUSE.md`). ۷ سوئیت شمارش گزارش نمی‌کنند (authorization، composer-lock، composer-lock-fresh، unstyled، calendar، credential-shots، xlsx-format) — این‌ها در roster «✓ OK» هستند، نه «پاس‌شده با عدد». **این گیت فقط «همهٔ تست‌های موجود سبزند» را می‌گوید، نه «محصول بی‌عیب است»** — شکاف‌های محیط production جدا ثبت شده‌اند (`docs/PHASE9_PRODUCTION_ENVIRONMENT.md` §۴) |
| **G13** | بستهٔ انتشار عاری از اسرار | صفر `.env`/DB/کلید/لاگ در ZIP | ✅ **PASS** | بستهٔ اول **یک DB** داشت → کشف و رفع شد؛ بستهٔ نهایی صفر نشت در ۱۴ الگو |
| **G14** | مستندات بخش ۱۰ (۱۲ سند) | همه در `docs/` | ✅ **PASS** | ۱۲/۱۲ موجود (این دور ۹ سند نوشته شد) |
| **G15** | نصب‌پذیری روی cPanel واقعی | نصب روی هاست واقعی با MySQL | 🔴 **BLOCKED** | فقط مسیر Linux/SQLite آزموده شد |
| **G16** | تأیید مالک | مالک صریحاً بگوید تأیید می‌کنم | 🟠 **OWNER_DECISION** | `C-1` در `tools/gates.json` از قبل OPEN است |

**شمارش:** ✅ PASS = ۷ · 🔴 BLOCKED = ۶ · 🟡 PARTIAL/IMPL_ONLY = ۲ (G5، G8) · 🟠 OWNER_DECISION = ۱ · ❌ FAIL = ۰

> **G12 این بار از PARTIAL به PASS ارتقا یافت** — و این تنها ارتقای این دور است. برخلاف بار قبل که G12 با عدد قدیمی یک roster ۴۲ سوئیتی PASS شده بود، این PASS روی roster v5 در **درخت تمیز** و با **۲۵۰۰ assertion** اندازه‌گیری شده است.
>
> G5 و G8 هنوز PARTIAL/IMPL_ONLY هستند و **هیچ‌کدام** با این دور ارتقا نیافتند: G5 منتظر هاست واقعی است (وابسته به G4)، و G8 بدون axe/Lighthouse نمی‌تواند «assessed» شود — هر چند ناوبری کیبورد با مرورگر واقعی تأیید شد.
>
> **حکم `NO` بدون تغییر است.** G12 سبز شدن یعنی «آنچه تست کردیم سبز است»، نه «آمادهٔ انتشار». G4 (MySQL/هاست) و G15 (cPanel) و G16 (تأیید مالک) هنوز بازند، و این سه قابل جایگزینی با هیچ تعداد تست نیستند.

> **`FAIL` صفر است.** یعنی هیچ گیتی با شاهد اجرایی **شکست** نخورده — همهٔ گیت‌های باز یا مسدودند (`BLOCKED`) یا منتظر تصمیم مالک‌اند. این تفاوت مهم است: `BLOCKED` یعنی «نتوانستم اندازه بگیرم»، `FAIL` یعنی «اندازه گرفتم و خراب بود».

---

## نگاشت به گیت‌های قبلی پروژه

`tools/gates.json` هفت گیت قبلی را ثبت کرده. رابطه:

| قبلی | موضوع | وضعیت | معادل جدید |
|---|---|---|---|
| PG-1 | Composer reproducibility | BLOCKED | **G1** |
| PG-2 | MySQL backup/restore | BLOCKED | **G2** |
| PG-3 | Scheduled backup + cron | BLOCKED | **G4** |
| PG-4 | TLS + trusted proxies | BLOCKED | **G3** |
| PG-5 | Private-file backup + SHA-256 | IMPL_ONLY | **G5** |
| REQ-6-10 | کلید رمزنگاری روی هاست | BLOCKED | بخشی از **G15** |
| C-1 | تأیید هاست توسط مالک | OPEN | **G16** |

`tools/gates.json` (ساخته‌شده `2026-12-01T19:54:03Z`) به‌طور مستقل ثبت کرده:

```json
"hostObservation": {
  "composerLock": false, "composerBinary": false, "mysqlBinary": false,
  "docker": false, "cron": false, "anyCert": false
}
```

هر شش مشاهده با یافته‌های این دور هم‌خوان است.

---

## آنچه در این دور **تازه ساخته و تأیید شد**

| کار | شاهد |
|---|---|
| `vira:install-check` (۲۴ بررسی، کد خروج ۰/۱/۲) | اجرا روی DB خالی (`NOT INSTALLED`) و نصب‌شده (`ALREADY INSTALLED — 18 migrations, 1 user`) |
| `tools/release/build-package.mjs` | بستهٔ ۱۰۸٫۷ MB با vendor، ۹٬۴۴۸ entry، بازرسی نشت روی آرشیو تمام‌شده |
| **کشف نشت دیتابیس در بسته** | `.arena/phase4-backup/target.sqlite.pre-restore-*` — ۶۳ MB → ۵۲ MB، ۱۹٬۲۲۹ → ۲٬۰۲۰ entry |
| **بازیابی واقعی از صفر** | DB حذف شد، بازیابی شد، `integrity=ok`، ۰ نقض FK، ۲۴۱ ردیف، ۲۱ فایل |
| نصب از داخل ZIP | `migrate=0 tables=59 seed=0 users=1`, `must_change_password=true` |
| ۹ سند بخش ۱۰ | ← بخش بعد |

---

## ۱۲ سند بخش ۱۰

| # | سند | وضعیت |
|---|---|---|
| ۱ | `RELEASE_READINESS_MASTER.md` | ✅ همین سند |
| ۲ | `REQUIREMENTS_TRACEABILITY_MATRIX.md` | ✅ نوشته شد |
| ۳ | `SECURITY_AUDIT_FINAL.md` | ✅ نوشته شد |
| ۴ | `C4_F11_REMEDIATION.md` | ✅ (دور قبل، ۴۴۸ خط) |
| ۵ | `INSTALLATION_GUIDE_FA.md` | ✅ این دور |
| ۶ | `DEPLOYMENT_GUIDE_FA.md` | ✅ این دور |
| ۷ | `BACKUP_RESTORE_GUIDE_FA.md` | ✅ این دور |
| ۸ | `OPERATIONS_RUNBOOK_FA.md` | ✅ این دور |
| ۹ | `TEST_EVIDENCE_INDEX.md` | ✅ این دور |
| ۱۰ | `RELEASE_CHANGELOG.md` | ✅ این دور |
| ۱۱ | `OPEN_DECISIONS.md` | ✅ موجود (۵۶۱ خط) |
| ۱۲ | `KNOWN_LIMITATIONS.md` | ✅ این دور |

---

## مشکلات باقی‌مانده که **کد** نیاز دارند (نه محیط)

اینها را می‌شد همین حالا رفع کرد و رفع نشدند — پس عمدی نیستند، بدهی‌اند:

| # | مشکل | جزئیات | اولویت |
|---|---|---|---|
| L-01 | `composer.lock` غایب | نیازمند محیط با Composer؛ **نمی‌تواند در این محیط جعل شود** | **بحرانی** |
| L-02 | `vendor/` دست‌ساز | تابع L-01 | بحرانی |
| L-03 | `VIRA_BACKUP_PATH` مطلق الحاق می‌شود | یک خط کد؛ آزمون شد که خراب است | بالا |
| L-06 | `/activities` مسیر ندارد | تصمیم: بسازیم یا ماتریس را اصلاح کنیم | متوسط |
| L-12 | `VERSION` همگام‌سازی خودکار ندارد | کم‌ریسک | پایین |

---

## مسیر رسیدن به `PRODUCTION READY`

سه گام، به ترتیب وابستگی:

**گام ۱ — روی ماشین با شبکه (می‌بندد: G1, G2, G3, G4, G15)**
```bash
composer update --no-dev      # ساخت composer.lock
composer install --no-dev --classmap-authoritative
# روی Staging با MySQL و HTTPS:
php artisan migrate --force && php artisan vira:install-check
node tools/release/build-package.mjs --vendor
```

**گام ۲ — روی ماشین با مرورگر (می‌بندد: G7, G8)**
```bash
npx playwright install chromium
# اسکرین‌شات + کنسول + شبکه + overflow + axe
```

**گام ۳ — تصمیم مالک (می‌بندد: G16)**
- آیا هاست تأیید می‌شود؟
- آیا قابلیت متکی به `customer_phones` فعال می‌شود؟ (C-4)
- آیا محتوای `docs/` برای مشتری مناسب است؟ (L-11)

**پس از سه گام،** اگر هیچ گیتی `BLOCKED` نماند و مالک تأیید کند، حکم می‌تواند `PRODUCTION READY` شود. تا آن زمان: **`NO`**.

---

## بازتولید همهٔ اعداد این سند

```bash
# G6, G9, G10, G12
export APP_KEY="base64:$(node -e "console.log(require('crypto').randomBytes(32).toString('base64'))")"
node docs/tools/php-cli.mjs tests/run.php

# G11
export VIRA_BACKUP_KEY="$(node -e "console.log(Buffer.alloc(32,7).toString('base64'))")"
DB_CONNECTION=sqlite DB_DATABASE=/tmp/t.sqlite node docs/tools/php-cli.mjs artisan vira:backup
rm /tmp/t.sqlite
DB_CONNECTION=sqlite DB_DATABASE=/tmp/t.sqlite node docs/tools/php-cli.mjs artisan vira:restore <file> --force --no-interaction

# G13
node tools/release/build-package.mjs --vendor

# G1-G4, G15, G16 (مشاهدات میزبان)
python3 -c "import json; print(json.load(open('tools/gates.json'))['hostObservation'])"
```

---

## یافتهٔ بحرانی این دور: تلهٔ `APP_KEY` در نصب

**پیدا شده در حین آزمون نصب از آرشیو نهایی.** نصب را شکست و رفع شد.

### نشانه

```
/up       200     <- health green
/login    500     <- every real page dead
```

```
production.ERROR: Unsupported cipher or incorrect key length.
```

### علت

`.env.example` خط `APP_KEY=` خالی دارد. اگر اپراتور یک `APP_KEY=...` **به انتهای فایل اضافه کند** (به‌جای `key:generate` که خط را جایگزین می‌کند)، PHP اولین مقدار را می‌خواند — خالی — و هر صفحه ۵۰۰ می‌شود. `/up` سالم می‌ماند چون به رمزنگار دست نمی‌زند.

### رفع — سه لایه

| لایه | چه کرد |
|---|---|
| `vira:install-check` | سه حالت را تشخیص می‌دهد: کلید تکراری (FAIL با شمارش)، طول غلط (FAIL با طول واقعی)، معتبر (PASS) |
| `INSTALLATION_GUIDE_FA.md` §۲.۵ | هشدار صریح با متن خطای واقعی و توضیح گمراه‌کنندگی `/up` |
| `C4InstallKeyTrapTest` | **۱۳ assertion** — قاعده قفل شد تا refactor بعدی حذفش نکند |

### شاهد اجرایی هر سه حالت

| حالت | خروجی |
|---|---|
| دو خط `APP_KEY` | `25 check(s): 2 failed` — `FAIL APP_KEY duplicates … 2 times` + `FAIL APP_KEY missing` |
| کلید ۵ بایتی | `24 check(s): 1 failed` — `decodes to 5 bytes, expected 16 or 32` |
| کلید ۳۲ بایتی | `24 check(s): 0 failed` — `READY, with notes` |

### پس از رفع: نصب کامل ۱۵ مرحله‌ای روی آرشیو نهایی

`READY` → migrate ۱۸ → seed (۱ کاربر، `customer_phones` ساخته نشد، رمز bcrypt-12) → `/login` ۲۰۰ → `storage:link` → سه کش تولید → همهٔ صفحات همان نتایج. **این کامل‌ترین آزمون نصب این پروژه است.**

> **درس:** یک health check که فقط `200` می‌دهد، سلامت را ثابت نمی‌کند. `/up` باید رمزنگار را هم لمس کند، یا نباید تنها معیار پایش باشد. این در `OPEN_DECISIONS.md` به‌عنوان OD-RC-07 ثبت شد.
