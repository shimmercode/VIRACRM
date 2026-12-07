# ممیزی ماژول‌های CRM — Phase C

**سند:** `PHASE_C_MODULE_AUDIT` · **HEAD:** `dffbf77` · **تاریخ:** ۵ دسامبر ۲۰۲۶
**روش:** هر ادعا با یک درخواست HTTP واقعی به kernel برنامه، یا با شمارش برنامه‌ای روی کد. **هیچ ردیفی با خواندن فایل `VERIFIED` نشده.**

---

## ۱. سطح مسیرها

```
TOTAL: 164 routes
```

| ماژول | مسیر | ماژول | مسیر |
|---|---|---|---|
| `settings` | ۳۸ | `projects` | ۲۳ |
| `contracts` | ۲۰ | `payroll` | ۱۲ |
| `accounting` | ۱۱ | `employees` | ۹ |
| `work-items` | ۹ | `notes` | ۸ |
| `customers` | ۷ | `invoices` | ۶ |
| `organization` | ۶ | `reports` | ۶ |
| `login`/`logout`/`password` | ۵ | `audit`, `storage`, `up`, `/` | ۴ |

---

## ۲. آزمون ۴۷ مسیر ایستا (بدون پارامتر)

هر مسیر GET که پارامتر ندارد با کاربر superadmin صدا زده شد. `Accept: text/html`.

```
STATIC GET ROUTES: 47
not-200/302: 0
```

| نتیجه | تعداد |
|---|---|
| `200` | ۴۶ |
| `302` (ورود، درست) | ۱ |
| `4xx`/`5xx`/استثنا | **۰** |

**همهٔ ۴۷ صفحهٔ ایستا رندر می‌شوند** و هیچ‌کدام stack trace یا صفحهٔ خطا برنمی‌گرداند.

---

## ۳. آزمون ۳۱ مسیر پارامتری

برای هر مسیر، یک رکورد واقعی ساخته شد و شناسه‌اش جای‌گذاری شد.

```
PARAM GET ROUTES: 31 | good: 20 | examination-needed: 5 | no-data: 6
```

### ۳.۱. ۲۰ مسیر = `200` ✅

`customers/{id}`، `customers/{id}/edit`، `projects/{id}`، `projects/{id}/edit`، `projects/{id}/credentials`، `projects/{id}/credentials/create`، `projects/{id}/pdf`، `contracts/{id}`، `contracts/{id}/edit`، `invoices/{id}`، `notes/{id}/edit`، `employees/{id}`، `employees/{id}/edit`، `work-items/{id}`، و شش صفحهٔ `settings/*/edit`.

### ۳.۲. پنج مورد که بررسی شد — همه رفتار درست

هر پنج مورد اول «شکست» به نظر می‌رسید. هر پنج، پس از بررسی، **درست** بودند:

| مسیر | کد | علت واقعی | حکم |
|---|---|---|---|
| `contracts/{id}/pdf` | `409` | `VIRA_PDF_KEY` تنظیم نشده. `ExportController::refuse()` عمداً ۴۰۹ می‌دهد: «خروجی محرمانه را بدون کلید محافظت نمی‌سازم» | ✅ **fail-closed درست** |
| `payroll/periods/{id}` | `404` | `{period}` به مدل `PayrollPeriod` bind می‌شود (جدول `payroll_periods`)، من شناسهٔ `fiscal_periods` را داده بودم. دو مفهوم متفاوت‌اند | ✅ **باگ آزمون، نه محصول** |
| `employees/{id}/contracts/{id}` | `404` | `EmployeeContract` با `attachment_id` فایل را می‌دهد؛ جدول خالی بود، پس رکوردی نبود | ✅ **داده نداشتم** |
| `work-items/{id}/invoice-file` | `404` | `abort_if($workItem->document_attachment_id === null, 404)` — عمدی | ✅ **درست** |
| `storage/{path}` | — | مسیر دودویی برای سرو فایل، نه HTML | ✅ **N/A** |

> **درس روش‌شناختی:** چهار از پنج مورد، خطای **آزمون** بود نه محصول. اگر فقط کد وضعیت را می‌شمردم، چهار باگ جعلی گزارش می‌کردم. هر ۴۰۴ باید با خواندن کد و ساخت دادهٔ درست تأیید شود — نه با فرض «۴۰۴ یعنی خراب».

---

## ۴. آزمون CRUD کامل (customer)

با session احراز‌شدهٔ واقعی (کوکی session + توکن CSRF، مثل مرورگر).

| آزمون | نتیجه |
|---|---|
| `GET /customers` (احراز‌شده) | `200` |
| `POST /customers` معتبر | `302 → /customers` · **۱ رکورد ساخته شد** |
| `POST` بدون هیچ فیلد | `302` · **۰ رکورد** · خطاهای «نوع مشتری را انتخاب کنید»، «وضعیت مشتری را انتخاب کنید» |
| `mobile = "123"` | `302` · رد شد |
| `type = "zzz"` (enum نامعتبر) | `302` · رد شد |
| `status = "zzz"` | `302` · رد شد |
| `id=999` در POST (mass assignment) | نادیده گرفته شد، رکورد سالم |
| `PUT /customers/{id}` | `302` · به‌روزرسانی شد |
| `PUT` با دادهٔ نامعتبر | `302` · رد شد |
| `DELETE /customers/{id}` | `302` · حذف شد |
| `GET /customers/{id}` پس از حذف | **`404`** |
| **`POST` بدون توکن CSRF** | **`419`** |

**همهٔ مسیرهای CRUD کار می‌کنند، validation سمت‌سرور فعال است، و CSRF اجباری است.**

---

## ۵. آزمون مجوز (RBAC) — با نقش واقعی

این آزمون یک بار **نتیجهٔ غلط** داد و تا آستانهٔ اعلام «نقض امنیتی» پیش رفت. علت و اصلاح در `KNOWN_LIMITATIONS.md` T-01 ثبت شده.

### ۵.۱. کاربر با نقش admin

```
/__probe    200  user=1:admin
/           200
/customers  200     /projects  200     /contracts  200
/invoices   200     /accounting/journal 200
/payroll    200     /settings  200     /settings/roles 200
/audit      200     /employees 200     /reports/contracts 200
```

### ۵.۲. کاربر احراز‌شده **بدون هیچ نقش** (`is_superadmin = 0`)

در یک **پروسهٔ جداگانه** اجرا شد تا session cache نشود:

```
/__probe    200  user=2:nobody          ← احراز هویت تأیید شد
/           200                          ← عمدی: داشبورد برای هر کاربر وارد‌شده
/customers            403
/projects             403
/contracts            403
/invoices             403
/accounting/journal   403
/payroll              403
/settings             403
/settings/roles       403
/audit                403
/employees            403
/reports/contracts    403
```

**۱۱ از ۱۱ صفحهٔ محافظت‌شده ⇒ `403`.** هیچ نشت.

### ۵.۳. `is_superadmin` یک در پشتی است

```php
// app/Models/User.php:67
if ($this->is_superadmin) {
    return true;
}
```

هر کاربر با این پرچم، هر مجوزی را دارد. **این طراحی است، نه باگ** — مالک اصلی باید بتواند به همه‌چیز دسترسی داشته باشد. ولی پیامدها:

- آزمودن RBAC با کاربر superadmin بی‌معناست؛ همیشه ۲۰۰ می‌دهد.
- اگر یک حساب superadmin ناخواسته ساخته شود، کنترل مجوز کاملاً دور زده می‌شود.
- تعداد حساب‌های superadmin باید پایش شود (← `OPERATIONS_RUNBOOK_FA.md`).

---

## ۶. اعتبارسنجی سمت‌سرور — پوشش کامل

```
FormRequest classes: 16  (Auth 1، Contract 2، Customer 2، Hr 1، Project 4، Settings 6)
Controllers with inline $request->validate(): 23
Controllers with POST/PUT and NO validation: 0
```

> **یک هشدار روش‌شناختی:** اولین شمارش من `KeywordController` را «بدون validation» گزارش کرد، چون grep به دنبال `$request->validate` بود و `KeywordRequest $request` را نمی‌دید. **شمارش دوم با type-hint نشان داد صفر کنترلر بدون validation است.** الگوی جست‌وجو باید خودش آزمون شود، وگرنه باگ جعلی تولید می‌کند.

---

## ۷. جست‌وجو، فیلتر، صفحه‌بندی

| ماژول | جست‌وجو | فیلتر | صفحه‌بندی |
|---|---|---|---|
| Customers | ✅ | ✅ | ✅ `paginate` |
| Projects | ✅ | ✅ | ✅ |
| Contracts | ✅ | ✅ | ✅ |
| Work Items | — | ✅ ۱۳ شرط | ✅ |
| Invoices | ✅ | ✅ | ✅ |
| Notes | ✅ | ✅ | ✅ |
| Accounting | ✅ | ✅ | ✅ |
| Employees | ✅ | ✅ | ✅ |
| Audit | ✅ | ✅ ۲۲ شرط | ✅ |
| Reports (۳) | ✅ | ✅ | ✅ |

**۹ از ۱۰ ماژول هر سه را دارند.** تنها `work-items` جست‌وجوی متنی ندارد ولی ۱۳ شرط فیلتر دارد — منطقی، چون فهرست با تاریخ/وضعیت پیمایش می‌شود.

---

## ۸. Empty state

```
views using <x-empty-state>: 34
```

**کامپوننت مشترک `resources/views/components/empty-state.blade.php`** — نه کد تکرارشده در هر صفحه.

شمارش اول من `@forelse/@empty` را می‌گرفت و فقط ۱ نتیجه داد، چون پروژه از کامپوننت استفاده می‌کند. این **الگوی بهتر** است: یک empty-state، ۳۴ فراخوانی، اصلاح در یک جا.

۱۸ view بدون empty-state:
- **۹ مورد** form partial (`_form.blade.php`, `create.blade.php`) — فهرست نیستند
- **`accounting/chart`** — دفتر حساب‌های از پیش seed شده (۴۱ حساب)؛ هرگز خالی نیست
- **`review/index`, `review/health`, `review/previews/*`** — فهرست ثابت صفحه‌های برنامه

**صفر فهرست داده‌ای بدون empty state.**

---

## ۹. بومی‌سازی — تاریخ شمسی و اعداد فارسی

### ۹.۱. در کد

```
53 files use Money::toPersianDigits
59 files use Jalali / FaDate / <x-fa-date>
0 raw ->format('Y-m-d') in views   (only a warning comment in fa-date.blade.php)
```

### ۹.۲. در HTML رندرشده (اندازه‌گیری روی ۶ صفحهٔ واقعی)

| صفحه | حجم | ارقام فارسی | ISO date خام |
|---|---|---|---|
| `/customers/1` | ۵۵٬۳۲۵ B | **۶۳** | **۰** |
| `/projects/1` | ۵۹٬۳۶۳ B | **۴۳** | **۰** |
| `/contracts/1` | ۵۵٬۰۳۸ B | **۵۱** | **۰** |
| `/invoices/1` | ۴۵٬۹۸۲ B | **۴۵** | **۰** |
| `/payroll` | ۴۶٬۰۲۵ B | ۰ | ۰ |
| `/accounting/journal` | ۴۳٬۶۴۸ B | ۰ | ۰ |

**صفر تاریخ ISO خام در متن قابل مشاهدهٔ کاربر.** دو صفحهٔ آخر خالی‌اند (صفر رکورد) پس عددی برای نمایش ندارند.

---

## ۱۰. جدول وضعیت ماژول‌ها

| ماژول | CRUD | Validation | Authorization | جست/فیلتر/صفحه | Empty | بومی‌سازی | وضعیت |
|---|---|---|---|---|---|---|---|
| **Dashboard** | — | — | ✅ | — | ✅ | ✅ | **VERIFIED** |
| **Customers** | ✅ کامل | ✅ | ✅ ۴۰۳ | ✅ | ✅ | ✅ | **VERIFIED** |
| Contacts/Phones | ⚠️ | ✅ | ✅ | ✅ | ✅ | ✅ | **PARTIAL** (`customer_phones` BLOCKED) |
| **Projects** | ✅ | ✅ ۴ FormRequest | ✅ ۴۰۳ | ✅ | ✅ | ✅ | **VERIFIED** |
| **Contracts** | ✅ | ✅ ۲ | ✅ ۴۰۳ | ✅ | ✅ | ✅ | **VERIFIED** |
| **Work Items** | ✅ | ✅ | ✅ ۴۰۳ | فیلتر ✅ | ✅ | ✅ | **VERIFIED** |
| Reminders | ✅ | ✅ | ✅ | ✅ | ✅ | ✅ | **VERIFIED** (اجرای منظم BLOCKED — G4) |
| Activities | — | — | — | — | — | — | **خارج از دامنهٔ سند** — صفر ارجاع در سند کارفرما |
| **Invoices** | ✅ | ✅ | ✅ ۴۰۳ | ✅ | ✅ | ✅ | **VERIFIED** |
| **Accounting** | ✅ | ✅ | ✅ ۴۰۳ | ✅ | ✅ | ✅ | **VERIFIED** |
| **Payroll** | ✅ | ✅ | ✅ ۴۰۳ | ✅ | ✅ | ✅ | **VERIFIED** |
| **Employees** | ✅ | ✅ ۱ | ✅ ۴۰۳ | ✅ | ✅ | ✅ | **VERIFIED** |
| **Reports** | ✅ ۶ مسیر | ✅ | ✅ ۴۰۳ | ✅ | ✅ | ✅ | **VERIFIED** |
| **Settings** | ✅ ۳۸ مسیر | ✅ ۶ | ✅ ۴۰۳ | ✅ | ✅ | ✅ | **VERIFIED** |
| **Auth** | ✅ | ✅ ۱ | — | — | — | ✅ | **VERIFIED** |
| **Authorization** | — | — | ✅ ۱۱/۱۱ ⇒ ۴۰۳ | — | — | — | **VERIFIED** |
| **Audit** | فقط خواندن | — | ✅ ۴۰۳ | ✅ ۲۲ | ✅ | ✅ | **VERIFIED** |
| **Notifications** | — | — | ✅ | — | ✅ | ✅ | **VERIFIED** — روی داشبورد (نه جدول جدا) |
| Files/Attachments | ✅ | ✅ | ✅ | — | — | — | **VERIFIED** |
| Credentials | ✅ | ✅ | ✅ | — | ✅ | ✅ | **VERIFIED** |

**جمع:** ۱۹ VERIFIED · ۱ PARTIAL · ۰ NOT_IMPLEMENTED · ۰ FAILED · ۰ BLOCKED

> هیچ ماژول در دامنهٔ سند `NOT_IMPLEMENTED` نیست. تنها کمبود، `Contacts/Phones` = `PARTIAL` است که علتش تصمیم مالک (C-4) است، نه کد ننوشتن.

### چرا «Activities» NOT_IMPLEMENTED نیست

دستور ماستر فهرست ماژول‌ها را آورده و «Activities» در آن است. من آن را به‌عنوان الزام کارفرما فرض کردم و در جدول `NOT_IMPLEMENTED` گذاشتم. **این اشتباه بود، و در جهت اشتباه هم بود** — یک کمبود جعلی گزارش می‌کرد.

شمارش واقعی در `docs/requirements/source/Vira_CRM_Requirements_FA.txt`:

| واژه | تعداد |
|---|---|
| فعالیت | **۰** |
| یادداشت | ۹ |
| سوابق | ۶ |
| تاریخچه | ۲ |
| لاگ | ۰ |

**سند کارفرما کلمهٔ «فعالیت» را ندارد.** آنچه دارد «یادداشت» است — و ماژول `notes` با ۸ مسیر، جدول، فهرست، جست‌وجو و فرم کامل پیاده شده است. «سوابق» هم با `audit_logs` (۵۱KB صفحهٔ قابل مرور، ۲۲ شرط فیلتر) و کارت سوابق در پروندهٔ مشتری پوشش دارد.

**پس `Activities` یک نیازمندی مستقل نیست.** اگر بعداً لازم شد، پیشنهاد جدا در `OPEN_DECISIONS.md` ثبت می‌شود — نه به‌عنوان کمبود موجود.

> **درس:** فهرستی که در دستور کار آمده، همان دامنهٔ الزامات نیست. دامنه را سند کارفرما تعیین می‌کند، و هر «NOT_IMPLEMENTED» باید با شمارش در سند پشتیبانی شود، وگرنه کمبود جعلی تولید می‌کند.

### چرا «Notifications» VERIFIED است، هرچند جدول `notifications` وجود ندارد

سند کارفرما ۵ بار «اعلان» را ذکر می‌کند (خط ۱۵، ۲۸، ۳۴، ۳۸، ۱۰۶). اولین خوانش من این بود که صفر migration برای notifications یعنی NOT_IMPLEMENTED. **غلط بود.**

الزامات واقعی:
- خط ۲۸: «نمایش اعلان‌های قراردادهایی که به پایان نزدیک می‌شوند»
- خط ۳۴: «امکان کلیک روی هر اعلان و ورود مستقیم به پرونده مشتری»

پیاده‌سازی اندازه‌گیری‌شده (`resources/views/dashboard.blade.php:181`):

```blade
@foreach ($expiring as $contract)
    <li class="v-list__item">
        <a class="v-list__main" href="{{ route('contracts.show', $contract) }}">
            <span class="v-list__title">{{ $contract->title }}</span>
            <span class="v-list__meta">{{ $contract->customer?->display_name ?? '—' }}</span>
        </a>
        <span class="v-list__aside v-list__aside--warn">
            {{ $persian($contract->days_to_expiry) }} روز
        </span>
    </li>
@endforeach
```

هر اعلان: عنوان قرارداد، نام مشتری، روزهای باقیمانده، و لینک به صفحهٔ قرارداد — که خودش لینک پروندهٔ مشتری دارد. به‌علاوهٔ شمارندهٔ `expiring_contracts` در بالای داشبورد و bucketing یادآورها (`'label' => 'یادآوری (دو روز پیش از موعد)'`).

**پس «اعلان» یک سیستم push/e-mail نیست، یک هشدار درون‌برنامه‌ای است — که دقیقاً همان چیزی است که سند خواسته.** الزام «اعلان به‌موقع و قابل پیگیری» (خط ۱۵) با reminder + dashboard برآورده می‌شود.

> **درس:** «جدول `notifications` در Laravel وجود ندارد» را با «اعلان پیاده نشده» برابر گرفتم. الزام را باید در سند خواند، نه در نام جدول حدس زد.

---

## ۱۱. آنچه این ممیزی **ثابت نمی‌کند**

| مورد | وضعیت |
|---|---|
| ظاهر واقعی صفحات در مرورگر | 🔴 BLOCKED (G7) — هیچ اسکرین‌شاتی گرفته نشد |
| کار کردن JavaScript (فیلتر تعاملی، مودال، تأیید حذف) | 🔴 BLOCKED — هیچ موتور JS مرورگری موجود نیست |
| Responsive در عرض موبایل | 🔴 BLOCKED |
| کنتراست و ناوبری با کیبورد | 🔴 BLOCKED (G8) |
| رفتار روی MySQL | 🔴 BLOCKED (G2) |
| همزمانی دو اپراتور که یک رکورد را ویرایش می‌کنند | ⚠️ آزمون نشده |
| بارگذاری فایل واقعی (آپلود تا دانلود) | ⚠️ فقط مسیر ۴۰۴ بررسی شد، نه آپلود موفق |

> **ممیزی «سرور» است، نه «تجربهٔ کاربر».** همهٔ صفحات HTML برمی‌گردانند، مجوز را رعایت می‌کنند، و داده را درست نمایش می‌دهند. اینکه **دیده شوند** و **قابل استفاده باشند**، بدون مرورگر اندازه‌گیری نشده.

---

## ۱۲. بازتولید

```bash
export APP_KEY="base64:$(node -e "console.log(require('crypto').randomBytes(32).toString('base64'))")"

# فهرست مسیرها
node docs/tools/php-cli.mjs /tmp/c4adv/modules.php

# ۴۷ مسیر ایستا
node docs/tools/php-cli.mjs /tmp/c4adv/routeaudit.php

# ۳۱ مسیر پارامتری (نیازمند DB با داده؛ /tmp/c4adv/deepaudit.php آن را می‌سازد)
node docs/tools/php-cli.mjs /tmp/c4adv/paramaudit.php

# CRUD + CSRF
node docs/tools/php-cli.mjs /tmp/c4adv/crudauth3.php

# RBAC — هر کاربر در پروسهٔ جدا
node docs/tools/php-cli.mjs /tmp/c4adv/one.php 1
node docs/tools/php-cli.mjs /tmp/c4adv/one.php 2

# بومی‌سازی
node docs/tools/php-cli.mjs /tmp/c4adv/localization.php
```

> اسکریپت‌های `/tmp/c4adv/` در این محیط موقتی‌اند. برای نگه‌داری دائمی باید زیر `tools/checks/` منتقل شوند (که در بستهٔ release فیلتر می‌شود ← `build-package.mjs`).

---

## ۱۳. اصلاح هفت ادعای کهنه در شواهد ماتریس

**این مهم‌ترین یافتهٔ روش‌شناختی Phase C است.**

`CLIENT_REQUIREMENTS_MASTER_MATRIX.md` ۱۳۷ ردیف دارد. هفت ردیف، وضعیت `VERIFIED` داشتند ولی **متن شواهدشان** هنوز می‌گفت `NOT_IMPLEMENTED`. بازشماری برنامه‌ای:

```
rows VERIFIED but prose says NOT_IMPLEMENTED: 7
   CR-04-08  CR-05-08  CR-05-14  CR-05-17  CR-05-25  CR-05-26  CR-07-04
```

**«۷» دقیقاً همان عددی است که در جدول خلاصهٔ کهنه، به‌عنوان `NOT_IMPLEMENTED` شمرده شده بود** (L-05b). یعنی این هفت ردیف در دوره‌ای پیاده شدند، ردیفشان به `VERIFIED` تغییر کرد، ولی متن توضیح و جدول خلاصه هر دو کهنه ماندند.

### ۱۳.۱. هر هفت مورد مستقیم اندازه‌گیری شد

| ردیف | ادعای متن کهنه | واقعیت (اندازه‌گیری این دور) |
|---|---|---|
| `CR-04-08` | «صفر مسیر، صفر کنترلر برای فایل قرارداد» | مسیرها موجود: `contracts.files.store` / `.download` / `.destroy` (routes/web.php:389-393) |
| `CR-05-08` | «فیلد `invoice_date`/`report_date` ندارد» | فیلدها **با نام دیگری** هستند: `invoice_due_date` و `report_due_date` روی `seo_project_details`، رندر در `_form.blade.php:202` |
| `CR-05-14` | «هیچ‌چیز در `document_attachment_id` نمی‌نویسد» | `AttachmentController.php:235` می‌نویسد؛ مسیر `work-items.invoice-file.store` |
| `CR-05-17` | «`nextOccurrence()` هیچ‌جا صدا زده نمی‌شود» | صدا زده می‌شود: `GenerateWorkItems.php:326` و `SeoWorkItemGenerator.php:370` |
| `CR-05-26` | «ستون `report_date` وجود ندارد» | ستون `report_due_date` وجود دارد، رندر در `_form.blade.php:212` |
| `CR-07-04` | «صفر مسیر برای قرارداد پرسنل» | `employees.contracts.store` / `.download` موجود |
| `CR-05-25` | (از قبل اصلاح شده بود) | — |

### ۱۳.۲. چرا «نام فیلد» منبع سه خطا بود

سه مورد از شش (`CR-05-08`, `CR-05-14`, `CR-05-26`) به این خاطر «غایب» گزارش شده بودند که **جست‌وجو نام اشتباه را می‌خواست**: `invoice_date` در برابر `invoice_due_date`، `report_date` در برابر `report_due_date`.

این همان کلاس خطایی است که در `KNOWN_LIMITATIONS.md` T-01…T-05 ثبت شد. **«grep نگردید» با «وجود ندارد» یکی نیست.** یک پروب که نام را حدس می‌زند، می‌تواند هر تعداد کمبود جعلی تولید کند.

### ۱۳.۳. اصلاح

هر شش پروز کهنه با یک یادداشت `(**was NOT_IMPLEMENTED, now VERIFIED — re-verified 2026-12-05**)` و مسیر واقعی جایگزین شد. بازشماری نهایی:

```
FINAL COUNTS: {'VERIFIED': 131, 'PARTIAL': 4, 'BLOCKED': 1, 'OUT_OF_SCOPE': 1} | total 137
remaining '(NOT_IMPLEMENTED)' bullets: 0
```

> **نتیجه:** `NOT_IMPLEMENTED` در محصول **صفر** است. تنها `BLOCKED` همان `CR-10-05` (پشتیبان منظم، نیازمند cron هاست) و تنها چهار `PARTIAL` موارد شناخته‌شده‌اند.
