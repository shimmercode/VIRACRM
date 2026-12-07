# راهنمای اجرای Preview برای بررسی دستی

> این فایل می‌گوید چطور خودتان صفحات را ببینید. نوشته شده چون گزارش «۶۳ صفحه
> بازبینی شد» بدون راهی برای دیدنشان، درخواست اعتماد می‌کند به‌جای دادن ابزار.

## چه چیزی واقعاً اجرا شده

این دستورها در همین سندبوکس اجرا شده‌اند و خروجی‌شان در فایل شواهد است. این‌ها را
نوشته نشده‌اند تا بعداً امتحان شوند:

| کار | نتیجهٔ واقعی |
|---|---|
| اجرای سرور | `[preview] listening on http://0.0.0.0:8080` |
| `GET /login` | **HTTP 200** · ۴۳۸۵ بایت · ۱.۷ ثانیه |
| ورود با POST | **HTTP 302** → `/` |
| `GET /` (داشبورد) | **HTTP 200** · ۴۵۳۹۰ بایت |
| دارد پنل یادآوری | ✅ یافت شد |
| حذف پروژه، `GET /` دوباره | **HTTP 200** · ۴۵۳۹۰ بایت · پنل **حذف شد** |

## اجرا

```bash
cd /home/user/VIRACRM

export APP_KEY="base64:$(node -e "console.log(require('crypto').randomBytes(32).toString('base64'))")"
export APP_ENV=local
export PHP_WASM_PATH=/tmp/phpwasm/node_modules
export DB_CONNECTION=sqlite
export DB_DATABASE=/tmp/vira-preview.sqlite

node tools/preview-serve.mjs --port=8080 --host=0.0.0.0
```

سپس `http://localhost:8080` را باز کنید. اولین صفحه، صفحهٔ ورود است.

## ساخت کاربر برای ورود

هیچ رمزی در مخزن نیست و سرور یکی نمی‌سازد. این را یک بار اجرا کنید تا کاربر
بازبینی ساخته شود؛ رمز چاپ می‌شود و در هیچ فایلی ذخیره نمی‌شود:

```bash
cat > /tmp/mkuser.php <<'PHP'
<?php
require '/home/user/VIRACRM/vendor/autoload.php';
$app = require '/home/user/VIRACRM/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$pw = 'Preview-Review-' . bin2hex(random_bytes(4));
App\Models\User::updateOrCreate(['username' => 'preview.admin'], [
    'name' => 'بازبین', 'email' => 'preview@example.test',
    'password' => bcrypt($pw), 'is_superadmin' => true,
    'is_active' => true, 'must_change_password' => false,
]);
echo "USER preview.admin\nPASS {$pw}\n";
PHP

node docs/tools/php-cli.mjs /tmp/mkuser.php
```

`preview.admin` سوپرادمین است تا همهٔ صفحه‌ها را ببینید. برای دیدن اینکه یک
کاربرِ محدود چه می‌بیند، کاربر دیگری با نقش محدودتر بسازید — این همان چیزی است
که مجوزها را واقعاً می‌سنجد.

## ساختن دادهٔ نمونه

دیتابیس preview خالی است. یک پروژه با تاریخ فاکتور، آیتم کار و یادآور:

```bash
cat > /tmp/seedrem.php <<'PHP'
<?php
require '/home/user/VIRACRM/vendor/autoload.php';
$app = require '/home/user/VIRACRM/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use App\Models\{Customer, Project, WorkItem};
use App\Services\Reminders\{ReminderService, ReminderSchedule};
use Carbon\CarbonImmutable;

$c = Customer::create(['type'=>'legal','company_name'=>'شرکت پیش‌نمایش',
    'mobile'=>'0200'.random_int(1000000,9999999),'status'=>'active']);
$p = Project::create(['customer_id'=>$c->id,'type'=>'seo','title'=>'پروژهٔ پیش‌نمایش',
    'amount'=>0,'status'=>'active']);

$due = CarbonImmutable::now()->addDays(2)->toDateString();  // so it fires today
$i = WorkItem::create(['project_id'=>$p->id,'kind'=>'invoice','due_date'=>$due,
    'period'=>'1405-4','state'=>'pending']);

$svc = new ReminderService(new ReminderSchedule([2]));
$svc->ensureFor($i, CarbonImmutable::now()->startOfDay());
$svc->activateDue(CarbonImmutable::now()->startOfDay());

echo "label=" . $i->fresh()->title . "\n";
PHP

node docs/tools/php-cli.mjs /tmp/seedrem.php
```

سپس داشبورد را باز کنید: پنل «یادآوری‌های فعال» باید دیده شود.

## اثبات اینکه حذف پروژه یادآور را از صفحه می‌برد

این را خودتان در دو ترمینال اجرا کنید:

```bash
# ترمینال ۱ — صفحه را بگیر
curl -s -b cookies.txt http://127.0.0.1:8080/ | grep -c 'یادآوری‌های فعال'   # → 1

# حذف پروژه
cat > /tmp/delproj.php <<'PHP'
<?php
require '/home/user/VIRACRM/vendor/autoload.php';
$app = require '/home/user/VIRACRM/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
App\Models\Project::find(1)->delete();
PHP
node docs/tools/php-cli.mjs /tmp/delproj.php

# ترمینال ۲ — صفحه را دوباره بگیر
curl -s -b cookies.txt http://127.0.0.1:8080/ | grep -c 'یادآوری‌های فعال'   # → 0
```

## آنچه این ابزار نیست

- **سرور تولید نیست.** تک‌رشته‌ای است، هر درخواست یک مفسر PHP تازه می‌سازد، و
  کند است. کندی عمدی است: نسخهٔ سریع‌تر یعنی نسخه‌ای که همان برنامه نیست.
- **`build/` را سرو نمی‌کند.** اگر دارایی‌های CSS/JS در `public/build` نبودند،
  صفحه بدون استایل دیده می‌شود ولی HTML و محتوا کامل است.
- **Screenshot خودکار نمی‌گیرد.** مرورگر Chromium در این سندبوکس نصب نیست و
  نصبش به شبکه‌ای نیاز دارد که در دسترس نیست. عکس‌های موجود در
  `docs/design/visual-audit/captures/` از کامیت `fae47db` هستند، نه از HEAD.

## محدودیتی که باید بدانید

`GET /login` با HTTP 200 و `POST /login` با 302 و داشبورد با 200 پاسخ داد — این
یعنی سرور واقعاً کار می‌کند. ولی **هیچ اسکرین‌شاتی از HEAD گرفته نشده.**
تصاویر موجود از یک کامیت قبلی‌اند. برای دیدن HEAD، خودتان سرور را بالا بیاورید یا
اسکرین‌شات بگیرید؛ من نمی‌توانم به‌جای شما «دیده شد» را ثبت کنم.
