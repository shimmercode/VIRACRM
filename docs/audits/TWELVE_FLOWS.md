# نگاشت دوازده گردش‌کار اجباری — §۱۲ و دستور

هر گردش‌کار با **آزمونی که واقعاً اجرا می‌شود** نگاشت شده، نه با ادعا. ستون
«آزمون» نام سوئیت در `run-all.mjs` است. ستون «وضعیت» یکی از پنج مقدار مجاز
است و از `traceability-status.json` خوانده شده.

## نگاشت

| # | گردش‌کار (به بیان دستور) | الزام | آزمون | وضعیت |
|---|---|---|---|---|
| ۱ | مشتری ← داشبورد | REQ-03.01، REQ-02.01 | `customer-create` + `flow-crud` | VERIFIED |
| ۲ | قرارداد ← PDF | REQ-04، REQ-09.05 | `template-to-pdf` → `contracts-flow` | VERIFIED |
| ۳ | پروژه سئو ← دسترسی‌ها | REQ-05.0x | `flow-projects` + `flow-credentials` | VERIFIED |
| ۴ | پروژه ← یادآوری | REQ-05.17 | `work-item-flow` | VERIFIED |
| ۵ | یادآوری ← رابط کاربری | REQ-05.17 | `reminder-e2e` | VERIFIED |
| ۶ | تغییر موعد ← به‌روزرسانی یادآوری | REQ-05.17 | `reschedule` | VERIFIED |
| ۷ | فاکتور ← کارتابل | REQ-05.17 | `accounting-flow` + `reminder-e2e` | VERIFIED |
| ۸ | گزارش ← مشاهده | REQ-09.04 | `work-item-report` + `contract-report` | VERIFIED |
| ۹ | پرسنل ← فیش حقوقی | REQ-07 / REQ-08 | `payroll-flow` | VERIFIED |
| ۱۰ | کنترل دسترسی کاربر محدود | REQ-10 | `flow-authz` + `project-assignment` | VERIFIED |
| ۱۱ | پشتیبان‌گیری/بازیابی دیتابیس | §۱۰ | `backup-driver-matrix` + `backup-hardening` | **BLOCKED** |
| ۱۲ | پشتیبان‌گیری/بازیابی فایل خصوصی | §۱۵ / PG-5 | `backup-private-files` | **BLOCKED (عملیاتی)** |

## تصحیح نام‌ها

پنج نام آزمون در نسخهٔ اول این جدول **وجود نداشتند** — از حافظه نوشته شده بودند
(`crud-flow`، `project-flow`، `credential-flow`، `authz-flow`،
`private-file-backup`). شناسه‌های واقعی با `grep` روی فهرست سوئیت‌ها استخراج و
جایگزین شد. این دقیقاً همان خطایی است که این پروژه بارها روی آن افتاده: نامی که
درست به نظر می‌رسد، آزمونی که وجود ندارد.

## چرا ۱۱ و ۱۲ بلاک‌اند

- **۱۱** — بازیابی MySQL روی میزبان واقعی. در سندباکس MySQL وجود ندارد. آزمون
  `backup-driver-matrix` **۲۳/۲۳** و `backup-hardening` **۱۶/۱۶** سبز است، اما
  آن‌ها **پیاده‌سازی** را می‌سنجند، نه **عملیات روی هاست**. یک بازیابی
  آزمایش‌شده در WASM، بازیابی روی MySQL نیست.
- **۱۲** — همان تفکیک: مسیر کد و SHA-256 اثبات شده (`PG-5` =
  PROVEN_IMPLEMENTATION_ONLY)، اما بکاپ **زمان‌بندی‌شده** به cron نیاز دارد که
  روی هیچ ماشین واقعی وجود ندارد.

## نکته‌ای که باید صریح گفته شود

> «۱۲ گردش‌کار سبز» **ادعای درستی نیست.** ۱۰ گردش‌کار VERIFIED است و ۲ گردش‌کار
> BLOCKED. میانگین‌گیری از این دو، عددی می‌سازد که هیچ معنایی ندارد.

## آنچه یک آزمون غیرمرورگری ثابت نمی‌کند

همهٔ آزمون‌های بالا **HTTP + دیتابیس** را می‌سنجند. هیچ‌کدام:

- نمی‌گویند کاربر واقعاً می‌تواند دکمه را ببیند یا بزند؛
- نمی‌گویند چیدمان در عرض ۳۶۰ پیکسل می‌شکند یا نه؛
- نمی‌گویند کنتراست کافی است.

آن‌ها به شواهد مرورگری و مرور انسانی نیاز دارند که هر دو در این محیط
**BLOCKED** اند. این جدول، ادعای «کار می‌کند» نمی‌کند؛ ادعا می‌کند «از مسیر
HTTP/D B درست کار می‌کند» و همین را اثبات می‌کند.

## بازتولید

```bash
node tools/checks/run-all.mjs \
  --only customer-create,flow-crud,template-to-pdf,contracts-flow,flow-projects \
  --only flow-credentials,work-item-flow,reminder-e2e,reschedule,accounting-flow \
  --only work-item-report,contract-report,payroll-flow,flow-authz,project-assignment
```
