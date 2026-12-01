# وضعیت اجرای آزمون — VIRA CRM

**این سند از یک اجرای واقعی تولید شده است، نه از حافظه.**
هر عددی که اینجا آمده در لاگ همان اجرا قابل بازبینی است.

| | |
|---|---|
| تاریخ اجرا | ۲۰۲۶-۱۱-۳۰ |
| HEAD هنگام اجرا | `712b41e` |
| HEAD این سند | `525f3e6` |
| سوئیت‌ها | **۸۷ اجرا · ۸۷ سبز · ۰ ناموفق · ۰ ردشده** |
| Assertions | **۲۱۴۵ اجرا · ۲۱۴۵ سبز · ۰ ناموفق** |
| جداسازی دیتابیس | **سالم** — «۵۸ جدول · هر ردیف یکسان · digest `67a2d80472ff5d9b…`» |
| خروجی | `REGRESSION SUITE PASSED` / `exit 0` |

این اجرا **پس از** آخرین ویرایش کد انجام شد و در طول آن هیچ فایلی تغییر نکرد.
اجراهای پیشین که همراه با ویرایش بودند کنار گذاشته شدند، چون نتیجه‌شان
قابل اعتماد نبود — از جمله اجرایی که خودِ من با ویرایش یک سوئیت در حین
اجرا خراب کردم و به‌درستی کنار گذاشته شد.

---

## جدول کامل 87 سوئیت

هر ردیف، خروجی همان اجرایی است که در بالا خلاصه شد. ستون زمان از خودِ
لاگ خوانده شده است.

| # | سوئیت | نتیجه | زمان |
|---:|---|---|---:|
| 1 | `unit` | **24/24** | 59.6s |
| 2 | `views` | **123/123** | 3.3s |
| 3 | `authorization` | **OK** | 2.1s |
| 4 | `policies` | **14/14** | 3.1s |
| 5 | `route-permissions` | **4/4** | 1.6s |
| 6 | `cutover-runbook` | **18/18** | 0.1s |
| 7 | `composer-lock` | **OK** | 0.0s |
| 8 | `tls-proxy` | **11/11** | 14.4s |
| 9 | `navigation-clarity` | **11/11** | 51.7s |
| 10 | `route-smoke` | **8/8** | 365.2s |
| 11 | `composer-integrity` | **11/11** | 9.2s |
| 12 | `query-performance` | **19/19** | 3.9s |
| 13 | `docs-integrity` | **53/53** | 120.5s |
| 14 | `flow-login` | **8/8** | 19.5s |
| 15 | `flow-authed` | **20/20** | 43.2s |
| 16 | `flow-authz` | **11/11** | 26.1s |
| 17 | `flow-crud` | **18/18** | 47.8s |
| 18 | `customer-create` | **8/8** | 29.1s |
| 19 | `expert-workload` | **14/14** | 41.4s |
| 20 | `project-assignment` | **15/15** | 78.7s |
| 21 | `contract-report` | **14/14** | 62.2s |
| 22 | `project-keyword` | **15/15** | 110.3s |
| 23 | `seo-packages` | **14/14** | 87.0s |
| 24 | `seo-website` | **14/14** | 74.3s |
| 25 | `migration-safety` | **14/14** | 22.3s |
| 26 | `admin-config` | **24/24** | 197.1s |
| 27 | `work-item-report` | **13/13** | 82.5s |
| 28 | `phase4-integration` | **26/26** | 171.7s |
| 29 | `ui-modules` | **83/83** | 195.8s |
| 30 | `security-headers` | **16/16** | 22.6s |
| 31 | `ui-shots-auth` | **3/3** | 50.8s |
| 32 | `security-deployment` | **16/16** | 77.3s |
| 33 | `backup-driver-matrix` | **23/23** | 25.5s |
| 34 | `backup-hardening` | **16/16** | 31.7s |
| 35 | `flow-projects` | **33/33** | 84.8s |
| 36 | `flow-credentials` | **21/21** | 51.9s |
| 37 | `credential-export` | **13/13** | 65.2s |
| 38 | `audit-log-page` | **16/16** | 100.4s |
| 39 | `settings-page` | **24/24** | 143.5s |
| 40 | `global-search` | **9/9** | 30.9s |
| 41 | `contracts-flow` | **25/25** | 66.4s |
| 42 | `attachments-flow` | **14/14** | 48.6s |
| 43 | `reminder-window` | **13/13** | 28.8s |
| 44 | `customer-dossier` | **15/15** | 54.4s |
| 45 | `template-to-pdf` | **12/12** | 55.4s |
| 46 | `pdf-flow` | **44/44** | 87.9s |
| 47 | `payroll-flow` | **27/27** | 74.4s |
| 48 | `accounting-flow` | **19/19** | 42.3s |
| 49 | `organization-flow` | **15/15** | 65.6s |
| 50 | `work-item-flow` | **16/16** | 58.5s |
| 51 | `review-seed-check` | **OK** | 9.6s |
| 52 | `e2e-workflows` | **32/32** | 151.4s |
| 53 | `css-audit` | **42/42** | 0.1s |
| 54 | `css-built` | **OK** | 0.0s |
| 55 | `contrast` | **OK** | 0.0s |
| 56 | `unstyled` | **OK** | 0.1s |
| 57 | `tokens` | **OK** | 0.0s |
| 58 | `calendar` | **OK** | 27.5s |
| 59 | `a11y` | **11/11** | 66.9s |
| 60 | `login-shots` | **24/24** | 12.6s |
| 61 | `ui-shots` | **330/330** | 238.9s |
| 62 | `table-cards` | **21/21** | 41.3s |
| 63 | `credential-shots` | **OK** | 37.7s |
| 64 | `php-unit` | **5/5** | 2.9s |
| 65 | `php-feature` | **19/19** | 58.6s |
| 66 | `pure-backup` | **26/26** | 0.6s |
| 67 | `pure-core` | **42/42** | 0.8s |
| 68 | `requirements-reconcile` | **13/13** | 0.0s |
| 69 | `xlsx-flow` | **16/16** | 34.5s |
| 70 | `scheduler-flow` | **6/6** | 9.9s |
| 71 | `xlsx-format` | **OK** | 0.6s |
| 72 | `version-shots` | **10/10** | 29.8s |
| 73 | `overflow-1024` | **48/48** | 95.1s |
| 74 | `design-system` | **28/28** | 38.5s |
| 75 | `filter-chips` | **22/22** | 76.7s |
| 76 | `regression-matrix` | **249/249** | 261.7s |
| 77 | `console-perf` | **103/103** | 47.5s |
| 78 | `runner-contract` | **11/11** | 7.8s |
| 79 | `lock-concurrency` | **15/15** | 3.8s |
| 80 | `review-integrity` | **9/9** | 0.1s |
| 81 | `review-authz` | **9/9** | 78.3s |
| 82 | `review-embed` | **9/9** | 14.5s |
| 83 | `asset-origin` | **7/7** | 19.0s |
| 84 | `asset-basepath` | **3/3** | 15.1s |
| 85 | `decision-audit` | **19/19** | 0.0s |
| 86 | `decision-pack` | **2/2** | 0.1s |
| 87 | `review-report` | **17/17** | 0.0s |

---

## آنچه این اجرا اثبات می‌کند و آنچه نمی‌کند

**اثبات می‌کند:** ۸۷ سوئیت روی یک دیتابیس تازه‌ساخته‌شده، پشت سر هم، بدون
تغییر دیتابیس پایه، همگی سبزند — و این عدد از لاگ استخراج شده است، نه
دستی نوشته شده.

**اثبات نمی‌کند:** هیچ‌کدام از پنج گیت تولید. `PG-1` (نصب بازتولیدپذیر)
بدون Composer بسته نمی‌شود؛ `PG-2` (موتور دوم) بدون MySQL؛ `PG-3` (cron
میزبان) بدون cron؛ `PG-4` (TLS واقعی) بدون گواهی دامنه؛ `PG-5` (Acrobat)
بدون خوانندهٔ دسکتاپ. این پنج در `docs/FINAL_PROJECT_COMPLETION_REPORT.md`
جداگانه داوری شده‌اند و هیچ‌کدام به‌خاطر سبز بودن بقیه سبز نشده است.
