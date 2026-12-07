# راهنمای بازتولید سوییت — هفت دسته

**تاریخ:** ۲۰۲۶-۱۲-۰۷ · **شاخه:** `arena/3b43de84-viracrm`

هر دسته با **دستور دقیق** و **خروجی مورد انتظار** آمده است، تا کسی بتواند همین
اعداد را خودش بگیرد یا رد کند. اعدادی که در گزارش نهایی آمده‌اند، همه از همین
دستورها می‌آیند.

---

## پیش‌نیاز مشترک

```bash
cd /home/user/VIRACRM

# ۰) اگر sandbox بازنشانی شده باشد، این‌ها خالی‌اند و باید ساخته شوند.
#    هر سه از snapshot حذف می‌شوند (`vendor/`, `public/build/`, `/tmp`)، پس
#    نبودشان نشانهٔ نقص کد نیست — ولی تا ساخته نشوند، هر ۵۹ کلاس «no-result»
#    می‌شوند و شمارش خطا می‌دهد. یک بار در ابتدای هر نشست:

# ۰-الف) PHP و کتابخانه‌ها
mkdir -p /tmp/phpwasm && (cd /tmp/phpwasm && npm i @php-wasm/node@3.1.65)
python3 tools/dev/reconstruct-vendor.py      # چون packagist مسدود است

# ۰-ب) asset‌ها (فونت وزیرمتن، CSS، JS) — DesignSystemTest به آن‌ها وابسته است
node tools/build-assets.mjs

# ۰-ج) `.env` — بدون APP_KEY هر درخواست HTTP با 500 برمی‌گردد و هر
#      check امنیتی روی «صفحهٔ خطا» می‌سنجد، نه روی محصول. علامت مشخصش:
#      نبود X-Content-Type-Options و Cache-Control: no-cache, private.
cp .env.example .env
php -r "echo 'APP_KEY=base64:'.base64_encode(random_bytes(32));" >> .env   # یا هر روش دیگری
#      `.env` در gitignore است و هرگز commit نمی‌شود.

# ۰-د) دیتابیس پایهٔ fixture — دو جای مختلف، هر دو لازم
node docs/tools/php-cli.mjs /tmp/seed-db.php                 # → /tmp/vira-regression.sqlite
DB_DATABASE=$PWD/database/database.sqlite \
  node docs/tools/php-cli.mjs tools/seed.php --demo           # → database/database.sqlite
#      دومی مهم است: flow-harness از `database/database.sqlite` کپی می‌گیرد،
#      نه از /tmp. اگر فقط اولی اجرا شود، هر flow روی دیتابیس بدون داده
#      اجرا می‌شود و تست‌هایی مثل T-AZ-09 با 404 به‌جای 403 «شکست» می‌خورند
#      — که نقص محصول نیست.

# ۱) دیتابیس مخصوص تست: کپی، نه فایل اصلی
cp /tmp/vira-regression.sqlite /tmp/vira-suite.sqlite

# ۲) متغیرهای محیطی که هر اجرا لازم دارد
export APP_ENV=testing
export DB_CONNECTION=sqlite
export DB_DATABASE=/tmp/vira-suite.sqlite
export APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
```

**چرا `APP_KEY` اجباری است و نه اختیاری؟** `MigrationGrantLedger` کلید HMAC خود
را از `config('app.key')` می‌گیرد و بدون آن از صدور هر grant **امتناع** می‌کند —
درست و به‌عمد، چون grant بدون امضا قابل جعل است. اگر `APP_KEY` ست نشود، چهار
کلاس تست با `BlockedMigrationException` شکست می‌خورند و شکست شبیه نقص محصول
می‌شود. این دقیقاً همان چیزی بود که ۸ کلاس را ماه‌ها پنهان کرده بود.

---

## ۱. Unit

```bash
for c in $(ls tests/Unit/*Test.php | sed 's|.*/||;s|\.php$||'); do
  printf "%-24s " "$c"
  node docs/tools/php-cli.mjs tests/run.php --class=$c 2>&1 \
    | grep -oE "tests: [0-9]+ \| passed: [0-9]+ \| failed: [0-9]+ \| assertions: [0-9]+"
done
```

**خروجی مورد انتظار:** ۵ کلاس، همه `passed: 1 | failed: 0`، مجموع **۲۱۳ assertion**.

| کلاس | assertion |
|---|---|
| AuditRedactionTest | 36 |
| EnvelopeEncrypterTest | 26 |
| JalaliDateTest | 56 |
| MoneyTest | 52 |
| ReminderScheduleTest | 43 |

---

## ۲. Feature

```bash
for c in $(ls tests/Feature/*Test.php | sed 's|.*/||;s|\.php$||'); do
  printf "%-28s " "$c"
  node docs/tools/php-cli.mjs tests/run.php --class=$c 2>&1 \
    | grep -oE "passed: [0-9]+ \| failed: [0-9]+ \| assertions: [0-9]+" \
    || echo "NO RESULT"
done
```

**خروجی مورد انتظار:** ۴۹ کلاس، همه پاس، مجموع **۲۲۰۹ assertion**.

**مهم — یک کلاس در هر پروسه.** اجرای همهٔ ۴۹ کلاس در یک پروسهٔ php-wasm heap را
تمام می‌کند و runtime trap می‌شود. تفاوت trap با شکست assertion این است که trap
**هیچ شمارشی باقی نمی‌گذارد**؛ پس یک گزارش می‌تواند «۰ کلاس، ۰ خطا» نشان دهد در
حالی که واقعاً ۴۹ کلاس اجرا شده‌اند. به همین دلیل هر کلاس جدا اجرا می‌شود.

---

## ۳. Authorization

```bash
node docs/tools/php-cli.mjs tests/run.php --class=AuthorizationTest
node docs/tools/php-cli.mjs tests/run.php --class=C4LedgerSecurityTest
node docs/tools/php-cli.mjs tools/checks/non-superadmin-permissions.mjs  # HTTP واقعی
```

**خروجی مورد انتظار:**

| منبع | assertion |
|---|---|
| `AuthorizationTest` | **۱۶۰** — بزرگ‌ترین کلاس سوییت |
| `C4LedgerSecurityTest` | ۶۸ |
| `non-superadmin-permissions.mjs` | روی HTTP، نقش‌ها را می‌سنجد |

`AuthorizationTest` با ۱۶۰ assertion ستون اصلی این دسته است: هر مسیر محافظت‌شده
در برابر هر نقش. اگر این عدد پایین بیاید، یعنی پوشش نقش‌ها کاهش یافته.

---

## ۴. CRUD

```bash
node tools/checks/customer-create.mjs
node tools/checks/flow-crud.mjs
node docs/tools/php-cli.mjs tests/run.php --class=CustomerDeduplicationTest
node docs/tools/php-cli.mjs tests/run.php --class=WorkItemAndNoteLifecycleTest
```

**خروجی مورد انتظار:** چرخهٔ ساخت/خواندن/ویرایش/حذف روی HTTP واقعی (flow-crud)،
به‌علاوهٔ ۴۶ assertion در `CustomerDeduplicationTest` و ۳۶ در
`WorkItemAndNoteLifecycleTest`.

این دسته عمداً هم PHP و هم HTTP دارد: `StoreCustomerRequest` زمانی `Rule::in`
بدون import داشت و هر ساخت مشتری ۵۰۰ می‌داد، در حالی که تست‌های مدل پاس می‌شدند
چون دادهٔ seed شده از قبل وجود داشت.

---

## ۵. File Management

```bash
# ذخیره‌سازی و نسخه‌بندی
node docs/tools/php-cli.mjs tests/run.php --class=AttachmentStorageTest    # 41
node docs/tools/php-cli.mjs tests/run.php --class=FileWorkspaceTest       # 59
node docs/tools/php-cli.mjs tests/run.php --class=FileRetentionTest        # 13
node docs/tools/php-cli.mjs tests/run.php --class=FileUploadRateLimitTest  # 9

# روی HTTP واقعی
node tools/checks/file-workspace-flow.mjs
node tools/checks/attachments-flow.mjs

# ایمنی پاک‌سازی — sandbox، نه دادهٔ واقعی
node docs/tools/php-cli.mjs /tmp/prune-sandbox/run.php
```

**خروجی مورد انتظار برای دستور آخر:**

```
DRY RUN orphans (2): general/2020/01/real-orphan.pdf | workspace/2026/12/x.pdf
PRUNE exit=0
AFTER:
  survived: .gitignore
  survived: workspace/2026/12/legit-workspace.pdf
```

یعنی: فایل workspace که ردیف `file_versions` دارد **زنده ماند**، orphan واقعی
**حذف شد**، و `.gitignore` **زنده ماند**. این تست، همان چیزی است که اجازهٔ اجرای
`--delete-orphans` روی دادهٔ واقعی را مشروط می‌کند.

**این دسته یک باگ واقعی پیدا کرد:** `FileRetentionTest` به دیسکی به نام `private`
assert می‌کرد که هیچ سرویسی در آن نمی‌نوشت؛ کد به `local` می‌نوشت. پس همهٔ
assertionهای `count(...allFiles())` صفر را با صفر مقایسه می‌کردند و پاس می‌شدند،
و هر اجرا فایل‌های تست را در `storage/app/private` واقعی می‌ریخت (۲۵۵ فایل انباشته
شد). رفع شد: دیسک `local` در هر اجرا به یک پوشهٔ موقت اشاره می‌کند.

---

## ۶. Traceability

```bash
node tools/checks/traceability-map.mjs
node tools/checks/build-requirement-ledger.mjs \
  --evidence=docs/requirements/evidence/merged-run.json
node tools/checks/suite-evidence.mjs
```

**خروجی مورد انتظار:** `traceability-map: 10/10`. علاوه بر آن، ledger این اعداد
را چاپ می‌کند:

```
requirements : 97
evidence     : 113 classes, 3363 assertions
by status    : TESTED_PASS=81  BLOCKED_EXTERNAL=3  IMPLEMENTED_UNTESTED=10  NOT_IMPLEMENTED=3
weighted     : 84.1% TESTED_PASS
P0           : 37/40 passed, 2 blocked-external, 1 unproven
```

**صفر بودن `TESTED_FAIL` به‌تنهایی معنا ندارد.** این عدد فقط وقتی معتبر است که
همهٔ کلاس‌ها واقعاً اجرا شده باشند. در دور قبل `TESTED_FAIL=0` بود در حالی که ۸
کلاس شکست می‌خوردند، چون runner کلاس‌هایی که نتیجه نمی‌دادند را **دور می‌ریخت**.
حالا چنین کلاسی `no_result` شمرده می‌شود و صفر نیست.

---

## ۷. Class Sweep

```bash
bash scripts/sweep-classes.sh   # یا حلقهٔ دستهٔ ۲ بالا
```

سوییپ کامل = ۵۴ کلاس، یک پروسه برای هر کلاس. نتایج در
`docs/requirements/evidence/php-suite-sweep.json`.

**خروجی مورد انتظار:** `classes=54 passed=54 failed=0 no-result=0 assertions=2422`.

---

## دو کلاس crash — بررسی جداگانه

درخواست شده بود که این دو **جداگانه** بررسی شوند. بررسی شدند و نتیجه این است که
هیچ‌کدام crash نمی‌کند:

| کلاس | ادعای قبلی | اندازه‌گیری این دور |
|---|---|---|
| `C4WebSecurityTest` | `RuntimeError: unreachable` در `Auth::guard()->attempt()` | `attempt(bad)` سه بار `false` برگرداند؛ کلاس **۳۹ assertion**، پاس |
| `C4InstallFromZeroTest` | abort پیش از گزارش | کلاس **۹۶ assertion**، پاس |

**ریشهٔ ادعای غلط:** traceها به `stderr` نوشته می‌شدند. php-wasm خروجی `stderr`
را بافر می‌کند و هنگام trap **دور می‌ریزد**. پس هر مرگی در هر خطی، به‌صورت «مرگ
در خط اول» دیده می‌شد. با نوشتن trace در **فایل**، همهٔ مراحل کامل شدند.

```bash
# بازتولید: attempt() با رمز اشتباه
node docs/tools/php-cli.mjs /tmp/attempt-check.php && cat /tmp/attempt.log
# انتظار:
#   attempt #1 -> false
#   attempt #2 -> false
#   attempt #3 -> false
#   done, all attempts returned
```

**یک باگ واقعی که پشت این برچسب پنهان بود:** `T-SEC-02` انتظار `419` داشت، در
حالی که `VerifyCsrfToken` وقتی `runningInConsole() && runningUnitTests()` باشد
اعتبارسنجی را رد می‌کند. یعنی در حالت `APP_ENV=testing` و اجرای کنسولی، `419`
**از نظر سازه‌ای دست‌نیافتنی** است. آن assertion فقط می‌توانست شکست بخورد یا به
دلیل نامرتبط پاس شود.

جایی که CSRF **واقعاً** اثبات می‌شود:

```bash
node tools/checks/login-flow.mjs
# انتظار:
#   PASS T-AUTH-05   POST without CSRF token -> 419
#   PASS T-AUTH-05b  POST with a valid token -> 302 (must not be CSRF-rejected)
```

خط `T-AUTH-05` قبلاً `419 || 302` را می‌پذیرفت — یعنی «رد شد» و «پردازش شد» هر دو
قبول بودند، پس خط نمی‌توانست به دلیل خودش شکست بخورد. حالا دقیقاً `419` است.

---

## محدودیت‌های محیط که در گزارش می‌مانند (حذف نمی‌شوند)

| محدودیت | چرا حذف نمی‌شود |
|---|---|
| MySQL واقعی اجرا نشد | `mysqld` نیست؛ PG-2 مسدود است |
| Apache واقعی اجرا نشد | `apache2`/`httpd` نیست؛ رفتار `.htaccess` اثبات نشده |
| `composer` واقعی اجرا نشد | phar به میزبان مسدود redirect می‌خورد |
| `crontab` نیست | زمان‌بندی واقعی دیده نشده |
| مالکیت POSIX نیست | `chown()` مقدار true برمی‌گرداند و چیزی تغییر نمی‌دهد |
| `intl` بارگذاری نیست | fallback تاریخ جلالی به حساب PHP |
| WebDAV کد ندارد | `REQ-16.06` = `NOT_IMPLEMENTED` |

این‌ها «تست‌های اجرانشده» نیستند که از مجموعه حذف شوند؛ شرط‌های محیطی‌اند که تا
رفع نشوند، نیازمندی مربوطه `PROVEN` نمی‌شود.

---

## پیوست ۰ — ساخت `/tmp/vira-regression.sqlite`

این فایل تا پیش از این دور **فقط به‌عنوان موجود فرض می‌شد**. پس از یک بازنشانی
sandbox، `C4CommandWiringTest` با پیام «no database with a migrations ledger is
available» شکست می‌خورد و چند check (a11y-static، app-env-immutability،
backup-private-files) نیز به همان فایل اشاره می‌کنند. ساختش یک دستور است:

```bash
cat > /tmp/seed-db.php <<'PHP'
<?php
$db = $argv[1] ?? '/tmp/vira-regression.sqlite';
@unlink($db); touch($db);
foreach (['APP_ENV'=>'testing','DB_CONNECTION'=>'sqlite','DB_DATABASE'=>$db,
          'APP_KEY'=>'base64:'.base64_encode(hash('sha256','fixture',true)),
          'CACHE_STORE'=>'array','SESSION_DRIVER'=>'array','QUEUE_CONNECTION'=>'sync'] as $k=>$v) {
    putenv("$k=$v"); $_ENV[$k]=$v; $_SERVER[$k]=$v;
}
require '/home/user/VIRACRM/vendor/autoload.php';
$app = require '/home/user/VIRACRM/bootstrap/app.php';
$k = $app->make(\Illuminate\Contracts\Console\Kernel::class);
$k->bootstrap();
$k->call('migrate', ['--force' => true]);
$k->call('db:seed', ['--force' => true]);
echo "tables=" . \Illuminate\Support\Facades\DB::select("select count(*) c from sqlite_master where type='table'")[0]->c . "\n";
PHP

node docs/tools/php-cli.mjs /tmp/seed-db.php
```

**خروجی انتظاری:** `db=/tmp/vira-regression.sqlite tables=67 migrations=21 users=1`

اعداد باید با جدول PHASE 0 هم‌خوان باشند: ۲۱ فایل migration، ۶۷ جدول. اگر
`tables` چیز دیگری بود، migration تازه‌ای اضافه شده و این سند باید به‌روز شود.

**چرا این در خود مخزن نیست؟** چون `/tmp` مخصوص هر نشست است و فایل fixture هم
دادهٔ ساختگی دارد که نباید در مخزن بماند. ولی **دستور** آن باید در مخزن باشد،
وگرنه «قابل بازتولید» ادعایی بی‌پشتوانه است.
