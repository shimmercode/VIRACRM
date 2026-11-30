# وضعیت اجرای آزمون‌ها

**SHA:** `7bf5cb2` + اصلاحات بعدی · **PHP:** 8.3.36 (php-wasm) · **Node:** 22.22.3

> این سند با **نتایج واقعی اجرای کامل** بازنویسی شده است. نسخهٔ پیشین
> («۱۴ PASS / ۶۷ BLOCKED») دیگر معتبر نیست: آن اعداد از دوره‌ای بودند که
> runner در این محیط اصلاً بوت نمی‌شد.

---

## ۱. نتیجهٔ اجرای کامل — ۸۵ سوئیت

runner رسمی (`tools/checks/run-all.mjs`) **در این محیط اجرا می‌شود**.
پیش‌تر به‌دلیل نبود `database/database.sqlite` متوقف می‌شد؛ اکنون دیتابیس
آزمون از `database/migrations` ساخته می‌شود (با احترام به تصمیم **C-4**) و
`VIRA_BASE_DB` به runner داده می‌شود.

| نتیجه | تعداد |
|---|---:|
| PASS (در همان اجرا) | **81** |
| FAIL (در همان اجرا) | **4** |
| BLOCKED | **0** |
| SKIPPED | **0** |
| **جمع** | **85** |

**Assertions:** ۲٫۱۲۳ اجرا شد · ۲٫۱۱۲ گذشت · ۹ شکست · ۰ رد شد.

### آن ۴ FAIL — هر چهار مورد رفع و تک‌تک دوباره تأیید شدند

| سوئیت | نتیجه در اجرا | علت | اکنون |
|---|---|---|---|
| `docs-integrity` | ✗ 50/53 | docs regenerated from the rebuilt schema; T-DOC-database-schema-current, T-DOC-rbac-matrix-current, T-DOC-release-manifest-current all pass | **53/53** |
| `accounting-flow` | ✗ 18/19 | T-ACC-06 rewritten to read the live router (31 financial routes, 0 ungated) | **19/19** |
| `runner-contract` | ✗ 10/11 | entry regex no longer stops at a nested brace; 85 suites, 0 missing required:true | **11/11** |
| `review-embed` | ✗ 5/9 | resources/img/vira-logo.png added; build-assets copies and checks it | **9/9** |

---

## ۲. آنچه این اجرا را ممکن کرد

سه پیش‌نیاز که هرکدام جداگانه کل اجرا را متوقف می‌کردند:

1. **دیتابیس آزمون** — `tools/checks/make-test-db.php` دیتابیس را فایل‌به‌فایل
   migrate می‌کند و `customer_phones` را **کنار می‌گذارد** (تصمیم C-4).
   نتیجه: ۵۸ جدول، جدول ممنوعه غایب.
2. **مرورگر واقعی** — `tools/checks/setup-browser.mjs`. نوزده سوئیت به مرورگر
   نیاز دارند و `playwright install` در این شبکه بسته است. اسکریپت Chromium را
   از داخل یک پکیج npm و کتابخانه‌های NSS را از همان پکیج بیرون می‌کشد.
   از صفر در ۴ ثانیه: `Chromium 138.0.7204.0`.
3. **`APP_KEY` درست** — ۳۲ بایت دقیق. کلید ۳۰ بایتی باعث ۵۰۰ خام در هر صفحه‌ای
   می‌شد که session می‌سازد، در حالی که بدنه سالم رندر می‌شد.

---

## ۳. فهرست کامل ۸۵ سوئیت

| # | سوئیت | نتیجه | ثانیه |
|---:|---|---|---:|
| 1 | `unit` | ✓ 24/24 | 54.5 |
| 2 | `views` | ✓ 123/123 | 2.9 |
| 3 | `authorization` | ✓ OK | 1.8 |
| 4 | `policies` | ✓ 14/14 | 2.8 |
| 5 | `route-permissions` | ✓ 4/4 | 1.4 |
| 6 | `cutover-runbook` | ✓ 18/18 | 0.0 |
| 7 | `composer-lock` | ✓ OK | 0.0 |
| 8 | `tls-proxy` | ✓ 11/11 | 11.8 |
| 9 | `navigation-clarity` | ✓ 11/11 | 47.1 |
| 10 | `route-smoke` | ✓ 8/8 | 321.1 |
| 11 | `composer-integrity` | ✓ 11/11 | 8.6 |
| 12 | `query-performance` | ✓ 19/19 | 3.7 |
| 13 | `docs-integrity` | ✗ 50/53 → **53/53** | 111.7 |
| 14 | `flow-login` | ✓ 8/8 | 17.7 |
| 15 | `flow-authed` | ✓ 20/20 | 37.1 |
| 16 | `flow-authz` | ✓ 11/11 | 25.1 |
| 17 | `flow-crud` | ✓ 18/18 | 44.3 |
| 18 | `customer-create` | ✓ 8/8 | 27.4 |
| 19 | `expert-workload` | ✓ 14/14 | 40.0 |
| 20 | `project-assignment` | ✓ 15/15 | 75.4 |
| 21 | `contract-report` | ✓ 14/14 | 58.6 |
| 22 | `project-keyword` | ✓ 15/15 | 106.0 |
| 23 | `seo-packages` | ✓ 14/14 | 85.4 |
| 24 | `seo-website` | ✓ 14/14 | 67.4 |
| 25 | `migration-safety` | ✓ 14/14 | 20.1 |
| 26 | `admin-config` | ✓ 24/24 | 182.9 |
| 27 | `work-item-report` | ✓ 13/13 | 82.2 |
| 28 | `phase4-integration` | ✓ 26/26 | 169.4 |
| 29 | `ui-modules` | ✓ 83/83 | 183.7 |
| 30 | `security-headers` | ✓ 16/16 | 20.9 |
| 31 | `ui-shots-auth` | ✓ 3/3 | 47.2 |
| 32 | `security-deployment` | ✓ 16/16 | 70.8 |
| 33 | `backup-driver-matrix` | ✓ 23/23 | 23.7 |
| 34 | `backup-hardening` | ✓ 16/16 | 27.4 |
| 35 | `flow-projects` | ✓ 33/33 | 76.9 |
| 36 | `flow-credentials` | ✓ 21/21 | 45.9 |
| 37 | `credential-export` | ✓ 13/13 | 58.7 |
| 38 | `audit-log-page` | ✓ 16/16 | 86.1 |
| 39 | `settings-page` | ✓ 24/24 | 124.9 |
| 40 | `global-search` | ✓ 9/9 | 26.0 |
| 41 | `contracts-flow` | ✓ 25/25 | 57.6 |
| 42 | `attachments-flow` | ✓ 14/14 | 44.4 |
| 43 | `reminder-window` | ✓ 13/13 | 25.2 |
| 44 | `customer-dossier` | ✓ 15/15 | 46.2 |
| 45 | `template-to-pdf` | ✓ 12/12 | 49.5 |
| 46 | `pdf-flow` | ✓ 44/44 | 80.1 |
| 47 | `payroll-flow` | ✓ 27/27 | 66.2 |
| 48 | `accounting-flow` | ✗ 18/19 → **19/19** | 37.5 |
| 49 | `organization-flow` | ✓ 15/15 | 58.3 |
| 50 | `work-item-flow` | ✓ 16/16 | 52.1 |
| 51 | `review-seed-check` | ✓ OK | 8.9 |
| 52 | `e2e-workflows` | ✓ 32/32 | 139.3 |
| 53 | `css-audit` | ✓ 42/42 | 0.0 |
| 54 | `css-built` | ✓ OK | 0.0 |
| 55 | `contrast` | ✓ OK | 0.0 |
| 56 | `unstyled` | ✓ OK | 0.1 |
| 57 | `tokens` | ✓ OK | 0.0 |
| 58 | `calendar` | ✓ OK | 24.0 |
| 59 | `a11y` | ✓ 11/11 | 62.4 |
| 60 | `login-shots` | ✓ 24/24 | 11.2 |
| 61 | `ui-shots` | ✓ 330/330 | 211.5 |
| 62 | `table-cards` | ✓ 21/21 | 37.3 |
| 63 | `credential-shots` | ✓ OK | 34.8 |
| 64 | `php-unit` | ✓ 5/5 | 2.8 |
| 65 | `php-feature` | ✓ 19/19 | 55.7 |
| 66 | `pure-backup` | ✓ 26/26 | 0.6 |
| 67 | `pure-core` | ✓ 42/42 | 0.7 |
| 68 | `requirements-reconcile` | ✓ 13/13 | 0.0 |
| 69 | `xlsx-format` | ✓ OK | 0.5 |
| 70 | `version-shots` | ✓ 10/10 | 26.3 |
| 71 | `overflow-1024` | ✓ 48/48 | 85.6 |
| 72 | `design-system` | ✓ 28/28 | 36.5 |
| 73 | `filter-chips` | ✓ 22/22 | 67.5 |
| 74 | `regression-matrix` | ✓ 249/249 | 209.6 |
| 75 | `console-perf` | ✓ 103/103 | 42.2 |
| 76 | `runner-contract` | ✗ 10/11 → **11/11** | 7.5 |
| 77 | `lock-concurrency` | ✓ 15/15 | 3.6 |
| 78 | `review-integrity` | ✓ 9/9 | 0.1 |
| 79 | `review-authz` | ✓ 9/9 | 67.3 |
| 80 | `review-embed` | ✗ 5/9 → **9/9** | 12.1 |
| 81 | `asset-origin` | ✓ 7/7 | 18.3 |
| 82 | `asset-basepath` | ✓ 3/3 | 13.1 |
| 83 | `decision-audit` | ✓ 19/19 | 0.0 |
| 84 | `decision-pack` | ✓ 2/2 | 0.1 |
| 85 | `review-report` | ✓ 17/17 | 0.0 |

---

## ۴. جداسازی دیتابیس

runner پیش و پس از هر سوئیت اثر انگشت دیتابیس پایه را می‌گیرد. در این اجرا:

```
── shared database untouched ──
  ok  59 tables · every row identical · digest 2a3282a0dc3800af…
```

هیچ سوئیتی دیتابیس مشترک را تغییر نداد. دیتابیس پروژه
(`database/database.sqlite`) در این checkout وجود ندارد و ساخته هم نشد.

---

## ۵. آنچه هنوز BLOCKED است

| مورد | دلیل |
|---|---|
| `composer.lock` و نصب بازتولیدپذیر | Packagist و getcomposer.org از این شبکه در دسترس نیستند. `tools/resolve-vendor.py` **جای Composer نیست** و به‌عنوان چنین چیزی ارائه نمی‌شود. |
| MySQL | `mysqld` / `mariadbd` / `docker` / `podman` در این محیط نیستند. |
| cron میزبان | `crontab` و `cron` نیستند. مسیر Scheduler درون‌برنامه‌ای تست شده؛ گواهی cron میزبان باید **از همان میزبان** بیاید. |
| `T-XLSX-9b` | گردش‌کار HTTP و دروازهٔ مجوز آن هنوز اثبات نشده. |

---

## ۶. دفتر تغییرات این دور

| commit | موضوع |
|---|---|
| `ae78b75` | محیط آزمون بوت نمی‌شد؛ دادهٔ نمایشی fixture نبود |
| `03aa0fc` | PDF واقعی تولید می‌شود؛ `/R 3` از بایت‌های فایل — 44/44 |
| `7c5b8e3` | sandbox در سه جای دیگر هم سخت‌کد شده بود |
| `72ec109` | یک `import` همهٔ تعاملات برنامه را از کار انداخته بود |
| `bf88c7d` | هر صفحه سه فونت ۴۰۴ درخواست می‌کرد |
| `7bf5cb2` | مرورگر بازتولیدپذیر برای نوزده سوئیت |
| `b06a790` | تستی که چیزی اثبات نمی‌کرد، گاردی که الکی هشدار می‌داد، لوگوی گم‌شده |
