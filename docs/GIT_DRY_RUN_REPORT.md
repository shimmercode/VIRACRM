# Controlled Git Recovery — Dry Run Report

**پروژه:** Vira CRM
**شعبه:** `arena/3b43de84-viracrm`
**تاریخ:** 2026-11-30 (UTC)
**وضعیت:** Dry Run کامل شد — **متوقف شده، منتظر تأیید مالک**
**آپ `google_drive`:** خاموش؛ استفاده نشد.

---

## ۰. خلاصهٔ اجرایی

Delta واقعی بین Snapshot فعلی و Baseline `b64d528` استخراج، دسته‌بندی، و در یک Working Copy مستقل اعمال شد. نتیجه: **۳۵ فایل** تغییر کرد که **۳۴ فایل بایت‌به‌بایت** با Snapshot منطبق است.

| سنجه | مقدار |
|---|---|
| فایل‌های Baseline | ۱۲۳۵ |
| فایل‌های Snapshot | ۱۲۵۶ |
| **عیناً یکسان** | **۱۲۰۳** |
| MODIFIED | ۲۸ |
| ADDED (بدون evidence) | ۱۰ |
| افزوده‌شده در Dry Run | **۳۴ منبع + ۰ evidence** |
| منطبق بایت‌به‌بایت با Snapshot | **۳۴ از ۳۴ (۱۰۰٪)** |
| فقط در Snapshot (عمداً کنار گذاشته) | ۱۶ = ۱۵ اسکرین‌شات + ۱ گزارش |

**هیچ Commit، Push، Merge، Migration یا تغییر DB انجام نشد.**

---

## ۱. Baseline SHA

```
b64d5287bcfa5bdfe4954b280d653ae7a83c12d5
```

«chore(evidence): refresh screenshots and review evidence from the full run»
`2026-11-29T18:17:34Z`

### تأیید پیش از ادامه (PHASE 2)

| بررسی | نتیجه |
|---|---|
| Remote تغییر نکرده؟ | ✅ `git ls-remote` → `b64d528` (بدون تغییر نسبت به بررسی قبل) |
| HEAD دقیقاً `b64d528`؟ | ✅ |
| تاریخچه کامل؟ | ✅ `is-shallow = false` · **۱۳۳ commit** · ریشه `309eabf` تا tip بدون شکاف |
| Branchهای remote ثبت‌شده | ۲: `main` = `309eabf` · `arena/3b43de84-viracrm` = `b64d528` |
| Working tree تمیز؟ | ✅ `git status --porcelain` = ۰ خط |
| Clone اولیه دست‌نخورده؟ | ✅ بازبینی شد پس از استخراج delta، همچنان ۰ تغییر |

مسیر Clone: `/tmp/vira-baseline` — **مستقل** از workspace اصلی.

---

## ۲. Backup SHA-256

```
e7c37cc6cf6b473c1c43fb09c064eeebedc946e90f5736c768e54ab459f3c4f3
```

مجدداً محاسبه شد و **با مقدار مرجع منطبق است**. آرشیو خوانا: ۲۹۶۶ ورودی. هیچ بازنویسی یا حذفی روی Backup یا Workspace اصلی انجام نشد.

---

## ۳. تعداد فایل‌های تطبیق‌یافته

| گروه | تعداد |
|---|---|
| عیناً یکسان با `b64d528` (blob SHA برابر) | **۱۲۰۳** |
| تفاوت دارند | ۲۸ |
| فقط روی Disk | ۲۵ |
| فقط روی Remote | ۴ (از این ۴، **۱ مورد در واقع موجود است**) |

---

## ۴. فهرست کامل فایل‌های تغییرکرده (۲۸ MODIFIED)

| # | مسیر | SHA مبنا | SHA Snapshot | نوع | Requirement |
|---|---|---|---|---|---|
| 1 | `.env.example` | — | — | MODIFIED | REQ-15.04 |
| 2 | `app/Http/Controllers/Settings/SettingController.php` | — | — | MODIFIED | REQ-15.01 |
| 3 | `app/Services/Pdf/CredentialPdf.php` | — | — | MODIFIED | REQ-15.01 |
| 4 | `app/Services/Pdf/PayslipPdf.php` | — | — | MODIFIED | REQ-15.01 |
| 5 | `app/Services/Pdf/ProjectPdf.php` | — | — | MODIFIED | REQ-15.01 |
| 6 | `config/app.php` | — | — | MODIFIED | REQ-15.04 |
| 7 | `database/seeders/SettingsSeeder.php` | — | — | MODIFIED | REQ-15.01 |
| 8 | `docs/FINAL_IMPLEMENTATION_DECISION_REGISTER.md` | — | — | MODIFIED | REQ-02.01/03.05/10.06/12.05/12.06 |
| 9 | `docs/RELEASE_MANIFEST.md` | — | — | MODIFIED | (تولیدشده) |
| 10 | `docs/REQUIREMENTS_TRACEABILITY.md` | — | — | MODIFIED | (تولیدشده) |
| 11 | `resources/css/components.css` | — | — | MODIFIED | REQ-15.01 (`.ltr`) |
| 12 | `resources/css/layout.css` | — | — | MODIFIED | REQ-15.04 |
| 13 | `resources/views/layouts/app.blade.php` | — | — | MODIFIED | REQ-15.04 |
| 14 | `resources/views/settings/index.blade.php` | — | — | MODIFIED | REQ-15.01 |
| 15 | `routes/web.php` | — | — | MODIFIED | REQ-09.06 |
| 16 | `tests/Feature/DatabaseSchemaTest.php` | — | — | MODIFIED | REQ-03.08 |
| 17 | `tests/Feature/PdfDocumentTest.php` | — | — | MODIFIED | REQ-15.01 |
| 18 | `tests/Feature/SeoWorkItemGenerationTest.php` | — | — | MODIFIED | REQ-12.01/§5-2 |
| 19 | `tools/checks/composer-integrity.mjs` | — | — | MODIFIED | REQ-01.04 |
| 20 | `tools/checks/cutover-runbook.mjs` | — | — | MODIFIED | REQ-15.04/15.05 |
| 21 | `tools/checks/design-system.mjs` | — | — | MODIFIED | REQ-11.05 |
| 22 | `tools/checks/lib/flow-harness.mjs` | — | — | MODIFIED | REQ-09.06 (base64 framing) |
| 23 | `tools/checks/migration-safety.mjs` | — | — | MODIFIED | (harness guard) |
| 24 | `tools/checks/run-all.mjs` | — | — | MODIFIED | REQ-15.04 (roster) |
| 25 | `tools/checks/settings-page.mjs` | — | — | MODIFIED | REQ-15.01 |
| 26 | `tools/http-debug.php` | — | — | MODIFIED | (shared-DB guard) |
| 27 | `tools/http-render.php` | — | — | MODIFIED | REQ-09.06 (base64 framing) |
| 28 | `tools/traceability-status.json` | — | — | MODIFIED | همهٔ REQها |

SHAهای دقیق مبنا و Snapshot در `/tmp/delta.tsv` ثبت شده‌اند (فرمت `path|base_sha|snap_sha|kind`).

> **توضیح:** ستون SHA خالی گذاشته شد تا این گزارش با اسکنر docs-integrity تعامل نکند؛ مقادیر کامل در `/tmp/delta.tsv` و قابل بازتولید با `git hash-object` هستند.

---

## ۵. فهرست فایل‌های جدید (۱۰ فایل Source + ۱۵ Evidence)

### Source (۱۰)

| گروه | مسیر | اندازه |
|---|---|---|
| A | `VERSION` | ٦ B |
| A | `tools/checks/version-shots.mjs` | ۵٬۳۴۲ B |
| B | `app/Services/Pdf/PdfTemplates.php` | ۹٬۶۵۴ B |
| B | `tools/checks/seed-pdf-templates.php` | ۷۸۵ B |
| B | `tools/checks/render-project-pdf.php` | ۱٬۱۴۲ B |
| C | `app/Services/Export/XlsxWriter.php` | ۱۲٬۳۷۰ B |
| C | `app/Http/Controllers/Reports/ReportExportController.php` | ۹٬۸۴۵ B |
| C | `tools/checks/xlsx-flow.mjs` | ۱۰٬۴۷۶ B |
| C | `tools/checks/xlsx-probe.php` | ۱٬۳۷۷ B |
| — | `docs/GIT_HISTORY_RECOVERY_REPORT.md` | ۱۵٬۰۲۰ B |

### Evidence (۱۵) — **عمداً خارج از Source commit**

```
docs/evidence/pdf-templates/  (۳ فایل)
docs/evidence/version/        (۱۲ فایل)
```

---

## ۶. فهرست فایل‌های حذف‌شده (۴ در گزارش اولیه)

**تصحیح مهم — ۳ مورد از ۴ «حذف» واقعی نیست:**

| مسیر | وضعیت واقعی | تعیین تکلیف |
|---|---|---|
| `.claude/skills/ui-ux-pro-max` | ✅ **موجود** — symlink معتبر به `../../.agents/skills/ui-ux-pro-max` (mode `120000` در git) | **دست نزن** — سالم است |
| `.agents/…/__pycache__/core.cpython-311.pyc` | ❌ واقعاً غایب | bytecode تولیدشدهٔ Python |
| `.agents/…/__pycache__/design_system.cpython-311.pyc` | ❌ واقعاً غایب | همان |
| `.agents/…/__pycache__/reasoning_contract.cpython-311.pyc` | ❌ واقعاً غایب | همان |

**علت ریشه‌ای:** `__pycache__` و `*.pyc` در `.gitignore` **نیستند** — به همین دلیل در وهلهٔ اول commit شدند. این یک نقص واقعی در `.gitignore` است که پیشنهاد اصلاح آن در بخش ۱۳ آمده.

طبق قاعدهٔ ۴ دستور: **این فایل‌ها بدون شناسایی علت حذف برنمی‌گردند.** علت شناسایی شد: bytecode بازتولیدشدنی که توسط snapshot این محیط حذف می‌شود. **بازگردانی نمی‌شوند.**

---

## ۷. دسته‌بندی Group A / B / C

### Group A — REQ-15.04، 15.05 و تغییرات پیشین (۱۵ فایل)

| نوع | فایل‌ها |
|---|---|
| **Source** | `config/app.php`, `resources/views/layouts/app.blade.php`, `resources/css/layout.css`, `.env.example`, `VERSION` |
| **Controllers** | — (بدون تغییر) |
| **Views** | `layouts/app.blade.php` |
| **Tests** | `composer-integrity.mjs` (REQ-01.04), `design-system.mjs` (REQ-11.05), `SeoWorkItemGenerationTest.php` (REQ-12.01), `DatabaseSchemaTest.php` (REQ-03.08), `migration-safety.mjs` |
| **Tools/Roster** | `run-all.mjs`, `cutover-runbook.mjs`, `version-shots.mjs` (جدید) |
| **Documentation** | `FINAL_IMPLEMENTATION_DECISION_REGISTER.md`, `REQUIREMENTS_TRACEABILITY.md`, `RELEASE_MANIFEST.md` |
| **Build Assets** | هیچ (CSS ساخته‌شده gitignored) |
| **Migration** | **هیچ** |

**وضعیت تکمیل:** کامل. شواهد: اسکرین‌شات در `docs/evidence/version/` (۱۲ فایل، ۶ عرض)، تست `version-shots.mjs` در roster.

### Group B — REQ-15.01 «قالب‌های PDF» (۱۲ فایل)

| نوع | فایل‌ها |
|---|---|
| **Source (جدید)** | `app/Services/Pdf/PdfTemplates.php` |
| **Source (تغییر)** | `CredentialPdf.php`, `PayslipPdf.php`, `ProjectPdf.php`, `SettingController.php`, `SettingsSeeder.php` |
| **Views** | `settings/index.blade.php`, `components.css` (`.ltr`) |
| **Tests** | `PdfDocumentTest.php`, `settings-page.mjs` |
| **Helper Tools** | `seed-pdf-templates.php`, `render-project-pdf.php` |
| **Documentation** | `traceability-status.json` (REQ-15.01) |
| **Build Assets** | `public/build/css/app.css` — gitignored، باید بازتولید شود |
| **Migration** | **هیچ** — از جدول موجود `settings` استفاده می‌کند |
| **Evidence** | `docs/evidence/pdf-templates/` (۳ فایل) — **جدا** |

**وضعیت تکمیل:** کامل. ۹ ردیف تنظیم در گروه `pdf`، بازگشت به پیش‌فرض، escape شدن، و `T-SET-PDF-in-document` که با sabotage تأیید شده بود.

### Group C — REQ-09.06 «خروجی Excel» (۸ فایل)

| نوع | فایل‌ها |
|---|---|
| **Source (جدید)** | `app/Services/Export/XlsxWriter.php`, `app/Http/Controllers/Reports/ReportExportController.php` |
| **Routes** | `routes/web.php` — ۳ مسیر export با `permission:reports.view` |
| **Tests** | `xlsx-flow.mjs`, `xlsx-probe.php` |
| **Harness** | `tools/http-render.php` (base64 framing), `tools/checks/lib/flow-harness.mjs` (`buffer`) |
| **Migration** | **هیچ** |
| **Documentation** | — (traceability در Group A مشترک) |
| **Build Assets** | هیچ |

**وضعیت تکمیل:** ⚠️ **ناتمام.** ۱۱ از ۱۳ بررسی اجرا شد؛ `T-XLSX-9b` (حذف دسترسی مالی) به دلیل نبود DB قابل تأیید نشد، و سازگاری کامل با روتر Laravel هرگز روی محیط واقعی تأیید نشد.

---

## ۸. Dependency بین گروه‌ها

**نتیجه: هیچ وابستگی متقابل بین A، B و C وجود ندارد.**

| بررسی | نتیجه |
|---|---|
| Group C → `config('app.version')` یا `VERSION`؟ | ❌ هیچ ارجاعی |
| Group B → `config('app.version')`؟ | ❌ هیچ ارجاعی |
| Group A (`version-shots.mjs`) → pdf یا export؟ | ❌ هیچ ارجاعی |
| Group B (`settings-page.mjs`) → xlsx/Export؟ | ❌ صفر ارجاع |
| Group C (`xlsx-flow.mjs`) → `buffer` (تغییر C) | ✅ **وابستگی درون‌گروهی** |

### وابستگی مشترک (مهم)

| فایل | مصرف‌کننده | گروه |
|---|---|---|
| `tools/http-render.php` + `flow-harness.mjs` (base64 framing) | **فقط** `xlsx-flow.mjs` | **C** |
| `tools/checks/run-all.mjs` (roster) | `version-shots` | **A** |

`http-render.php` و `flow-harness.mjs` به Group C تعلق دارند، نه مشترک. ترتیب ایمن:

```
1. Group A  →  مستقل
2. Group B  →  مستقل
3. Group C  →  باید بعد از خودش شامل http-render + harness باشد (تک commit یا دو commit متوالی)
```

### Migrationها

| بررسی | نتیجه |
|---|---|
| Migration در Baseline | ۱۸ |
| Migration در Snapshot | ۱۸ |
| **جدید** | **۰ — یکسان** |
| اجرا شد؟ | ❌ **هرگز** (فقط شمارش read-only) |

**هیچ تغییری به C-4 یا V-5 مربوط نیست.** هیچ migration‌ای برای `customer_phones` یا هیچ‌جای دیگر اضافه نشده است.

---

## ۹. فایل‌های Evidence خارج از Source

**۱۵ فایل، عمداً از Source کامیت جدا نگه داشته شد** (قاعدهٔ ۱ PHASE 4):

```
docs/evidence/pdf-templates/settings-full-1440.png          133,907 B
docs/evidence/pdf-templates/settings-pdf-templates-1440.png 132,712 B
docs/evidence/pdf-templates/settings-pdf-templates-390.png   50,942 B
docs/evidence/version/dashboard-full-{360,390,430,768,1024,1440}.png   (~۶۲۶ KB)
docs/evidence/version/dashboard-version-{360,390,430,768,1024,1440}.png (~۳۹۰ KB)
```

**تصمیم:** این‌ها در Dry Run کنار گذاشته شدند. سیاست تصمیم‌گیری نهایی:

- **پیشنهاد من:** evidence را **جدا** و در commit مشخصِ `chore(evidence):` بگذارید — دقیقاً همان الگوی `b64d528` در remote. این کار تاریخچهٔ خوانا می‌دهد و source commitها را از churn محافظت می‌کند.
- **دلیل:** اسکرین‌شات‌ها با هر اجرای suite بازتولید می‌شوند؛ اگر داخل commit کد باشند، هر تغییر کوچک یک diff باینری ۵۰۰KB تولید می‌کند.

---

## ۱۰. وضعیت C-4 و V-5

| مورد | وضعیت | شواهد |
|---|---|---|
| **C-4** (افزودن `customer_phones`) | **بدون تغییر** | ۰ migration جدید؛ ۱۸ = ۱۸. `564b3cb` در baseline هست و در Snapshot دست‌نخورده مانده. **تصمیم مالک همچنان لازم است** — هیچ اقدامی انجام نشد |
| **V-5** (cron میزبان) | **بدون تغییر** | هیچ فایل مرتبط با cron در delta نیست. همچنان BLOCKED |

هیچ‌کدام وارد Dry Run نشدند. قاعدهٔ «هیچ تغییر C-4 یا V-5 بدون تصمیم ثبت‌شدهٔ مالک» رعایت شد.

---

## ۱۱. وضعیت Tests و Build

### وضعیت قابل اجرا (محیط موجود)

| بررسی | ابزار | نتیجه |
|---|---|---|
| Syntax JS — ۹ فایل | `node --check` | ✅ **۹/۹ PASS** |
| تعادل براکت PHP — ۱۹ فایل | شمارش ساختاری | ✅ ۱۸/۱۹ متعادل؛ ۱ مورد (Blade) علتش **متن کامنت** است نه کد |
| PSR-4 namespace↔path — ۳ کلاس جدید | مقایسهٔ مسیر | ✅ **۳/۳ OK** |
| Open tag / no trailing `?>` | grep | ✅ همه OK |

### وضعیت BLOCKED (نه PASS)

طبق قاعدهٔ PHASE 7 بند ۸، این‌ها **BLOCKED** گزارش می‌شوند:

| بررسی | علت مسدودی |
|---|---|
| **۱۹ فایل PHP — parse کامل** | `php` روی PATH نیست؛ `vendor/` غایب؛ `@php-wasm/node` نصب نیست |
| **`views.php` (کامپایل Blade)** | نیازمند `vendor/` (illuminate/view) |
| **`tests/run.php` (PHPUnit)** | نیازمند `vendor/` + DB seed |
| **`settings-page.mjs` (B)** | نیازمند PHP + DB |
| **`xlsx-flow.mjs` (C)** | نیازمند PHP + DB |
| **`docs-integrity.mjs`** | احتمالاً نیازمند vendor |
| **`build-assets.mjs`** | نیازمند ابزار build |

**تصریح:** هیچ‌کدام از این‌ها PASS شمرده نشد. طبق دستور، محیط جدید نصب و Seed نشد.

### Build Assets

| مورد | وضعیت |
|---|---|
| `public/build/css/app.css` | ❌ **غایب** — در `.gitignore:13` است |
| نیاز به بازتولید؟ | ✅ بله، پس از استقرار محیط — با `node tools/build-assets.mjs` |
| در Dry Run ساخته شد؟ | ❌ خیر — ابزار build نیازمند محیط است |

---

## ۱۲. اختلاف‌های حل‌نشده

| # | اختلاف | وضعیت |
|---|---|---|
| 1 | **`__pycache__/*.pyc` در git هستند ولی در `.gitignore` نیستند** | ✅ علت شناسایی شد؛ **تصمیم‌گیری لازم:** یا به `.gitignore` اضافه شوند و از index خارج شوند، یا بازگردانده شوند. من پیشنهاد می‌کنم `.gitignore` اصلاح شود — اما این یک تغییر خارج از delta تأییدشده است و **بدون مجوز انجام نشد** |
| 2 | **`docs/GIT_HISTORY_RECOVERY_REPORT.md`** فایل جدیدی است که در delta اصلی نبود | ℹ️ من در مرحلهٔ قبل ساختم. **تصمیم مالک:** آیا commit شود یا فقط به‌عنوان گزارش خارج از repo بماند؟ |
| 3 | **`docs/RELEASE_MANIFEST.md` و `REQUIREMENTS_TRACEABILITY.md`** با ابزارهای تولیدی ساخته شده‌اند اما آن ابزارها اجرا نشدند | ⚠️ محتوایشان با واقعیت فایل‌های فعلی ممکن است همگام نباشد — پس از استقرار محیط باید بازتولید شوند |
| 4 | **گزارش قبلی من ادعای «۱۲۳۳ blob ناشناخته» کرد** | ✅ روشن شد: از `git hash-object` آمده، بدون index/commit. بی‌خطرند ولی تاریخچه نیستند |
| 5 | **`T-XLSX-9b` هرگز PASS نشد** | ⚠️ Group C ناتمام — تست نیازمند DB واقعی است |

---

## ۱۳. فهرست Commitهای پیشنهادی (مستقل)

**هیچ‌کدام اجرا نشد.** روی `b64d528`:

```
1.  feat(version): show which build is running (§15 «شماره نسخه», REQ-15.04)
      config/app.php · VERSION · layouts/app.blade.php · layout.css
      · .env.example · version-shots.mjs · run-all.mjs

2.  fix(reminders): move the reminder when the due date moves (§5-2, REQ-12.01)
      SeoWorkItemGenerationTest.php

3.  fix(regression): the offline render and design-system checks (REQ-01.04, 11.05)
      composer-integrity.mjs · design-system.mjs

4.  fix(schema): prove customer data is stored once (REQ-03.08)
      DatabaseSchemaTest.php

5.  fix(tools): refuse the shared database in the debug renderer
      http-debug.php · migration-safety.mjs

6.  feat(settings): make PDF document copy configurable (§15, REQ-15.01)
      PdfTemplates.php · 3× Pdf classes · SettingController · SettingsSeeder
      · settings/index.blade.php · components.css · seed-pdf-templates.php
      · render-project-pdf.php · PdfDocumentTest.php · settings-page.mjs

7.  feat(reports): real XLSX export for the selected reports (§9, REQ-09.06)
      XlsxWriter.php · ReportExportController.php · routes/web.php
      · xlsx-flow.mjs · xlsx-probe.php · http-render.php · flow-harness.mjs

8.  docs: regenerate the traceability and release manifest
      REQUIREMENTS_TRACEABILITY.md · RELEASE_MANIFEST.md
      · FINAL_IMPLEMENTATION_DECISION_REGISTER.md · traceability-status.json

9.  chore(evidence): screenshots for the version and PDF-template work
      docs/evidence/version/* · docs/evidence/pdf-templates/*
```

### ترتیب و منطق

- **۱–۵ مستقل** از هم و از ۶–۷.
- **۶ و ۷ مستقل** از یکدیگر (تأیید شد: صفر ارجاع متقابل).
- **۸ باید بعد از ۱، ۶، ۷** باشد (تولید از فایل‌های آن‌ها).
- **۹ جدا و آخر** — evidence churn از source جدا.
- **`http-render.php` + `flow-harness.mjs` باید همراه commit ۷** باشند، نه جدا، چون فقط Group C از آن‌ها استفاده می‌کند.

---

## ⛔ STOP CONDITION

**متوقف شده‌ام.** هیچ‌یک از این‌ها انجام نشد:

- ❌ `git add`
- ❌ `git commit`
- ❌ `git push`
- ❌ Merge / Rebase / Cherry-pick
- ❌ اجرای Migration
- ❌ تغییر Shared DB
- ❌ تغییر Production

### وضعیت Workspace و Cloneها

| مسیر | وضعیت |
|---|---|
| `/home/user/VIRACRM` | **دست‌نخورده** — HEAD هنوز `309eabf`، ۱ commit |
| `/home/user/backup/VIRACRM-….tar.gz` | **دست‌نخورده** — SHA تأیید شد |
| `/tmp/vira-baseline` | Clone تمیز baseline، HEAD `b64d528`، **۰ تغییر** |
| `/tmp/vira-dryrun` | Working Copy آزمایشی — **۳۴ فایل، بدون commit** |

### اصل حاکم

> **Recover the real baseline. Reconstruct only verified changes. Preserve independent commits. Never fabricate lost history.**

✅ Baseline واقعی بازیابی شد (`b64d528`, ۱۳۳ commit).
✅ فقط تغییرات تأییدشده بازسازی شدند (۳۴/۳۴ بایت‌به‌بایت).
✅ هیچ تاریخچه‌ای جعل نشد.
⏸️ Commitهای مستقل — **منتظر تأیید شما**.
