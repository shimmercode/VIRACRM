# فهرست شواهد نیازمندی‌های کارفرما — Vira CRM

**HEAD ممیزی:** `9ecbc2de87424cb4e9c10385cf70c23d62e0def7`
**تاریخ:** ۲ آذر ۱۴۰۵ · **دامنه:** همهٔ شواهد استنادشده در ماتریس و تحلیل شکاف

---

## ۱. سند مرجع

| مورد | مقدار |
|---|---|
| مسیر | `docs/requirements/source/Vira_CRM_Requirements_FA.txt` |
| SHA256 | `96dcd365a16a7bcdf4568983563b704f51135bace14c0757a9b7c996a7cce796` |
| حجم | ۳۰۴ خط · ۱۵ بخش |
| تطبیق با پیوست کاربر | **یکسان** — همان SHA256 |
| بخش‌ها | §۱ خط ۹ · §۲ خط ۲۲ · §۳ خط ۴۰ · §۴ خط ۵۸ · §۵ خط ۸۱ · §۶ خط ۱۳۷ · §۷ خط ۱۶۶ · §۸ خط ۱۸۷ · §۹ خط ۱۹۷ · §۱۰ خط ۲۱۲ · §۱۱ خط ۲۲۵ · §۱۲ خط ۲۳۷ · §۱۳ خط ۲۵۲ · §۱۴ خط ۲۶۸ · §۱۵ خط ۲۸۷ |

---

## ۲. شواهد منفی — چیزهایی که **وجود ندارند**

این‌ها مهم‌ترین شواهد این ممیزی‌اند، چون شکاف‌ها را اثبات می‌کنند. هر مورد با
دستور بازتولیدپذیر.

### ۲.۱ هیچ مسیر آپلودی وجود ندارد

```bash
grep -nE "attachment|upload" routes/web.php
# خروجی: دو توضیح در خطوط 480 و 595 — هیچ route ای
```

جدول‌ها موجود و خالی‌اند:

```bash
sqlite3 database/database.sqlite "select count(*) from attachments; select count(*) from contract_files;"
# 0
# 0
```

مدل‌ها موجود اما بدون مصرف‌کننده:

```bash
grep -rn "Attachment::" app/ routes/ resources/ --include=*.php | grep -v Models/Attachment
# (خروجی ندارد)
grep -rn "EmployeeContract" app/ --include=*.php | grep -v Models/EmployeeContract.php
# app/Models/Employee.php:88  ← فقط رابطه، بدون هیچ کنترلر
```

### ۲.۲ هیچ تولید خودکار کار وجود ندارد

```bash
grep -rn "WorkItem::create\|new WorkItem\|WorkItem::firstOrCreate\|WorkItem::updateOrCreate" app/
# app/Http/Controllers/WorkItems/WorkItemController.php:246   ← تنها یک محل، دستی
```

```bash
grep -rn "nextOccurrence" app/ tests/ tools/
# app/Services/Reminders/ReminderSchedule.php:157  ← تعریف
# tests/Unit/ReminderScheduleTest.php:158-170      ← تست
# (هیچ فراخوانی در app/)
```

```bash
ls app/Jobs app/Listeners app/Observers app/Notifications 2>/dev/null
# هیچ‌کدام وجود ندارد
```

### ۲.۳ هیچ ورودی زمان‌بندی وجود ندارد

```bash
cat routes/console.php
# تنها یک فرمان: inspire
```

```bash
ls app/Console/Commands/
# BackupDatabase.php  GenerateBackupKey.php  ResetAdminPassword.php  RestoreBackup.php
# هیچ فرمان تولید کار یا ارسال یادآوری
```

### ۲.۴ هیچ فیلد تاریخ فاکتور/گزارش روی پروژه نیست

```bash
grep -nE "invoice_date|report_date|invoice.*date|report.*date" app/Http/Requests/Project/StoreProjectRequest.php
# (خروجی ندارد)
```

```bash
grep -nE "invoice|report" resources/views/projects/_form.blade.php
# (خروجی ندارد)
```

### ۲.۵ فاصلهٔ یادآوری ذخیره می‌شود ولی خوانده نمی‌شود

```bash
grep -rn "reminder_offset_days" app/Http/Controllers/ app/Services/ | grep -vE "'reminder_offset_days' => \[|=> \(int\)"
# (خروجی ندارد — فقط اعتبارسنجی و cast)
grep -n "offset" app/Http/Controllers/DashboardController.php
# (خروجی ندارد)
```

### ۲.۶ فاکتور در پروندهٔ مشتری نیست

```bash
grep -c "invoice\|Invoice" resources/views/customers/show.blade.php
# 0
```

### ۲.۷ رمزگذاری PDF نیست

```bash
grep -rniE "password|encrypt" app/Services/Pdf/
# تنها توضیحات در CredentialPdf.php:30 و :105 — نه کد
```

---

## ۳. شواهد مثبت — قابلیت‌های اثبات‌شده

### ۳.۱ امنیت رمزها (§۶)

| مورد | مسیر | تست |
|---|---|---|
| AES-256-GCM | `app/Services/Security/EnvelopeEncrypter.php` | `CredentialVaultTest` |
| خزانه به‌عنوان تنها مسیر | `app/Services/Security/CredentialVault.php` | `flow-credentials` ۲۱/۲۱ |
| audit هر نمایش | `app/Services/Security/AuditRecorder.php` | `audit-log-page` ۱۶/۱۶ |
| خروجی با `no-store` | `CredentialPdf` + route POST-only | `credential-export` ۱۳/۱۳ |
| دروازهٔ نهایی‌سازی | `app/Services/Projects/FinalizationGate.php` | `FinalizationGateTest` ۲۰ assertion |

### ۳.۲ قراردادها (§۴)

| مورد | مسیر |
|---|---|
| رندر بدون `eval` | `app/Services/Contracts/ContractRenderer.php` |
| قفل متن نهایی | `rendered_body` + `finalized_at` |
| نسخه‌بندی | `contract_versions` + `ContractVersion` |
| PDF فارسی | `app/Services/Pdf/ContractPdf.php` |
| تست | `contracts-flow` ۲۵/۲۵ · `template-to-pdf` ۱۲/۱۲ · `ContractRendererTest` |

### ۳.۳ داشبورد و کارتابل (§۲)

| مورد | مسیر | خط |
|---|---|---|
| پنج سنجه | `DashboardController.php` | ۴۴–۵۱ |
| سه سبد کارتابل | `DashboardController.php` | ۶۴–۶۷ |
| لینک به پرونده | `resources/views/dashboard.blade.php` | ۱۱۰، ۱۴۰، ۱۵۶ |
| آستانه از تنظیمات | `Contract::expiringWithin($warningDays)` | — |
| تست | `settings-page` ۱۵/۱۵ · `W-04d` در `work-item-flow` |

### ۳.۴ حقوق (§۷)

| مورد | مسیر | تست |
|---|---|---|
| فرمول OD-16 | `app/Services/Payroll/PayrollCalculator.php` | `payroll-flow` ۲۷/۲۷ |
| دروازهٔ مصوب‌بودن | `payroll_rules.is_approved` | `PayrollTest` |
| فیش PDF تک‌صفحه | `app/Services/Pdf/PayslipPdf.php` | `T-PDF-10/10b` |
| نسخه‌بندی اصلاح | `payslip_versions` | `T-PAY-25..27` |
| محرمانگی | `payroll.*` permissions | `T-PAY-22..24` |

### ۳.۵ UI/UX (§۱۱)

| مورد | مجموعه | نتیجه |
|---|---|---|
| ۱۱ صفحه × ۷ عرض | `ui-shots` | **۳۳۰/۳۳۰** |
| ۷ عرض × ۴ صفحه | `regression-matrix` | **۲۴۹/۲۴۹** |
| بدون سرریز | `overflow-1024` | **۴۸/۴۸** |
| جدول به کارت | `table-cards` | **۲۱/۲۱** |
| دسترس‌پذیری | `a11y` | **۱۰/۱۰** |
| سیستم طراحی | `design-system` | **۲۲/۲۲** |
| انتظام توکن | `css-audit` | **۴۲/۴۲** |

اسکرین‌شات‌ها:
- `docs/phase-2/evidence/2c/dashboard-desktop-1440.png`
- `docs/phase-2/evidence/2c/customers-list-phone-390.png`
- `docs/evidence/ui-modules/settings-index-desktop-1440.png`
- `docs/evidence/ui-modules/payroll-desktop-1440.png`

---

## ۴. شواهد زیرساختی — وضعیت شش دروازه

| دروازه | نتیجه | شاهد | چرا |
|---|---|---|---|
| ۱ Composer | **BLOCKED** | `composer` موجود نیست؛ packagist بسته | نه PASS نه FAIL |
| ۲ MySQL backup | **BLOCKED** | سرور MySQL نیست؛ `proc_open` پیاده‌سازی نشده | SQLite جایگزین MySQL نیست |
| ۳ Scheduled backup | **BLOCKED** | `routes/console.php` فقط `inspire`؛ cron daemon نیست | «منظم» اثبات‌نشدنی |
| ۴ TLS/Proxy | **PARTIAL** | `tls-proxy` ۱۱/۱۱ روی terminator خودساخته | `TRUSTED_PROXIES` قابل اجرا نیست |
| ۵ Requirement closure | PASS (با اصلاحات این ممیزی) | `requirement-evidence` ۹۷/۰/۰ | — |
| ۶ Final regression | PASS | ۷۴/۷۴ · ۱۹۰۶ assertion · exit 0 · DB `69d8b91f…` | — |

### تفکیک چهار سطح برای هر دروازه

```
دروازه ۲:  کد ✓  |  آزمایش SQLite ✓  |  MySQL واقعی ✗  |  بهره‌برداری ✗
دروازه ۳:  کد ✓  |  اجرای دستی ✓     |  cron واقعی ✗   |  بهره‌برداری ✗
دروازه ۴:  کد ✓  |  TLS خودساخته ✓   |  میزبان واقعی ✗ |  بهره‌برداری ✗
```

---

## ۵. بازتولید کامل

```bash
# احراز هویت مخزن
git rev-parse --show-toplevel
git remote -v
git rev-parse HEAD                     # 9ecbc2de87424cb4e9c10385cf70c23d62e0def7

# سلامت دیتابیس مشترک
sha256sum database/database.sqlite     # 69d8b91f7ef3ba23…

# سند مرجع
sha256sum docs/requirements/source/Vira_CRM_Requirements_FA.txt   # 96dcd365…

# شواهد منفی (شکاف‌ها)
grep -rn "WorkItem::create" app/
grep -rn "nextOccurrence" app/
grep -nE "invoice_date|report_date" app/Http/Requests/Project/StoreProjectRequest.php
grep -rn "reminder_offset_days" app/Http/Controllers/ app/Services/
grep -c "invoice\|Invoice" resources/views/customers/show.blade.php
grep -rniE "password|encrypt" app/Services/Pdf/

# رگرسیون کامل (۸۵ دقیقه — دیتابیس مشترک را لمس نمی‌کند)
node tools/checks/run-all.mjs
```

---

## ۶. آنچه تغییر نکرد

| مورد | قبل | بعد |
|---|---|---|
| HEAD | `9ecbc2d` | `9ecbc2d` |
| دیتابیس مشترک | `69d8b91f…` | `69d8b91f…` |
| فایل‌های کد | — | صفر تغییر |
| فایل‌های تست | — | صفر تغییر |
| Branch | `arena/3b43de84-viracrm` | همان |
| Commit جدید | — | **صفر** |
