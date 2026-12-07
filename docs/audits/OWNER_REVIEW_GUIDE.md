# راهنمای بازبینی مالک — VIRA CRM

> **این سند مجوز انتشار نیست.** یک راهنمای بررسی است: می‌گوید چه چیزی وجود
> دارد، چه چیزی اثبات شده، و چه چیزی فقط با تصمیم شما می‌تواند تغییر کند.
> هیچ صفحه‌ای در این سند پذیرفته نمی‌شود. هیچ دروازه‌ای در این سند بسته نمی‌شود.

هر عدد از یک فایل خوانده شده است که نامش کنارش آمده. عددی دستی در این سند
نیست. اگر عددی با گزارش دیگری نمی‌خواند، آن را نگه داشته‌ام و توضیح داده‌ام،
نه اینکه یکی را به دلخواه عوض کنم.

## ۱. وضعیت شاخه و HEAD در لحظهٔ بررسی

<!-- volatile:begin -->
| | |
|---|---|
| HEAD کامل | `4517fc5e31a06ef52d20a60361eef700ab5ddb2e` |
| HEAD کوتاه | `4517fc5` |
| فایل‌های تغییر‌یافته | ۲ — **درخت کثیف** |
| کامیت‌های محلی جلوتر از ریموت | ۲۹ |
<!-- volatile:end -->

**چهار ردیف بالا عکس لحظهٔ تولیدند، نه وضعیت زنده** — سند نمی‌تواند SHA کامیت
حاوی خودش را بداند، پس آن‌ها یکی عقب‌اند. برای وضعیت زنده: `git status` و
`git rev-parse HEAD`.

| | |
|---|---|
| شاخه | `arena/3b43de84-viracrm` |
| Push / Merge / Deploy | **انجام نشده** |

این دو ردیف به هیچ کامیتی وابسته نیستند و تغییر نمی‌کنند. باقی اعداد این سند
دربارهٔ محصول‌اند و از فایل‌های JSON خوانده شده‌اند، نه از git.

## ۲. نتیجهٔ بازبینی چهار گزارش

چهار گزارش بررسی شدند و هر کدام با منبع JSON خودش تطبیق داده شد. شش پرسشی که
پرسیده بودید، یکی‌یکی:

| پرسش | پاسخ | شاهد |
|---|---|---|
| ۱. شمارش پیاده‌سازی با گزارش Implementation Status می‌خواند؟ | **بله** | هر دو از `REQUIREMENT_STATUS_SPLIT.json`: ۱۱۴ کامل، ۵ ناقص، ۲ مسدود، جمع ۱۲۱ |
| ۲. شمارش تست با پوشش تست سازگار است؟ | **خیر — دو عدد متفاوت، هر دو درست** | `TEST_SUITE_EVIDENCE.json` می‌گوید ۴۸ الزام تست اجراشده دارد؛ `REQUIREMENT_STATUS_SPLIT.json` می‌گوید ۲۸. بخش ۴ تفاوت را می‌شکند. |
| ۳. ۶۳ صفحهٔ مرورشده و صفر پذیرفته درست منعکس شده؟ | **بله** | `VISUAL_STATUS_MAPPED.json`: ۶۳ × `REVIEWED_NO_KNOWN_DEFECT`، ۰ × `OWNER_ACCEPTED` |
| ۴. هفت دروازه با Deployment Readiness سازگار است؟ | **بله** | `DEPLOYMENT_READINESS.json`: ۷ دروازه، ۰ اثبات‌شده، ۱ فقط-سمت-اپلیکیشن |
| ۵. شناسه‌ها و تعاریف در چهار گزارش یکسان‌اند؟ | **نه در دو نقطه** | شناسه‌ها یکسان‌اند (`REQ-*` و `CR-*`)؛ ولی **واحد شمارش تست** یکی نیست (بخش ۴) و **دو نقص باز** ثبت شده که یک گزارش صفر می‌گوید (مغایرت ۴). |
| ۶. چیزی از «بررسی‌شده» به «پذیرفته‌شده» ارتقا یافته؟ | **خیر** | `OWNER_ACCEPTED` = ۰ در هر شش فایل کلید. نگاشت وضعیت‌ها در `STATUS-MAPPING.md` می‌گوید `ACCEPTED` هرگز توسط ابزار صادر نمی‌شود. |

### مغایرت‌های یافت‌شده

**مغایرت ۱ — دو واحد شمارش تست.**

- `TEST_SUITE_EVIDENCE.json` → `summary.requirementsWithExecutedTest` = **۴۸** = ۱۸ ادعای بی‌نگاشت + ۲۸ ردیف REQ نگاشت‌شده
- `REQUIREMENT_STATUS_SPLIT.json` → `summary.test.TEST_EXECUTED` = **۲۸**

این لیست را تغییر ندادم، چون هر دو عدد از یک اجرا و یک نگاشت محاسبه می‌شوند و
انتخاب اینکه کدام منتشر شود تصمیم شماست. جزئیات و علت در بخش ۴.

**مغایرت ۲ — سند بستهٔ پذیرش و سند وضعیت، دو عدد متفاوت برای یک چیز چاپ می‌کنند.**

`VIRA_CRM_ACCEPTANCE_STATUS.md` عدد «الزام با تست اجراشده» را
`evidence.executed` (یعنی ۲۸) چاپ می‌کند، درحالی‌که
`PRODUCT_IMPLEMENTATION_STATUS.md` عدد
`suite.summary.requirementsWithExecutedTest` (یعنی ۴۸) را.
هر دو از یک ابزار می‌خوانند و هر دو درست‌اند — ولی کنار هم خوانده شوند،
یکی از آن‌ها اشتباه به نظر می‌رسد. این یک نقص گزارش‌دهی است، نه نقص محصول، و
اصلاحش یک کامیت است که شما نگفته‌اید.

**مغایرت ۴ — دو نقص «باز» وجود دارد، در حالی که گزارش می‌گوید صفر.**

این جدی‌ترین مغایرتی است که دیدم، چون به وضعیت بصری مربوط است، نه به یک عدد
تست.

`docs/design/visual-audit/STATUS-MAPPING.md` قاعده را این‌طور تعریف می‌کند: یک نقص
بسته است اگر فیلد `fix` آن `Fixed in <sha>`، `No fix needed` یا `REFUTED` داشته
باشد. همان فایل می‌گوید «نقص باز: ۰».

قاعده را عیناً روی ۱۷ نقص ثبت‌شده اعمال کردم:

| نقص | صفحه | فیلد `fix` | طبق قاعده |
|---|---|---|---|
| `V-04` | `/settings/roles/create` | «A nested .v-fsection is now a subsection: 13px/500…» — کامیت ذکر نشده | **باز** |
| `V-04` | `/settings/roles/1/edit` | همان | **باز** |

بقیهٔ ۱۵ نقص قاعده را برآورده می‌کنند.

**این یعنی چه:** کار انجام شده است — فیلد `evidence` همان رکورد می‌گوید
«measured: distinct legend sizes are now 16px/600 and 13px/500… overflow 0px»، که
یعنی اندازه‌گیری پس از اصلاح انجام شده. ولی رکورد، قاعدهٔ خودش را برآورده
نمی‌کند چون نام کامیت را ندارد. این یک نقص **ثبت** است، نه نقص **محصول**.

**تصمیم من:** فایل بازبینی را بازنویسی نکردم. آن فایل‌ها شاهدند و ویرایششان
شاهد را از بین می‌برد. عدد «۰ نقص باز» را هم در گزارش‌هایم عوض نکردم، چون آن
عدد خروجی ابزار دیگری است و تغییرش یعنی دست‌کاری وضعیت. به‌جایش این را
گزارش می‌کنم و در جدول ۶۳ صفحه، این دو ردیف را `نقص باز — نیازمند تصمیم شما`
علامت زده‌ام.

**تصمیم شما یکی از این‌هاست:** (الف) بپذیرید که V-04 رفع‌شده است و اجازه دهید
کامیت مربوطه در فیلد `fix` ثبت شود؛ (ب) بگویید هنوز باز است و باید بررسی شود.

**مغایرت ۳ — تاریخ‌ها یکسان نیستند.**

| فایل | تاریخ |
|---|---|
| `docs/audits/REQUIREMENT_STATUS_SPLIT.json` | 2026-12-04 (کامیت `0887fb8`) |
| `docs/audits/TEST_SUITE_EVIDENCE.json` | 2026-12-04 (کامیت `a76809a`) |
| `docs/audits/REQUIREMENT_TEST_COVERAGE.json` | 2026-12-04 (کامیت `dd506e4`) |
| `docs/audits/DEPLOYMENT_READINESS.json` | 2026-12-04 (کامیت `d2eebcd`) |

همه در یک روز تولید شده‌اند. `TEST_SUITE_EVIDENCE.json` ساعت اجرا را هم دارد:
`2026-12-04T12:10:50+00:00`، محیط: PHP 8.3.36، Laravel 12.40.0، درایور sqlite.

## ۳. جدول کامل هفت دروازهٔ استقرار

منبع: `DEPLOYMENT_READINESS.json`، اندازه‌گیری‌شده در 2026-12-04.

### PG-1 — Composer reproducibility

**وضعیت ثبت‌شده:** `BLOCKED`

**به زبان ساده:** فایل قفل وابستگی‌ها وجود ندارد؛ بدون آن «همان نسخه‌ها دوباره نصب می‌شوند» قابل اثبات نیست.

**چه کاری آن را می‌بندد:** روی ماشینی با Composer `composer install` بزنید تا `composer.lock` ساخته شود، بعد `composer install --no-dev` را دوباره اجرا کنید و ببینید همان درخت نصب می‌شود.

| فیلد | مقدار |
|---|---|
| وضعیت فعلی | `BLOCKED` |
| شاهد موجود | composer-lock and composer-integrity assert that composer.json parses and that vendor/ matches expectations. Neither can prove reproducibility without a lock file to check. |
| شاهد روی میزبان | No composer.lock. No composer binary. Packagist and getcomposer.org are unreachable from this sandbox. |
| مدرک مفقود | A composer.lock must be generated on a machine with Composer and network access. It cannot be synthesised here, and synthesising it would be a fabrication. |
| محل انجام آزمون | A machine with Composer and reachable packagist.org, using the same PHP minor version as the target host. |
| مسئول | Deployment operator, on the build machine. Not the application developer, and not this sandbox. |
| معیار PASS | A clean checkout installs the same dependency tree from a committed lock file, with no network step that cannot be repeated. |

### PG-2 — MySQL backup and restore

**وضعیت ثبت‌شده:** `BLOCKED`

**به زبان ساده:** هیچ دیتابیس MySQLی اجرا نشده، پس پشتیبان‌گرفتن و بازگرداندن روی MySQL هرگز دیده نشده.

**چه کاری آن را می‌بندد:** یک `mysqldump` بگیرید، در یک نمونهٔ خالی دوم بازگردانید، و تعداد ردیف‌ها را با مبدأ مقایسه کنید.

| فیلد | مقدار |
|---|---|
| وضعیت فعلی | `BLOCKED` |
| شاهد موجود | backup-driver-matrix exercises the driver selection logic. The actual mysqldump→restore round trip has never run: there is no MySQL server in this sandbox. |
| شاهد روی میزبان | No mysqld, mariadbd, mysql, docker or podman. cdn.mysql.com is blocked. |
| مدرک مفقود | A reachable MySQL server is required to execute the round trip. The code path exists and is guarded, but an executed MySQL restore has never been observed. |
| محل انجام آزمون | A reachable MySQL 8 server, and a second empty instance to restore into. |
| مسئول | Deployment operator with database access. |
| معیار PASS | A backup is taken from MySQL and restored into an independent MySQL instance, with the row counts and referential integrity verified after restore. |

### PG-3 — Scheduled backup and cron

**وضعیت ثبت‌شده:** `BLOCKED`

**به زبان ساده:** هیچ cronی وجود ندارد؛ معلوم نیست چیزی پشتیبان‌گیری را زمان‌بندی می‌کند یا نه.

**چه کاری آن را می‌بندد:** یک ورودی crontab اضافه کنید، `crontab -l` را نشان دهید، و یک اجرای بی‌نظارت را در لاگ ببینید.

| فیلد | مقدار |
|---|---|
| وضعیت فعلی | `BLOCKED` |
| شاهد موجود | scheduler-flow 6/6 — proves the command runs correctly when invoked. It says nothing about whether anything invokes it on a schedule. |
| شاهد روی میزبان | No crontab and no cron daemon in this sandbox. Nothing schedules anything here. |
| مدرک مفقود | A host cron entry, and one observed unattended run, are required. Note that this is PG-3 and not a condition of PG-5. |
| محل انجام آزمون | Shell access on the host, and a crontab the deployment user can write. |
| مسئول | System administrator on the host. |
| معیار PASS | The backup runs on a schedule managed by the host, unattended, and a failure is visible. |

### PG-4 — TLS and trusted proxies

**وضعیت ثبت‌شده:** `BLOCKED`

**به زبان ساده:** گواهی TLS برای دامنهٔ واقعی وجود ندارد؛ امنیت اتصال یک ویژگی استقرار است، نه کد.

**چه کاری آن را می‌بندد:** `curl -sI https://<دامنه>/` باید `HTTP/2 200` بدهد و `openssl s_client` تاریخ اعتبار گواهی را نشان دهد.

| فیلد | مقدار |
|---|---|
| وضعیت فعلی | `BLOCKED` |
| شاهد موجود | tls-proxy and security-headers assert the application-side behaviour over real HTTP, including cookie flags and header policy. Both are behavioural, not certificate checks. |
| شاهد روی میزبان | No certificate on a real domain. A behavioural test is not a certificate. |
| مدرک مفقود | A certificate issued for the production domain, terminating on the real proxy, is required. It cannot be obtained from inside the sandbox. |
| محل انجام آزمون | A DNS name pointing at the host, and a certificate issued for it. |
| مسئول | System administrator, with whoever controls the domain. |
| معیار PASS | The application is served over TLS on the real domain, and proxy headers are trusted only from the actual proxy, so client IPs and scheme cannot be spoofed. |

### PG-5 — Private-file backup and restore with SHA-256

**وضعیت ثبت‌شده:** `PROVEN_IMPLEMENTATION_ONLY`

**به زبان ساده:** سمت اپلیکیشن با ۱۶ بررسی اثبات شده — فایل‌ها بایت‌به‌بایت بازگردانده و SHA-256 بعد از بازگردانی مقایسه شده. روی هاست مقصد هیچ چیز اجرا نشده.

**چه کاری آن را می‌بندد:** همان دستور پشتیبان و بازگردانی را روی هاست با فایل‌های واقعی اجرا کنید و SHA-256 را مقایسه کنید.

| فیلد | مقدار |
|---|---|
| وضعیت فعلی | `PROVEN_IMPLEMENTATION_ONLY` |
| شاهد موجود | backup-private-files 16/16 EXECUTED: seven files restored byte-identical, SHA-256 compared AFTER restore; a 0-byte file survives; a Persian filename survives; duplicate basenames stay distinct; nested folders recreated; a flipped byte and a truncated archive are both refused at the GCM gate; a wrong key is refused; a refused restore writes nothing; the container holds no plaintext; the database restores into an INDEPENDENT file with 58 tables, matching rows, integrity_check ok and 0 FK violations; the source is unchanged. |
| شاهد روی میزبان | None. Every run above was inside this sandbox against a throwaway tree. No scheduled backup has been observed to run or restore on a host. |
| مدرک مفقود | The operational leg: an unattended scheduled backup that actually runs and restores on the host. That depends on PG-3 and is tracked there, not here. Backup monitoring is also still absent. |
| محل انجام آزمون | PG-3 (a schedule that runs) plus a writable private-files directory on the host. |
| مسئول | System administrator; the application-side behaviour is already the developer's and is proven. |
| معیار PASS | Private files under storage/app/private are backed up into an archive that contains the files and a manifest with a SHA-256 per file; the archive is encrypted with a key separate from other keys; a restore puts the files back and their SHA-256 is verified afterwards; nothing is disclosed; retention is defined. |

> **هشدار تفسیر.** این دروازه `PROVEN_IMPLEMENTATION_ONLY` است، یعنی فقط
> سمت اپلیکیشن با ۱۶ بررسی اجراشده اثبات شده. روی هاست مقصد هیچ چیز اجرا
> نشده. **این دروازه بسته نیست** و در هیچ گزارشی نباید «اثبات‌شده» خوانده
> شود.

### REQ-6-10 — Install the credential-encryption key on the target host

**وضعیت ثبت‌شده:** `BLOCKED`

**به زبان ساده:** کد رمزنگاری اعتبارنامه کامل و آزمون‌شده است؛ کلید واقعی روی هیچ هاستی نصب نشده.

**چه کاری آن را می‌بندد:** `VIRA_CREDENTIAL_KEY` را روی هاست در متغیر محیطی قرار دهید و `tools/checks/credential-provisioning-probe.php` را همان‌جا اجرا کنید.

| فیلد | مقدار |
|---|---|
| وضعیت فعلی | `BLOCKED` |
| شاهد موجود | tools/checks/credential-provisioning-probe.php — 8 checks, PASS. The probe generates a throwaway key, proves a row cannot be read with a different key, and never prints key material. |
| شاهد روی میزبان | NONE. No target host exists in this environment. |
| مدرک مفقود | The key must be installed by the host operator and the probe re-run there. A local or PHP-WASM pass closes nothing: the question is whether the real host holds a key the repository does not. |
| محل انجام آزمون | A target host the client controls, and an operator who can set an environment variable there. |
| مسئول | Host operator. The application-side handling is the developer's and is proven here. |
| معیار PASS | The application encrypts stored credentials with a key held outside the repository. Provisioning must be proved on the target host, without the key appearing in the repository, a report, a screenshot or a log. |

### C-1 — Host approval to deploy

**وضعیت ثبت‌شده:** `OPEN` (تصمیم باز، نه دروازهٔ زیرساختی)

**به زبان ساده:** تصمیم شما. هیچ آزمون و فایلی جای آن را نمی‌گیرد.

**چه کاری آن را می‌بندد:** در کلمات خودتان بنویسید که محیط میزبانی تأیید شده است، و تاریخ بزنید.

| فیلد | مقدار |
|---|---|
| وضعیت فعلی | `DECISION_PENDING` |
| شاهد موجود | N/A — no test can prove an approval. |
| شاهد روی میزبان | NONE. The owner has not approved a host. |
| مدرک مفقود | Owner decision. Stays OPEN until the owner states, in their own words, that the host is approved. |
| محل انجام آزمون | The owner deciding the hosting arrangement is acceptable. |
| مسئول | The product owner. No one else can give this, and no artefact in this repository can stand in for it. |
| معیار PASS | The product goes live only with the client's explicit approval of the hosting environment. Nothing in this repository can grant it. |

> **تفکیک لازم.** `C-1` دروازهٔ فنی نیست؛ یک تصمیم است. تا زمانی که شما
> در کلمات خودتان میزبان را تأیید نکنید، `Decision Pending` می‌ماند. هیچ
> آزمون یا فایلی نمی‌تواند جایش را بگیرد.

### چرا صفر از هفت؟

| دروازه | چه چیزی کم است | چرا در این محیط ممکن نیست |
|---|---|---|
| `PG-1` | فایل `composer.lock` وجود ندارد | بدون Composer و دسترسی به packagist نمی‌شود lock ساخت؛ ساختگی‌اش جعل است |
| `PG-2` | هیچ سرور MySQL وجود ندارد | mysqld/mariadb/docker نیست و cdn.mysql.com مسدود است |
| `PG-3` | هیچ cron daemon و crontab وجود ندارد | هیچ چیزی در این سندبوکس زمان‌بندی نمی‌کند |
| `PG-4` | هیچ گواهی TLS برای دامنهٔ واقعی وجود ندارد | گواهی از داخل سندبوکس گرفتنی نیست |
| `PG-5` | فایل‌ها روی هاست واقعی پشتیبان‌گیری نشده‌اند | آزمون رفت‌وبرگشت روی ذخیره‌سازی هاست اجرا نشده |
| `REQ-6-10` | هیچ هاست مقصدی وجود ندارد | کلید باید توسط اپراتور روی هاست نصب و همان‌جا آزمون شود |
| `C-1` | تصمیم شما ثبت نشده است | تصمیم است، نه کار — فقط شما می‌توانید بدهید |

**۷ دروازه، ۰ بسته.** هیچ‌کدام با موفقیت محلی یا
PHP-WASM بسته نمی‌شود. پنج دروازه منتظر زیرساخت‌اند، یکی فقط سمت اپلیکیشن
اثبات شده، و یکی منتظر تصمیم شماست.

## ۴. تفکیک سه عدد تست

این‌ها سه چیز متفاوت‌اند و جمع‌کردنشان بی‌معنی است:

| کمیت | مقدار | منبع | معنی دقیق |
|---|---:|---|---|
| کلاس تست اجراشده | ۲۸ | `TEST_SUITE_EVIDENCE.json` | تعداد فایل تستی که اجرا شد و کامل پاس شد |
| assertion موفق | ۱۲۵۵ | همان | تعداد بررسی درون آن کلاس‌ها |
| ادعای CR با تست اجراشده | ۴۸ | همان، `claims` | تعداد ردیف‌های CR که به کلاس تستی نگاشت شده‌اند |
| ردیف REQ با تست اجراشده | ۲۸ | `REQUIREMENT_STATUS_SPLIT.json` | تعداد ردیف‌های REQ که از مسیر decisions.json به یک CR اجراشده می‌رسند |
| ردیف REQ بدون تست | ۹۳ | همان | بقیهٔ ۱۲۱ ردیف |

### چرا ۲۸ ≠ ۴۸

- ۴۸ ادعای CR وضعیت `EXECUTED_PASS` دارند.
- از این‌ها، **۱۸** در `decisions.json` هیچ جفت CR→REQ ندارند،
  پس شاهدشان به هیچ ردیف REQ نمی‌رسد:

```
CR-03-04, CR-03-05, CR-03-06, CR-09-01, CR-09-02, CR-09-03, CR-09-04, CR-11-01, CR-11-02, CR-12-02, CR-12-01, CR-12-06, CR-12-07, CR-12-08, CR-13-01, CR-13-02, CR-14-01, CR-14-02
```

- باقی از طریق `decisions.json` به ردیف REQ نگاشت می‌شوند و
  **۲۸** ردیف REQ را پوشش می‌دهند.

- **۹** ردیف REQ بیش از یک CR دارند، پس چند CR
  اجراشده می‌توانند به یک ردیف برسند و تعداد REQ کمتر از CR شود.

- **۲** ردیف REQ بیش از یک تست اجراشده دارند.

### حساب دقیق: از ۴۸ به ۲۸

این تفاوت را می‌شود ردیف‌به‌ردیف بست، و این‌طور بسته می‌شود:

| گام | مقدار |
|---|---:|
| ادعای CR اجراشده | ۴۸ |
| منها: بدون جفت CR→REQ | −۱۸ |
| ادعاهایی که به ردیف REQ می‌رسند | ۳۰ |
| منها: ردیف‌هایی که دو CR اجراشده دارند (تجمیع) | −۲ |
| **ردیف REQ پوشش‌داده‌شده** | **۲۸** |

دو ردیفی که دو CR را در خود جمع می‌کنند:

- `REQ-5-10` ← CR-05-10 + CR-05-25
- `REQ-5-15` ← CR-05-15 + CR-05-26

پس این دو عدد متناقض نیستند: یکی **ادعا** می‌شمارد و دیگری **ردیف الزام**.
انتخاب اینکه کدام در گزارش‌ها منتشر شود، تصمیم شماست — بخش ۲ مغایرت ۱.

### چرا ۲۸ کلاس ≠ ۲۸ الزام

این دو عدد **تصادفاً** برابرند و این خطرناک‌ترین چیز در این سند است، چون
خوانندهٔ عجول نتیجه می‌گیرد «هر کلاس یک الزام». این‌طور نیست:

- کلاس‌های تست اجراشده: **۲۸**
- ردیف‌های REQ پوشش‌داده‌شده: **۲۸**
- کلاس‌های متمایزی که پشت آن ۲۸ ردیف هستند: **۱۲**

یعنی ۲۸ ردیف REQ فقط با ۱۲ کلاس تست پوشش داده شده‌اند — یک کلاس چند الزام را
آزمون می‌کند. و ده‌ها کلاس دیگر (بکاپ، امنیت، PDF، RBAC، دیتابیس، پرداخت) در
مجموعه اجرا شده‌اند ولی به هیچ ردیف REQ نگاشت نشده‌اند. پس:

| نتیجه‌گیری | درست است؟ |
|---|---|
| «۲۸ کلاس تست، هر کدام یک الزام» | **نه** |
| «۱۲ کلاس، ۲۸ الزام را پوشش می‌دهند» | بله، دقیقاً |
| «۲۸ از ۱۲۱ = ۲۳٪ پوشش» | **نه — این تقسیم غلط است** |

**درصد پوشش را گزارش نمی‌کنم.** برای درصد، باید مشخص باشد هر ASSERTION به کدام
الزام تعلق دارد و هر الزام چند assertion لازم دارد. هیچ‌کدام از این‌ها در داده
نیست. تقسیم ۲۸ بر ۱۲۱ یک عدد تولید می‌کند که شبیه سنجش است و نیست.

### ادعاهای اجراشده‌ای که پشتشان کلاس نیست

- ادعای CR با تست ناموجود: ۰
- ادعای CR با تست شکست‌خورده: ۰

## ۵. راهنمای مشاهده و پذیرش ۶۳ صفحه

**وضعیت فعلی: ۶۳ مسیر `REVIEWED_NO_KNOWN_DEFECT`، صفر `OWNER_ACCEPTED`.**

### چطور این جدول را بخوانید

ستون «وضعیت شما» عمداً خالی است. من هیچ صفحه‌ای را نمی‌توانم به‌جای شما پر کنم.
برای هر صفحه یکی از این چهار مقدار را انتخاب کنید:

| مقدار | معنی |
|---|---|
| `ACCEPTED` | دیدید و قبول دارید |
| `ACCEPTED_WITH_NOTES` | قبول دارید، با ایراد جزئی که ثبت کرده‌اید |
| `REJECTED` | قبول ندارید؛ باید اصلاح شود |
| `NOT_REVIEWED` | هنوز ندیدید (وضعیت پیش‌فرض) |

### پیش‌نیاز مشاهده

هر سه لازم است:

1. **سرور پیش‌نمایش** — دستور در بخش ۷. بدون آن هیچ صفحه‌ای از HEAD فعلی دیدنی نیست.
2. **یک کاربر با دسترسی کافی** — ستون «مجوز لازم» در جدول پایین. اگر ۴۰۳ گرفتید،
   مشکل از محصول نیست؛ کاربر شما مجوز آن صفحه را ندارد.
3. **دادهٔ آزمایشی** — صفحه‌های `/1/edit` و `/1` به رکورد با شناسهٔ ۱ نیاز دارند.
   صفحه‌های خالی هم معتبرند: حالت خالی خودش یک رفتار است.

### آنچه در هر صفحه باید بررسی کنید

1. عدد و تاریخ **شمسی** است؟ (هیچ `2026-11-22` نباید دیده شود)
2. جمع‌های ریالی با ارقام فارسی و جداکنندهٔ هزارگان درست است؟
3. دکمه‌هایی که نباید باشد (مجوز ندارید) دیده نمی‌شوند؟
4. حالت خالی متن راهنما دارد، نه جدول خالی؟
5. متن فارسی راست‌به‌چپ و بدون شکستگی در ۳۶۰ پیکسل است؟

### فهرست ۶۳ صفحه

دادهٔ آزمایشی لازم بر اساس الگوی مسیر تعیین می‌شود: صفحه‌های `/{id}` به رکورد
موجود نیاز دارند، صفحه‌های `/create` نه، صفحه‌های فهرست با صفر رکورد هم معنی‌دارند.

**منبع ستون «مجوز لازم»:** از روتر همین نسخه خوانده شد — ۷۶ روت GET احرازشده

| # | مسیر | مجوز لازم | نقش‌های دارای این مجوز | نقص ثبت‌شده | حفظ نتایج بازبینی | وضعیت شما |
|---:|---|---|---|---|---|---|
| ۱ | `/` | **؟ حل نشد — نقشهٔ مجوزها خوانده نشد** | — | — | — | `NOT_REVIEWED` |
| ۲ | `/accounting/balance-sheet` | accounting.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۳ | `/accounting/chart` | accounting.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۴ | `/accounting/journal` | accounting.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۵ | `/accounting/payments` | accounting.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۶ | `/accounting/periods` | accounting.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۷ | `/accounting/profit-loss` | accounting.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۸ | `/accounting/trial-balance` | accounting.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۹ | `/audit` | audit.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-12 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۱۰ | `/contracts` | contracts.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-10 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۱۱ | `/contracts/1` | contracts.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۱۲ | `/contracts/1/edit` | contracts.update | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۱۳ | `/contracts/create` | contracts.create | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۱۴ | `/contracts/templates` | contracts.finalize | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۱۵ | `/contracts/templates/1/edit` | contracts.finalize | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۱۶ | `/contracts/templates/create` | contracts.finalize | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۱۷ | `/customers` | customers.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-01 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۱۸ | `/customers/1` | customers.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-02 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۱۹ | `/customers/1/edit` | customers.update | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۲۰ | `/customers/create` | customers.create | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۲۱ | `/employees` | personnel.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-05 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۲۲ | `/employees/1` | personnel.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-13 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۲۳ | `/employees/1/edit` | personnel.update | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۲۴ | `/employees/create` | personnel.create | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۲۵ | `/invoices` | invoices.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۲۶ | `/invoices/create` | invoices.create | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-08 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۲۷ | `/notes` | notes.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۲۸ | `/notes/1/edit` | notes.update | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۲۹ | `/notes/create` | notes.create | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۳۰ | `/organization` | departments.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۳۱ | `/payroll` | payroll.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-06 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۳۲ | `/payroll/payslips/1` | payroll.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۳۳ | `/payroll/periods/1` | payroll.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-07 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۳۴ | `/projects` | projects.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-11 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۳۵ | `/projects/1` | projects.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۳۶ | `/projects/1/credentials` | credentials.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۳۷ | `/projects/1/credentials/create` | credentials.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۳۸ | `/projects/1/edit` | projects.update | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۳۹ | `/projects/create` | projects.create | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۴۰ | `/reports/contracts` | reports.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۴۱ | `/reports/expert-workload` | reports.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۴۲ | `/reports/work-items` | reports.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۴۳ | `/settings` | settings.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-09 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۴۴ | `/settings/access-requirements` | settings.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۴۵ | `/settings/access-requirements/1/edit` | settings.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۴۶ | `/settings/access-requirements/create` | settings.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۴۷ | `/settings/contract-types` | settings.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-14, V-15, V-16 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |
| ۴۸ | `/settings/contract-types/1/edit` | settings.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۴۹ | `/settings/contract-types/create` | settings.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۵۰ | `/settings/payroll-rules` | settings.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۵۱ | `/settings/payroll-rules/1/edit` | settings.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۵۲ | `/settings/payroll-rules/create` | settings.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۵۳ | `/settings/project-types` | settings.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۵۴ | `/settings/project-types/1/edit` | settings.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۵۵ | `/settings/project-types/create` | settings.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۵۶ | `/settings/roles` | users.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۵۷ | `/settings/roles/1/edit` | users.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-04 | **نقص باز — ببینید و تصمیم بگیرید** | `NOT_REVIEWED` |
| ۵۸ | `/settings/roles/create` | users.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-04 | **نقص باز — ببینید و تصمیم بگیرید** | `NOT_REVIEWED` |
| ۵۹ | `/settings/seo-packages` | settings.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۶۰ | `/settings/seo-packages/1/edit` | settings.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۶۱ | `/settings/seo-packages/create` | settings.manage | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۶۲ | `/work-items` | work_items.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | — | — | `NOT_REVIEWED` |
| ۶۳ | `/work-items/1` | work_items.view | سوپرادمین؛ یا نقشی که این مجوز را دارد | V-03 | نقص ثبت‌شده، طبق قاعده رفع‌شده | `NOT_REVIEWED` |

> **۱ مسیر حل نشد** و مجوزشان ناشناخته است.
> این یعنی نقشهٔ مجوزها خوانده نشد، نه اینکه این صفحه‌ها مجوز ندارند:

> - `/`

### محل ثبت نتیجه

دو راه، هر دو در همین مخزن:

1. **فایل جداگانه برای هر صفحه** —
   `docs/design/visual-audit/reviews/<route>.json` را کپی کنید به
   `docs/design/visual-audit/owner-accepted/<route>.json` و `status` را به
   `ACCEPTED` تغییر دهید. فایل‌های بازبینی اصلی **نباید** ویرایش شوند؛ شاهدند.
2. **جدول بالا** — اگر ترجیح می‌دهید یک فایل داشته باشید، همین ستون «وضعیت شما»
   را پر کنید و بگویید تا به JSON تبدیل شود.

> ثبت `OWNER_ACCEPTED` یک کامیت است. من هیچ کامیتی در این مرحله نمی‌سازم.
> وقتی گفتید کدام صفحه‌ها را پذیرفتید، ابزار ثبتش را می‌سازم و وضعیت را همان
> زمان تغییر می‌دهم — نه قبلش.

## ۶. شش برگهٔ تصمیم مالک

این‌ها پرسش‌اند، نه توصیه. برای هرکدام گزینه‌ها و پیامدشان آمده تا بتوانید
انتخاب کنید، نه اینکه تأیید کنید.

### ۶.۱ — انتخاب میزبان

**تنها دروازه‌ای که می‌تواند بقیه را باز کند.** بدون میزبان، پنج دروازه در حال
انتظار می‌مانند.

**مشخصات فنی موردنیاز** (از `DEPLOYMENT_READINESS.json`، `prerequisite` هر دروازه):

| نیاز | برای کدام دروازه | جزئیات |
|---|---|---|
| PHP 8.3+ با افزونه‌های استاندارد Laravel | همه | همان نسخهٔ minor که هنگام ساخت `composer.lock` استفاده می‌شود |
| Composer و دسترسی به packagist.org | `PG-1` | برای ساخت `composer.lock` روی خود میزبان یا ماشین ساخت |
| MySQL 8 (و یک نمونهٔ خالی دوم) | `PG-2` | دوم برای بازگردانی، تا بازگردانی روی همان نمونه آزمون نشود |
| cron daemon + crontab قابل‌نوشتن | `PG-3` | یک ورودی cron و یک اجرای بی‌نظارت مشاهده‌شده |
| دامنهٔ DNS + گواهی TLS | `PG-4` | گواهی باید برای همان دامنه صادر شود |
| دسترسی shell برای نصب کلید | `REQ-6-10` | متغیر محیطی `VIRA_CREDENTIAL_KEY` |
| فضای ذخیره‌سازی بیرون از document root | `PG-5` | برای `storage/app/private` و آرشیوهای پشتیبان |

**گزینه‌های میزبانی:** من هیچ میزبانی را پیشنهاد نمی‌کنم، چون نمی‌دانم شما چه
دارید و حدس‌زدن در این مورد خطرناک است — یک پیشنهاد نادرست می‌تواند به انتخاب
زیرساخت غلط منجر شود. سه دستهٔ رایج:

| گزینه | دروازه‌هایی که باز می‌کند | آنچه باید تأیید شود |
|---|---|---|
| VPS اختصاصی (شما root دارید) | همهٔ ۶ دروازهٔ فنی | دسترسی cron، MySQL، گواهی، و نصب کلید |
| میزبانی مدیریت‌شده/پنل‌دار | به پنل بستگی دارد | cron و MySQL اغلب در پنل قابل تنظیم‌اند؛ گواهی معمولاً خودکار |
| PaaS | `PG-3` و `PG-5` معمولاً بسته | cron و ذخیره‌سازی ماندگار باید صریحاً بررسی شوند |

**تصمیم شما:** نام میزبان (یا دستهٔ آن) و تأییدیه که «این محیط قابل قبول است».

### ۶.۲ — پذیرش ۶۳ صفحه

فهرست کامل در بخش ۵. سه چیز لازم است:

1. صفحه را در مرورگر خودتان ببینید (بخش ۷).
2. برای هر صفحه یکی از چهار مقدار بخش ۵ را انتخاب کنید.
3. `ACCEPTED_WITH_NOTES` و `REJECTED` را با یک جملهٔ کوتاه همراه کنید.

**آنچه نمی‌توانم به‌جای شما انجام دهم:** دیدن. خروجی HTTP (۲۰۰ و ۴۵٬۳۹۰
بایت) ثابت می‌کند صفحه خطا نمی‌دهد؛ ثابت نمی‌کند درست به نظر می‌رسد.

**وضعیت فعلی: ۰ از ۶۳.**

### ۶.۳ — ترتیب ۹۳ الزام بدون تست

منبع: `REQUIREMENT_TEST_COVERAGE.json`، ۹۳ ردیف.
این ترتیب **پیشنهاد** است و باید جدا از **تأیید** خوانده شود. ترتیب فعلی
ترتیب اولویت خود شماست (بند شماره‌دار سند الزامات)؛ من آن را با ریسک تلاقی
داده‌ام، تغییرش نداده‌ام.

| باند | حوزه | ردیف | چرا این‌جا | هزینهٔ آزمون |
|---:|---|---:|---|---|
| ۱ — قراردادها | قراردادها | ۱۰ | مبلغ قرارداد و پروندهٔ مشتری؛ خطا پول را جابه‌جا می‌کند | Feature، دیتابیس migrate‌شده |
| ۳ — پروژه‌ها و گردش‌کار سئو | پروژه‌ها و گردش‌کار سئو | ۷ | تولید کار از بستهٔ سئو؛ خطا کار به مشتری نشان نمی‌دهد | Feature + دادهٔ بسته |
| ۴ — یادآوری‌ها | یادآوری‌ها | ۶ | یادآوری از دست رفته = تعهد از دست رفته | Feature، ساعت ساختگی |
| ۵ — دسترسی‌ها و فایل‌های محرمانه | دسترسی‌ها و فایل‌های محرمانه | ۶ | نشت رمز مشتری | Feature + تست رمزنگاری |
| ۵ — اسناد و PDF | اسناد و PDF | ۷ | سند محرمانهٔ بدون رمز | Feature + PDF |
| ۶ — حقوق و فیش حقوقی | حقوق و فیش حقوقی | ۵ | خطای پرداخت | Feature + دادهٔ حقوق |
| ۷ — کاربران، مجوزها و امنیت | کاربران، مجوزها و امنیت | ۴ | دسترسی غیرمجاز | Feature + RBAC |
| ۸ — اصول عمومی | اصول عمومی | ۶ | — | — |
| ۸ — رابط کاربری | رابط کاربری | ۶ | — | — |
| ۸ — بومی‌سازی | بومی‌سازی | ۶ | — | — |
| ۸ — معیار پذیرش | معیار پذیرش | ۹ | — | — |
| ۸ — پیکربندی | پیکربندی | ۶ | — | — |
| ۸ — داشبورد | داشبورد | ۸ | — | — |
| ۸ — یادداشت‌ها | یادداشت‌ها | ۵ | — | — |
| ۸ — جمع‌بندی | جمع‌بندی | ۲ | — | — |

**چرا آزمون ننوشتم:** گفتید هیچ قابلیت جدیدی توسعه ندهم. یک فایل تست، کد جدید
است. نوشتن ۹۳ تست یک تغییر محصول است که در این مرحله مجاز نیست.

**وابستگی‌ها:** هر ردیف ستون `dependencies` دارد (دیتابیس، موتور PDF، کاربر
و...). برخی ردیف‌ها به قابلیت‌هایی وابسته‌اند که وجود ندارند (`CR-04-08`).

### ۶.۴ — چهار ردیف PARTIAL

این‌ها نقص واقعی‌اند، نه یادداشت کهنه. هرکدام با متن الزام، رفتار فعلی، و
گزینه‌های تصمیم:

#### `CR-04-11`

- **متن الزام:** «فرم متناسب با همان نوع» برای قرارداد — انتخاب نوع، فرم را تغییر دهد (§۴، P2)
- **رفتار فعلی:** `contracts.contract_type_id` یک کلید خارجی به جدول انواع قابل‌تنظیم است؛ فرم قرارداد فیلد `نوع` را دارد ولی فیلدهایش با نوع عوض نمی‌شوند.
- **رفتار ناقص یا مفقود:** هیچ فیلد مخصوص نوعی وجود ندارد. برای پروژه‌ها این رفتار هست (تأییدشده)؛ برای قرارداد نیست.
- **اثر بر کاربر:** کاربر برای قرارداد طراحی سایت و قرارداد سئو همان فرم را می‌بیند و فیلدهای نامرتبط را دستی خالی می‌گذارد.
- **گزینه‌های تصمیم:** پذیرش: نوع به‌عنوان یک فیلد کافی است · اصلاح: فرم نوع‌محور با فیلدهای شرطی · تعویق با ثبت به‌عنوان بدهی
- **پیامد:** پذیرش ⇒ ردیف از PARTIAL به VERIFIED می‌رود. اصلاح ⇒ کد جدید، خارج از این مرحله.

#### `CR-10-06`

- **متن الزام:** استفاده از اتصال امن و سیاست رمز عبور مناسب (§۱۰، P0)
- **رفتار فعلی:** سیاست رمز عبور پیاده و آزمون‌شده؛ هدرهای امنیتی با ۱۶/۱۶ روی HTTP واقعی و ۱۱/۱۱ روی TLS اثبات شده.
- **رفتار ناقص یا مفقود:** خودِ HTTPS یک ویژگی استقرار است: دروازهٔ `PG-4` مسدود است. سمت کد کامل است، سمت استقرار نه.
- **اثر بر کاربر:** کاربر فعلاً فقط روی HTTP محلی می‌بیند. در استقرار واقعی، بدون گواهی، رمز روی شبکهٔ باز می‌رود.
- **گزینه‌های تصمیم:** پذیرش سمت کد و ثبت استقرار به‌عنوان بدهی · نگه‌داشتن PARTIAL تا بازشدن PG-4
- **پیامد:** این تنها PARTIAL است که با تصمیم شما بسته نمی‌شود؛ با گواهی TLS بسته می‌شود.

#### `CR-13-06`

- **متن الزام:** اولویت تکمیلی: نقش‌های پیشرفته، گزارش‌های مدیریتی بیشتر، توسعهٔ گردش‌کارها (§۱۳، P3)
- **رفتار فعلی:** نقش‌ها و گزارش‌ها از حداقل فراترند (نقش قابل‌ساخت، سه گزارش، خروجی CSV).
- **رفتار ناقص یا مفقود:** «توسعهٔ گردش‌کارها» در دامنه تعریف نشده است. نمی‌دانم چه چیزی می‌خواهید، پس PARTIAL ثبت شده.
- **اثر بر کاربر:** اگر گردش‌کار موردنیاز دارید، امروز وجود ندارد. اگر «تکمیلی» یعنی اختیاری، اثری ندارد.
- **گزینه‌های تصمیم:** پذیرش با یادداشت «تکمیلی، فعلاً لازم نیست» · تعریف دامنه و تبدیل به الزام جدید
- **پیامد:** پذیرش ⇒ بسته می‌شود. تعریف ⇒ الزام جدید، خارج از این مرحله.

#### `CR-15-05`

- **متن الزام:** قالب PDF قرارداد، پروژه، دسترسی و فیش حقوقی — چهار قالب (§۱۵، P1)
- **رفتار فعلی:** هر چهار PDF وجود دارند و درست رندر می‌شوند (`ContractPdf`، `ProjectPdf`، `PayslipPdf`، دسترسی).
- **رفتار ناقص یا مفقود:** قالب‌ها کلاس کد هستند، از پنل قابل ویرایش نیستند. §۱۵ می‌گوید در طراحی نهایی قابل‌تنظیم باشند.
- **اثر بر کاربر:** برای تغییر لوگو یا چیدمان، یک کامیت لازم است — کاربر نمی‌تواند خودش عوض کند.
- **گزینه‌های تصمیم:** پذیرش چهار قالب کلاسی · افزودن ویرایشگر قالب (قابلیت جدید، خارج از این مرحله)
- **پیامد:** پذیرش ⇒ بسته می‌شود. افق دوم ⇒ کار آینده.

### ۶.۵ — `CR-10-05` (BLOCKED)

- **متن کامل الزام:** «تهیهٔ نسخهٔ پشتیبان منظم از پایگاه داده **و فایل‌های بارگذاری‌شده**» — پشتیبان DB + فایل‌ها به‌صورت منظم (§۱۰، P0)
- **وضعیت:** `BLOCKED` (نه PARTIAL — دو نیمهٔ آن جدا مسدودند)

**چرا مسدود است — دو دلیل مستقل:**

1. **«منظم» اثبات‌شدنی نیست.** کد پشتیبان‌گیری کامل است (`BackupBuilder` / `BackupRestorer`، ۹۶ assertion، driver-matrix ۲۳/۲۳، hardening ۱۶/۱۶)، ولی `routes/console.php` فقط `inspire` را ثبت می‌کند و هیچ cron daemonی وجود ندارد. بدون زمان‌بند، «منظم» یک ادعاست.
2. **«فایل‌های بارگذاری‌شده» موضوع ندارد.** قابلیت آپلود وجود ندارد (`CR-04-08`، `CR-07-04`، `CR-05-14` همه NOT_IMPLEMENTED). نمی‌توان فایلی را پشتیبان گرفت که نمی‌توان آپلود کرد.

**تصمیم موردنیاز:**

| گزینه | پیامد |
|---|---|
| اجرای cron روی میزبان (باز کردن `PG-3`) | نیمهٔ اول باز می‌شود؛ نیمهٔ دوم هنوز نه |
| پذیرش که «فایل بارگذاری‌شده» موضوع ندارد و از دامنه حذف شود | الزام دامنه کوچک می‌شود؛ نیاز به ثبت رسمی |
| افزودن قابلیت آپلود | قابلیت جدید — خارج از این مرحله |

**تا تصمیم شما `BLOCKED` می‌ماند.**

### ۶.۶ — کلید رمزنگاری اعتبارنامه‌ها

**برای چه کاری:** رمزنگاری اعتبارنامه‌هایی که در پنل ذخیره می‌شوند (رمز پنل مدیریت
مشتری، دسترسی هاست، حساب سرویس‌های بیرونی). فایل: `config/vira.php` →
`credential_key` → متغیر محیطی `VIRA_CREDENTIAL_KEY`.

**چه داده‌ای را محافظت می‌کند:** ستون‌های رمزنگاری‌شدهٔ اعتبارنامه. اگر کلید نباشد،
ذخیره‌سازی اعتبارنامه **رد می‌شود** — به متن ساده برنمی‌گردد.

**کجا نگهداری می‌شود:** فقط در متغیر محیطی روی سرور. نه در مخزن، نه در دیتابیس،
نه در گزارش، نه در لاگ، نه در اسکرین‌شات. `.env.example` صریحاً همین را می‌گوید.

**چه کسی دسترسی دارد:** اپراتور میزبان. هیچ کس دیگری لازم ندارد.

**چرا سه کلید جدا:**

| کلید | محافظت از | ویژگی مواجهه |
|---|---|---|
| `VIRA_CREDENTIAL_KEY` | اعتبارنامه‌های ذخیره‌شده | **هرگز** سرور را ترک نمی‌کند |
| `VIRA_BACKUP_KEY` | آرشیوهای `.vbk1` | با فایل پشتیبان به ذخیره‌سازی بیرونی می‌رود |
| `VIRA_PDF_KEY` | PDFهای محرمانه | با فایل دانلودشده می‌رود |

دلیل جدایی: اگر یکی بود، نشت یک آرشیو پشتیبان (که سیارترین آن‌هاست) همهٔ رمزهای
ذخیره‌شده را هم لو می‌داد.

**پیامد گم‌شدن:** هر اعتبارنامهٔ ذخیره‌شده غیرقابل‌بازخوانی می‌شود. راه بازیابی
نیست — رمزها باید دستی دوباره وارد شوند.

**پیامد تعویض:** بدون مهاجرت، اعتبارنامه‌های قبلی خوانده نمی‌شوند. تعویض نیاز به
بازرمزنگاری با کلید قدیمی دارد.

**تصمیم موردنیاز:** چه کسی کلید را روی هاست تولید و نصب می‌کند، و کجا (بیرون از
مخزن) پشتیبان می‌شود. تا آن زمان `REQ-6-10` مسدود است.

> **هیچ کلیدی در این سند نیست.** هیچ کلیدی هم تولید یا ثبت نکردم. این سند فقط
> تصمیم و الزامات مدیریت کلید را توضیح می‌دهد.

## ۷. محدودیت‌های Preview و نبود اسکرین‌شات

### آنچه هست

سرور پیش‌نمایش واقعی کار می‌کند و در همین سندبوکس اجرا شد:

```bash
export APP_KEY="base64:$(node -e "console.log(require('crypto').randomBytes(32).toString('base64'))")"
export APP_ENV=local PHP_WASM_PATH=/tmp/phpwasm/node_modules
export DB_CONNECTION=sqlite DB_DATABASE=/tmp/vira-preview.sqlite
node tools/preview-serve.mjs --port=8080
```

نتایج ثبت‌شدهٔ اجرای واقعی:

| درخواست | نتیجه |
|---|---|
| `GET /login` | ۲۰۰ · ۴۳۸۵ بایت · ۱.۷۱ ثانیه · عنوان «ورود · ويرا» |
| `POST /login` | ۳۰۲ → `/` |
| `GET /` | ۲۰۰ · ۴۵۳۹۰ بایت |
| `GET /` با یادآور | ۲۰۰ · ۴۷۶۳۶ بایت · پنل و برچسب حاضر |
| `GET /` بعد از حذف پروژه | ۲۰۰ · ۴۵۳۹۰ بایت · پنل و برچسب غایب |

### آنچه نیست

**هیچ اسکرین‌شاتی از HEAD گرفته نشده است.**

- ۵۲۰ تصویر موجود در `docs/design/visual-audit/captures/` از کامیت `fae47db` هستند.
- Chromium در این سندبوکس نصب نیست (`chromium_headless_shell-1255` مفقود) و نصبش
  به شبکه‌ای نیاز دارد که در دسترس نیست.
- **خروجی HTTP جایگزین مشاهدهٔ بصری نیست.** ۲۰۰ و ۴۵٬۳۹۰ بایت ثابت می‌کند صفحه
  خطا نمی‌دهد؛ ثابت نمی‌کند چیدمان، رنگ، یا راست‌به‌چپ درست است.

**یعنی:** تصمیم «آیا این صفحه قابل قبول است» فقط با چشم شما گرفته می‌شود، در یک
مرورگر واقعی، از سرور پیش‌نمایش. من نمی‌توانم آن را به‌جای شما انجام دهم و
نمی‌توانم تصویری بسازم که ادعا کند دیده‌ام.

## ۸. دستورالعمل ثبت تصمیم‌های مالک

هر تصمیم یک اثر مشخص در فایل دارد. این‌ها را **من** انجام می‌دهم، وقتی شما
بگویید — و فقط آن‌وقت.

| تصمیم | فایلی که تغییر می‌کند | تغییر |
|---|---|---|
| ۶.۱ میزبان | `docs/audits/DEPLOYMENT_READINESS.json` → `C-1` | `OPEN` → `CLOSED`، با جملهٔ شما و تاریخ |
| ۶.۲ صفحه پذیرفته | `docs/design/visual-audit/owner-accepted/<route>.json` | فایل جدید با `status: ACCEPTED` |
| ۶.۲ صفحه رد‌شده | `docs/design/visual-audit/reviews/<route>.json` | **ویرایش نمی‌شود**؛ فایل رد در `owner-accepted/` |
| ۶.۳ ترتیب ۹۳ ردیف | `tools/reconciliation/coverage-priority.json` (اگر بسازیم) | ترتیب تأییدشده |
| ۶.۴ PARTIAL پذیرفته | `docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md` | `PARTIAL` → `VERIFIED` با ارجاع به تصمیم شما |
| ۶.۵ `CR-10-05` | `docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md` | `BLOCKED` → وضعیت جدید |
| ۶.۶ کلید | `docs/audits/DEPLOYMENT_READINESS.json` → `REQ-6-10` | پس از نصب و آزمون روی هاست |

**قالب جملهٔ تأیید.** برای اینکه بعداً قابل استناد باشد، جمله‌ای مثل این کافی است:

```
صفحه‌های /customers و /customers/1 را دیدم و قبول دارم.
صفحهٔ /settings/roles/create را رد می‌کنم: ستون «تعداد کاربر» را ندارد.
میزبان: VPS خودمان با MySQL 8 و cron. تأیید می‌کنم.
```

**آنچه تا آن زمان تغییر نمی‌کند:**

- `OWNER_ACCEPTED` = ۰
- `PROVEN` دروازه‌ها = ۰ از ۷
- هیچ الزامی از NO_TEST به VERIFIED نمی‌رود

## ۹. بازتولیدپذیری همین سند، و یک دروازهٔ قرمز

### ابزار

```bash
node tools/reconciliation/owner-review-guide.mjs          # بنویس
node tools/reconciliation/owner-review-guide.mjs --check  # فقط بسنج
```

این ابزار پیش از نوشتن، هش شش فایل وضعیت را می‌گیرد و بعد از نوشتن دوباره
می‌سنجد. اگر یکی تغییر کرده باشد، **نوشتن را رد می‌کند**. یعنی نمی‌تواند وضعیتی
را به‌جای شما عوض کند؛ اگر عوض کند، خودش شکست می‌خورد.

### استثنای ثبت‌شده: بلوک volatile

دو ردیف «فایل‌های تغییر‌یافته» و «کامیت‌های محلی جلوتر از ریموت» به وضعیت git
وابسته‌اند، و سند نمی‌تواند SHA کامیت حاوی خودش را بداند. این دو ردیف در یک بلوک
`volatile:begin` و `volatile:end` (نشانه‌های HTML comment در خط ۱۳) هستند و
`--check` فقط بدنهٔ همین بلوک را نرمال می‌کند.

برای اینکه این استثنا به راه فرار تبدیل نشود، چهار قاعده اعمال می‌شود:

| قاعده | اگر نقض شود |
|---|---|
| دقیقاً **یک** بلوک، نه صفر و نه دو | `--check` شکست می‌خورد — با صفر بلوک کل سند بی‌دلیل قرمز می‌ماند و کسی آن را شل می‌کند |
| حداکثر **۶۰۰ کاراکتر** | شکست — استثنایی که بزرگ شود، کم‌کم صفحهٔ اول سند را می‌بلعد |
| باید **هر چهار** برچسب ردیف را داشته باشد | شکست — اگر جدولی به داخل بلوک منتقل شود، برچسب‌ها آنجا نیستند |
| بقیهٔ سند **بایت‌به‌بایت** مقایسه شود | شکست، با شمارهٔ خط و هر دو مقدار |

اندازهٔ فعلی: **۲۳۱ کاراکتر**، یعنی حدود ۰٫۵٪ سند.

**آنچه بیرون بلوک است:** نام شاخه (به هیچ کامیتی وابسته نیست)، و همهٔ اعداد
محصول — همین‌ها هستند که خواننده بر اساسشان تصمیم می‌گیرد.

> یک درس ثبت‌شده: در نسخهٔ اول، HEAD را بیرون بلوک گذاشتم با این استدلال که «SHA
> یک کامیت تغییر نمی‌کند». درست است، ولی سند برای هر کامیت **بازتولید می‌شود**،
> پس ردیف HEAD آن با هر کامیت عوض می‌شود. پس از اولین کامیت، `--check` در خط ۱۸
> شکست خورد و همان گارد این را گرفت. HEAD به داخل بلوک منتقل شد.

### گاردها در این لحظه

| گارد | نتیجه |
|---|---|
| `final-report-claims` | **PASS** |
| `guard-selftest` | **PASS** |
| `design-system` | **PASS** |
| `docs-integrity` | **۶۷/۶۷** |

این جدول یک عکس لحظه‌ای از زمان تولید است. برای نتیجهٔ واقعی همین حالا:
`node tools/checks/docs-integrity.mjs`.

**گیت `T-DOC-release-manifest-current` — حل شد.**

`docs/RELEASE_MANIFEST.md` پیش از این می‌گفت ۲۰۰۷ فایل در انتشار هست، در حالی که
چهار فایل این مرحله شمار واقعی را به ۲۰۱۱ رسانده بودند و manifest بازتولید نشده
بود. حالا بازتولید شده و با درخت می‌خواند.

این شکاف **از وضعیت واقعی مخزن پیروی کرد، نه برعکس:** ابتدا شکاف گزارش شد، مالک
دربارهٔ آن تصمیم گرفت، و تنها پس از آن manifest بازتولید شد. هیچ عددی برای سبز
شدن گارد دست‌کاری نشد — شمارش تازه از همان `git ls-files` می‌آید که شمارش قبلی
از آن می‌آمد.

### زنجیرهٔ وابستگی مجوزها

ستون «مجوز لازم» از روتر خوانده می‌شود، نه از یک جدول دستی:

```
tools/checks/route-map.php          (روتر واقعی → JSON روی stdout)
        ↓  node docs/tools/php-cli.mjs  (PHP-WASM)
owner-review-guide.mjs::buildRouteMap()
        ↓  در صورت موفقیت، کش را می‌نویسد
docs/audits/ROUTE_PERMISSION_MAP.json   (کش کامیت‌شده)
        ↓
docs/audits/OWNER_REVIEW_GUIDE.md
```

**مسیر عادی:** `route-map.php` اجرا می‌شود و JSON از stdout خوانده می‌شود. اگر
خروجی با کش فرق کند، کش **بازنویسی** می‌شود.

**مسیر جایگزین** — اگر اسکریپت نباشد، یا PHP اجرا نشود، یا خروجی JSON نامعتبر
باشد، از کش خوانده می‌شود و در سند نوشته می‌شود که نقشه از کش آمده و ممکن است
کهنه باشد. اگر هیچ‌کدام نباشد، ستون مجوز «حل نشد» می‌شود — **نه** «بدون مجوز».

## ۱۰. فهرست مواردی که هنوز نیازمند آزمون یا تصمیم‌اند

| # | مورد | نوع نیاز | مسئول | مسدود به |
|---:|---|---|---|---|
| ۱ | ۹۳ الزام بدون تست اجراشده | آزمون | توسعه‌دهنده | تصمیم ۶.۳ |
| ۲ | ۴ ردیف PARTIAL | تصمیم یا اصلاح | شما | بخش ۶.۴ |
| ۳ | `CR-10-05` | تصمیم | شما | بخش ۶.۵ |
| ۴ | ۶۳ صفحه | بازبینی بصری | **شما** | بخش ۷ (مرورگر واقعی) |
| ۵ | `PG-1` composer.lock | زیرساخت | اپراتور استقرار | ماشین با Composer |
| ۶ | `PG-2` پشتیبان MySQL | زیرساخت | اپراتور دیتابیس | سرور MySQL |
| ۷ | `PG-3` cron | زیرساخت | مدیر سیستم | crontab |
| ۸ | `PG-4` TLS | زیرساخت | مدیر سیستم + دامنه | گواهی |
| ۹ | `PG-5` پشتیبان فایل‌های خصوصی | آزمون روی هاست | مدیر سیستم | هاست مقصد |
| ۱۰ | `REQ-6-10` کلید اعتبارنامه | زیرساخت | اپراتور میزبان | هاست مقصد |
| ۱۱ | `C-1` تأیید میزبان | **تصمیم** | **شما** | بخش ۶.۱ |
| ۱۲ | مغایرت ۲۸/۴۸ در گزارش‌ها | تصمیم گزارش‌دهی | شما | بخش ۴ |

---

**این سند فقط راهنمای بررسی است.** سند پذیرش نیست، مجوز انتشار نیست، و هیچ
وضعیتی را تغییر نداده است. برای اثبات: هش شش فایل وضعیت پیش و پس از تولید این
سند یکسان است و خودِ ابزار در غیر این صورت شکست می‌خورد.

