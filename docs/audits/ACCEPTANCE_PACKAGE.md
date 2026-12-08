# بستهٔ پذیرش — VIRA CRM

> این فایل فهرست و خلاصه است، نه جای چهار گزارش. هر عدد از یک فایل JSON
> خوانده شده که یک ابزار نوشته است. هیچ عددی دستی در این سند نیست.

## وضعیت لحظهٔ تولید

<!-- volatile:begin -->
| | |
|---|---|
| شاخه | `arena/3b43de84-viracrm` |
| فایل‌های تغییر‌یافته | ۱۰۳ — **درخت کثیف است** |
| کامیت‌های محلی جلوتر از ریموت | ۲۵۳ |
| Push / Merge / Deploy | **انجام نشده** |

**این بلوک عکس لحظهٔ تولید است، نه وضعیت زنده.** سند نمی‌تواند SHA کامیت
خودش را بداند، پس تعداد «جلوتر از ریموت» همیشه یکی کمتر از واقعیت است و
«تغییر‌یافته» وضعیت همان ثانیه را می‌گوید. وضعیت زندهٔ درخت را با `git status`
و `git log -1` ببینید. اعدادی که این سند دربارهٔ محصول می‌دهد، کار همین چند
کامیت است.

| کامیت | تاریخ | عنوان |
|---|---|---|
| `f7fb6b0` | 2026-12-07 | feat(browser): make Chromium run here, unlocking all 17 browser suites |
| `032e2f1` | 2026-12-07 | docs(readiness): G12 was PASS on a number from a 42-suite roster |
| `8c45eab` | 2026-12-07 | fix(ui): workspace.css used a token namespace that does not exist |
| `1f8ebf9` | 2026-12-07 | fix(checks): T-ACC-03 read the roster through a formatting contract |
| `effce15` | 2026-12-07 | docs(audit): PHASE 4 security review — 5 categories, 3 defects |
| `8d4be2c` | 2026-12-07 | fix(qa): two harness bugs that made real checks unable to pass |
<!-- volatile:end -->

## ۱. چهار گزارش

این چهار گزارش پاسخ چهار پرسش متفاوت‌اند و عمداً روی هم اثر نمی‌گذارند. یک
الزام می‌تواند ۱۰۰٪ پیاده‌شده و ۰٪ مستقر باشد؛ یک عدد ترکیبی از این‌ها شبیه
پیشرفت است و معنی ندارد.

### ۱. وضعیت پیاده‌سازی محصول

- **مسیر:** `docs/audits/PRODUCT_IMPLEMENTATION_STATUS.md`
- **پرسشی که پاسخ می‌دهد:** آیا کدی وجود دارد که به این الزام پاسخ دهد؟
- **پرسشی که پاسخ نمی‌دهد:** آیا رفتار درست است.
- **آخرین به‌روزرسانی:** 2026-12-07 (کامیت `61ba0c5`)
- **حجم:** ۳۸ خط، ۳ بخش

### ۲. پوشش تست الزامات

- **مسیر:** `docs/audits/REQUIREMENT_TEST_COVERAGE.md`
- **پرسشی که پاسخ می‌دهد:** آیا این رفتار واقعاً اجرا و مشاهده شده؟
- **پرسشی که پاسخ نمی‌دهد:** آیا روی سرور شما هم درست کار می‌کند.
- **آخرین به‌روزرسانی:** 2026-12-07 (کامیت `61ba0c5`)
- **حجم:** ۱۹۹ خط، ۶ بخش

### ۳. آمادگی استقرار

- **مسیر:** `docs/audits/DEPLOYMENT_READINESS.md`
- **پرسشی که پاسخ می‌دهد:** آیا روی زیرساخت شما اجرا می‌شود؟
- **پرسشی که پاسخ نمی‌دهد:** آیا کد کامل است — این را گزارش اول می‌گوید.
- **آخرین به‌روزرسانی:** 2026-12-07 (کامیت `1f8ebf9`)
- **حجم:** ۲۶۸ خط، ۷ بخش

### ۴. وضعیت ممیزی و آمادگی پذیرش

- **مسیر:** `docs/audits/VIRA_CRM_ACCEPTANCE_STATUS.md`
- **پرسشی که پاسخ می‌دهد:** چهار وضعیت کنار هم، بدون میانگین گرفتن.
- **پرسشی که پاسخ نمی‌دهد:** هیچ پذیرشی. این فایل هیچ صفحه‌ای را تأیید نمی‌کند.
- **آخرین به‌روزرسانی:** 2026-12-07 (کامیت `61ba0c5`)
- **حجم:** ۵۶ خط، ۳ بخش

## ۲. چهار وضعیت، بدون میانگین

| وضعیت | سنجه | مقدار |
|---|---|---:|
| **پیاده‌سازی** | کد کامل | ۱۱۴ |
| | کد ناقص | ۵ |
| | مسدود | ۲ |
| **شاهد تست** | کلاس اجراشده | ۵۲ |
| | assertion | ۲۲۸۷ |
| | شکست | ۰ |
| | الزام با تست اجراشده | ۲۸ از ۱۲۱ |
| | الزام بدون تست | ۹۳ |
| **بازبینی بصری** | مسیر بازبینی‌شده | ۶۳ |
| | `REVIEWED_NO_KNOWN_DEFECT` | ۶۳ |
| | `REVIEWED_NEEDS_FIX` | ۰ |
| | `OWNER_ACCEPTED` | **۰** |
| **استقرار** | دروازه | ۵ |
| | `PROVEN` | **۰** |
| | بسته‌نشده | **۵** |

## ۳. سه اصلاح Reminder و شاهدشان

### الف. حذف پروژه، یادآور یتیم باقی می‌گذاشت

- **کامیت:** `dd70750`
- **فایل‌های تغییرکرده:** `app/Models/Project.php` (هوک `deleting`)، `app/Http/Controllers/DashboardController.php` (فیلتر ایمنی)
- **نقص در `c5e4e86`:** `grep -c deleting app/Models/Project.php` → **۰**
- **پروب مستقل:** `tools/checks/reminder-hook-safety-probe.php` → **۱۳/۱۳**
- **اثبات روی صفحه:** `tools/checks/deleted-project-not-on-dashboard-probe.php` → **۱۲/۱۲**
- **اثبات در مرورگر واقعی:** پایین‌تر، بخش ۵

### ب. داشبورد هیچ‌وقت یادآوری را نشان نمی‌داد

- **کامیت:** `866237c`
- **فایل‌های تغییرکرده:** `resources/views/dashboard.blade.php`، `app/Http/Controllers/WorkItems/WorkItemController.php`، `routes/web.php`، `resources/views/work-items/show.blade.php`
- **نقص در `c5e4e86`:** `grep -c activeReminders resources/views/dashboard.blade.php` → **۰**
- **پروب مستقل:** `tools/checks/dashboard-reminder-render-probe.php` → **۹/۹**
- **تست هارنس:** `tests/Feature/ReminderCycleTest.php` → ۲۲ assertion

### ج. هیچ راهی برای تغییر تاریخ سررسید وجود نداشت

- **کامیت:** `866237c`
- **فایل‌های تغییرکرده:** `app/Http/Controllers/WorkItems/WorkItemController.php` (متد `reschedule`)، `routes/web.php` (روت)، `resources/views/work-items/show.blade.php` (فرم)
- **نقص در `c5e4e86`:** `grep -c reschedule app/Http/Controllers/WorkItems/WorkItemController.php` → **۰**
- **تست هارنس:** `tests/Feature/ReminderCycleTest.php` (چرخه) + `tests/Feature/ProjectDateToReminderChainTest.php` (زنجیره)

## ۴. ۹۳ ردیف بدون تست

جدول کامل با یازده ستون در `docs/audits/REQUIREMENT_TEST_COVERAGE.md` است.
ستون‌ها: اولویت · REQ · CR · متن الزام · پیاده‌سازی · مسیر کد · سطح لازم · اجرا ·
ریسک · دلیل اجرا نشدن.

به ترتیب اولویت شما:

| اولویت | حوزه | ردیف |
|---|---|---:|
| ۱ | قراردادها | ۱۰ |
| ۳ | پروژه‌ها و گردش‌کار سئو | ۷ |
| ۴ | یادآوری‌ها | ۶ |
| ۵ | دسترسی‌ها و فایل‌های محرمانه | ۶ |
| ۵ | اسناد و PDF | ۷ |
| ۶ | حقوق و فیش حقوقی | ۵ |
| ۷ | کاربران، مجوزها و امنیت | ۴ |
| ۸ | اصول عمومی | ۶ |
| ۸ | رابط کاربری | ۶ |
| ۸ | بومی‌سازی | ۶ |
| ۸ | معیار پذیرش | ۹ |
| ۸ | پیکربندی | ۶ |
| ۸ | داشبورد | ۸ |
| ۸ | یادداشت‌ها | ۵ |
| ۸ | جمع‌بندی | ۲ |

**هیچ‌کدام از این‌ها VERIFIED نیستند.** ستون «اجرا» در جدول عمداً `NOT_RUN` است.

## ۵. هفت دروازهٔ استقرار

| دروازه | عنوان | وضعیت | مسئول |
|---|---|---|---|
| `PG-1` | Composer reproducibility | **PROVEN_IMPLEMENTATION_ONLY** | Deployment operator, on the build machine. Not the applicati |
| `PG-2` | MySQL backup and restore | **BLOCKED** | Deployment operator with database access. |
| `PG-3` | Scheduled backup and cron | **BLOCKED** | System administrator on the host. |
| `PG-4` | TLS and trusted proxies | **BLOCKED** | System administrator, with whoever controls the domain. |
| `PG-5` | Private-file backup and restore with SHA-256 | **PROVEN_IMPLEMENTATION_ONLY** | System administrator; the application-side behaviour is alre |

**۳ دروازه از ۵ دروازه بسته نشده است** (۲ دروازه فقط در بخش پیاده‌سازی اثبات شده و بخش میزبان آن باز است، ۰ دروازه کامل بسته شده).
دروازه‌های بسته‌نشده با موفقیت محلی یا PHP-WASM بسته نمی‌شوند — هر کدام به میزبان
واقعی نیاز دارند. جدول شش‌پرسشی برای هر دروازه در
`docs/audits/DEPLOYMENT_READINESS.md` است.

## ۶. تصمیم‌هایی که فقط شما می‌توانید بگیرید

اینها پرسش‌اند، نه توصیه. من نمی‌توانم هیچ‌کدام را به‌جای شما پاسخ دهم.

**۶.۱ — میزبان.** کدام سرور؟ `C-1` باز می‌ماند تا شما نام میزبان را تأیید کنید.

**۶.۲ — پذیرش صفحه‌ها.** ۶۳ مسیر بازبینی شده و هیچ‌کدام پذیرفته نشده.
`OWNER_ACCEPTED` صفر است. برای هر صفحه‌ای که خودتان دیدید و پذیرفتید، بگویید تا
ثبت شود — یا بگویید کدام صفحه‌ها باید اصلاح شوند.

**۶.۳ — ۹۳ ردیف بدون تست.** کدام‌ها را اول می‌خواهید؟ ترتیب پیشنهادی من همان
ترتیب خودتان است (قراردادها، مشتریان، پروژه‌ها، یادآوری‌ها…) ولی این تصمیم شماست.

**۶.۴ — چهار ردیف PARTIAL.** این‌ها نقص واقعی‌اند، نه یادداشت کهنه:

| ردیف | چه چیزی کم است |
|---|---|
| `CR-04-11` | فرم قرارداد نوع‌محور نیست؛ فقط فیلد نوع دارد |
| `CR-10-06` | HTTPS در PG-4 مسدود است |
| `CR-13-06` | «توسعهٔ گردش‌کارها» در دامنه تعریف نشده |
| `CR-15-05` | قالب‌های PDF کلاس‌اند، نه قابل ویرایش از پنل |

**۶.۵ — `CR-10-05`.** پشتیبان‌گیری زمان‌بندی‌شده، مسدود به PG-3.

**۶.۶ — کلید رمزنگاری.** `REQ-6-10` مسدود است تا کلید روی هاست شما نصب شود.

## ۷. اجرای Preview برای بررسی دستی

دستور کامل در `docs/audits/PREVIEW-GUIDE.md` است. خلاصه:

```bash
export APP_KEY="base64:$(node -e "console.log(require('crypto').randomBytes(32).toString('base64'))")"
export APP_ENV=local PHP_WASM_PATH=/tmp/phpwasm/node_modules
export DB_CONNECTION=sqlite DB_DATABASE=/tmp/vira-preview.sqlite
node tools/preview-serve.mjs --port=8080
```

این دستورها در همین سندبوکس اجرا شده‌اند: `GET /login` → **HTTP 200**، ورود →
**302**، داشبورد → **HTTP 200 · ۴۵۳۹۰ بایت**.

## ۸. محدودیتی که باید بدانید

**هیچ اسکرین‌شاتی از HEAD گرفته نشده.** ۵۲۰ تصویر موجود در
`docs/design/visual-audit/captures/` از کامیت `fae47db` هستند و از
کامیت‌های بعدی نیستند. دلیلش این است که Chromium در این سندبوکس نصب نیست و نصبش
به شبکه‌ای نیاز دارد که در دسترس نیست.

آنچه به‌جایش دارم: خروجی HTTP واقعی از سروری که واقعاً اجرا شد، و HTML
رندرشده‌ای که پنل در آن هست و بعد از حذف پروژه نیست. این رفتار را اثبات می‌کند؛
ظاهر را نه.

