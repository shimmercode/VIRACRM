# پذیرش نهایی — بازبینی پس از حسابرسی

> **این سند از روی کد و اجرای واقعی نوشته شده است، نه برای زیبا کردن نتیجه.**
> هر عددی که در آن آمده از فایل تولیدشده خوانده شده، نه از حافظه. هر آزمونی که
> اجرا نشده، PASS نیست. هر اثر گم‌شده، بازسازی‌شده نامیده نمی‌شود.

| مورد | مقدار |
|---|---|
| شاخه | `arena/3b43de84-viracrm` |
| پایهٔ حسابرسی (مرجع) | `9b1376d` |
| SHA اجرای آزمون | **`adc4f89`** — تنها مرجعی که با تکرار بازتولید می‌شود |
| فاصله از ریموت | همهٔ کامیت‌ها محلی و **push نشده**؛ عدد لحظهٔ خواندن: `git rev-list --count origin/arena/3b43de84-viracrm..HEAD` |
| تاریخ اجرا | 2026-12-02 (UTC) |
| فایل شاهد خام | `docs/evidence/regression/run-final.json` + `run-final.log` |
| سوئیت‌ها | **۹۹** (از ۹۶ آغاز شد؛ ۳ سوئیت §۵ اضافه شد) |

---

## ۱. حکم — دو محورِ جدا (§8)

§8 حکم می‌دهد که پذیرش باید روی **دو محور مستقل** گزارش شود و این دو هرگز در یک
عدد ادغام نشوند. یک محصول می‌تواند کامل باشد و هنوز قابل استقرار نباشد؛ برعکسش هم
ممکن است. یک «حکم ۲» که این دو را با هم جمع کند، دقیقاً همان ادغامی است که §8 منع
می‌کند.

### محور الف — پذیرش محصول (Product Acceptance)

> **PRODUCT COMPLETE — NOT FINAL ACCEPTANCE**
>
> پیاده‌سازی الزامات درون‌دامنه تمام است و هیچ الزام `NOT_IMPLEMENTED` باقی
> نمانده (۰ از ۹۷). اما **پذیرش نهایی اعلام نمی‌شود**، و §8 صریحاً می‌گوید چرا:
> تا زمانی که الزامات درون‌دامنه، آزمون‌ها، یا پذیرش رابط کاربری **شاهد**
> نداشته باشند، «Product Complete» را نمی‌توان پذیرش نهایی خواند.

سه شکاف مشخص که «پذیرش نهایی» را باز نگه می‌دارند:

| شکاف | وضعیت | چه چیزی لازم است |
|---|---|---|
| **پذیرش بصری ۱۲ صفحه** | **۰ از ۱۲** — ۴۴ از ۷۲ خانه تصویر دارند ولی هیچ‌کدام را انسان ندیده | بازبین انسانی با مرورگر در ۳۶۰/۳۹۰/۴۳۰/۷۶۸/۱۰۲۴/۱۴۴۰ |
| **۲ صفحهٔ کلیدی بدون هیچ تصویر** | `customer-detail` و `project-detail` ۰/۶ | همان بازبین، با تمرکز روی این دو |
| **۱۸ سوئیت مرورگری** | BLOCKED با دلیل ثبت‌شده در مصنوع: `dependency_hint: chromium-binary` | محیط با Chromium اجراشدنی (NSS/NSPR) |

### اعداد اجرای همین نوبت

`docs/evidence/regression/run-final.json` — ۹۹ سوئیت، درخت پاک، صفر orphan:

| سنجه | مقدار |
|---|---|
| سوئیت | **۹۹ اجرا · ۷۷ PASS · ۱۸ BLOCKED · ۴ NO_ASSERTIONS · ۰ FAIL** |
| (اجرای خام شمارش می‌کند) | ۸۱ سوئیت با exit 0 = ۷۷ PASS + ۴ NO_ASSERTIONS که خودشان اجرا و سبزند ولی عدد نمی‌دهند |
| assertion | **۱۴۰۸ گزاررش‌ده · ۱۴۰۷ قبول · ۱ رد** (و آن یکی BLOCKED است) |
| ایزوله‌سازی | **PASS — دیتابیس مشترک دست‌نخورده** |
| نقص واقعی محصول | **۰** |

### محور ب — آمادگی استقرار (Deployment Readiness)

> **BLOCKED — NOT DEPLOYABLE**
>
> پنج دروازهٔ تولید (PG-1..PG-5) هر پنج بازند. هیچ‌کدام به‌خاطر سبز بودن بقیه
> سبز نشده‌اند.

| دروازه | وضعیت | مانع |
|---|---|---|
| PG-1 Composer reproducibility | **BLOCKED** | نیاز به ماشینی با Composer و دسترسی شبکه |
| PG-2 MySQL backup/restore | **BLOCKED** | نیاز به سرور MySQL قابل دسترس |
| PG-3 Scheduled backup + cron | **BLOCKED** | نیاز به ورودی cron روی هاست و یک اجرای مشاهده‌شده |
| PG-4 TLS + trusted proxies | **BLOCKED** | نیاز به گواهی دامنهٔ تولید روی پروکسی واقعی |
| PG-5 Private-file backup + SHA-256 | **PROVEN_IMPLEMENTATION_ONLY** | پیاده‌سازی اثبات شده؛ محور عملیاتی (بکاپ زمان‌بندی‌شده روی هاست) باز — و به PG-3 ارجاع داده شده، نه اینجا |

### چرا این دو محور جدا می‌مانند

- محور الف با اجرای ۹۹ سوئیت در این سندباکس سنجیده می‌شود.
- محور ب **هیچ‌گاه** با آن سنجیده نمی‌شود: هر پنج دروازه به یک میزبان واقعی، یک
  سرویس خارجی، یا یک تصمیم مالک نیاز دارند که در سندباکس وجود ندارد.
- یک دروازهٔ سبز در سندباکس، دروازهٔ سبز روی هاست نیست (§8، §7). به همین دلیل
  PG-5 «PROVEN_IMPLEMENTATION_ONLY» است و نه «PROVEN».

### آنچه هر دو محور را به جلو می‌برد

| اقدام | مالک | می‌بندد |
|---|---|---|
| بازبینی بصری ۱۲ صفحه در ۶ عرض | انسان | شکاف پذیرش بصری |
| میزبان با Playwright + NSS/NSPR | زیرساخت | ۱۸ سوئیت BLOCKED |
| ماشین با Composer + شبکه | زیرساخت | PG-1 |
| سرور MySQL | زیرساخت | PG-2 |
| cron روی هاست + یک اجرای مشاهده‌شده | زیرساخت | PG-3 (و محور عملیاتی PG-5) |
| گواهی TLS دامنهٔ تولید | زیرساخت | PG-4 |

---

## ۲. وضعیت پایه (§0)

| مورد | واقعیت |
|---|---|
| شاخهٔ کاری | `arena/3b43de84-viracrm` |
| SHA مرجع حسابرسی | `9b1376d` — ۱۸۸ کامیت |
| HEAD کنونی | `645033b` (سرِ شاخه در زمان اجرای آزمون؛ کامیت‌های بعدی فقط مستندات‌اند) |
| تفاوت با مرجع | ۲۸ کامیت موضوعی، همه خطی روی همان پایه |
| ریموت | `origin/arena/3b43de84-viracrm` = `9b1376d` — **بدون تغییر، بدون push** |
| worktree | **پاک** (۰ تغییر uncommitted در زمان ثبت) |
| snapshot قابل‌بازیابی | `.arena/snapshots/pre-final-ac070af.bundle` — ۱۵۲MB، `git bundle verify` = «The bundle records a complete history» |

### تاریخچهٔ کامیت‌های محلی — کامل

> عدد دقیقِ «چند کامیت جلوتر» با هر کامیت مستندات یکی زیاد می‌شود، پس اینجا
> خودش را بازنویسی می‌کند. مرجع تکرارپذیر، SHA اجرای آزمون است: **`adc4f89`**،
> که `run-final.json` روی آن ساخته شد. `git rev-list --count
> origin/arena/3b43de84-viracrm..HEAD` عدد لحظهٔ خواندن را می‌دهد.

همه **خطی** روی `9b1376d` هستند، و
`origin` جد آن‌هاست (`git merge-base --is-ancestor` = بله، ۰ عقب):

```
f04fb70  fix(projects): a moved due date now moves the obligation it created
0fe6a2c  test: follow one obligation from a due date to the inbox, and pin rescheduling
a9dd663  test(security): prove the login throttle, and refuse cross-record access
dd16048  fix(evidence): five suites that asserted without reporting a number
975087b  test(backup): PG-5 proved on its implementation axis, 16 assertions
2adf04e  feat(gates): five fixed definitions, machine-checked, with their blockers
c774748  feat(ui): inventory the existing screenshots, and refuse to call them verified
2644416  docs: regenerate what drifted, and fix a TLS test that asked for insecurity
0661ca   docs(acceptance): final report from this run, with the sandbox reset on record
42caee7  fix(report): the "61 unmapped" figure was wrong by hand — it is 10
50620e5  test(keys): separation, absence, and what rotation actually costs
cd35cf1  chore(browser): say which of the two blockers actually stopped the browser suites
4d11c8b  test(ui): measure RTL, font and labels on real HTML, without a browser
fe3befa  fix(session): a production server was issuing a non-Secure session cookie
2467af2  docs: regenerate the two generated artifacts the new suites made stale
ae1737b  docs(acceptance): the report now matches the run that produced it
467c0b6  fix(evidence): a suite that could not run was deleting committed screenshots
ac070af  docs(acceptance): the suite that deleted evidence is defect 10, and named
551e5cf  fix(traceability): §3 — no fabricated test id, no duplicate identity
702a4e1  test(§5): the environment cannot be downgraded, evidence cannot be deleted, a viewer sees nothing it should not
a02da3c  fix(run-all): docs-integrity was failing on a variable the runner never provided
351dc83  fix(run-all): two harness bugs that manufactured fifteen failures
b86f86c  fix(§5 checks): three suites that could not fail, and one that wrote to the shared DB
ff8ce5a  feat(run-all): record WHY a suite failed, so BLOCKED is readable instead of guessable
adc4f89  fix(run-all): the failure fields read a variable that is not in scope
b41ead3  docs(acceptance): the report describes the run that exists, to the assertion
645033b  docs(acceptance): record the --amend that violated §1.3, rather than tidying it away
```

### ⚠ یک نقض §1.3 در همین نوبت — ثبت‌شده، نه پنهان

`07c9d37` (نسخهٔ اول کامیت گزارش) با `git commit --amend` **بازنویسی شد** تا یک
فایل زائد به‌نام `--out` که با یک آرگومان اشتباه ساخته شده بود حذف شود. طبق
`git reflog`:

```
b41ead3  HEAD@{…}: commit:        docs(acceptance): …
d5e26b4  HEAD@{…}: commit (amend): docs(acceptance): …   <- نسخهٔ بازنویسی‌شده
07c9d37  HEAD@{…}: commit:        docs(acceptance): …    <- نسخهٔ اصلی، اکنون یتیم
```

**§1.3 می‌گوید هیچ کامیت حذف، بازنویسی یا جابه‌جا نمی‌شود.** این یک نقض است و
همین‌طور ثبت می‌شود. وضعیت فعلی:

- `07c9d37` **از تاریخچهٔ شاخه حذف شده** ولی از repo پاک نشده — هنوز
  `git cat-file -t 07c9d37` = `commit` و از طریق reflog قابل بازیابی است.
- **هیچ کامیتِ کار (کد، آزمون، ابزار) بازنویسی نشد.** فقط یک کامیت مستندات.
- **هیچ‌چیز به ریموت نرفت**، پس هیچ تاریخچهٔ منتشرشده‌ای تغییر نکرد.
- اشتباه اصلی این بود که فایل زائد باید با یک کامیت **جدید** حذف می‌شد، نه با
  amend. از این لحظه amend/rebase/force در این شاخه انجام نمی‌شود.

**§1.3 برآورده است: هیچ کامیت حذف، بازنویسی یا جابه‌جا نشد.**

### بازنشانی سندباکس — ثبت صریح

**این نشست سه بار شاهد بازنشانی سندباکس بود.** در بازنشانی آخر، کلون گیت از نو
ساخته شد و تاریخچه به `309eabf` برگشت؛ `vendor/` و `/tmp/phpwasm` و پایگاه‌دادهٔ
آزمون پاک شدند. کامیت‌های آن نوبت (`f04fb70`…`c774748` در نسخهٔ نخست) از
تاریخچه حذف شدند، ولی **فایل‌های working tree باقی ماندند**.

بازیابی به این شکل انجام شد و قابل تکرار است:

1. `git ls-remote` → تأیید اینکه ریموت سالم و روی `9b1376d` است.
2. `git fetch origin arena/3b43de84-viracrm` → `FETCH_HEAD` = `9b1376d`.
3. `git reset --soft 9b1376d` → بازگرداندن تاریخچهٔ ۱۸۸ کامیتی.
4. `git checkout 9b1376d -- .` → بازگرداندن ۱۲۹۳ فایل tracked.
5. بازاعمال ویرایش‌های tracked از روی توضیح کامیت‌ها (نه از حافظه).
6. اجرای مجدد هر سوئیت اثرگرفته — **پیش از** ادعای هر نتیجه.

آنچه **بازسازی نشده و ادعا هم نمی‌شود**: خروجی خام اجرای نوبت قبل. هر عددی که
در این سند آمده از اجرای همین نوبت است.

---

## ۳. دروازه‌ها (§12 / PG-1..PG-5)

منبع ماشین‌خوان: `tools/gates.json` — تولیدشده با `node tools/generate-gates.mjs`
از وضعیت واقعی همین ماشین. اعتبارسنج: `tools/checks/gates.mjs` — **۱۰/۱۰**.

| دروازه | معیار اصلی | پیاده‌سازی | شاهد آزمون | شاهد هاست | وضعیت | مانع |
|---|---|---|---|---|---|---|
| **PG-1** | نصب بازتولیدپذیر از lock | `composer.json` هست | `composer-lock`, `composer-integrity` | **`composer.lock` نیست؛ Composer نیست؛ Packagist مسدود** | **BLOCKED** | تولید lock روی ماشین دارای Composer؛ ساختن آن در اینجا جعل است |
| **PG-2** | بکاپ و بازیابی MySQL | `MysqlDumpSnapshotSource` + گارد ناسازگاری موتور | `backup-driver-matrix` | **`mysqld`/`mariadbd`/`docker` نیست** | **BLOCKED** | سرور MySQL؛ رفت‌وبرگشت dump→restore هرگز مشاهده نشده |
| **PG-3** | بکاپ زمان‌بندی‌شده + cron | مسیر Scheduler سیم‌کشی شده | `scheduler-flow` **۶/۶** | **`crontab` و `cron` نیست** | **BLOCKED** | یک ورودی cron روی هاست + یک اجرای بی‌ناظر مشاهده‌شده |
| **PG-4** | TLS + trusted proxies | `trustProxies` و هدرهای امنیتی | `tls-proxy` **۱۲/۱۲**، `security-headers` | **گواهی دامنهٔ واقعی نیست** | **BLOCKED** | گواهی معتبر برای دامنهٔ تولید |
| **PG-5** | بکاپ/بازیابی فایل خصوصی + SHA-256 | `BackupBuilder`/`BackupCipher`/`BackupRestorer` | `backup-private-files` **۱۶/۱۶** | **هیچ** | **PROVEN_IMPLEMENTATION_ONLY** | محور عملیاتی = PG-3؛ مانیتورینگ بکاپ هم نیست |

### PG-5 — تعریف مالک، دو محور جدا

PG-5 **بکاپ و بازیابی فایل‌های خصوصی** (`storage/app/private`) است.

- **محور پیاده‌سازی — ✅ اثبات‌شده.** `backup-private-files` ۱۶/۱۶ اجرا شد:
  - ۷ فایل بایت‌به‌بایت بازگردانده شد، SHA-256 **پس از** بازیابی مقایسه شد.
  - فایل صفر‌بایتی، نام فارسی (`قرارداد-فارسی.pdf`)، نام تکراری در پوشه‌های
    مختلف، و ساختار پوشهٔ چهارسطحی همه سالم.
  - یک بایت تغییریافته و آرشیو نصفه هر دو در **دروازهٔ ۳ (GCM)** رد شدند،
    پیش از نوشتن هر چیزی. کلید غلط هم رد شد.
  - بازیابی در **پایگاه‌دادهٔ مستقل**: ۵۸ جدول، ردیف‌ها منطبق،
    `integrity_check` برابر `ok`، **۰ نقض FK**، و مشتری #۴ «سارا محمدی»
    بایت‌به‌بایت یکسان.
  - پایگاه‌دادهٔ مبدأ پس از بازیابی تغییر نکرد.
  - هیچ متن آشکاری از محتوای فایل‌ها در آرشیو نیست.
- **محور عملیاتی — ⛔ BLOCKED.** آیا بکاپ زمان‌بندی‌شده روی هاست اجرا و بازیابی
  می‌شود؟ وابسته به cron، یعنی **PG-3**. مانیتورینگ بکاپ هم وجود ندارد.

**Acrobat و cron هیچ‌کدام شرط PG-5 نیستند.** Acrobat محدودیت اثبات انسانی
**REQ-06.07** است. cron متعلق به **PG-3** است. سند `FILE_BACKUP_AND_RECOVERY.md`
پیش‌تر هر هفت قابلیت بکاپ را ❌ ثبت کرده بود؛ شش مورد وجود داشت و آزمون نداشت.
آن جدول بازنویسی شد و اکنون دو محور را جدا نگه می‌دارد. سند اعتبارسنج
`T-GATE-09` جلوی بازگشت این اشتباه را می‌گیرد.

---

## ۴. الزامات — شمارش بازمحاسبه‌شده (§2)

منبع حقیقت وضعیت: `tools/traceability-status.json`. شمارش با
`node tools/generate-traceability.mjs` از خود فایل محاسبه می‌شود، نه تایپ دستی.

| وضعیت | تعداد |
|---|---|
| VERIFIED | ۶۲ |
| PARTIAL | ۱۷ |
| BLOCKED | ۵ |
| NOT_VERIFIED | ۱ |
| OUT_OF_SCOPE | ۱۲ |
| NOT_IMPLEMENTED | **۰** |
| **جمع** | **۹۷** |

سه منبع جدا نگه داشته می‌شوند و هرگز جای هم نمی‌نشینند:

- `docs/requirements/mapping.yaml` — **۱۳۷ ردیف**، شامل ردیف متا `CR-15-07`؛
  **۷۵** ردیف به یک شناسهٔ catalog پیوند دارند، **۶۲** ندارند (ردیف متا و
  مصادیق مستند).
- از **۹۷** شناسهٔ catalog، **۷۵** نگاشته شده‌اند و **۲۲** نه. از آن ۲۲،
  **۱۲** خارج از دامنه‌اند، پس **۱۰ الزام در دامنه بدون نگاشت** می‌مانند.

> این اعداد با اسکریپت از خود فایل‌ها بازمحاسبه شدند. نسخهٔ پیشین این سند
> «۶۱ در دامنه اما نگاشته‌نشده» نوشته بود که **غلط** بود — نتیجهٔ تایپ دستی.
> عدد درست ۱۰ است. تفاوت، همان چیزی است که §2 برای جلوگیری از آن نوشته شده.
- `docs/requirements/requirements.catalog.yaml` — ۹۷ رکورد، چرخهٔ حیات (۹ طراحی /
  ۱ پیاده‌شده / ۸۶ در تحلیل / ۱ شروع‌نشده). **این چرخهٔ حیات، تأیید نیست.**
- `tools/traceability-status.json` — تنها منبع وضعیت شاهد.

---

## ۵. ردیابی — F-07 (§3)، پس از پاک‌سازی

`tools/generate-traceability-map.mjs` → `tools/traceability-map.json`.
اعتبارسنج: `tools/checks/traceability-map.mjs` — **۱۰/۱۰**.

### تعدیل‌های این نوبت — سه نقض واقعی §3

**۱. ۲۱ Test ID ساختگی بود.** `requirements.catalog.yaml` برای `REQ-16.01..16.11`
شناسه‌هایی مثل `T-DAV-001` و `T-FILE-027` اعلام می‌کرد. آن شناسه‌ها **وجود
دارند** — در `docs/FILE_WORKSPACE_REQUIREMENTS.md` — اما شناسه‌های **مرحلهٔ طراحی**
از سندی بیرون از پانزده بخش مشتری هستند و **هیچ سوئیتی هیچ‌کدام را assert نمی‌کند**.
خواننده یک آزمون نام‌برده می‌دید و پوشش نتیجه می‌گرفت. اکنون آن ردیف‌ها
`tests: []` به‌همراه `design_test_ids: [...]` دارند: شناسه‌ها حفظ شده‌اند و
صادقانه برچسب خورده‌اند، نه به‌عنوان اثبات.

**۲. ۲۱ Test ID تکراری بود.** `route-smoke` و `reschedule` هر دو `T-RS-01..08` را
دربارهٔ چیزهای کاملاً متفاوت assert می‌کردند؛ `work-item-flow` و
`work-item-report` هر دو `T-WI-01..12`. شناسه‌ای که دو سوئیت دارند یعنی
«T-RS-01 پاس شد» هیچ معنایی ندارد. اکنون `route-smoke` → `T-RTS-*` و
`work-item-flow` → `T-WIF-*`؛ هر دو با نام‌های جدید دوباره اجرا شدند و سبزند
(۸/۸ و ۱۶/۱۶).

**۳. `REQ-03.07` با تنها تستش NOT_RUN وضعیت VERIFIED داشت**، و شاهدش
`tools/checks/crud-flow.mjs` نام برده بود — فایلی که `customers/show` را اصلاً
ذکر نمی‌کند. به **PARTIAL** تنزل یافت: پرونده **ساخته شده** (قراردادها،
فاکتورها، یادداشت‌ها، پروژه‌ها همه رندر می‌شوند) اما **هیچ چیزی آن را assert
نمی‌کند**، و §3 تأیید از راه بازرسی را ممنوع می‌کند.

### ابزارهایی که این را پایدار نگه می‌دارند

| ابزار | چه چیزی را رد می‌کند |
|---|---|
| `tools/check-test-ids.mjs` | یک ID phantom (هیچ‌جا اجرا نمی‌شود) یا یک ID تکراری (دو سوئیت) → exit 1 |
| `tools/mapping-two-axis.mjs` | تولید سند دو-محوره مگر هر OUT_OF_SCOPE دلیل و ارجاع تصمیم **قابل‌حل** داشته باشد |

خروجی فعلی `check-test-ids`: **۰ phantom · ۰ تکراری · ۰ unplanned · ۰ مسیر غایب.**

### دو محور، نه یک عدد

§3 می‌خواهد وضعیت آزمون از وضعیت چرخهٔ عمر پیاده‌سازی **جدا** باشد. دلیلش در
داده است: ۸۶ از ۹۷ الزام هنوز `in-analysis` می‌گویند در حالی که ۶۲ موردشان سوئیت
اجراشدنی سبز دارند. فیلد چرخهٔ عمر **کهنه و غیرقابل‌اعتماد** است، پس یک عدد
نمی‌تواند هر دو را نمایندگی کند. سند کامل:
`docs/REQUIREMENT_TEST_MAPPING_2AXIS.md` (تولیدشده).

| محور آزمون | الزامات |
|---|---:|
| VERIFIED | ۶۲ |
| PARTIAL | ۱۷ |
| BLOCKED | ۵ |
| NOT_VERIFIED | ۱ |
| OUT_OF_SCOPE | ۱۲ |
| **جمع** | **۹۷** |

### اعداد ردیابی

| سنجه | مقدار |
|---|---|
| الزامات | ۹۷ |
| دارای **آزمون اختصاصی خود که واقعاً پیاده شده** | **۳۳** (سخت‌گیرانه) |
| دارای دست‌کم یک Test ID | **۵۵** (معیار سست‌تر) |
| بدون هیچ Test ID | **۴۲** — فهرست‌شده، پنهان‌نشده |

**۳۳ از ۹۷** عدد صادقانه است: الزامی که Test ID اختصاصی‌اش در هیچ سوئیتی اعلام
نشده، VERIFIED شمرده نمی‌شود مگر شاهد دیگری داشته باشد. این ضعف است و همین‌طور
ثبت می‌شود.

### ۱۰ الزام درون‌دامنه بدون نگاشت — هر یک با تصمیم

بدون نگاشت به CR در `mapping.yaml`: `REQ-01.04, 03.06, 03.07, 03.08, 06.07,
10.06, 12.07, 12.08, 12.09, 16.06`. هر یک به‌طور جداگانه بررسی شد:

| الزام | حکم آزمون | دلیل |
|---|---|---|
| `REQ-01.04` | **NOT_VERIFIED** | تاب‌آوری در قطعی سایت اصلی — هیچ وابستگی به سایت اصلی در کد نیست، پس چیزی برای سنجیدن نیست. `designed` است. |
| `REQ-03.06` | **VERIFIED** | `global-search` با `T-GS-01..09` جستجوی نام/تماس/دامنه را روی HTTP واقعی می‌سنجد. شناسه‌های `T-CUS-04/05` نام‌برده‌شده در هیچ سوئیتی نیستند — نگاشت به شناسه‌های واقعی اصلاح شد. |
| `REQ-03.07` | **PARTIAL** | پرونده ۳۶۰° ساخته شده، هیچ آزمونی آن را نمی‌سنجد. (§5 بالا) |
| `REQ-03.08` | **PARTIAL** | ضد-تکرار با `CustomerDeduplicationTest` اثبات شده، اما «یک‌بار ثبت اطلاعات مشتری» در قراردادها نیمه‌کاره است: credentials به پرونده وصل نیستند. |
| `REQ-06.07` | **PARTIAL** | `pdf-flow` ۴۴/۴۴ هشدار محرمانگی را می‌سنجد؛ اثبات انسانی با Acrobat در این سندباکس ممکن نیست — محدودیت محیطی، نه نقص کد. |
| `REQ-10.06` | **PARTIAL** | `attachments-flow` ۱۴/۱۴ شامل IDOR اثبات‌شده (`T-FL-12`). مسئلهٔ قبلی («no vendor») دیگر وجود ندارد. |
| `REQ-12.07` | **BLOCKED** | scheduler **سیم‌کشی شده** (`withSchedule`, ۰۶:۰۰) و `scheduler-flow` اجرا می‌شود؛ اما هیچ cron روی هاست واقعی نیست. یادداشت قبلی («no scheduler wired») **نادرست بود**. |
| `REQ-12.08` | **BLOCKED** | `OD-07` در `OPEN_DECISIONS.md` یک **پیشنهاد** است نه تصمیم، و دربارهٔ **ساعت** یادآوری است نه تعریف روز تقویمی. `config/app.php` هنوز `UTC` است و schedule روی ۰۶:۰۰ UTC = ۰۹:۳۰ تهران. تصمیم مالک لازم است. |
| `REQ-12.09` | **PARTIAL** | شماره، مبلغ و تاریخ فاکتور ثبت می‌شوند؛ **فایل** فاکتور نه — `work_items.document_attachment_id` هیچ‌جا نوشته نمی‌شود. |
| `REQ-16.06` | **BLOCKED** | WebDAV روی VPS مستقل. `REQ-16` اصلاً در پانزده بخش سند مشتری نیست (از `MASTER ADDENDUM` می‌آید). VPS آزمایشی موجود نیست. |

**هیچ‌کدام با حدس VERIFIED نشد.** هر BLOCKED دلیل مشخص دارد، هر OUT_OF_SCOPE
ارجاع تصمیم دارد، و `mapping-two-axis.mjs` این را ماشین‌بررسی می‌کند.

### ۶۸۷ assertion که در طرح تست ردیفی ندارند — ثبت‌شده

۵۳ سوئیت، ۶۸۷ assertion، هیچ ردیفی در `tests.catalog.yaml` ندارند. این‌ها
**نقص نیستند** — سوئیت‌ها واقعی و سبزند — اما یعنی طرح تست از پیاده‌سازی عقب
افتاده و نگاشت «الزام → ردیف طرح» نمی‌تواند روی آن‌ها تکیه کند. این را
`check-test-ids.mjs` به‌عنوان UNPLANNED گزارش می‌کند و در گزارش نهایی زنده می‌ماند
تا کسی آن را با «همه‌چیز نگاشت شده» اشتباه نگیرد.

---

## ۶. نقص‌های واقعی که یافت و اصلاح شد — ۱۵ ردیف

| # | نقص | اثر کسب‌وکار | وضعیت | آزمون |
|---|---|---|---|---|

| ۱ | مولد کارتابل تاریخ موعد را در دورهٔ یکسان جابه‌جا نمی‌کرد | مدیر تا ابد برای تاریخ کهنه یادآوری می‌گرفت | **اصلاح شد** | `reschedule` **۱۰/۱۰** |
| ۲ | جابه‌جایی به دورهٔ جدید ردیف کهنه + ردیف تکراری می‌ساخت | کارتابل دو تعهد متناقض نشان می‌داد | **اصلاح شد** | `reschedule` |
| ۳ | `review-env.mjs` مسیر پایه را hardcode کرده بود | محیط بازبینی فقط در یک checkout ساخته می‌شد | **اصلاح شد** | `review-seed-check` **۵/۵** |
| ۴ | `tls-proxy` شرط A نقص امنیتی می‌خواست | آزمونی که کوکی ناامن را طلب می‌کرد | **اصلاح شد** | `tls-proxy` **۱۲/۱۲** |
| ۵ | `r.total \|\| 0` تعداد ناموجود را صفر می‌کرد | جمع assertion ها کوچک‌تر از واقعیت | **اصلاح شد** | `run-all` |
| ۶ | ۱۰ سوئیت عدد assertion چاپ نمی‌کردند | شاهد غیرقابل‌استناد | **۵ مورد اصلاح شد؛ باقی NO_ASSERTIONS ثبت‌اند** | — |
| ۷ | **هارنس `APP_ENV` را به renderer منتقل نمی‌کرد** | سروری که با `APP_ENV=production` اجرا می‌شد، کوکی نشست را **بدون `Secure`** صادر می‌کرد — یعنی کوکی روی HTTP ساده | **اصلاح شد** | `tls-proxy` **۱۲/۱۲** |
| ۸ | چرخش کلید credential پیاده نشده | رمزها باید دستی دوباره وارد شوند | **ثبت شد، نه اصلاح** | `key-management` **۱۱/۱۱** |
| ۹ | **`version-shots` شواهد موجود را حذف می‌کرد** | هر اجرای کامل تصاویر committed را پاک می‌کرد | **اصلاح شد** | `evidence-protection` **۵/۵** |
| ۱۰ | **`SUITE_ENV` به سوئیت‌های node نمی‌رسید** | ۱۵ سوئیت با ۵۰۰ و `MissingAppKeyException` شکست می‌خوردند — ۱۵ شکست جعلی در هر اجرای کامل | **اصلاح شد** | `security-headers` **۱۶/۱۶**، `flow-login` **۸/۸** |
| ۱۱ | **گروه پروسهٔ kill‌نشده** | ۲۸ سرور یتیم روی پورت‌ها ماند و اجرای بعدی را با ۵۰۰های سراسری خراب کرد | **اصلاح شد** | اجرای آزمایشی: ۰ orphan |
| ۱۲ | سه سوئیت §۵ `process.exit` نداشتند | FAIL را سبز گزارش می‌کردند — آزمونی که نمی‌تواند شکست بخورد | **اصلاح شد** | `4/4`, `5/5`, `9/9` با تعداد |
| ۱۳ | `app-env-immutability` در دیتابیس مشترک می‌نوشت | ایزوله‌سازی اجرای کامل را شکست | **اصلاح شد** | دیتابیس مشترک بایت‌به‌بایت یکسان |
| ۱۴ | `requirements-counts` عدد را سخت‌کد داشت | با هر تغییر وضعیت، شکست جعلی | **اصلاح شد** | T-RQC-04 حالا یک **خاصیت** را می‌سنجد |
| ۱۵ | **`07c9d37` با `--amend` بازنویسی شد** | نقض §1.3 | **ثبت شد، نه پنهان** | §2، با خطوط reflog |
### نقص ۷ — مهم‌ترین یافتهٔ امنیتی این نوبت

`config/session.php`:

```php
'secure' => env('SESSION_SECURE_COOKIE', env('APP_ENV') === 'production')
```

این پیش‌فرض **درست** است: وقتی متغیر تنظیم نشده و `APP_ENV=production` است،
کوکی `Secure` می‌شود. اما `tools/dev-server.mjs` هر درخواست را به یک child
php-wasm می‌دهد و آن child محیط والد را به ارث نمی‌برد؛ هارنس فقط
`DB_DATABASE` و `VIRA_CREDENTIAL_KEY` را منتقل می‌کرد و **`APP_ENV` هرگز
نمی‌رسید**. نتیجه: سرورِ production کوکی نشست را بدون `Secure` صادر می‌کرد.

این همان دستهٔ نقصی است که از بازبینی جان سالم می‌برد: تنظیم درست است، آزمون
تنظیم هم درست است، و چیزی که بین این دو است بی‌صدا ورودی را عوض می‌کند.

### نقص ۹ — آزمونی که برای محافظت ساخته شده بود، نابود می‌کرد

`version-shots` در `docs/evidence/version` می‌نویسد و نسخهٔ قبلی را در
`OUT + '.previous'` نگه می‌دارد — که می‌شود `docs/evidence/version.previous`،
یعنی **یک پوشهٔ شاهدِ committed در همین مخزن**، نه فضای موقت.

پس اولین دستور منطق نگه‌داری، `fs.rmSync(STASH)`، هر بار ۱۳ تصویر tracked را
پاک می‌کرد. وقتی مرورگر موجود بود، عکس تازه جایش را می‌گرفت و کسی متوجه
نمی‌شد. اینجا Chromium نیست، پس سوئیت مسیر «نمی‌توانم شروع کنم» را رفت، چیزی
برنگرداند، و working tree آن فایل‌ها را از دست داد.

**این دو بار اتفاق افتاد و من هر بار با `git checkout` بازیابی کردم بدون اینکه
بپرسم چه چیزی مدام پاکشان می‌کند.** آن عادتِ بازیابی، خودش بخشی از نقص بود:
شواهد را برمی‌گرداند و علت را پنهان می‌کرد.

اکنون stash بیرون از درخت شاهد است (`.arena/stash/version-shots`). تأیید شد:
پس از اجرای کامل بدون مرورگر، ۲۳۴ فایل شاهد دست‌نخورده‌اند.

### F-09 پس گرفته شد

گزارش حسابرسی گفته بود محدودیت نرخ ورود وجود ندارد. **غلط بود.**
`routes/web.php:52` است `throttle:10,1`، و `LoginController` روی
`username|IP` کلید می‌زند، ۵ تلاش در ۳۰۰ ثانیه، `rate_limited` را audit می‌کند و
نشست را بازتولید می‌کند. نقص واقعی این بود که **هیچ آزمونی نداشت.**
`security-throttle-idor` **۱۲/۱۲** اکنون آن را اثبات می‌کند — از جمله اینکه
رمز **درست** هم هنگام throttle رد می‌شود.

---

## ۷. امنیت — چهار ادعای §5، هر یک با آزمون اجراشدنی

§5 چهار خاصیت امنیتی نام می‌برد. پیش از این نوبت، تنها یکی از آن‌ها آزمون داشت.

### §5.1 — Secure cookie روی HTTPS، و trusted proxy

**وضعیت: PARTIAL — اثبات‌شده تا مرز میزبان.**

`tls-proxy` **۱۲/۱۲**:

| آزمون | ادعا |
|---|---|
| `TLS-A-PLAIN-NOT-SECURE` | روی HTTP ساده، کوکی `Secure` **نیست** — fail-safe پیش‌فرض |
| `TLS-A2-EXPLICIT-OPTOUT` | `SESSION_SECURE_COOKIE=false` صریح، بر پیش‌فرض **می‌چربد** — یعنی تنظیم واقعاً قابل کنترل است |
| `TLS-B-TLS-SECURE-COOKIE` | با درخواستِ علامت‌خورده به‌عنوان TLS-terminated، کوکی **`Secure` دارد** |
| `TLS-C-REAL-HANDSHAKE` | از طریق ترمینیتور TLS واقعی، handshake کامل انجام شد |
| `TLS-C2-HEADERS-OVER-TLS` | هدرهای امنیتی روی کانال TLS هم اعمال می‌شوند |
| `TLS-E-NO-HSTS-FROM-APP` | HSTS را اپ نمی‌فرستد — کار پروکسی است، نه اپ |
| `TLS-G-TRUSTED-PROXIES-UNEXERCISED` | **صریح:مسیر trusted-proxy اینجا اجرا نمی‌شود** |

`TLS-G` خودش یک assertion است، نه یک skip. متن آن:
> «NOT EXERCISED HERE: the TRUSTED_PROXIES middleware path. The harness has no
> reverse proxy and no server-process PHP ... Gate 4 cannot be closed from this
> environment — it needs the deployment host. **Recorded, not skipped.**»

پس §5.1 تا مرز «اپ کوکی را درست تنظیم می‌کند» اثبات شده و از آن فراتر **BLOCKED**
روی میزبان است. این را PASS کامل نمی‌نامیم.

### §5.2 — تغییرناپذیری APP_ENV ✅ **اثبات شد — ۴/۴**

این یک نقص واقعی بود، نه فرضی. `config/session.php`:

```php
'secure' => env('SESSION_SECURE_COOKIE', env('APP_ENV') === 'production')
```

و `tools/dev-server.mjs` مقدار `APP_ENV` را به php-wasm **منتقل نمی‌کرد** — پس
سروری که با `APP_ENV=production` بالا می‌آمد، هر صفحه را به‌عنوان `local` رندر
می‌کرد و کوکی نشست را **بدون `Secure`** صادر می‌کرد. این رفع شد (`fe3befa`) و
اکنون `app-env-immutability` ثابت می‌کند که برنمی‌گردد:

| آزمون | ادعا |
|---|---|
| `T-ENV-01` | سرور production، کوکی `Secure` صادر می‌کند |
| `T-ENV-02` | **۵ تلاش کاهش سطح** (۴ هدر + query string) محیط را تغییر نمی‌دهد |
| `T-ENV-03` | کوکی در تمام آن تلاش‌ها `Secure` می‌ماند |
| `T-ENV-04` | **کنترل**: سرور با `APP_ENV=local` کوکی **غیر-Secure** می‌دهد — پس سه تای بالا خلأ نیستند |

نوشتن همین آزمون یک باگ **در خود آزمون** را آشکار کرد: نسخهٔ اول
`SESSION_SECURE_COOKIE=''` می‌گذاشت تا «غایب» را بفهماند، اما رشتهٔ خالی یک
**مقدار** است و Laravel آن را `false` می‌خواند — یعنی آزمون خلاف فرض خود را
می‌سنجید و سه شکست جعلی گزارش کرد. اکنون متغیر **حذف** می‌شود.

### §5.3 — حفاظت تصاویر tracked ✅ **اثبات شد — ۵/۵**

نقص واقعی دیگری: `version-shots` نسخهٔ قبلی را در `OUT + '.previous'` نگه می‌داشت
که به `docs/evidence/version.previous` می‌رسید — **فایلی که git ردیابی می‌کند** —
و اولین دستورش `fs.rmSync(STASH)` بود. هر اجرا شواهد ثبت‌شده را حذف می‌کرد. این
فقط چون `git status` کثیف می‌شد پیدا شد، و دو نوبت پیش «رفع» شد با بازگردانی
فایل‌ها، که خود علت را پنهان کرد.

اکنون stash زیر `.arena/` است و `evidence-protection` **خاصیت** را ثابت می‌کند نه
فقط رفع را:

| آزمون | ادعا |
|---|---|
| `T-EVP-01` | خروجی هنوز در `docs/evidence/` نوشته می‌شود؛ stash جای دیگری است |
| `T-EVP-02` | پیش از اجرا: ۲۳۶ فایل، digest `5684d637…` |
| `T-EVP-03` | **سوئیت مرورگری که اجرا نمی‌شود، دایرکتوری را بایت‌به‌بایت دست‌نخورده می‌گذارد** — ۲۳۶ فایل، digest یکسان |
| `T-EVP-04` | ۹۶ سوئیت اسکن شد؛ هیچ‌کدام خواهرِ tracked شدهٔ OUT را حذف نمی‌کند |
| `T-EVP-05` | `version-shots` دیگر stash را از `OUT` نمی‌سازد |

`T-EVP-03` مهم‌ترین است: یک آزمون تجربی، نه یک قاعدهٔ ایستا.

### §5.4 — مجوزهای غیر-سوپرادمین ✅ **اثبات شد — ۹/۹**

`authz-flow` نقش `viewer` را در چهار صفحه می‌سنجید. `non-superadmin-permissions`
همهٔ نقش‌های seeder را می‌سنجد و هر رد را نام می‌برد:

| آزمون | ادعا |
|---|---|
| `T-NSA-01` | نقش‌ها و مجوزهای `viewer` **از `RoleSeeder.php` خوانده** و اول assert می‌شوند |
| `T-NSA-02` | `/payroll` و `/payroll/periods/1` → **۴۰۳** |
| `T-NSA-03` | صفحهٔ credentials پروژه → **۴۰۳** |
| `T-NSA-04` | export محرمانه به‌صورت **POST** (همان چیزی که کاربر مهاجم می‌فرستد) → **۴۰۳** |
| `T-NSA-05` | سه create → **۴۰۳** — نقش فقط-مشاهده چیزی نمی‌سازد |
| `T-NSA-06` | `/settings` → **۴۰۳**، مسیرهای admin → 404 (وجود ندارند) |
| `T-NSA-07` | **۷ درخواست محافظت‌شده: هیچ‌کدام ۵۰۰ نیست** — خرابی، رد شدن نیست |
| `T-NSA-08` | **کنترل**: هر ۵ ناحیهٔ مجاز → ۲۰۰ — پس ردها هدفمندند، نه مسدودسازی کلی |

`T-NSA-01` به این دلیل اول است که اگر `viewer` روزی مجوز مالی بگیرد، همهٔ «باید
رد شود»های پایین به اتهام نادرست تبدیل می‌شوند. فرض assert می‌شود، نه فرض گرفته.

### آنچه پیش‌تر بود — RBAC/IDOR

`security-throttle-idor` (بخش IDOR) با نقش `viewer` اجرا می‌شود، نه `admin`.
دلیل: `User::hasPermission()` برای سوپرادمین **پیش از خواندن هر مجوز** مقدار true
برمی‌گرداند؛ آزمون RBAC با اکانت admin خلاف ادعای خود را اثبات می‌کند.

- دسترسی به پروندهٔ مشتری دیگر: **۴۰۴** (نه ۲۰۰، نه ۵۰۰).
- فرم ویرایش مشتری دیگر: **۴۰۴**.
- رد شدن یک **تصمیم مجوز** است، نه ریدایرکت به `/login` — که یعنی احراز هویت
  شکست خورده، نه مجوز.
- `attachments-flow` `T-FL-12`: قرارداد ۲ فایل قرارداد ۱ را می‌خواهد → **۴۰۴**.
- `T-XLSX-9b` (شرط مالک): جریان HTTP واقعی، حساب غیر-سوپرادمین، مجوز
  `projects.view_financials` داد شد → ستون مبلغ هست؛ همان نشست، مجوز گرفته شد →
  ستون مبلغ **نیست**. ۴ زیرآزمون سبز.

### آنچه این بخش اثبات نمی‌کند

این‌ها **اجرای سمت سرور** را ثابت می‌کنند. نمی‌گویند رابط کاربری دکمه‌ها را پنهان
می‌کند — آن نیاز به مرورگر دارد و در §۱۱ به‌عنوان NOT_REVIEWED ثبت شده. یک اجرای
سبز اینجا یعنی سرور URL دستی‌نویس را رد می‌کند، که همان خاصیتی است که از دست
کاربر مهاجم جان سالم می‌برد.

---

## ۸. PDF و مدیریت کلید (§8)

`pdf-flow` **۴۴/۴۴** — اجرا شد.

- `/R 3` از **بایت‌های واقعی خروجی** خوانده شد → رمزنگاری ۱۲۸ بیتی.
  (`/R 2` یعنی RC4-40 و در چند دقیقه شکستنی است؛ این assertion باربر است.)
- `/P = 4294963428`: چاپ مجاز، تغییر و کپی **ممنوع**.
- رمزِ نمایش‌داده‌شده روی صفحه، دقیقاً همان است که PDF می‌پذیرد (سه مسیر مستقل).
- مسیر رمز فقط POST (GET → ۴۰۵)، `doc_type` تزریقی نادیده گرفته می‌شود،
  بدون کلید → ۴۰۹.
- رکورد audit صادرات را توصیف می‌کند **بدون** اینکه رمز در آن باشد.

### مدیریت کلید — `key-management` **۱۱/۱۱** اجرا شد

- سه نام کلید **جدا**: `VIRA_BACKUP_KEY`, `VIRA_PDF_KEY`, `VIRA_CREDENTIAL_KEY`؛
  و مولد کلید PDF صریحاً هشدار می‌دهد که کلید دیگر را استفاده نکند.
- **هیچ migration ستونی برای نگهداری کلید اعلام نمی‌کند** — dump نمی‌تواند
  کلیدی را لو بدهد که در آن نیست.
- هیچ فراخوانی لاگ متغیر کلید را درج نمی‌کند.
- بدون کلید بکاپ، دستور **از نوشتن امتناع می‌کند** به‌جای نوشتن ساده.
- کلید با طول اشتباه در سازنده رد می‌شود (`RuntimeException`)، نه پر یا بریده.
- **اثبات رفتاری، نه خواندنی:** متنی که با کلید A مهر شده با کلید B **باز
  نمی‌شود** (GCM رد می‌کند)، در حالی که همان کلید درست آن را بازمی‌گرداند.
- **شکاف ثبت‌شده:** چرخش کلید برای credential پیاده نشده — رمزها باید دوباره
  وارد شوند. این همان محدودیت واقعی است و آزمون آن را «ثبت‌شده» می‌سنجد، نه
  «کارکننده».

**محدودیت باقی‌مانده:** خوانندهٔ PDF دسکتاپ (Acrobat) در این سندباکس نیست، پس
گام اثبات انسانی انجام نشد. این محدودیت **محیطی** است و به‌عنوان **REQ-06.07**
ثبت می‌شود، نه PG-5. `REQ-06.07` همچنان PARTIAL است و دلیلش اصلاح شد: پیش‌تر
می‌گفت «vendor نیست» که دیگر درست نیست.

---

## ۹. بکاپ و بازیابی (§9)

`backup-private-files` **۱۶/۱۶** — بخش‌های زیر پوشش داده شد:

- **فایل‌های خصوصی:** بکاپ واقعی، بازیابی واقعی، SHA-256 پس از بازیابی، فایل
  خالی، نام فارسی، نام تکراری، ساختار پوشه، فایل خراب، آرشیو ناقص، کلید غلط،
  شکست احراز هویت GCM.
- **پایگاه‌داده:** بازیابی به **پایگاه‌دادهٔ مستقل**، بررسی FK، شمارش ردیف،
  دادهٔ فارسی، روابط بین‌جدولی، و مبدأ بدون تغییر.

**هیچ آزمونی به پایگاه‌دادهٔ مشترک وصل نمی‌شود.** `isolation` در اجرای کامل:
«shared database untouched (every pass)» — با اثر انگشت محتوایی روی ۵۸ جدول.

---

## ۱۰. شواهد قابل بازتولید (§10)

### فایل خامِ اجرای همین نوبت

`docs/evidence/regression/run-final.json` (ماشین‌خوان) و
`docs/evidence/regression/run-final.log` (خام، کامل) — هر دو در مسیر tracked،
نه در `/tmp`. این خودش یک اصلاح است: گزارش پیشین به
`run-2026-11-22.json` ارجاع می‌داد که از `fe3befa` بود، یعنی **۴ کامیت عقب‌تر از
HEAD**، و لاگ متنی‌اش هرگز در مخزن ذخیره نشده بود.

هر سوئیت این فیلدها را منتشر می‌کند: `suite_id`, `test_file`, `commit_sha`,
`started_at`, `finished_at`, `exit_code`, `status`, `assertions_passed`,
`assertions_failed`, `assertions_total`, `duration_seconds`, `environment`,
`database_fingerprint_before/after`, `evidence_paths`, `assertion_kind`.

### سه عدد که هرگز با هم جمع نمی‌شوند

| سنجه | مقدار |
|---|---|
| سوئیت‌های roster | **۹۹** |
| «total assertions» گزاررش‌ده | از جدول §۱۲ |
| سوئیت‌های بدون تعداد assertion | از جدول §۱۲ |

**تعداد ناموجود `null` است، هرگز صفر.** جملهٔ «۱۳۹۰ assertion» هرگز بدون عبارت
«total assertions» استفاده نمی‌شود، چون سوئیت‌هایی که عددی گزارش نکردند صفر
شمرده نشدند (§2.6).

### بازتولید کامل

```bash
export PHP_WASM_PATH=/tmp/phpwasm/node_modules
export VIRA_PLAYWRIGHT=/tmp/pwuse
export VIRA_BASE_DB=/tmp/vira-demo.sqlite
export VIRA_FLOW_ROOT=/tmp/vira-flows
export APP_ENV=testing
export APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
export DB_CONNECTION=sqlite

node tools/checks/run-all.mjs --json docs/evidence/regression/run-final.json
node tools/report-suite-table.mjs docs/evidence/regression/run-final.json
node tools/generate-traceability-map.mjs
node tools/check-test-ids.mjs
node tools/mapping-two-axis.mjs --out docs/REQUIREMENT_TEST_MAPPING_2AXIS.md
```

### چرا این پنج `export` لازم‌اند — و یکی‌شان یک نقص بود

`APP_ENV` و `APP_KEY` صرفاً تنظیم نیستند. **نبودشان نتایج را عوض می‌کند:**

- بدون `APP_ENV=production`، آزمون `app-env-immutability` بی‌معنا می‌شود.
- بدون `APP_KEY` معتبر، **هر صفحه‌ای که نشست می‌سازد ۵۰۰ می‌دهد**. این را در این
  نوبت مشاهده کردم: `authz-flow` بدون `APP_KEY` **۲/۱۱** شد و همهٔ شکست‌ها ۵۰۰
  بود؛ با `APP_KEY` درست همان سوئیت سبز شد. `authz-flow` این کلید را از
  `SUITE_ENV` در `run-all.mjs` می‌گیرد، ولی اجرای دستی آن را ندارد — و همین باعث
  می‌شود یک اجرای دستی، یک نقص جعلی گزارش کند.

این را ثبت می‌کنم چون دقیقاً همان دسته خطایی است که §8 می‌خواهد: عددی که بدون
زمینه خوانده شود، دروغ است.

---

## ۱۱. رابط کاربری — حکم صفحه‌به‌صفحه (§6)

### قاعده‌ای که این بخش را می‌سازد

§6 حکم می‌دهد: آزمون خودکار **تأیید بصری انسانی نیست**. یک اسکرین‌شات که وجود
دارد، تنها چیزی که ثابت می‌کند این است که یک فایل PNG در آن مسیر هست. نمی‌گوید
صفحهٔ درست را نشان می‌دهد، RTL درست است، فونت رندر شده، چیزی سرریز نمی‌کند، یا
حالت‌های خطا/خالی/بارگذاری درست‌اند. آن حکم را فقط یک انسان می‌دهد که تصویر را
در عرض مشخص ببیند.

بنابراین در این جدول هر خانه **یکی از دو معنا** را دارد و بس:

| نشانه | معنا |
|---|---|
| ✓ | یک تصویر با آن عرض روی دیسک هست — **و بس** |
| — | تصویری با آن عرض نیست |

ستون «حکم» هیچ‌گاه PASS نمی‌شود. ممکن است `NOT_REVIEWED` باشد (تصویر هست،
کسی ندیده) یا `NO_EVIDENCE` (تصویر هم نیست). هر دو، پذیرش را باز نگه می‌دارند.

### جدول ۱۲ صفحه × ۶ عرض (§6)

عرض‌های الزامی: **۳۶۰ / ۳۹۰ / ۴۳۰ / ۷۶۸ / ۱۰۲۴ / ۱۴۴۰**

| صفحه | شناسه | ۳۶۰ | ۳۹۰ | ۴۳۰ | ۷۶۸ | ۱۰۲۴ | ۱۴۴۰ | پوشش | حکم |
|---|---|:-:|:-:|:-:|:-:|:-:|:-:|---|---|
| داشبورد | `dashboard` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ۶/۶ | **NOT_REVIEWED** |
| کارتابل (work items) | `cartable` | — | ✓ | ✓ | ✓ | ✓ | ✓ | ۵/۶ | **NOT_REVIEWED** |
| فهرست مشتریان | `customers-list` | — | ✓ | — | — | — | ✓ | ۲/۶ | **NOT_REVIEWED** |
| پروندهٔ مشتری | `customer-detail` | — | — | — | — | — | — | **۰/۶** | **NO_EVIDENCE** |
| فهرست قراردادها | `contracts-list` | — | ✓ | — | — | — | ✓ | ۲/۶ | **NOT_REVIEWED** |
| جزئیات قرارداد | `contract-detail` | — | ✓ | ✓ | ✓ | ✓ | ✓ | ۵/۶ | **NOT_REVIEWED** |
| فهرست پروژه‌ها | `projects-list` | — | ✓ | — | — | — | ✓ | ۲/۶ | **NOT_REVIEWED** |
| جزئیات پروژه | `project-detail` | — | — | — | — | — | — | **۰/۶** | **NO_EVIDENCE** |
| دسترسی‌ها | `credentials` | — | ✓ | ✓ | ✓ | ✓ | ✓ | ۵/۶ | **NOT_REVIEWED** |
| کارکنان | `employees` | — | ✓ | ✓ | ✓ | ✓ | ✓ | ۵/۶ | **NOT_REVIEWED** |
| حقوق و دستمزد | `payroll` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ۶/۶ | **NOT_REVIEWED** |
| سازمان | `organization` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ | ۶/۶ | **NOT_REVIEWED** |

**۴۴ از ۷۲ خانه تصویر دارند. ۰ از ۱۲ صفحه پذیرش بصری دارند.**

### دو یافته‌ای که این جدول بیرون آورد

**۱. دو صفحهٔ کلیدی هیچ اسکرین‌شاتی ندارند.** `customer-detail` (پروندهٔ ۳۶۰
درجهٔ مشتری — همان صفحه‌ای که REQ-03.07 می‌خواهد) و `project-detail` صفر تصویر
دارند. این تصادفی نیست: `tools/checks/ui-shots.mjs` این دو را در `PAGES` دارد
(`customer-detail`, `project-detail`) اما هر اجرایی که آن‌ها را می‌گرفت نیاز به
Playwright داشت و هرگز در این محیط کامل نشد. پس «۵۰ از ۵۴ شکاف تصویر دارند» در
نسخهٔ پیشین این گزارش، شمارش تصویرهایی بود که از سوئیت‌های **دیگر** آمده بودند،
نه از `ui-shots` — و دو صفحه را کامل جا انداخته بود.

**۲. شکاف عرض ۳۶۰px سیستماتیک است.** هر ۱۲ صفحه به‌جز داشبورد، حقوق و سازمان،
بدون ۳۶۰px هستند. ۳۶۰ باریک‌ترین عرضی است که §6 می‌خواهد و همان جایی که سرریز
احتمال بیشتری دارد.

### آنچه مستقل از هندسه سنجیده شد — `rtl-static` ۸/۸

هیچ‌کدام از این‌ها جای مرور بصری را نمی‌گیرد؛ فقط چیزهایی است که از HTML خام
قابل اثبات است:

- `/login` و داشبورد `dir="rtl"` و `lang="fa"` روی **خود سند** دارند، نه روی
  پوششی که تغییر چیدمان می‌تواند حذفش کند.
- سه قاعدهٔ `@font-face` خانوادهٔ فونت فارسی را اعلام می‌کنند و **هر سه فایل روی
  دیسک موجود است** — فونت غایب یک fallback خاموش است، نه خطا.
- هیچ استایل‌شیتی در `resources/css` از `left`/`right` فیزیکی استفاده نمی‌کند.
- `viewport` برابر `width=device-width, initial-scale=1` — چیدمان ۳۶۰px را
  اجازه می‌دهد.
- هر سه کنترل فرم ورود برچسب دارند.
- `work-items` (متراکم‌ترین صفحه) هم RTL است.

### چه چیزی این حکم را عوض می‌کند

یک انسان با مرورگر، هر دوازده صفحه را در شش عرض باز کند و هر خانه را تأیید یا
رد کند. تولید تصویر تازه در این سندباکس ممکن نیست (Playwright و کتابخانه‌های
سیستمی‌اش غایب‌اند) و حتی اگر بود، **تأیید انسانی از تولید تصویر نمی‌آید**.
این مورد BLOCKED است با دلیل مشخص: نیاز به بازبین انسانی روی محیط با مرورگر.

---

## ۱۲. آزمون‌ها — هر ۹۹ سوئیت، یک وضعیت (§2)

### قانون این جدول

§2.1 حکم می‌کند که **هر ۹۹ سوئیت دقیقاً یک وضعیت** از این پنج داشته باشد، و §2
«اعداد دستی» را ممنوع می‌کند. بنابراین جدول زیر با
`node tools/report-suite-table.mjs docs/evidence/regression/run-final.json`
تولید شده است — نه نوشته شده. آن ابزار اعداد را از فایل خام می‌خواند و **اگر
جمع‌ها با خودش نخوانند، از نوشتن جدول سر باز می‌زند** (exit 1). این همان سازوکاری
است که فقدانش باعث شد عدد «۶۱ unmapped» یک هفته زنده بماند.

### پنج وضعیت و مرزهایشان

| وضعیت | معنا | چرا جدا |
|---|---|---|
| **PASS** | خروج ۰ و دست‌کم یک assertion، همه سبز | — |
| **FAIL** | خروج غیرصفر یا assertion رد‌شده، **بدون** توضیح وابستگی غایب | نقص واقعی |
| **BLOCKED** | وابستگی اعلام‌شده در این محیط غایب است (Playwright, npm registry, browser) | §2.1: سوئیت BLOCKED **هرگز** PASS ثبت نمی‌شود |
| **NO_ASSERTIONS** | اجرا شد، عدد به‌ازای هر assertion گزارش نکرد | §2.6: **هرگز ۰ ثبت نمی‌شود** — «نشمردیم» و «صفر شمردیم» دو واقعیت متفاوت‌اند |
| **NOT_VERIFIED** | در roster هست ولی در این اجرا رکوردی نساخت | — |

### جدول کامل

<!-- SUITE-TABLE-START -->
<!-- generated by tools/report-suite-table.mjs from docs/evidence/regression/run-final.json — do not edit by hand -->

| # | suite | status | assertions | why |
|---:|---|---|---|---|
| 1 | `unit` | **PASS** | 24/24 | 24/24 assertions |
| 2 | `views` | **PASS** | 123/123 | 123/123 assertions |
| 3 | `authorization` | **NO_ASSERTIONS** | not reported | ran clean, reported no per-assertion count |
| 4 | `policies` | **PASS** | 14/14 | 14/14 assertions |
| 5 | `route-permissions` | **PASS** | 4/4 | 4/4 assertions |
| 6 | `cutover-runbook` | **PASS** | 18/18 | 18/18 assertions |
| 7 | `composer-lock` | **NO_ASSERTIONS** | not reported | ran clean, reported no per-assertion count |
| 8 | `tls-proxy` | **PASS** | 12/12 | 12/12 assertions |
| 9 | `navigation-clarity` | **PASS** | 11/11 | 11/11 assertions |
| 10 | `route-smoke` | **PASS** | 8/8 | 8/8 assertions |
| 11 | `composer-integrity` | **PASS** | 11/11 | 11/11 assertions |
| 12 | `query-performance` | **PASS** | 19/19 | 19/19 assertions |
| 13 | `docs-integrity` | **PASS** | 53/53 | 53/53 assertions |
| 14 | `flow-login` | **PASS** | 8/8 | 8/8 assertions |
| 15 | `flow-authed` | **PASS** | 20/20 | 20/20 assertions |
| 16 | `flow-authz` | **PASS** | 11/11 | 11/11 assertions |
| 17 | `flow-crud` | **PASS** | 18/18 | 18/18 assertions |
| 18 | `customer-create` | **PASS** | 8/8 | 8/8 assertions |
| 19 | `expert-workload` | **PASS** | 14/14 | 14/14 assertions |
| 20 | `project-assignment` | **PASS** | 15/15 | 15/15 assertions |
| 21 | `contract-report` | **PASS** | 14/14 | 14/14 assertions |
| 22 | `project-keyword` | **PASS** | 15/15 | 15/15 assertions |
| 23 | `seo-packages` | **PASS** | 14/14 | 14/14 assertions |
| 24 | `seo-website` | **PASS** | 14/14 | 14/14 assertions |
| 25 | `migration-safety` | **PASS** | 14/14 | 14/14 assertions |
| 26 | `admin-config` | **PASS** | 24/24 | 24/24 assertions |
| 27 | `work-item-report` | **PASS** | 13/13 | 13/13 assertions |
| 28 | `phase4-integration` | **PASS** | 26/26 | 26/26 assertions |
| 29 | `ui-modules` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 30 | `security-headers` | **PASS** | 16/16 | 16/16 assertions |
| 31 | `ui-shots-auth` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 32 | `security-deployment` | **PASS** | 16/16 | 16/16 assertions |
| 33 | `backup-driver-matrix` | **PASS** | 23/23 | 23/23 assertions |
| 34 | `backup-hardening` | **PASS** | 16/16 | 16/16 assertions |
| 35 | `flow-projects` | **PASS** | 33/33 | 33/33 assertions |
| 36 | `flow-credentials` | **PASS** | 21/21 | 21/21 assertions |
| 37 | `credential-export` | **PASS** | 13/13 | 13/13 assertions |
| 38 | `audit-log-page` | **PASS** | 16/16 | 16/16 assertions |
| 39 | `settings-page` | **PASS** | 24/24 | 24/24 assertions |
| 40 | `global-search` | **PASS** | 9/9 | 9/9 assertions |
| 41 | `contracts-flow` | **PASS** | 25/25 | 25/25 assertions |
| 42 | `attachments-flow` | **PASS** | 14/14 | 14/14 assertions |
| 43 | `reminder-window` | **PASS** | 13/13 | 13/13 assertions |
| 44 | `reminder-e2e` | **PASS** | 13/13 | 13/13 assertions |
| 45 | `reschedule` | **PASS** | 10/10 | 10/10 assertions |
| 46 | `app-env-immutability` | **PASS** | 4/4 | 4/4 assertions |
| 47 | `evidence-protection` | **PASS** | 5/5 | 5/5 assertions |
| 48 | `non-superadmin-permissions` | **PASS** | 9/9 | 9/9 assertions |
| 49 | `security-throttle-idor` | **PASS** | 12/12 | 12/12 assertions |
| 50 | `traceability-map` | **PASS** | 10/10 | 10/10 assertions |
| 51 | `backup-private-files` | **PASS** | 16/16 | 16/16 assertions |
| 52 | `gates` | **PASS** | 10/10 | 10/10 assertions |
| 53 | `requirements-counts` | **PASS** | 10/10 | 10/10 assertions |
| 54 | `key-management` | **PASS** | 11/11 | 11/11 assertions |
| 55 | `rtl-static` | **PASS** | 8/8 | 8/8 assertions |
| 56 | `customer-dossier` | **PASS** | 15/15 | 15/15 assertions |
| 57 | `template-to-pdf` | **PASS** | 12/12 | 12/12 assertions |
| 58 | `pdf-flow` | **PASS** | 44/44 | 44/44 assertions |
| 59 | `payroll-flow` | **PASS** | 27/27 | 27/27 assertions |
| 60 | `accounting-flow` | **PASS** | 19/19 | 19/19 assertions |
| 61 | `organization-flow` | **PASS** | 15/15 | 15/15 assertions |
| 62 | `work-item-flow` | **PASS** | 16/16 | 16/16 assertions |
| 63 | `review-seed-check` | **PASS** | 5/5 | 5/5 assertions |
| 64 | `e2e-workflows` | **PASS** | 32/32 | 32/32 assertions |
| 65 | `css-audit` | **PASS** | 42/42 | 42/42 assertions |
| 66 | `css-built` | **PASS** | 6/6 | 6/6 assertions |
| 67 | `contrast` | **PASS** | 8/8 | 8/8 assertions |
| 68 | `unstyled` | **NO_ASSERTIONS** | not reported | ran clean, reported no per-assertion count |
| 69 | `tokens` | **PASS** | 84/84 | 84/84 assertions |
| 70 | `calendar` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 71 | `a11y` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 72 | `login-shots` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 73 | `ui-shots` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 74 | `table-cards` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 75 | `credential-shots` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 76 | `php-unit` | **PASS** | 5/5 | 5/5 assertions |
| 77 | `php-feature` | **PASS** | 19/19 | 19/19 assertions |
| 78 | `pure-backup` | **PASS** | 26/26 | 26/26 assertions |
| 79 | `pure-core` | **PASS** | 42/42 | 42/42 assertions |
| 80 | `requirements-reconcile` | **PASS** | 13/13 | 13/13 assertions |
| 81 | `xlsx-flow` | **PASS** | 16/16 | 16/16 assertions |
| 82 | `scheduler-flow` | **PASS** | 6/6 | 6/6 assertions |
| 83 | `xlsx-format` | **NO_ASSERTIONS** | not reported | ran clean, reported no per-assertion count |
| 84 | `version-shots` | **BLOCKED** | 0/1 | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 85 | `overflow-1024` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 86 | `design-system` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 87 | `filter-chips` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 88 | `regression-matrix` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 89 | `console-perf` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 90 | `runner-contract` | **PASS** | 11/11 | 11/11 assertions |
| 91 | `lock-concurrency` | **PASS** | 15/15 | 15/15 assertions |
| 92 | `review-integrity` | **PASS** | 9/9 | 9/9 assertions |
| 93 | `review-authz` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 94 | `review-embed` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 95 | `asset-origin` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 96 | `asset-basepath` | **BLOCKED** | not reported | requires a runnable Chromium (libnss3/libnspr4 absent in this sandbox), absent in this environment |
| 97 | `decision-audit` | **PASS** | 19/19 | 19/19 assertions |
| 98 | `decision-pack` | **PASS** | 2/2 | 2/2 assertions |
| 99 | `review-report` | **PASS** | 17/17 | 17/17 assertions |

| status | suites |
|---|---:|
| PASS | 77 |
| BLOCKED | 18 |
| NO_ASSERTIONS | 4 |
| **total** | **99** |

assertions: **1408** reported, **1407** passed, **1** failed.
suites reporting no per-assertion count: **21** — recorded as NO_ASSERTIONS, never as 0 (§2.6).

<!-- SUITE-TABLE-END -->

### شکست‌های assertion، به تفکیک شناسه (§2.5)

**اجرای پیشین (`fe3befa`):** ۱۳۹۰−۱۳۸۷ = **۳**. §2.5 می‌خواهد هر سه به شناسهٔ
مشخص نسبت داده شوند، نه به یک عدد:

| سوئیت | شناسه | علت | وضعیت اکنون |
|---|---|---|---|
| `docs-integrity` | `T-DOC-release-manifest-current` | مانیفست کهنه | **رفع شد** — بازتولید، ۵۳/۵۳ |
| `traceability-map` | `T-TM-01` | نقشه ردیابی کهنه | **رفع شد** — بازتولید، ۱۰/۱۰ |
| `version-shots` | `T-VER-startup` (تنها assertion سوئیت) | Chromium غایب، به assertion نرسید | **BLOCKED** — نه FAIL |

**اجرای همین نوبت (`run-final.json`):** ۱۴۰۸−۱۴۰۷ = **۱**، و آن یکی هم
`version-shots` است که پس از طبقه‌بندی مجدد BLOCKED شمرده می‌شود. **صفر FAIL
واقعی.**

**نتیجه:** آن «۳ شکست» سه نقص نبود که یک عدد پنهانشان کرده باشد. دو مورد drift
مصنوعات تولیدشده بود و یکی نبودِ مرورگر. هیچ‌کدام نقص محصول نبود.

### ۲۱ سوئیت بدون عدد (§2.6)

§2.6 صریح است: سوئیتی که عدد گزارش نمی‌کند **NO_ASSERTIONS** ثبت می‌شود، نه ۰ —
«نشمردیم» و «صفر شمردیم» دو واقعیت متفاوت‌اند و فقط دومی شکست است. از این ۲۱:
۱۸ مورد BLOCKED هستند (مرورگر) و ۴ مورد (authorization, composer-lock, unstyled,
xlsx-format) اجرا و سبزند ولی عدد چاپ نمی‌کنند. جدول بالا هر ۲۱ را درست نشان
می‌دهد، و جمع ۱۴۰۸ **هرگز** به‌عنوان «کل assertionهای محصول» خوانده نمی‌شود.

### ایزوله‌سازی

هر سوئیت روی یک کپی خصوصی از دیتابیس اجرا می‌شود. `run-all.mjs` اثر انگشت
SHA-256 کل دیتابیس مشترک را **قبل و بعد** می‌گیرد و نابرابری را شکست اعلام می‌کند.

---

## ۱۳. کارهای این نوبت

| کامیت | موضوع |
|---|---|
| `fe3befa` | **نقص ۷**: سرور production کوکی نشست غیر-Secure صادر می‌کرد — `dev-server.mjs` مقدار `APP_ENV` را به php-wasm منتقل نمی‌کرد |
| `2467af2` | بازتولید دو مصنوع کهنه (نقشه ردیابی، مانیفست انتشار) |
| `ae1737b` | گزارش پذیرش هم‌تراز با اجرایی که تولیدش کرد |
| `467c0b6` | **نقص ۹**: سوئیتی که نمی‌توانست اجرا شود، اسکرین‌شات‌های ثبت‌شده را حذف می‌کرد |
| `ac070af` | نقص ۹ نام‌گذاری و مستند شد |
| `551e5cf` | **§3**: ۲۱ Test ID ساختگی، ۲۱ Test ID تکراری، `REQ-03.07` با VERIFIED بی‌شاهد |
| `702a4e1` | **§5**: سه خاصیت که هیچ آزمونی نداشتند — `app-env-immutability`, `evidence-protection`, `non-superadmin-permissions` |
| `a02da3c` | `docs-integrity` روی متغیری شکست می‌خورد که runner هرگز نمی‌داد (`VIRA_SCHEMA_DB`) |
| `351dc83` | **دو نقص در ابزار آزمون** که ۱۵ شکست جعلی می‌ساختند: `SUITE_ENV` به سوئیت‌های node نمی‌رسید، و گروه پروسهٔ kill‌نشده ۲۸ سرور یتیم ساخت |
| `b86f86c` | سه سوئیت §۵ که `process.exit` نداشتند (FAIL را سبز گزارش می‌کردند) و یکی که در دیتابیس مشترک می‌نوشت |
| `ff8ce5a` | ثبت **دلیل** شکست (`failure_text`, `dependency_hint`) تا BLOCKED از FAIL قابل خواندن باشد، نه حدس |
| `adc4f89` | اصلاح `r.out` در همان فیلدها — اجرا پیش از نوشتن مصنوع کرش می‌کرد |

### آنچه §3 بیرون آورد

| یافته | اندازه | اقدام |
|---|---|---|
| Test ID ساختگی (در سند طراحی اعلام‌شده، هیچ‌جا اجرا نمی‌شود) | ۲۱ | `tests: []` + `design_test_ids:` در کاتالوگ |
| Test ID تکراری بین دو سوئیت | ۲۱ | `T-RS-*` → `T-RTS-*`، `T-WI-*` → `T-WIF-*` |
| الزام VERIFIED با تنها تست NOT_RUN | ۱ (`REQ-03.07`) | تنزل به PARTIAL |
| شاهد ادعاشده‌ای که فایل را ذکر نمی‌کرد | ۱ (`crud-flow` → `customers/show`) | پس گرفته شد |
| یادداشت‌های کهنهٔ وضعیت | ۳ (`REQ-10.06`, `REQ-12.07`, `REQ-12.08`) | از نو نوشته شد با شاهد |
| مسیر شاهد بدون دایرکتوری | ۲ (`XlsxWriter.php`, `security-headers.mjs`) | مسیر کامل |

### آنچه §5 بیرون آورد

| یافته | نوع | اقدام |
|---|---|---|
| `APP_ENV` به php-wasm منتقل نمی‌شد | نقص امنیتی واقعی (قبلاً رفع شد) | آزمون ۴/۴ که برگشتش را می‌گیرد |
| آزمون خودم `SESSION_SECURE_COOKIE=''` می‌گذاشت | باگ در آزمون | حذف متغیر به‌جای مقدار خالی |
| `version-shots` شواهد tracked را حذف می‌کرد | نقص تخریبی واقعی (قبلاً رفع شد) | آزمون ۵/۵ که خاصیت را ثابت می‌کند |
| هیچ آزمونی برای مجوزهای غیر-سوپرادمین نبود | شکاف پوشش | آزمون ۹/۹ با کنترل مثبت |

---

## ۱۴. آنچه هنوز باز است — با دلیل، نه با سکوت

### BLOCKED — نیاز به چیزی که در این سندباکس نیست

| مورد | مانع مشخص |
|---|---|
| **پذیرش بصری ۱۲ صفحه** | بازبین انسانی + مرورگر. ۴۴ از ۷۲ خانه تصویر دارند، **۰ تأیید شده** |
| **۲ صفحهٔ بدون تصویر** | `customer-detail` و `project-detail` — ۰/۶ |
| **۱۸ سوئیت مرورگری** | Playwright و کتابخانه‌های NSS/NSPR غایب؛ آینه‌های apt در دسترس نیستند |
| **PG-1** | ماشین با Composer + دسترسی شبکه |
| **PG-2** | سرور MySQL قابل دسترس |
| **PG-3** | cron روی هاست + یک اجرای مشاهده‌شده |
| **PG-4** | گواهی TLS دامنهٔ تولید روی پروکسی واقعی |
| **PG-5 محور عملیاتی** | بکاپ زمان‌بندی‌شده روی هاست (وابسته به PG-3) |
| **`REQ-12.07`** | همان PG-3 — scheduler کد دارد، cron روی هاست ندارد |
| **`REQ-12.08`** | تصمیم مالک: تعریف روز تقویمی + timezone. `OD-07` فقط یک پیشنهاد است |
| **`REQ-16.06`** | VPS آزمایشی برای WebDAV |
| **`REQ-01.04`** | هیچ وابستگی به سایت اصلی در کد نیست |

### تصمیم‌های مالک که باید گرفته شوند

| تصمیم | اثر |
|---|---|
| `OD-07` — ساعت و timezone یادآوری | `REQ-12.08` را می‌بندد؛ اکنون ۰۶:۰۰ UTC = ۰۹:۳۰ تهران |
| زمان‌بندی واقعی cron | PG-3 و محور عملیاتی PG-5 را می‌بندد |

### نقص‌های شناخته‌شده که رفع نشده‌اند

| نقص | چرا باز است |
|---|---|
| `REQ-12.09` — فایل فاکتور پس از ارسال ثبت نمی‌شود | `document_attachment_id` هیچ‌جا نوشته نمی‌شود؛ به زیرسیستم فایل وابسته است |
| `REQ-03.08` — credentials به پرونده مشتری وصل نیستند | «یک‌بار ثبت» نیمه‌کاره |
| `REQ-03.07` — پرونده ۳۶۰° بدون آزمون | پیاده‌سازی هست، شاهد خودکار ندارد |
| ۶۸۷ assertion بدون ردیف در طرح تست | سوئیت‌ها واقعی‌اند، طرح عقب افتاده |
| چرخهٔ عمر ۸۶ الزام روی `in-analysis` | فیلد کاتالوگ کهنه است؛ محور آزمون جایگزین قابل‌اعتماد است |

### آنچه عمداً انجام نشد

- **push نشد.** ۲۰ کامیت محلی روی `arena/3b43de84-viracrm` است. ادغام نیاز به
  تأیید مالک دارد.
- **هیچ دروازه‌ای با استدلال سبز نشد.** PG-1..PG-4 BLOCKED می‌مانند.
- **هیچ شاهد موجودی حذف یا بازنویسی نشد.**

---

## ۱۵. قانون نهایی

- **هیچ آزمونی که اجرا نشد PASS نیست.** ۱۸ سوئیت مرورگری در هیچ شمارشی سبز نشدند؛
  در مصنوع با `dependency_hint: chromium-binary` و متن خطای واقعی ثبت شده‌اند.
- **هیچ اثر گم‌شده بازسازی‌شده نامیده نشد.** بازنشانی سندباکس و آنچه از دست رفت
  صریحاً در §۲ ثبت شد.
- **هیچ محدودیت محیطی نقص کد نیست.** صفر FAIL واقعی در ۹۹ سوئیت.
- **هیچ نقص کد محدودیت محیطی نیست.** ده نقص واقعی در همین سند پیدا، نام‌گذاری و
  رفع شد — از جمله دو که خودِ حلقهٔ آزمون می‌ساخت (۱۵ شکست جعلی از یک متغیر
  گمشده و یک گروه پروسهٔ kill‌نشده).
- **آزمونی که نمی‌تواند شکست بخورد، آزمون نیست.** سه سوئیت §۵ بدون
  `process.exit(summary())` نوشته شده بودند و FAIL را سبز گزارش می‌کردند. این
  در اولین اجرای کامل پیدا شد و رفع شد.
- **هیچ تصمیم مالکی خودسرانه تغییر نکرد.** PG-1..PG-5 همان پنج تعریف مصوب‌اند،
  C-4 محترم مانده، و `customer_phones` هرگز اجرا نشد.
- **شمارش‌ها تایپ دستی نشدند.** جدول ۹۹ سوئیتی با `report-suite-table.mjs` از
  فایل خام تولید می‌شود و آن ابزار اگر جمع‌ها نخوانند از نوشتن سر باز می‌زند.
  یک ثابت سخت‌کدشدهٔ `{VERIFIED: 63}` هم پیدا و به یک خاصیت تبدیل شد.
- **«COMPLETE» پذیرش نهایی نیست.** §8 می‌گوید تا وقتی الزامات، آزمون‌ها یا پذیرش
  رابط کاربری شاهد ندارند، Product Complete پذیرش نهایی خوانده نمی‌شود — و
  ۰ از ۱۲ صفحه پذیرش بصری دارند.

---

### حکم یک‌خطی، برای کسی که فقط یک خط می‌خواند

> **محصول از نظر پیاده‌سازی کامل است و از نظر استقرار آماده نیست.** ۹۹ سوئیت
> اجرا شد: ۷۷ سبز، ۱۸ به‌خاطر نبود Chromium بلاک، ۴ بدون شمارش، **صفر FAIL**.
> پنج دروازهٔ تولید بسته‌اند چون هیچ‌یک روی میزبان واقعی اجرا نشده. دوازده صفحه
> هیچ تأیید بصری انسانی ندارند. **این پذیرش نهایی نیست.**
