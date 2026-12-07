# وضعیت اجرای آزمون — VIRA CRM

**این سند از فایل JSON همان اجرا تولید شده است، نه از حافظه.**
دستور تولید: `node tools/checks/run-all.mjs --json /tmp/r89.json`

| | |
|---|---|
| تاریخ اجرا | ۲۰۲۶-۱۱-۳۰ |
| HEAD | `9eac81b` |
| سوئیت‌ها | **۸۷ اجرا · ۸۷ سبز · ۰ ناموفق · ۰ ردشده** |
| Assertions | **۲۱۴۵ اجرا · ۲۱۴۵ سبز · ۰ ناموفق** |
| زمان کل | **۷۹ دقیقه** |
| جداسازی دیتابیس | **سالم** — «۵۸ جدول · هر ردیف یکسان · digest `fac7ed7513e9360f…`» |
| خروجی | `REGRESSION SUITE PASSED` / `exit 0` |

این اجرا پس از آخرین ویرایش کد انجام شد و در طول آن هیچ فایلی تغییر نکرد.
شاخص جداسازی پیش و پس از **هر** سوئیت گرفته شد و در همهٔ ۸۷ مورد یکسان بود.

---

## جدول کامل ۸۷ سوئیت

هر ردیف از رکورد همان سوئیت در فایل JSON خوانده شده است.

| # | سوئیت | نتیجه | زمان |
|---:|---|---|---:|
| ۱ | `unit` | **۲۴/۲۴** | ۵۹.۹s |
| ۲ | `views` | **۱۲۳/۱۲۳** | ۳.۳s |
| ۳ | `authorization` | **OK** | ۲.۰s |
| ۴ | `policies` | **۱۴/۱۴** | ۲.۹s |
| ۵ | `route-permissions` | **۴/۴** | ۱.۵s |
| ۶ | `cutover-runbook` | **۱۸/۱۸** | ۰.۰s |
| ۷ | `composer-lock` | **OK** | ۰.۰s |
| ۸ | `tls-proxy` | **۱۱/۱۱** | ۱۲.۹s |
| ۹ | `navigation-clarity` | **۱۱/۱۱** | ۵۶.۳s |
| ۱۰ | `route-smoke` | **۸/۸** | ۳۹۰.۶s |
| ۱۱ | `composer-integrity` | **۱۱/۱۱** | ۱۰.۲s |
| ۱۲ | `query-performance` | **۱۹/۱۹** | ۴.۱s |
| ۱۳ | `docs-integrity` | **۵۳/۵۳** | ۱۲۷.۸s |
| ۱۴ | `flow-login` | **۸/۸** | ۲۰.۴s |
| ۱۵ | `flow-authed` | **۲۰/۲۰** | ۴۳.۰s |
| ۱۶ | `flow-authz` | **۱۱/۱۱** | ۲۹.۸s |
| ۱۷ | `flow-crud` | **۱۸/۱۸** | ۵۰.۰s |
| ۱۸ | `customer-create` | **۸/۸** | ۳۱.۰s |
| ۱۹ | `expert-workload` | **۱۴/۱۴** | ۴۴.۸s |
| ۲۰ | `project-assignment` | **۱۵/۱۵** | ۸۴.۶s |
| ۲۱ | `contract-report` | **۱۴/۱۴** | ۶۴.۶s |
| ۲۲ | `project-keyword` | **۱۵/۱۵** | ۱۱۶.۵s |
| ۲۳ | `seo-packages` | **۱۴/۱۴** | ۹۴.۵s |
| ۲۴ | `seo-website` | **۱۴/۱۴** | ۷۴.۲s |
| ۲۵ | `migration-safety` | **۱۴/۱۴** | ۲۳.۴s |
| ۲۶ | `admin-config` | **۲۴/۲۴** | ۲۱۶.۴s |
| ۲۷ | `work-item-report` | **۱۳/۱۳** | ۹۴.۷s |
| ۲۸ | `phase4-integration` | **۲۶/۲۶** | ۱۹۶.۶s |
| ۲۹ | `ui-modules` | **۸۳/۸۳** | ۲۱۴.۵s |
| ۳۰ | `security-headers` | **۱۶/۱۶** | ۲۲.۹s |
| ۳۱ | `ui-shots-auth` | **۳/۳** | ۵۳.۰s |
| ۳۲ | `security-deployment` | **۱۶/۱۶** | ۸۲.۷s |
| ۳۳ | `backup-driver-matrix` | **۲۳/۲۳** | ۲۷.۴s |
| ۳۴ | `backup-hardening` | **۱۶/۱۶** | ۳۳.۰s |
| ۳۵ | `flow-projects` | **۳۳/۳۳** | ۹۱.۶s |
| ۳۶ | `flow-credentials` | **۲۱/۲۱** | ۵۶.۷s |
| ۳۷ | `credential-export` | **۱۳/۱۳** | ۷۰.۴s |
| ۳۸ | `audit-log-page` | **۱۶/۱۶** | ۹۹.۹s |
| ۳۹ | `settings-page` | **۲۴/۲۴** | ۱۴۲.۰s |
| ۴۰ | `global-search` | **۹/۹** | ۲۹.۳s |
| ۴۱ | `contracts-flow` | **۲۵/۲۵** | ۶۶.۰s |
| ۴۲ | `attachments-flow` | **۱۴/۱۴** | ۴۹.۱s |
| ۴۳ | `reminder-window` | **۱۳/۱۳** | ۲۷.۷s |
| ۴۴ | `customer-dossier` | **۱۵/۱۵** | ۵۳.۷s |
| ۴۵ | `template-to-pdf` | **۱۲/۱۲** | ۵۶.۳s |
| ۴۶ | `pdf-flow` | **۴۴/۴۴** | ۸۹.۹s |
| ۴۷ | `payroll-flow` | **۲۷/۲۷** | ۷۴.۶s |
| ۴۸ | `accounting-flow` | **۱۹/۱۹** | ۴۰.۹s |
| ۴۹ | `organization-flow` | **۱۵/۱۵** | ۶۲.۹s |
| ۵۰ | `work-item-flow` | **۱۶/۱۶** | ۵۷.۰s |
| ۵۱ | `review-seed-check` | **OK** | ۹.۳s |
| ۵۲ | `e2e-workflows` | **۳۲/۳۲** | ۱۵۶.۳s |
| ۵۳ | `css-audit` | **۴۲/۴۲** | ۰.۱s |
| ۵۴ | `css-built` | **OK** | ۰.۰s |
| ۵۵ | `contrast` | **OK** | ۰.۰s |
| ۵۶ | `unstyled` | **OK** | ۰.۱s |
| ۵۷ | `tokens` | **OK** | ۰.۰s |
| ۵۸ | `calendar` | **OK** | ۲۶.۷s |
| ۵۹ | `a11y` | **۱۱/۱۱** | ۷۰.۸s |
| ۶۰ | `login-shots` | **۲۴/۲۴** | ۱۲.۱s |
| ۶۱ | `ui-shots` | **۳۳۰/۳۳۰** | ۲۴۵.۱s |
| ۶۲ | `table-cards` | **۲۱/۲۱** | ۴۳.۷s |
| ۶۳ | `credential-shots` | **OK** | ۴۰.۹s |
| ۶۴ | `php-unit` | **۵/۵** | ۳.۳s |
| ۶۵ | `php-feature` | **۱۹/۱۹** | ۶۱.۰s |
| ۶۶ | `pure-backup` | **۲۶/۲۶** | ۰.۶s |
| ۶۷ | `pure-core` | **۴۲/۴۲** | ۰.۷s |
| ۶۸ | `requirements-reconcile` | **۱۳/۱۳** | ۰.۰s |
| ۶۹ | `xlsx-flow` | **۱۶/۱۶** | ۳۴.۳s |
| ۷۰ | `scheduler-flow` | **۶/۶** | ۱۰.۱s |
| ۷۱ | `xlsx-format` | **OK** | ۰.۶s |
| ۷۲ | `version-shots` | **۱۰/۱۰** | ۳۱.۸s |
| ۷۳ | `overflow-1024` | **۴۸/۴۸** | ۹۵.۸s |
| ۷۴ | `design-system` | **۲۸/۲۸** | ۴۳.۱s |
| ۷۵ | `filter-chips` | **۲۲/۲۲** | ۷۶.۶s |
| ۷۶ | `regression-matrix` | **۲۴۹/۲۴۹** | ۲۴۶.۷s |
| ۷۷ | `console-perf` | **۱۰۳/۱۰۳** | ۴۹.۳s |
| ۷۸ | `runner-contract` | **۱۱/۱۱** | ۸.۰s |
| ۷۹ | `lock-concurrency` | **۱۵/۱۵** | ۳.۷s |
| ۸۰ | `review-integrity` | **۹/۹** | ۰.۱s |
| ۸۱ | `review-authz` | **۹/۹** | ۷۸.۳s |
| ۸۲ | `review-embed` | **۹/۹** | ۱۵.۸s |
| ۸۳ | `asset-origin` | **۷/۷** | ۲۰.۵s |
| ۸۴ | `asset-basepath` | **۳/۳** | ۱۴.۱s |
| ۸۵ | `decision-audit` | **۱۹/۱۹** | ۰.۰s |
| ۸۶ | `decision-pack` | **۲/۲** | ۰.۱s |
| ۸۷ | `review-report` | **۱۷/۱۷** | ۰.۰s |

---

## آنچه این اجرا اثبات می‌کند و آنچه نمی‌کند

**اثبات می‌کند:** ۸۷ سوئیت روی یک دیتابیس تازه‌ساخته‌شده، پشت سر هم، بدون
تغییر دیتابیس پایه، همگی سبزند. این عدد از فایل JSON استخراج شده است.

**اثبات نمی‌کند:** هیچ‌کدام از پنج گیت تولید.

| گیت | وضعیت |
|---|---|
| PG-1 نصب بازتولیدپذیر | **BLOCKED** — بدون Composer و بدون دسترسی به Packagist |
| PG-2 موتور دیتابیس دوم | **BLOCKED** — بدون `mysqld`/`docker`؛ `cdn.mysql.com` مسدود |
| PG-3 cron میزبان | **BLOCKED** — بدون `crontab`؛ فقط مسیر اجرای Scheduler اثبات شد |
| PG-4 TLS روی دامنهٔ واقعی | **BLOCKED** — گواهی باید از میزبان بیاید |
| PG-5 بکاپ/بازیابی فایل خصوصی | **BLOCKED (فقط محور عملیاتی)** — پیاده‌سازی اثبات شد (`backup-private-files` **۱۶/۱۶**)؛ اجرای زمان‌بندی‌شده به PG-3 وابسته است |

این پنج در `docs/FINAL_PROJECT_COMPLETION_REPORT.md` جداگانه داوری شده‌اند و
هیچ‌کدام به‌خاطر سبز بودن بقیه سبز نشده است.

Acrobat/خوانندهٔ دسکتاپ **در این جدول نیست**، چون هیچ‌گاه PG-5 نبوده است. آن یک
محدودیت اثبات انسانی برای **REQ-06.07** است.
