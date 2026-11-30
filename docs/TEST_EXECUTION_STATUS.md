# وضعیت اجرای آزمون — VIRA CRM

**این سند از یک اجرای واقعی تولید شده است، نه از حافظه.**
هر عددی که اینجا آمده در `/tmp/rG.log` قابل بازبینی است.

| | |
|---|---|
| تاریخ اجرا | ۲۰۲۶-۱۱-۳۰ |
| HEAD | `351f512` |
| سوئیت‌ها | **۸۷ اجرا · ۸۷ سبز · ۰ ناموفق · ۰ ردشده** |
| Assertions | **۲۱۴۵ اجرا · ۲۱۴۵ سبز · ۰ ناموفق** |
| جداسازی دیتابیس | **سالم** — «۵۸ جدول · هر ردیف یکسان · digest `6b173793…`» |
| خروجی | `REGRESSION SUITE PASSED` / `exit 0` |

این اجرا **پس از** آخرین ویرایش انجام شد و در طول آن هیچ فایلی تغییر نکرد.
اجراهای پیشین که همراه با ویرایش بودند کنار گذاشته شدند، چون نتیجه‌شان
قابل اعتماد نبود.

---

## جدول کامل ۸۷ سوئیت

هر ردیف، خروجی همان اجرایی است که در بالا خلاصه شد.

| # | سوئیت | نتیجه |
|---:|---|---|
| 1 | `unit` | **24/24** |
| 2 | `views` | **123/123** |
| 3 | `authorization` | **OK** |
| 4 | `policies` | **14/14** |
| 5 | `route-permissions` | **4/4** |
| 6 | `cutover-runbook` | **18/18** |
| 7 | `composer-lock` | **OK** |
| 8 | `tls-proxy` | **11/11** |
| 9 | `navigation-clarity` | **11/11** |
| 10 | `route-smoke` | **8/8** |
| 11 | `composer-integrity` | **11/11** |
| 12 | `query-performance` | **19/19** |
| 13 | `docs-integrity` | **53/53** |
| 14 | `flow-login` | **8/8** |
| 15 | `flow-authed` | **20/20** |
| 16 | `flow-authz` | **11/11** |
| 17 | `flow-crud` | **18/18** |
| 18 | `customer-create` | **8/8** |
| 19 | `expert-workload` | **14/14** |
| 20 | `project-assignment` | **15/15** |
| 21 | `contract-report` | **14/14** |
| 22 | `project-keyword` | **15/15** |
| 23 | `seo-packages` | **14/14** |
| 24 | `seo-website` | **14/14** |
| 25 | `migration-safety` | **14/14** |
| 26 | `admin-config` | **24/24** |
| 27 | `work-item-report` | **13/13** |
| 28 | `phase4-integration` | **26/26** |
| 29 | `ui-modules` | **83/83** |
| 30 | `security-headers` | **16/16** |
| 31 | `ui-shots-auth` | **3/3** |
| 32 | `security-deployment` | **16/16** |
| 33 | `backup-driver-matrix` | **23/23** |
| 34 | `backup-hardening` | **16/16** |
| 35 | `flow-projects` | **33/33** |
| 36 | `flow-credentials` | **21/21** |
| 37 | `credential-export` | **13/13** |
| 38 | `audit-log-page` | **16/16** |
| 39 | `settings-page` | **24/24** |
| 40 | `global-search` | **9/9** |
| 41 | `contracts-flow` | **25/25** |
| 42 | `attachments-flow` | **14/14** |
| 43 | `reminder-window` | **13/13** |
| 44 | `customer-dossier` | **15/15** |
| 45 | `template-to-pdf` | **12/12** |
| 46 | `pdf-flow` | **44/44** |
| 47 | `payroll-flow` | **27/27** |
| 48 | `accounting-flow` | **19/19** |
| 49 | `organization-flow` | **15/15** |
| 50 | `work-item-flow` | **16/16** |
| 51 | `review-seed-check` | **OK** |
| 52 | `e2e-workflows` | **32/32** |
| 53 | `css-audit` | **42/42** |
| 54 | `css-built` | **OK** |
| 55 | `contrast` | **OK** |
| 56 | `unstyled` | **OK** |
| 57 | `tokens` | **OK** |
| 58 | `calendar` | **OK** |
| 59 | `a11y` | **11/11** |
| 60 | `login-shots` | **24/24** |
| 61 | `ui-shots` | **330/330** |
| 62 | `table-cards` | **21/21** |
| 63 | `credential-shots` | **OK** |
| 64 | `php-unit` | **5/5** |
| 65 | `php-feature` | **19/19** |
| 66 | `pure-backup` | **26/26** |
| 67 | `pure-core` | **42/42** |
| 68 | `requirements-reconcile` | **13/13** |
| 69 | `xlsx-flow` | **16/16** |
| 70 | `scheduler-flow` | **6/6** |
| 71 | `xlsx-format` | **OK** |
| 72 | `version-shots` | **10/10** |
| 73 | `overflow-1024` | **48/48** |
| 74 | `design-system` | **28/28** |
| 75 | `filter-chips` | **22/22** |
| 76 | `regression-matrix` | **249/249** |
| 77 | `console-perf` | **103/103** |
| 78 | `runner-contract` | **11/11** |
| 79 | `lock-concurrency` | **15/15** |
| 80 | `review-integrity` | **9/9** |
| 81 | `review-authz` | **9/9** |
| 82 | `review-embed` | **9/9** |
| 83 | `asset-origin` | **7/7** |
| 84 | `asset-basepath` | **3/3** |
| 85 | `decision-audit` | **19/19** |
| 86 | `decision-pack` | **2/2** |
| 87 | `review-report` | **17/17** |

---

## چه چیزی در این دور سبز شد که پیش‌تر نبود

پیش از این دور ۲۴ سوئیت سبز و ۵۸ ناموفق بود. ناموفق‌ها سه لایه علت داشتند و
لایه به لایه رفع شدند:

**لایهٔ ۱ — محیط.** دیتابیس آزمون وجود نداشت، مرورگر نصب نبود، `APP_KEY`
۳۲ بایتی نبود. با `make-test-db.php` و `setup-browser.mjs` هر سه رفع شد.

**لایهٔ ۲ — محصول.** وقتی تست‌ها می‌توانستند اجرا شوند، پنج نقص واقعی پیدا شد
که هیچ تست ایستایی نمی‌دید: یک `import` که تمام جاوااسکریپت را از کار انداخته
بود، سه فونت ۴۰۴ روی هر صفحه، PDF قرارداد که به ۴۹۰ می‌رسید چون دادهٔ نمایشی
قرارداد را نهایی نمی‌کرد، تستی که ادعای بررسی ۳۱ مسیر را داشت و فقط یک مسیر را
می‌سنجید، و کامندی که به UNIQUE index ی تکیه می‌کرد که وجود نداشت.

**لایهٔ ۳ — خود آزمون.** چند سوئیت به `database/database.sqlite` قفل بودند که
وجود ندارد؛ بعضی `ENOENT` می‌دادند و بعضی هش «بی‌تغییر» فایلی را گزارش می‌کردند
که نبود. ۱۸ فایل با `VIRA_BASE_DB` یکدست شد. یک سوئیت هم خودش دیتابیس مشترک را
تغییر می‌داد — که گارد جداسازی درست گرفت.

---

## آنچه این جدول **نمی‌گوید**

«۸۷/۸۷» یعنی ۸۷ سوئیت از ۸۷ سوئیت انتظارشده سبز است. یعنی **هیچ آزمون نوشته‌شده‌ای
شکست نمی‌خورد**. این با «محصول آمادهٔ تولید است» یکی نیست، و در
`docs/FINAL_PROJECT_COMPLETION_REPORT.md` جداگانه داوری شده است.

موارد BLOCKED در این جدول نیستند چون **اجرا نمی‌شوند**، نه چون شکست می‌خورند —
و در گزارش نهایی با شاهد فهرست شده‌اند: Composer/Packagist، MySQL، cron میزبان،
TLS روی دامنهٔ واقعی، و Acrobat دسکتاپ.
