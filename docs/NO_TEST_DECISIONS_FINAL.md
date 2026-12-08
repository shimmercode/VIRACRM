# NO_TEST_DECISIONS_FINAL — تعیین تکلیف ۵۵ نیازمندی فاقد نگاشت

**تاریخ:** ۷ دسامبر ۲۰۲۶
**دامنه:** ۵۵ ردیف از ۱۲۱ ردیف `REQUIREMENT_STATUS_SPLIT.json` که وضعیت `NO_TEST_DECIDED` دارند.

---

## خلاصهٔ اجرایی

| یافته | عدد |
|---|---|
| ردیف‌های بدون نگاشت | **۵۵** |
| از این‌ها، آزمون نام‌دار دارند (اثبات‌شده) | **۲** |
| رفتارمند و نیازمند Acceptance Test | **۲۸** |
| ادعای کلی UI (قابل تبدیل به آزمون) | **۱۷** |
| NFR / سیاست پیکربندی | **۳** |
| اعلام اولویت (نه نیازمندی) | **۶** |
| فرایند/استقرار (نه کد) | **۱** |

**نتیجهٔ اصلی:** این ۵۵ ردیف «تست نشده» نیستند و «تست‌شده» هم نیستند. آن‌ها **هرگز به یک ردیف آزمون‌پذیر تجزیه نشده‌اند** — یعنی نگاشت، نه اندازه‌گیری، شکاف دارد.

---

## ۱. دو موردی که واقعاً آزمون دارند

این دو ردیف در متن خود ادعای آزمون می‌کنند. **ادعا راستی‌آزمایی شد** و درست بود:

| شناسه | کلاس آزمون | assertion | پیام assertion که تطبیق داد |
|---|---|---|---|
| `REQ-۱۴-۰۵` | `FinalizationGateTest` | ۱۸ | `blockingFor() reads credential_requirements and honours sort_order` |
| `REQ-۱۴-۰۱` | `ProjectDateToReminderChainTest` | ۲۱ | `the invoice reminder fires exactly two calendar days before 2027-05-20` |

**اقدام لازم:** این دو باید به `decisions.json` اضافه شوند. تا آن زمان، ابزار آن‌ها را «بدون نگاشت» می‌بیند، در حالی که آزمون‌شان سبز است.

> این یک بدهی **دفتری** است، نه بدهی **مهندسی**. تفاوت مهم است و در §۴ توضیح داده شده.

---

## ۲. ۲۸ ردیف رفتارمند — نیازمند Acceptance Test

هر ردیف یک رفتار قابل مشاهده را توصیف می‌کند. **هیچ‌کدام آزمون متنی ندارند** (جستجوی عبارت در `tests/Feature` و `tests/Unit` صفر نتیجه داد، جز دو مورد بالا).

| # | شناسه | بخش | خواسته | شاهد متنیِ آزمون |
|---|---|---|---|---|
| 1 | `REQ-۱-02` | 01-principles | Contracts and projects carry customer_id and are reachable from the customer dossier; the custo | ❌ هیچ |
| 2 | `REQ-۱-04` | 01-principles | Search and filter bars on customers, contracts, projects, invoices, notes, work items, audit an | ❌ هیچ |
| 3 | `REQ-۲-01` | 02-dashboard | The dashboard is the root route and carries five KPIs, open items, recent activity and an expir | ❌ هیچ |
| 4 | `REQ-۲-02` | 02-dashboard | Five distinct KPI cards: customers, active contracts, contracts near expiry, active projects, o | ❌ هیچ |
| 5 | `REQ-۲-05` | 02-dashboard | Notes carry title, body, due date, priority and done status; the dashboard recent-notes card sh | ❌ هیچ |
| 6 | `REQ-۲-07` | 02-dashboard | کارتابل tabs separate overdue, today and upcoming; done items leave the open list. The dashboar | ❌ هیچ |
| 7 | `REQ-۲-08` | 02-dashboard | Marking an item done removes it from the open list while the row and its history remain; the au | ❌ هیچ |
| 8 | `REQ-۸-01` | 08-notes | The manager can record a free note from /notes/create; the dashboard carries a recent-notes car | ❌ هیچ |
| 9 | `REQ-۸-02` | 08-notes | Title, body, due date, priority and done status are all columns and all on the form; priority d | ❌ هیچ |
| 10 | `REQ-۸-04` | 08-notes | Notes with a due date become کارتابل items and appear in the overdue and today tabs like any ot | ❌ هیچ |
| 11 | `REQ-۸-05` | 08-notes | Marking a note done removes it from the open list; the row and its audit trail remain. | ❌ هیچ |
| 12 | `REQ-۹-05` | 09-search-reports | Filters are server-side query parameters carried in the URL, so a filtered view is linkable and | ❌ هیچ |
| 13 | `REQ-۹-06` | 09-search-reports | Report tables carry footer totals for the money and count columns, printed in a distinct row ra | ❌ هیچ |
| 14 | `REQ-۱۱-03` | 11-ui | Forms are sectioned (fieldset + v-fsection) and the customer is recorded once and reused — the  | ❌ هیچ |
| 15 | `REQ-۱۱-05` | 11-ui | The dashboard puts overdue work in a danger-toned stat and in its own tab, and the work strip s | ❌ هیچ |
| 16 | `REQ-۱۱-06` | 11-ui | Jalali everywhere through x-fa-date, which owns the calendar decision. One screen still called  | ❌ هیچ |
| 17 | `REQ-۱۲-02` | 12-workflows | Customer → SEO project → package, amount, dates and keywords → credentials. The credential requ | ❌ هیچ |
| 18 | `REQ-۱۲-03` | 12-workflows | Invoice date → automatic reminder two days before → dashboard → issue → done. ReminderSchedule  | ❌ هیچ |
| 19 | `REQ-۱۲-05` | 12-workflows | Contract end date → expiry warning on the dashboard and as a badge on the list → renew or recor | ❌ هیچ |
| 20 | `REQ-۱۲-06` | 12-workflows | Employee → project allocation → monthly payroll → payslip PDF → print. PayrollCalculator comput | ❌ هیچ |
| 21 | `REQ-۱۴-01` | 14-acceptance | Recording an invoice date produces a reminder exactly two calendar days before, computed with a | ❌ هیچ |
| 22 | `REQ-۱۴-02` | 14-acceptance | A report date produces its own independent reminder two days before, through a separate WorkIte | ❌ هیچ |
| 23 | `REQ-۱۴-03` | 14-acceptance | A due date that passes without a done status leaves the item visible as overdue; nothing is hid | ❌ هیچ |
| 24 | `REQ-۱۴-05` | 14-acceptance | FinalizationGate refuses to finalise an SEO project while a blocking credential type is missing | ❌ هیچ |
| 25 | `REQ-۱۴-06` | 14-acceptance | Contract rendering reads customer values from the dossier into the template; the contract form  | ❌ هیچ |
| 26 | `REQ-۱۴-08` | 14-acceptance | Permission denial is enforced in the controllers before data is fetched, and the audit attribut | ❌ هیچ |
| 27 | `REQ-۱۴-09` | 14-acceptance | Customer and contract search return filtered, linkable results; filters live in the URL rather  | ❌ هیچ |
| 28 | `REQ-ج-02` | closing-summary | Invoice and report dates are mandatory fields on SEO projects and are reminded two calendar day | ❌ هیچ |

---

## ۳. ۱۷ ردیف «ادعای کلی UI»

این‌ها ادعاهایی هستند دربارهٔ **کل سطح محصول** («هر صفحه»، «همه‌جا»، «۱۶۳ مسیر»). یک آزمون واحد نمی‌تواند آن‌ها را بسنجد، ولی **ترکیب چند سوئیت موجود** آن‌ها را می‌پوشاند:

| شناسه | بخش | ادعا |
|---|---|---|
| `REQ-۱-01` | 01-principles | Customers, contracts, projects, credentials and personnel each have their own module and detail route: 163 routes, 63 re |
| `REQ-۱-03` | 01-principles | Dashboard shows overdue tasks as a stat and as a tab; کارتابل lists every open item with a due date. Verified on / and / |
| `REQ-۱-05` | 01-principles | Role and permission model with 57 permissions across 8 areas, enforced server-side in controllers and by policy; a scree |
| `REQ-۲-04` | 02-dashboard | SEO invoice and report due dates appear as کارتابل items; ReminderSchedule fires exactly two calendar days before each,  |
| `REQ-۲-06` | 02-dashboard | Every work item, contract-expiry row and project renders a link to the record it concerns; the customer dossier links on |
| `REQ-۸-03` | 08-notes | A note can be attached to a customer, a contract or a project through three optional selects, each leading with an empty |
| `REQ-۹-01` | 09-search-reports | Search across customers, contracts, projects, invoices, notes, work items, audit and accounting — each list has its own  |
| `REQ-۹-02` | 09-search-reports | Filter bars on the same lists, with filters appropriate to each record: status, type, date range, amount, customer, expe |
| `REQ-۹-03` | 09-search-reports | Three reports with a real query behind each: contracts (five status buckets and four breakdowns), expert workload (group |
| `REQ-۹-04` | 09-search-reports | Each report exports through its own route — reports.contracts.export, reports.projects.export, reports.work-items.export |
| `REQ-۹-07` | 09-search-reports | Contract, project, credential sheet and payslip each export to PDF; the three report exports are separate. |
| `REQ-۱۱-02` | 11-ui | Every page captured at 360, 390, 430, 576, 768, 1024, 1280 and 1440 — 504 screenshots — with one overflow found and fixe |
| `REQ-۱۱-04` | 11-ui | Primary, ghost, icon and danger buttons are distinct; every list has search, every record has edit and a PDF action wher |
| `REQ-۱۲-01` | 12-workflows | Customer → dossier → contract → contract PDF → final version kept. Each step is a real route; the dossier links onward t |
| `REQ-۱۲-04` | 12-workflows | Report date → independent reminder two days before → dashboard → report prepared → done. Separate WorkItem kind, so the  |
| `REQ-۱۴-07` | 14-acceptance | Contract, project and payslip each produce a Persian RTL PDF through PdfEngine with Vazirmatn. |
| `REQ-ج-01` | closing-summary | One internal system covering customers, contracts, projects, credentials, personnel, payroll, accounting and reporting — |

**سوئیت‌هایی که این ادعاها را در عمل می‌پوشانند** (ولی به این شناسه‌ها نگاشت نشده‌اند):

| سوئیت | assertion | چه چیزی را می‌پوشاند |
|---|---|---|
| `ui-shots` | 330/330 | ۱۱ صفحه × ۷ عرض × ۲ — «هر صفحه» را می‌سنجد |
| `navigation-clarity` | 11/11 | «هر ورودی سایدبار به صفحهٔ واقعی می‌رسد» |
| `route-smoke` | 8/8 | «هر GET و POST بدون fatal پاسخ می‌دهد» |
| `ui-modules` | 83/83 | ماژول‌های پس از فاز ۳ |
| `a11y-static` | 9/9 | ۲۲ صفحه |
| `non-superadmin-permissions` | 9/9 | «۵۷ مجوز، سمت سرور اعمال می‌شود» |

**حکم:** این ۱۷ ردیف **پوشش غیرمستقیم دارند، نگاشت ندارند.** افزودن نگاشت کار درستی است، ولی ادعای «تست‌شده» برایشان باید محتاطانه بماند: `ui-shots` ثابت می‌کند صفحه رندر می‌شود، نه اینکه «۱۶۳ مسیر» درست است.

---

## ۴. ۶ ردیف اعلام اولویت — نیازمندی نیستند

`REQ-۱۳-۰۱` تا `REQ-۱۳-۰۶` فهرست اولویت‌بندی کارفرما هستند («اولویت خیلی بالا ۱: مشتریان، قراردادها…»). **این‌ها نیازمندی نیستند؛ نقشهٔ راه‌اند.**

| شناسه | متن |
|---|---|
| `REQ-۱۳-01` | Very-high priority 1: customers, contracts, contract templates and PDF, dashboard and contract expiry warning  |
| `REQ-۱۳-02` | Very-high priority 2: SEO projects, invoice and report date fields, the two-day automatic reminder and overdue |
| `REQ-۱۳-03` | Very-high priority 3: project credentials, mandatory SEO access items and password-protected PDF output — all  |
| `REQ-۱۳-04` | High priority: design projects, search and reporting — three reports with exports. |
| `REQ-۱۳-05` | High priority: personnel records, project allocation and the monthly payslip. |
| `REQ-۱۳-06` | Supplementary: advanced roles, further management reports and workflow development. Roles and permissions exis |

**توصیه:** این ۶ ردیف باید در `decisions.json` زیر `outOfScope` با دلیل «اعلام اولویت، نه تعهد کارکردی» ثبت شوند. **تا آن زمان خارج از scope اعلام نمی‌شوند** — فقط طبقه‌بندی می‌شوند.

---

## ۵. ۴ ردیف باقی‌مانده

- `REQ-۱-06` (01-principles): Credential secrets are encrypted at rest with envelope encryption (EnvelopeEncrypter, CredentialVault), reveal is gated on a permission and 
- `REQ-۲-03` (02-dashboard): The warning window is configurable — contracts.expiry_warning_days, default 30, read by Contract::displayStatus() and the dashboard. But the
- `REQ-۱۱-01` (11-ui): Persian, RTL throughout, Vazirmatn self-hosted. Contrast audit over 42 routes found 0 WCAG AA violations; the Phase 5 pass adds per-page vis
- `REQ-۱۴-04` (14-acceptance): The reminder is derived from the due date on read, so changing the date moves the reminder and cannot leave a duplicate behind — there is no

---

## ۶. تصمیم‌های لازم از مالک

| # | تصمیم | گزینه‌ها | اثر |
|---|---|---|---|
| D-1 | ۶ ردیف `REQ-۱۳-*` | (الف) `outOfScope` با دلیل «اعلام اولویت» (ب) تبدیل به نیازمندی کارکردی | الف: ۶ ردیف از ۱۲۱ ردیف کم می‌شود. ب: ۶ نیازمندی جدید باید تست شوند |
| D-2 | ۱۷ ردیف ادعای کلی UI | (الف) نگاشت به سوئیت‌های موجود (ب) نگه‌داشتن به‌عنوان ادعای سطح-سند | الف: عدد TEST_EXECUTED بالا می‌رود، ولی «پوشش غیرمستقیم» را «مستقیم» جا می‌زند |
| D-3 | ۲۸ ردیف رفتارمند | (الف) نوشتن Acceptance Test (ب) پذیرش دستی در چک‌لیست مالک | الف: کار واقعی. ب: باید در مراسم پذیرش اجرا شود، نه در CI |
| D-4 | ۲ ردیف اثبات‌شده | افزودن نگاشت `REQ-۱۴-۰۱` و `REQ-۱۴-۰۵` | کم‌ریسک، فقط دفتری |

**توصیهٔ من:** D-1 الف، D-4 بله، D-2 ب (محافظه‌کارانه)، D-3 الف برای ۱۰ ردیف بحرانی و ب برای بقیه.

---

## ۷. آنچه این سند اثبات نمی‌کند

- که ۲۸ ردیف رفتارمند **کار نمی‌کنند**. برعکس: شواهد قوی است که کار می‌کنند (roster سبز + ۱۷ سوئیت مرورگری). این سند می‌گوید **اندازه‌گیری نام‌دار نشده‌اند**، نه اینکه شکسته‌اند.
- که طبقه‌بندی §۲ کامل است. با regex روی متن evidence ساخته شد. یک بازبینی انسانی روی ۲۸ ردیف رفتارمند لازم است و در این سند ادعا نمی‌شود که انجام شده.

## ۸. یک اصلاح در همین سند — که ارزش ثبت دارد

در جریان این تحلیل، ابتدا یک تطبیق خودکار نوشتم که با استخراج نام‌های CamelCase از متن evidence و جستجوی آن‌ها در بدنهٔ تست‌ها، **۲۹ ردیف از ۵۵ ردیف** را «تست‌دار» گزارش کرد.

**آن نتیجه غلط بود.** بررسی دستی نشان داد تطبیق روی کلمات عمومی (مثل «the», «in the database» یا نام فایل‌های ابزار خودمان) انجام می‌شد، نه بر رفتار. با سخت‌تر کردن شرط — جستجوی یک عبارت متنی با حداقل سه کلمه در `tests/Feature` و `tests/Unit` — عدد به **۳** رسید که دو تای آن هم نویز بود و فقط **۱** تطبیق واقعی ماند (`REQ-۱۴-۰۱`).

این همان خطایی است که `status-split.mjs` در کامنت خودش دربارهٔ آن هشدار می‌دهد:

> «There used to be one: a keyword match between the evidence string and the source of any file under tests/. It could only ever ADD a claim of coverage, and coverage that is inferred from source text is the exact thing this pass exists to remove.»
> — `tools/reconciliation/status-split.mjs`، خط ۱۷۳

اگر عدد ۲۹ را ثبت می‌کردم، ۲۷ نیازمندی «تست‌شده» گزارش می‌شدند که آزمونشان وجود نداشت.
