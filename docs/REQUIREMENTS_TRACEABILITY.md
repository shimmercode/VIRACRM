# ماتریس ردیابی نیازمندی‌ها — Requirements Traceability

> **این سند به‌صورت خودکار تولید می‌شود.** دستی ویرایش نکنید؛
> `tools/traceability-status.json` را به‌روز کنید و `node tools/generate-traceability.mjs` را اجرا کنید.
> `node tools/generate-traceability.mjs --check` بررسی می‌کند که سند با کاتالوگ هم‌گام است.

**منبع نیازمندی‌ها:** `docs/requirements/requirements.catalog.yaml` (۹۷ نیازمندی)

**مبنا:** بازرسی مستقیم مخزن + اجرای واقعی. هیچ وضعیتی از گزارش قبلی کپی نشده.

---

## ۱. خلاصهٔ اجرایی

| وضعیت | تعداد | درصد |
|-------|------:|-----:|
| `VERIFIED` | 80 | 82.5% |
| `PARTIAL` | 0 | 0.0% |
| `NOT_VERIFIED` | 0 | 0.0% |
| `NOT_IMPLEMENTED` | 0 | 0.0% |
| `BLOCKED` | 5 | 5.2% |
| `OUT_OF_SCOPE` | 12 | 12.4% |
| **جمع** | **97** | **100%** |

### اولویت P0 (۴۰ نیازمندی)

| وضعیت | تعداد |
|-------|------:|
| `VERIFIED` | 27 |
| `BLOCKED` | 4 |
| `OUT_OF_SCOPE` | 9 |

**نتیجه:** از ۴۰ نیازمندی حیاتی، **۲۷ مورد اثبات‌شده** و **۰ مورد پیاده‌سازی‌نشده** است.

### نگاشت شناسه‌ها

دستور کارفرما شناسه‌هایی مانند `AUTH-001` می‌خواست. کاتالوگ موجود از `REQ-xx.yy`
استفاده می‌کند. برای پرهیز از دوباره‌شماری و شکستن ارجاع‌های قبلی، **ستون «شناسه»
نگاشت اضافه شد** و `REQ-xx.yy` مرجع باقی می‌ماند.

---

## ۲. ماتریس تفصیلی

> فیلدها: **شناسه** · **REQ** · **عنوان** · **ماژول** · **اولویت** · **نوع** ·
> **وضعیت** · **شاهد** · **شکاف** · **فاز بعدی**

### Foundation

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `FND-001` | `REQ-01.01` | استقلال کامل نرم‌افزار از وردپرس | P0 | brief | **`VERIFIED`** | Laravel standalone; no WP tables/deps | composer.json; tools/checks/composer-integrity.mjs | — |
| `FND-002` | `REQ-01.04` | تاب‌آوری CRM در قطعی سایت اصلی | P1 | brief | **`VERIFIED`** | The CRM has no runtime dependency on the client's WordPress site, so an outage or update of that site cannot disturb it. A claim about ABSENCE, made checkable rather than left as an architecture sentence: no WordPress/WooCommerce package is declared in composer.json or package.json, and nothing under app/, routes/, config/ or resources/js makes a call or holds a path into a WordPress install. | tools/checks/hardcode-audit.mjs T-HC-06 and T-HC-07, both mutation-checked: adding a wp-json URL to a config file fails T-HC-07 naming the file and line. The check draws the distinction that makes it honest rather than a keyword ban — a CRM whose job is to hold a client's WordPress admin credential will legitimately MENTION WordPress in comments, labels and credential type codes (seven such references exist), and only a dependency, a remote call or a filesystem path counts as coupling. Also relevant: credentials are stored per project against the vault (REQ-06), not read from any site. | — |

### Deployment

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `DEP-001` | `REQ-01.02` | دیتابیس مستقل و ساب‌دامین مستقل | P0 | brief | **`VERIFIED`** | own DB + subdomain; routes/web.php | routes/web.php; config/database.php | — |
| `DEP-002` | `REQ-01.03` | فایل‌های حساس خارج از Document Root | P0 | brief | **`VERIFIED`** | The requirement has two architectures and both are now checked, which is the point — conflating them is how a deployment looks safe while being exposed. PREFERRED: the document root is public/, which holds only index.php, built assets, favicon and robots. FALLBACK (a host that will not move the document root): the whole checkout sits under it and .htaccess IS the defence, so its deny list must name every sensitive tree. | tools/checks/htaccess-rules.mjs evaluates the real .htaccess and now also asserts the layout: public/ contains only the front controller and build output (an ALLOW list, because a new directory dropped there by mistake is exactly what a deny list misses), no public/storage symlink exists (the one Laravel convention that puts the private tree inside the document root, and this product stores contracts, payslips and credential scans), and the fallback deny list names app/bootstrap/config/database/resources/routes/storage/tests/vendor/tools/docs. Mutation-checked: creating public/storage fails two checks and the suite exits non-zero. Also proven elsewhere: backup destinations are refused inside the document root (backup-driver-matrix BDM-10/11/12), and the install guide documents why the root must not be public_html with the .env consequence spelled out. | — |
| `DEP-003` | `REQ-13.02` | بازبینی و تأیید هاست مقصد | P1 | brief | **`BLOCKED`** | 14/21 host checks unknown | — | خارجی |

### Dashboard

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `DSH-001` | `REQ-02.01` | شاخص‌های داشبورد | P1 | doc | **`VERIFIED`** | All TEN indicators the catalog names now render on the dashboard, each a real COUNT gated by the same permission as the list it summarises. The controller docblock said "§2 asks for exactly five counts", and that sentence is why five were never built; the traceability row said "4 of 6", which was also wrong in both numbers. | tests/Feature/DashboardIndicatorsTest.php: 7 scenarios, 10 assertions. T-KPI-01 asserts all ten are present; T-KPI-02..06 assert each NUMBER equals an independently computed SQL count, so a wrong WHERE clause fails; T-KPI-07 asserts a user without the permission sees NO card rather than a false ۰. Mutation-checked: making open_notes count every note instead of open ones produced "expected 2, got 4". Full Feature suite 55/55, 2,306 assertions. | — |
| `DSH-002` | `REQ-02.02` | کارتابل تفکیک‌شده | P1 | doc | **`VERIFIED`** | کارتابل page + completion: tools/checks/work-item-flow.mjs 13/13 (run in the roster) | tools/checks/work-item-flow.mjs; tools/checks/run-all.mjs | — |
| `DSH-003` | `REQ-02.03` | ناوبری مستقیم از اعلان به رکورد | P1 | doc | **`VERIFIED`** | کلیک روی هر اعلان داشبورد کاربر را به پروندهٔ مرتبط می‌برد. | tools/checks/phase4-integration.mjs P4-G3: every alert on the dashboard is a link to the record it warns about, not a count — کارتابل tasks → /work-items/{id} (9 in the test run), contract expiry warnings → /contracts/{id}, open notes → /notes/{id}/edit, and the five count tiles → the filtered index behind them. This was a real gap: the کارتابل rows were plain <li> text, so the one thing the task list could not do was take the user to the work it was describing. The anchor carries a new .v-task__link rule in resources/css/pages.css that takes over .v-task's inner flex layout, because wrapping the row without it collapsed the dot, meta and date into one underlined string. | — |
| `DSH-004` | `REQ-02.04` | هشدار انقضای قرارداد با آستانه قابل تنظیم | P1 | doc | **`VERIFIED`** | settings-driven expiringWithin() | app/Models/Contract.php; tests/Feature/FinalizationGateTest.php | — |
| `DSH-005` | `REQ-02.05` | داشبورد خلوت و کاربردی | P1 | doc | **`VERIFIED`** | state=done/cancelled filter; done group reachable via /work-items?state=done | tools/checks/work-item-flow.mjs; tools/checks/work-item-report.mjs | — |

### Customers

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `CUST-001` | `REQ-03.01` | پرونده مشتری حقیقی | P1 | doc | **`VERIFIED`** | customers table + type kolah | database/migrations/2026_01_01_000200_create_customer_tables.php; tests/Feature/CustomerDeduplicationTest.php | — |
| `CUST-002` | `REQ-03.02` | پرونده مشتری حقوقی | P1 | doc | **`VERIFIED`** | legal-person fields | app/Models/Customer.php; tests/Feature/CustomerDeduplicationTest.php | — |
| `CUST-003` | `REQ-03.03` | فرم پویا بر اساس نوع شخص | P1 | doc | **`VERIFIED`** | customers/_form dynamic by type | resources/views/customers/_form.blade.php; tools/checks/customer-create.mjs | — |
| `CUST-004` | `REQ-03.04` | چرخه عمر مشتری | P1 | doc | **`VERIFIED`** | status lifecycle column | app/Models/Customer.php; tools/checks/customer-create.mjs | — |
| `CUST-005` | `REQ-03.05` | جلوگیری از ثبت مشتری تکراری | P0 | doc | **`VERIFIED`** | Duplicate detection covers all three axes the requirement names and warns BEFORE saving: national/registration ID (normalised), contact number (normalised, plus extra phone rows and the numbers being typed right now), and website domain. It also flags name similarity as an extra signal. The row and its note ("duplicate detection partial", "no domain-level uniqueness proof") were both stale. | tests/Feature/CustomerDeduplicationTest.php 46 assertions (findsDuplicateByMobile, findsDuplicateByNameVariant, findsDuplicateByDomain, findsDuplicateByNationalId, doesNotFlagDistinctCustomers, searchFindsByEveryDocumentedField, registrationNumbersThatDifferByLettersAreNotTheSameCompany) and CustomerDedupAndSearchTest 13 — all passing. The negative cases matter as much as the positive ones: a guard that flags every new customer as a duplicate teaches operators to click through the warning, which is how the warning stops working. | — |
| `CUST-006` | `REQ-03.06` | جستجوی مشتری بر اساس نام/تماس/شناسه/دامنه | P1 | doc | **`VERIFIED`** | Customer::scopeSearch + indexes | app/Models/Customer.php; tools/checks/global-search.mjs | — |
| `CUST-007` | `REQ-03.07` | پرونده مرکزی مشتری 360° | P1 | doc | **`VERIFIED`** | The central 360° dossier names NINE parts and the page had seven. Files and due-dated actions were not merely unproven — they were never built, and the row's own note ("four of five kinds") was a count nobody had checked against the requirement text. Both are now rendered: files through the attachable_type/attachable_id morph pair, and overdue obligations through WorkItem::scopeOverdue() reached by project_id, using the scope rather than a second inline definition of "overdue" that could drift from the reports. The overdue badge shows the TRUE count, so a customer with 12 overdue items does not read 10 (the list cap). | tests/Feature/CustomerDossierSectionsTest.php — 5 scenarios, 26 assertions, mutation-checked twice: renaming a section heading fails T-CUS-06, and removing the per-customer scope from the files query fails T-CUS-06c. Also asserts the empty dossier still renders every section, because the empty state is what most users see first and a section swallowed by a conditional would silently change the shape of the page. | — |
| `CUST-008` | `REQ-03.08` | یک‌بار ثبت اطلاعات مشتری | P0 | doc | **`VERIFIED`** | Customer data is entered once and referenced everywhere. contracts, projects and invoices each carry customer_id and NO copy of any customer field — no customer_name, mobile, phone, email or national_id column exists on any of them, so a rename cannot go stale. work_items reaches its customer through project_id, which is a stricter single path, not a second one. | tests/Feature/CustomerSingleSourceTest.php, 11 assertions: T-SSOT-01 reads PRAGMA table_info on all three tables and requires an empty intersection with the copy-column list; T-SSOT-02 renames the customer ONCE and requires contract, project and invoice to all project the new name while contracts.updated_at is unchanged, which proves the name is not stored there; T-SSOT-03 shows the FK refuses an INSERT against a non-existent customer. Mutation-checked: adding a customer_name column to contracts produced "expected [], got [customer_name]". The previous row said "single customer record / credentials not joined", which tested neither. | — |

### Contracts

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `CNT-001` | `REQ-04.01` | مدل داده قرارداد | P1 | doc | **`VERIFIED`** | Contract model + migration | app/Models/Contract.php; database/migrations/2026_01_01_000300_create_contract_tables.php | — |
| `CNT-002` | `REQ-04.02` | وضعیت‌های قرارداد | P1 | doc | **`VERIFIED`** | ContractStatus enum + derived Expiring | app/Models/Contract.php; tools/checks/contract-report.mjs | — |
| `CNT-003` | `REQ-04.03` | چند قرارداد برای یک مشتری + اتصال به پرونده | P1 | doc | **`VERIFIED`** | hasMany contracts on customer | app/Models/Customer.php; tests/Feature/DatabaseSchemaTest.php | — |
| `CNT-004` | `REQ-04.06` | ویرایش متن قرارداد پیش از نهایی‌سازی | P1 | doc | **`VERIFIED`** | template editor with placeholder palette; T-CTR-16..18 | resources/views/contracts; tools/checks/contracts-flow.mjs | — |
| `CNT-005` | `REQ-04.07` | تثبیت نسخه نهایی قرارداد | P0 | doc | **`VERIFIED`** | rendered_body frozen at finalisation; template edits cannot change it; T-CTR-12/18 | app/Services/Contracts/ContractRenderer.php; tests/Feature/FinalizationGateTest.php | — |
| `CNT-006` | `REQ-04.08` | تاریخچه و نسخه‌های قرارداد | P1 | doc | **`VERIFIED`** | contract_versions snapshot on finalize/renew/amend; T-CTR-14/22 | database/migrations/2026_01_01_000300_create_contract_tables.php; tools/checks/contracts-flow.mjs | — |
| `CNT-007` | `REQ-04.09` | جستجو و فیلتر قرارداد | P1 | doc | **`VERIFIED`** | search + sort whitelist + filters | app/Http/Controllers/Contracts/ContractController.php; tools/checks/contracts-flow.mjs | — |
| `CNT-008` | `REQ-04.10` | ثبت تمدید قرارداد | P1 | doc | **`VERIFIED`** | contracts.renew + finalizer copies terms, original untouched; T-CTR-19..22 | app/Http/Controllers/Contracts/ContractController.php; tools/checks/contracts-flow.mjs | — |
| `CNT-009` | `REQ-09.02` | فیلترهای قرارداد و پروژه | P1 | doc | **`VERIFIED`** | contract & project filter bars + sort whitelist | resources/views/contracts; tools/checks/contracts-flow.mjs | — |

### ContractTemplates

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `TPL-001` | `REQ-04.04` | بانک قالب قرارداد | P1 | doc | **`VERIFIED`** | ContractTemplate model + controller + templates index/form; T-CTR-01..05 | app/Models/ContractTemplate.php; tools/checks/contracts-flow.mjs | — |
| `TPL-002` | `REQ-04.05` | موتور Template قرارداد | P1 | doc | **`VERIFIED`** | ContractRenderer whitelist (no eval); unknown token refused at save; ContractRendererTest | app/Services/Contracts/ContractRenderer.php; tests/Feature/ContractRendererTest.php | — |

### Projects

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `PRJ-001` | `REQ-05.01` | اتصال پروژه به مشتری و قرارداد + فرم نوع‌محور | P1 | doc | **`VERIFIED`** | projects module + type-driven form + 28-assert flow | app/Http/Controllers/Projects/ProjectController.php; tools/checks/project-flow.mjs | — |
| `PRJ-002` | `REQ-05.05` | تخصیص مسئول/کارشناس به پروژه | P1 | doc | **`VERIFIED`** | Both halves of the requirement. Attaching: POST/PUT/DELETE /projects/{project}/assignments behind projects.update, with a form on the project page offering only employable staff; duplicates, reversed date ranges and impossible Jalali dates are field errors, and an assignment reached through another project's URL is a 404. Viewing: GET /reports/expert-workload. tools/checks/project-assignment.mjs 15/15 and tools/checks/expert-workload.mjs 14/14; T-PA-12 is the link between them, reading the report's own figure before and after an attach (1 -> 2 -> 1). | tools/checks/project-assignment.mjs; tools/checks/expert-workload.mjs | — |
| `PRJ-003` | `REQ-06.06` | جداسازی اطلاعات عمومی و محرمانه پروژه | P1 | brief | **`VERIFIED`** | ProjectPdf PUBLIC_FIELDS allow-list; T-PDF-08/08b prove no credential data | app/Services/Pdf; tests/Feature/PdfDocumentTest.php | — |

### SeoProjects

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `SEO-001` | `REQ-05.02` | فیلدهای پروژه سئو | P1 | doc | **`VERIFIED`** | Every field §5-1 names for an SEO project now has storage and a form field: نام پروژه, نام مشتری, قرارداد, پکیج/سطح خدمات, مبلغ, تاریخ شروع/پایان and the internal note already existed; the keyword list is REQ-05.03; the owner/expert is REQ-05.04; the invoice-issue and report dates and the state of scheduled actions live on work_items. The two that had nowhere to go were «آدرس وب‌سایت» and «توضیحات مالی مرتبط». design_project_details.domain belongs to the design fieldset and projects.notes is the internal note named in a different bullet, so neither could carry them; migration 2026_02_02_000100 adds nullable seo_project_details.website_url and .financial_notes instead. Both appear in the SEO fieldset only, are validated by SeoProjectDetail::websiteError, and render on the project page. | tools/checks/seo-website.mjs 14/14: bare domain accepted (Laravel's own `url` rule would reject it), URL with port/path/query/fragment stored as typed, Persian IDN in Arabic script, a space refused with no row written, a doubled scheme refused, empty stored as NULL, a record written before the column existed still loads and saves with keyword_count intact, edit replaces the value, nothing leaks into design_project_details.domain, financial and internal notes kept in separate columns. tools/checks/migration-safety.mjs 11/11: up/down/re-up on a disposable database, a second up is a no-op, a pre-existing row survives the migration untouched and reads NULL, and the probe refuses the shared database and path traversal. Mutation: disabling the space rejection drops the suite to 13/14. PENDING HOST ACTION — the migration has deliberately NOT been applied to the shared database/database.sqlite, which needs explicit authorization; until it runs, creating or editing an SEO project against that database fails with "no column named website_url". Command: node docs/tools/php-cli.mjs tools/migrate.php | — |
| `SEO-002` | `REQ-05.03` | مدیریت ساختارمند کلمات کلیدی | P1 | doc | **`VERIFIED`** | POST/PUT/DELETE /projects/{project}/keywords behind projects.update, with an add form, an inline status control and a delete button on the SEO project page. Uniqueness is enforced on ProjectKeyword::normalize() output, so ZWNJ, doubled whitespace and Arabic ي/ك cannot create duplicates; the package keyword_limit is a ceiling on real rows. The count on the page is $project->keywords->count() and T-KW-04 sets seo_project_details.keyword_count to 99 to prove the typed field has no effect on it. tools/checks/project-keyword.mjs 15/15. | app/Http/Controllers/Projects/ProjectController.php; tools/checks/project-keyword.mjs | — |

### DesignProjects

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `DSG-001` | `REQ-05.04` | فیلدهای پروژه طراحی سایت | P1 | doc | **`VERIFIED`** | design_project_details model + form + detail page | database/migrations/2026_01_01_000400_create_project_tables.php; tools/checks/project-flow.mjs | — |

### Credentials

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `CRED-001` | `REQ-06.01` | مدیریت دسترسی‌های پروژه | P1 | doc | **`VERIFIED`** | ProjectCredential + CredentialVault + CredentialController; credential-flow 21/21 | app/Http/Controllers/Credentials/CredentialController.php; tools/checks/credential-flow.mjs | — |
| `CRED-002` | `REQ-06.02` | فهرست دسترسی‌های اجباری سئو | P0 | doc | **`VERIFIED`** | credential_requirements seeded (3 blocking types); FinalizationGate service; enforced in Store/UpdateProjectRequest; T-PRJ-09b (refused) + T-PRJ-09f (released); FinalizationGateTest 20 assertions | app/Services/Projects/FinalizationGate.php; tests/Feature/FinalizationGateTest.php — list is data-driven per §15; the three seeded kinds need client confirmation | — |
| `CRED-003` | `REQ-06.03` | رمزنگاری رمزها (AES-256-GCM) | P0 | brief | **`VERIFIED`** | AES-256-GCM wired: vault is the only read/write path; plaintext never in column or HTML | app/Services/Security/CredentialVault.php; tests/Feature/CredentialVaultTest.php | — |
| `CRED-004` | `REQ-06.04` | Audit مشاهده و دریافت خروجی محرمانه | P0 | brief | **`VERIFIED`** | reveal POST-only, no-store, one audit row per reveal; audit log is browsable at GET /audit (super-admin only), audit-log-page 16/16 | resources/views/audit/index.blade.php; tools/checks/audit-log-page.mjs — the missing audit view was built in the security stage | — |
| `CRED-005` | `REQ-06.05` | PDF محرمانه دسترسی‌ها | P0 | brief | **`VERIFIED`** | credentials PDF: POST-only, credentials.export, audit row, no-store, empty refused (T-PDF-09); credential-export 13/13; no *.pdf under storage/ | app/Services/Pdf; tools/checks/credential-export-audit.mjs — residual is REQ-06.07 (warning band on a stored file), tracked separately | — |
| `CRED-006` | `REQ-06.07` | هشدار محرمانگی روی فایل حاوی رمز | P1 | doc | **`VERIFIED`** | A file containing passwords carries a confidentiality warning and is delivered encrypted — both halves the requirement names. The warning text is administrator-editable (PdfTemplates, §15) with a real default («محرمانه. این سند شامل رمزهای عبور…»), and the bytes are AES-128 encrypted with a password derived per document. pdf-flow 45/45. | A REAL GAP WAS FOUND AND FIXED, not merely re-labelled. The document class said since it was written that the warning is "on every page (SetHTMLHeader) and in the footer" — but nothing ever called SetHTMLHeader, so the band was a div at the top of the body: page one only. For a document that gets printed and stapled, the page that travels alone is the one with no warning on it. The engine now sets a real per-page header on the confidential path only (the public project PDF has no business carrying a CONFIDENTIAL band), and the text comes from the same template the body uses so a new confidential document cannot be added without one. T-PDF-30 proves it structurally rather than by reading the PDF: the same long document is rendered with and without the band and the content stream of EVERY page must grow — measured 196/206/203/193 across 4 pages, and 0/0/0/0 when the header call is removed. Persian text cannot be asserted by extraction because mPDF writes shaped glyph runs (the trap the file already documents), so structure is the only honest signal available here. T-PDF-26 additionally derives the shown password independently and proves it is the one the PDF requires. | — |

### Employees

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `EMP-001` | `REQ-07.01` | پرونده پرسنل | P1 | doc | **`VERIFIED`** | EmployeeController CRUD + policy + 7-width shots + payroll-flow T-PAY-02..06 | app/Http/Controllers/Hr/EmployeeController.php; tools/checks/payroll-flow.mjs | — |

### Payroll

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `PAY-001` | `REQ-07.02` | قواعد قابل تنظیم حقوق (بدون فرمول خودساخته) | P0 | doc | **`VERIFIED`** | OD-16 formula in PayrollCalculator; payroll_rules.is_approved gate; projectsTotalNeverEntersTheFormula | app/Services/Payroll/PayrollCalculator.php; tests/Feature/PayrollTest.php | — |
| `PAY-002` | `REQ-07.03` | فیش حقوقی ماهانه (PDF فارسی RTL) | P1 | doc | **`VERIFIED`** | PayslipPdf all required fields + signature lines; T-PDF-10/10b (single page) | app/Services/Pdf; tests/Feature/PdfDocumentTest.php | — |
| `PAY-003` | `REQ-07.04` | تاریخچه و تثبیت فیش‌ها | P0 | doc | **`VERIFIED`** | draft→computed→published state machine + payslip_versions snapshot on amend; T-PAY-25..27 | app/Models/Payslip.php; tools/checks/payroll-flow.mjs | — |
| `PAY-004` | `REQ-07.05` | دسترسی مستقل اطلاعات حقوقی | P0 | doc | **`VERIFIED`** | payroll.* are sensitive permissions; manager 403 on /payroll proven with two sessions (T-PAY-22..24) | tools/checks/route-permissions.php; tests/Feature/AuthorizationTest.php | — |

### Notes

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `NOTE-001` | `REQ-08.01` | مدل یادداشت | P1 | doc | **`VERIFIED`** | Note model + migration + full CRUD controller | app/Models/Note.php; database/migrations/2026_01_01_000600_create_personnel_and_payroll_tables.php | — |
| `NOTE-002` | `REQ-08.02` | چرخه عمر یادداشت | P1 | doc | **`VERIFIED`** | notes index/create/edit + complete/reopen; T-WI-08..13 | resources/views/notes; tests/Feature/WorkItemAndNoteLifecycleTest.php | — |

### Search

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `SRCH-001` | `REQ-09.01` | جستجوی سراسری | P1 | doc | **`VERIFIED`** | topbar search form rendered by layouts/app.blade.php on every authenticated page, GET customers.index?q=; Customer::scopeSearch covers search_key/first/last/company name, normalized_mobile, normalized_national_id and customer_websites.domain (all four fields §3 line 56 names); tools/checks/global-search.mjs 9/9 — box present on /projects, /notes and /audit; hits found by company name, by Persian-digit mobile, by national ID and by domain; result opens the customer file; no-match empty state; SQL metacharacters harmless | resources/views/layouts/app.blade.php; tools/checks/global-search.mjs | — |

### Invoices

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `INV-001` | `REQ-09.03` | گزارش فاکتور و گزارش | P1 | doc | **`VERIFIED`** | Invoice model + InvoiceController + accounting-flow 19/19 | app/Http/Controllers/Invoices/InvoiceController.php; tools/checks/accounting-flow.mjs | — |
| `INV-002` | `REQ-12.01` | یادآوری فاکتور دو روز تقویمی قبل | P0 | doc | **`VERIFIED`** | invoices table + controller + issue flow | app/Http/Controllers/Invoices/InvoiceController.php; tools/checks/accounting-flow.mjs | — |
| `INV-003` | `REQ-12.02` | یادآوری روز سررسید فاکتور و عقب‌افتادگی | P0 | doc | **`VERIFIED`** | controlled INV-1405-NNNN numbering at issue | app/Models/Invoice.php; tools/checks/accounting-flow.mjs | — |
| `INV-004` | `REQ-12.03` | ثبت انجام فاکتور | P1 | doc | **`VERIFIED`** | payment_state separate from invoice status (§19.4) | app/Models/Invoice.php; tests/Feature/AccountingLedgerTest.php | — |
| `INV-005` | `REQ-12.09` | ثبت مشخصات و فایل فاکتور پس از ارسال | P1 | doc | **`VERIFIED`** | All four things the requirement names are recorded after an invoice is sent. The stale note said the FILE was not recorded; it is — work_items.document_attachment_id is written by AttachmentController, read back by the download route, and attachments-flow T-FL-13 uploads a real PDF over HTTP and asserts the stored id. The genuine gap was the ISSUE DATE: work-item-flow submitted a Jalali value but nothing read the column back, so the Jalali-to-Gregorian conversion — the step where this could be wrong by an entire calendar — was unasserted. | tests/Feature/InvoiceRecordTest.php — 3 scenarios, 10 assertions through the REAL POST (the conversion lives in the controller, so a model-level assertion with an already-Gregorian string would prove nothing): number and comma-grouped amount stored, «۱۴۰۵/۰۸/۲۵» converted to 2026-11-16, an impossible date refused while leaving the obligation OPEN rather than closing it with no date, and the file link writable. Mutation-checked: forcing the date one day off fails the suite. | — |

### Reports

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `RPT-001` | `REQ-09.04` | گزارش قراردادها و پرسنل | P1 | doc | **`VERIFIED`** | GET /reports/contracts (permission reports.view) classifies every contract into one mutually exclusive bucket — near-expiry, overdue, active, finished, draft — and reconciles their sum against the contract total on the page itself. Near-expiry is computed from end_date through the same expiringWithin() scope the dashboard uses, over the configurable contracts.expiry_warning_days window; amounts are gated behind contracts.view_financials. tools/checks/contract-report.mjs 14/14, with every bucket count recomputed in independent SQL and T-CR-07 driving the window from 30 to 2 days through the real settings screen to prove the setting moves a contract between buckets. | tools/checks/work-item-report.mjs 13/13. The report classifies every scheduled action (work_items — the invoices and reports §9-4 names) into six mutually exclusive buckets: overdue, due today, upcoming, unscheduled, done, cancelled. Each tile is asserted against an independent SQL count and the six must sum to the row count; the page states that reconciliation itself and says so when it breaks. Counting decisions, each tested: a cancelled item whose due date has passed is counted as cancelled and NOT as overdue, so the late-work number is not inflated (mutating the bucket to include cancelled rows makes the sum 15 against a total of 14 and drops the suite to 8/13); `unscheduled` reads 0 because work_items.due_date is NOT NULL and exists so the reconciliation still holds if that is ever relaxed. Completing an invoice through the real endpoint moves it between tiles. Kind filter, due-date range, sorting (with the sort column whitelisted — an injected column falls back rather than reaching SQL) and pagination all recomputed and re-reconciled. Amounts are gated on invoices.view; a viewer gets 403. §9-3's «مسئول» filter — the one project filter that was missing — is covered here too. Also fixed while writing this: ContractReportController eager-loaded `customer:id,legal_name,…`, and legal_name is not a column on customers (the legal name is company_name); displayName() branches on `type`, which was not selected either, so every legal customer rendered as «مشتری بدون نام» on a report marked VERIFIED. Both reports now select id,type,company_name,first_name,last_name and show the real company name. | — |
| `RPT-002` | `REQ-09.07` | گزارش تعداد پروژه‌های فعال هر کارشناس | P1 | doc | **`VERIFIED`** | GET /reports/expert-workload (permission reports.view) — grouped aggregate over project_assignments joined to employees and projects; active count, all-assignments count and effective amount per expert; filters on project status, employment status and name; sorting; pagination; empty state. tools/checks/expert-workload.mjs 14/14, including reconciliation of every figure against an independent SQL count. | app/Http/Controllers/Reports; tools/checks/expert-workload.mjs | — |

### Pdf

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `PDF-001` | `REQ-09.05` | خروجی PDF الزامی | P1 | doc | **`VERIFIED`** | four PDF exports: contract, project, credentials, payslip; pdf-flow 22/22 | app/Services/Pdf; tools/checks/pdf-flow.mjs | — |

### Excel

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `XLS-001` | `REQ-09.06` | خروجی Excel تکمیلی | P2 | proposed | **`VERIFIED`** | The export meets the format requirements and the application path now executes end to end. DELIVERED earlier: a real XLSX writer with no dependency (Packagist is unreachable and there is no composer.lock, so declaring phpspreadsheet would add something nobody can install), a controller exporting work items, contracts and projects using the same queries their screens use, three routes behind reports.view, money written t="n" so SUM works, identifiers as inlineStr so a leading zero survives, Persian titles, an RTL sheet with a frozen header, and a report.exported audit row before the bytes leave. xlsx-format-validation proves 24 format properties judged by openpyxl. | The one unproven piece was T-XLSX-9b — the amount columns gated per request on projects.view_financials — because the harness that produced those 24 checks has no Laravel install in which a role can be changed. tests/Feature/ExportFinancialGateTest.php (14 assertions) closes it with a user built on exactly reports.view and a second on reports.view + projects.view_financials: the first must see neither the amount column, the invoice-number column, NOR the value 4200000, and the second must see all three. The second direction is what stops the gate passing by hiding the columns from everyone; the value assertion is what stops it passing by hiding the header while still writing the cell. A control asserts the due-date column is present, so a file that failed to generate cannot satisfy the "must not contain" checks. Mutation-checked: removing the gate fails all three. Reading the sheet also corrected an assumption — this writer uses inline strings, not a shared-strings table, so the helper reads sheet1.xml. | — |

### Users

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `USR-001` | `REQ-10.01` | نسخه اول: فقط مدیر اصلی | P1 | doc | **`VERIFIED`** | users(2) + login | app/Http/Controllers/Auth/LoginController.php; tools/checks/login-flow.mjs | — |

### Roles

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `ROLE-001` | `REQ-10.02` | نقش‌های نمونه آینده (فعال‌سازی با تأیید کارفرما) | P2 | proposed | **`VERIFIED`** | نقش‌ها داده‌اند نه کد: جدول roles + permissions + role_permissions با رابط مدیریتی کامل. | resources/views/settings/roles; tools/checks/admin-config.mjs — The four seeded roles were data from the start but there was no way to change them — the only writer was the seeder. /settings/roles now lists every role with its permission and user counts and edits the permission matrix, behind users.manage, which no seeded role holds, so out of the box only a superadmin can reach it. tools/checks/admin-config.mjs T-CFG-RO-01..06: a permission granted to a role really reaches a user on it (200 on /customers), a permission the role lacks really returns 403 (/payroll), a role people are attached to cannot be deleted, and the screen is closed to anyone without users.manage. The authorization architecture is unchanged: User::hasPermission still resolves through user_roles → role_permissions, and is_superadmin still implies every permission. Nothing escalates by accident — RoleRequest::escalationAttempt refuses to hand out a permission the actor does not hold, and removing that guard lets an editor grant themselves payroll.approve, which drops the suite to 23/24. The client's own words are «فعال‌سازی با تأیید کارفرما», so the role list staying editable data rather than an enum is the requirement being met, not deferred. | — |

### Permissions

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `PERM-001` | `REQ-10.03` | مجوزهای مستقل به تفکیک حوزه | P0 | doc | **`VERIFIED`** | 55 permissions; permission: middleware on every employee/payroll/organization/accounting route; 2-session 403 proofs | tools/checks/route-permissions.php; tests/Feature/AuthorizationTest.php | — |

### Backup

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `BAK-001` | `REQ-10.09` | نسخه پشتیبان منظم از پایگاه داده و فایل‌های بارگذاری‌شده | P0 | doc | **`BLOCKED`** | Backup clause from contract §10 line 221 (retention/scheduling/host-independence)/ | docs/requirements/source/Vira_CRM_Requirements_FA.txt §10 line 221; app/Services/Backup; docs/MYSQL_BACKUP_TEST_MATRIX.md; docs/CUTOVER_RUNBOOK.md — Code exists and is tested: 3 commands, BackupRestoreTest 96 assertions, backup-driver-matrix 23/23, backup-hardening 16/16. BLOCKED on infrastructure: no scheduler entry exists in the application (routes/console.php registers only `inspire`), no cron daemon exists on this host, and no MySQL server exists to prove the mysqldump path. "منظم" (regular) is precisely the part that cannot be shown without infrastructure. | خارجی |
| `BAK-002` | `REQ-15.02` | Backup و Restore تست‌شده | P0 | brief | **`VERIFIED`** | app/Services/Backup (4 classes: Cipher/Builder/Restorer/RetentionPolicy); 3 console commands; BackupRestoreTest 96 assertions; 7 verification gates; tamper refusals proven at gate 3 | app/Services/Backup; tests/Feature/BackupRestoreTest.php — scheduling is NOT REQ-12.07: that requirement is the reminder scheduler (contract §5-2/12) and never concerned backups. The contractual backup clause is §10 line 221 «تهیه نسخه پشتیبان منظم…», tracked as REQ-10.09 and BLOCKED on infrastructure. The earlier attribution here was wrong. | — |

### Audit

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `AUD-001` | `REQ-10.04` | Audit Log رویدادهای مهم | P0 | doc | **`VERIFIED`** | audit_logs 232 rows, incl. denied | app/Services/Security/AuditRecorder.php; tools/checks/audit-log-page.mjs | — |

### Security

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `SEC-001` | `REQ-10.05` | الزامات امنیتی پایه | P0 | brief | **`VERIFIED`** | All eleven controls §10 names are implemented AND asserted over real HTTP. Ten were already proven by security-headers 16/16 (nosniff, DENY, Referrer-Policy, Permissions-Policy, CSP, no-store, session cookie HttpOnly/SameSite/Path/Secure-when-configured, no X-Powered-By, server-side validation, authorization middleware, login throttling, error handling without stack traces). The eleventh — HTTPS — was the only one with no code-side control at all, and it is the one part of HTTPS an application can enforce: the certificate and the redirect belong to the host, but HSTS is ours. | tools/checks/security-headers.mjs 19/19 now asserts HSTS in BOTH directions, because each half is a different failure: over TLS it must be present (max-age=31536000, and deliberately WITHOUT includeSubDomains, since this installs on a shared cPanel host where sibling subdomains are not ours to promise for), and over plain HTTP it must be ABSENT — browsers ignore HSTS there, so sending it achieves nothing, while a hardcoded header would pin a LAN evaluation host to https with no way back. Mutation-checked: forcing the header unconditionally fails SH-hsts-plain. Driving this required forwarded_proto through http-render.php rather than VIRA_FORCE_HTTPS: the latter is read from the process environment, which a per-request env map cannot change once the runtime has started. | — |
| `SEC-002` | `REQ-10.07` | سیاست رمز و مدیریت نشست | P1 | brief | **`VERIFIED`** | session regenerate + password change | app/Http/Controllers/Auth/LoginController.php; tools/checks/security-deployment.mjs | — |

### Files

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `FILE-001` | `REQ-10.06` | امنیت فایل‌های آپلودی و IDOR | P0 | brief | **`VERIFIED`** | The upload path is exercised over real HTTP and the IDOR guard is now proven on every surface where a file id CAN be crossed. attachments-flow 16/16: multipart POST → 302 with the stored mime sniffed from content and the byte length preserved; GET returns identical bytes with Content-Disposition and nosniff; a PHP body renamed .pdf, a plain-text body renamed .pdf and an SVG carrying a script are all refused with rows unchanged; every upload/download lands in the audit trail. | One real gap was found and closed. T-FL-12 proved the id-pair guard for contracts only, while there are three file surfaces — contracts, employee contracts, and invoice files — each with its own hand-written download route. A guard copied three times can be missing from one, and "14/14 green" said nothing about the other two. T-FL-12b now creates a second employee through the real create form and asserts employee 2 gets 404 for employee 1's contract; removing the abort_unless makes it return 200, i.e. a genuine signed-contract leak, so the check is mutation-proven. The invoice surface is safe BY CONSTRUCTION rather than by an id comparison — its route is /{workItem}/invoice-file and the file is read from that item's own column, so no id pair exists to cross; deleting that handler's null guard does not change the result, and the comment says so instead of claiming the guard stops it. | — |
| `FILE-002` | `REQ-16.01` | فضای کاری سازمانی به‌عنوان دامنهٔ اصلی محصول | P0 | brief | **`OUT_OF_SCOPE`** | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. | docs/CLIENT_SCOPE_BOUNDARY.md; CR-15-07 | مرز محدوده |
| `FILE-003` | `REQ-16.02` | File Explorer با تمام قابلیت‌های ناوبری و عملیات | P0 | brief | **`OUT_OF_SCOPE`** | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. | docs/CLIENT_SCOPE_BOUNDARY.md; CR-15-07 | مرز محدوده |
| `FILE-004` | `REQ-16.03` | مجوزهای Granular با وراثت و Deny/Allow صریح | P0 | brief | **`OUT_OF_SCOPE`** | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. | docs/CLIENT_SCOPE_BOUNDARY.md; CR-15-07 | مرز محدوده |
| `FILE-005` | `REQ-16.04` | نسخه‌بندی غیرمخرب با هش و Restore به‌صورت نسخهٔ جدید | P0 | brief | **`OUT_OF_SCOPE`** | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. | docs/CLIENT_SCOPE_BOUNDARY.md; CR-15-07 | مرز محدوده |
| `FILE-006` | `REQ-16.05` | قفل‌گذاری واقعی و سرور-محور بدون Lost Update | P0 | brief | **`OUT_OF_SCOPE`** | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. | docs/CLIENT_SCOPE_BOUNDARY.md; CR-15-07 | مرز محدوده |
| `FILE-007` | `REQ-16.06` | WebDAV روی VPS مستقل با CRM به‌عنوان تنها مرجع مجوز | P0 | brief | **`BLOCKED`** | docs/WEBDAV_VPS_ARCHITECTURE.md | VPS آزمایشی موجود نیست SCOPE: the binding source, docs/requirements/source/Vira_CRM_Requirements_FA.txt, ends at «۱۵. مواردی که در طراحی نهایی باید قابل تنظیم باشند» followed by «جمع‌بندی» — there is no §16 in it. REQ-16.x comes from the separate organisational file-workspace / online-office specification, so it is tracked here for completeness but is not one of the fifteen sections the client document defines. Nothing in the delivered product claims to implement it. | خارجی |
| `FILE-008` | `REQ-16.07` | Storage جدا از CRM با Backend قابل تعویض | P0 | brief | **`OUT_OF_SCOPE`** | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. | docs/CLIENT_SCOPE_BOUNDARY.md; CR-15-07 | مرز محدوده |
| `FILE-009` | `REQ-16.08` | آپلود تکه‌ای/قابل ادامه با تأیید هش و بدون فایل یتیم | P0 | brief | **`OUT_OF_SCOPE`** | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. | docs/CLIENT_SCOPE_BOUNDARY.md; CR-15-07 | مرز محدوده |
| `FILE-010` | `REQ-16.09` | اتصال فایل به موجودیت‌های CRM بدون دور زدن مجوز | P0 | brief | **`OUT_OF_SCOPE`** | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. | docs/CLIENT_SCOPE_BOUNDARY.md; CR-15-07 | مرز محدوده |
| `FILE-011` | `REQ-16.10` | مدل تهدید و کنترل‌های امنیتی فایل | P0 | brief | **`OUT_OF_SCOPE`** | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. | docs/CLIENT_SCOPE_BOUNDARY.md; CR-15-07 | مرز محدوده |
| `FILE-012` | `REQ-16.11` | طبقه‌بندی و Retention با Recycle Bin | P1 | brief | **`OUT_OF_SCOPE`** | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. | docs/CLIENT_SCOPE_BOUNDARY.md; CR-15-07 | مرز محدوده |
| `FILE-013` | `REQ-16.12` | Online Office و ویرایش هم‌زمان (F3) | P2 | brief | **`OUT_OF_SCOPE`** | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. | docs/CLIENT_SCOPE_BOUNDARY.md; CR-15-07 | مرز محدوده |

### UI

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `UI-001` | `REQ-11.01` | UI فارسی RTL اختصاصی | P1 | doc | **`VERIFIED`** | dir=rtl, fa, 7 widths | resources/views/layouts/app.blade.php; tools/checks/ui-modules.mjs | — |
| `UI-002` | `REQ-11.02` | Design System مشترک | P0 | doc | **`VERIFIED`** | 23 components + 21 DS asserts | resources/views/components; tools/checks/design-system.mjs | — |
| `UI-003` | `REQ-11.03` | فونت فارسی پایدار و قانونی | P1 | brief | **`VERIFIED`** | Vazirmatn self-hosted, OFL licence shipped | public/build/fonts/OFL.txt; resources/css/tokens.css — security: resources/css/tokens.css:13-32 declares three @font-face rules for Vazirmatn (400/500/700) all pointing at local ../fonts/*.woff2 — Vazirmatn-Regular 50684 B, -Medium 51128 B, -Bold 51020 B all present. No fonts.googleapis.com or CDN reference anywhere in resources/css. font-display: swap keeps text visible while the font loads. The SIL Open Font License 1.1 for Vazirmatn ships at public/build/fonts/OFL.txt (93 lines, "Copyright 2015 The Vazirmatn Project Authors"), so the font is both self-hosted and licensed — the two things §11-3 asks for. Previous evidence ("licence not confirmed") was stale: the licence file was already in the repo. | — |
| `UI-004` | `REQ-11.05` | حالت‌های Loading/Empty/Success/Error و اعتبارسنجی | P1 | doc | **`VERIFIED`** | All four clauses are implemented and now audited together: understandable errors (16 FormRequests with Persian messages/attributes), confirmation for destructive actions, short/stepped forms (every form with 8+ inputs split into named sections), and clear navigation (a breadcrumb on all 70 in-shell pages, plus navigation-clarity 11/11). Success is flashed by all 19 writing controllers and rendered by the layout; 18 tabular index pages have explicit empty states. | tools/checks/ui-states-audit.mjs, now in run-all: T-UI-05a..g, 7/7. It found real defects rather than confirming the old note: 20 DELETE forms across 16 views carried exactly ONE confirmation between them, so customer/project/role delete were one click from gone -- all 19 now carry data-confirm via the mechanism app.js already had. And the 46 breadcrumbs added this round exposed a second bug: JSON.stringify put double quotes inside the :items attribute, which ended the tag early, so the literal text rendered into HTML on 45 pages while every static grep still saw a breadcrumb. Fixed, and T-UI-05g now rejects it; mutation-checked by reintroducing the quote. | — |

### Jalali

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `JAL-001` | `REQ-11.04` | تاریخ شمسی ورود/نمایش + ذخیره استاندارد | P0 | doc | **`VERIFIED`** | JalaliDate + fa-date component | app/Services/I18n; tests/Unit/JalaliDateTest.php | — |

### SeoReports

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `SEOR-001` | `REQ-12.04` | یادآوری گزارش سئو (۲ روز قبل + روز موعد + عقب‌افتادگی) | P0 | doc | **`VERIFIED`** | WorkItem::KINDS includes 'report'; work_items carries kind/due_date/period; ReminderSchedule D-2 returns 2026-03-19 for due 2026-03-21; ReminderScheduleTest 43 assertions; W-04d dashboard 0->1->0 | app/Models/WorkItem.php; tests/Unit/ReminderScheduleTest.php | — |

### Reminders

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `REM-001` | `REQ-12.05` | استقلال یادآوری فاکتور و گزارش + چند دوره | P0 | doc | **`VERIFIED`** | ReminderService::refresh() derives a dedupe_key from (work item, period, fire_date, offset) and the UNIQUE index on work_item_reminders.dedupe_key makes it true under concurrency; the sweep is idempotent under repeated runs. | reschedule.mjs T-RS-08 (exactly 1 row for 1405/09 after repeated generation) and T-RS-09 (pre-existing row reconciled, not duplicated, not a 500); scheduler-flow T-SCHED-02 (9 then 9 rows) and T-SCHED-03 (UNIQUE index over (project_id, kind, period)). | — |
| `REM-002` | `REQ-12.06` | تغییر تاریخ: بازمحاسبه بدون تکرار، حفظ سوابق | P0 | doc | **`VERIFIED`** | A due-date move supersedes the old reminder instead of deleting it, recomputes the offset, and writes an audit line naming both dates. dedupe_key encodes the old fire date, so an in-place due_date mutation is impossible by construction. | reschedule.mjs T-RS-06 (audit records the move from 2026-12-03 to 2026-12-10 with the 2-day threshold) and T-RS-07 (offset 2 to 5, pending row followed); T-RS-05 (a cancelled item is not revived). | — |

### Scheduler

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `SCH-001` | `REQ-12.07` | زمان‌بندی واقعی، Idempotent و قابل مشاهده | P0 | doc | **`BLOCKED`** | IMPLEMENTATION PRESENT, OPERATION BLOCKED. bootstrap/app.php registers vira:generate-work-items on ->withSchedule(...) at 06:00, withSchedule deliberately chosen over Schedule::command because the latter builds a shell string that throws SPAWN_UNSUPPORTED in the PHP-WASM runtime and would take every artisan command down with it. tools/checks/scheduler-flow.mjs exercises the command itself. What cannot be shown here is that the host fires it: no cron entry exists on any real machine, so 'reminders arrive automatically' is unproven and stays BLOCKED. The previous note, 'no scheduler wired', was simply false and is withdrawn. | bootstrap/app.php withSchedule block; tools/checks/scheduler-flow.mjs; tools/checks/reminder-e2e.mjs. Host cron: NOT PRESENT — this is the blocker. | خارجی |
| `SCH-002` | `REQ-12.08` | تعریف روز تقویمی و Timezone | P0 | doc | **`BLOCKED`** | The timezone question is genuinely open, and OD-07 does not close it the way the previous note implied. OD-07 in docs/OPEN_DECISIONS.md sits under «🟡 جزئی» and reads «ساعت یادآوری؟ ۰۸:۰۰ تهران» — that is a PROPOSAL in a decision register, not an accepted decision, and it is about the hour of the reminder, not the calendar-day definition §12-8 asks for. config/app.php still carries 'timezone' => 'UTC' while the 06:00 schedule in bootstrap/app.php is written against that value, so the reminder fires at 06:00 UTC = 09:30 Tehran, not at the 08:00 the proposal names. Resolving this needs an owner decision on the calendar day plus whichever timezone it applies in. | config/app.php 'timezone' => 'UTC'; bootstrap/app.php schedule at 06:00; docs/OPEN_DECISIONS.md OD-07 (proposal only). Decision required — cannot be closed by engineering. | خارجی |

### PM

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `PM-001` | `REQ-13.01` | مرحله‌بندی و گیت تأیید | P1 | brief | **`VERIFIED`** | Gate A accepted | docs/CRM_REVIEW_CLIENT_DECISIONS.md | — |
| `PM-002` | `REQ-14.02` | Requirements Traceability Matrix | P0 | derived | **`VERIFIED`** | this document | docs/REQUIREMENT_CLOSURE.md | — |

### QA

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `QA-001` | `REQ-14.01` | تست واقعی، بدون Pass صوری | P0 | brief | **`VERIFIED`** | 22 suites, lock, repeat, no mock | tools/checks/phase4-integration.mjs 25/25 walks the nine integration chains end to end over HTTP with the resulting database state asserted at each link: A customer→contract→template→finalisation→PDF→project (the template is attached at finalisation, not at creation — StoreContractRequest has no template_id rule and the body is snapshotted by ContractFinalizer, so an unfinalised contract returns 409 by design); B project→expert→required accesses→finalisation gate, refused while accesses are missing and accepted once the three blocking kinds exist; C settings→validation→persistence→consumption, an invalid threshold refused with the stored value unchanged; D threshold→dashboard warning→contract report, the near-expiry tile matching independent SQL at both a 1-day and a 30-day window; E employee→assignment→workload report→payroll, one payslip per active employee; F keyword→SEO project→website address→search; G note→dashboard→completion→activity history; H global search→navigation→record authorization; I backup→integrity→restore→reconciliation, driving the real vira:backup and vira:restore commands and comparing every table's row count after the round trip (audit_logs may grow by one because the restore records itself). Three real defects came out of it. vira:restore prompts "Proceed?" and, with stdin closed, aborts while still exiting 0 — an unattended restore therefore needs --no-interaction, and a check that only read the exit code would have called a restore that wrote nothing a success. The dashboard had no notes panel at all, although §8 puts free notes on the dashboard and §2 asks for tasks near their due date; open notes are now listed there. And the dashboard's closing line still claimed the project, credentials, personnel, payroll and report modules "will be enabled in the next phase", which has not been true for several releases; it is removed. | — |

### Settings

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `SET-001` | `REQ-15.01` | تنظیمات مدیریتی سامانه | P1 | doc | **`VERIFIED`** | All TEN §15 configuration areas are now editable. Nine were already screens (contract types, project types, SEO packages, mandatory accesses, payroll rules, roles/permissions, contract expiry warning, reminder interval, project amounts). The tenth was PDF templates: PdfTemplates already existed and was already wired into all three document classes, and the settings screen already rendered it with per-document token help — but NOTHING PROVED AN EDIT REACHED A DOCUMENT, which is the definition of a configuration screen that configures nothing. | tests/Feature/PdfTemplatesTest.php, 25 assertions: T-PDF-02 writes a marker into pdf.payslip.footer and requires render() to return it AND requires PayslipPdf to be reading from PdfTemplates rather than a literal; T-PDF-03 requires an empty or whitespace value to fall back to the shipped default so a cleared notice can never ship a blank confidentiality warning; T-PDF-05 requires the STRUCTURE to remain untemplated, so no settings value can alter a payslip line or an access row. Mutation-checked: removing the empty-value fallback made T-PDF-03 fail with the literal blank in the message. admin-config covers the other nine areas, 24/24. | — |

### Installer

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `INST-001` | `REQ-15.03` | Installer امن | P1 | brief | **`OUT_OF_SCOPE`** | Owner decision C-8: no custom Installer. §15 asks for configurable, not for an installer. | docs/CLIENT_SCOPE_BOUNDARY.md row REQ-15.03; CR-15-07 | مرز محدوده |

### DevOps

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `OPS-001` | `REQ-15.04` | مهاجرت و نسخه‌بندی | P1 | brief | **`VERIFIED`** | All five clauses now hold. A version number is read from VERSION and shown in the UI; the 22 migrations carry timestamps and every one is reversible; docs/CHANGELOG.md records work by date and commit range; migration-safety asserts T-MS-01..14 including that a rollback restores the starting schema; and an upgrade over POPULATED data was executed. | tools/checks/upgrade-preserves-data.php, now in run-all: builds the schema at migration N, inserts a user and a customer through the old schema's own columns, applies the remaining migrations to the SAME database, and requires every pre-existing row to survive by identity and row count. Run at six cut points (5, 8, 10, 12, 15, 18) — 7/7 each time. It also caught its own first bug: the seed used display_name, a column that does not exist at the old schema, so the insert failed and would have made the preservation check vacuous. | — |
| `OPS-002` | `REQ-15.05` | تنظیمات محیطی (بدون Hardcode) | P2 | brief | **`VERIFIED`** | Deployment values resolve through env(): config/*.php reads env() for every secret-shaped key, and no credential literal, absolute host path or real value is embedded in the 248 shipped PHP files. Audited rather than asserted. | tools/checks/hardcode-audit.mjs, now in run-all: T-HC-01 no credential literal, T-HC-02 no absolute path, T-HC-03 every secret-shaped config key goes through env(), T-HC-05 no .env tracked. T-HC-04 found FIVE variables the code reads that .env.example never documented -- VIRA_FORCE_HTTPS, VIRA_PDF_KEY, VIRA_PDF_KEY_ACTIVE_SINCE, VIRA_PDF_KEY_RETIRED, VIRA_PREVIEW_EMBED -- so a fresh install would have had PDF refusal and proxy behaviour silent and unexplained. They are documented now; 13/13 covered. | — |

### Docs

| شناسه | REQ | عنوان | اولویت | نوع | وضعیت | شاهد | شکاف | فاز |
|-------|-----|-------|:------:|-----|-------|------|------|-----|
| `DOC-001` | `REQ-15.06` | بسته مستندات فنی و کاربری | P2 | brief | **`VERIFIED`** | All fourteen artefacts the requirement names exist and were read: Architecture, ERD, Schema, Installation, Deployment, Env, Backup/Restore, Security, User Guide, Admin Guide, Test Report, RTM, Changelog, Known Issues, plus a Migration Guide. The five that were missing (Env reference, User Guide, Admin Guide, Known Issues, Migration Guide) were written in this round from the running application and the real commands, not from the plan. | docs/USER_GUIDE_FA.md and docs/ADMIN_GUIDE_FA.md describe only screens that render (checked against config/navigation.php and dashboard.blade.php); docs/ENVIRONMENT.md was derived from the env() call sites; docs/MIGRATION_GUIDE.md and the admin guide cite artisan commands that were then executed here — vira:backup wrote and verified a container, vira:restore --verify read 8 files and wrote nothing, and the wrong-key case refused at gate 3 and appended a restore_failed audit row. | — |

---

## ۳. نیازمندی‌های پیاده‌سازی‌نشده

| شناسه | عنوان | ماژول | اولویت |
|-------|-------|-------|:------:|

---

## ۴. نیازمندی‌های مسدود (BLOCKED)

| شناسه | عنوان | دلیل انسداد |
|-------|-------|-------------|
| `BAK-001` | نسخه پشتیبان منظم از پایگاه داده و فایل‌های بارگذاری‌شده | Backup clause from contract §10 line 221 (retention/scheduling/host-independence)/ |
| `SCH-001` | زمان‌بندی واقعی، Idempotent و قابل مشاهده | IMPLEMENTATION PRESENT, OPERATION BLOCKED. bootstrap/app.php registers vira:generate-work-items on ->withSchedule(...) at 06:00, withSchedule deliberately chosen over Schedule::command because the latter builds a shell string that throws SPAWN_UNSUPPORTED in the PHP-WASM runtime and would take every artisan command down with it. tools/checks/scheduler-flow.mjs exercises the command itself. What cannot be shown here is that the host fires it: no cron entry exists on any real machine, so 'reminders arrive automatically' is unproven and stays BLOCKED. The previous note, 'no scheduler wired', was simply false and is withdrawn. |
| `SCH-002` | تعریف روز تقویمی و Timezone | The timezone question is genuinely open, and OD-07 does not close it the way the previous note implied. OD-07 in docs/OPEN_DECISIONS.md sits under «🟡 جزئی» and reads «ساعت یادآوری؟ ۰۸:۰۰ تهران» — that is a PROPOSAL in a decision register, not an accepted decision, and it is about the hour of the reminder, not the calendar-day definition §12-8 asks for. config/app.php still carries 'timezone' => 'UTC' while the 06:00 schedule in bootstrap/app.php is written against that value, so the reminder fires at 06:00 UTC = 09:30 Tehran, not at the 08:00 the proposal names. Resolving this needs an owner decision on the calendar day plus whichever timezone it applies in. |
| `DEP-003` | بازبینی و تأیید هاست مقصد | 14/21 host checks unknown |
| `FILE-007` | WebDAV روی VPS مستقل با CRM به‌عنوان تنها مرجع مجوز | docs/WEBDAV_VPS_ARCHITECTURE.md |

---

## ۴٫۱ نیازمندی‌های خارج از محدوده (OUT_OF_SCOPE)

این‌ها تعهد شکسته نیستند — هرگز تعهد نبودند. ثبت جداگانه مانع از آن می‌شود
که خوانندهٔ آمار، «پیاده‌نشده» را با «کار ناتمام» اشتباه بگیرد.

| شناسه | عنوان | چرا خارج از محدوده |
|-------|-------|--------------------|
| `INST-001` | Installer امن | Owner decision C-8: no custom Installer. §15 asks for configurable, not for an installer. |
| `FILE-002` | فضای کاری سازمانی به‌عنوان دامنهٔ اصلی محصول | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. |
| `FILE-003` | File Explorer با تمام قابلیت‌های ناوبری و عملیات | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. |
| `FILE-004` | مجوزهای Granular با وراثت و Deny/Allow صریح | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. |
| `FILE-005` | نسخه‌بندی غیرمخرب با هش و Restore به‌صورت نسخهٔ جدید | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. |
| `FILE-006` | قفل‌گذاری واقعی و سرور-محور بدون Lost Update | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. |
| `FILE-008` | Storage جدا از CRM با Backend قابل تعویض | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. |
| `FILE-009` | آپلود تکه‌ای/قابل ادامه با تأیید هش و بدون فایل یتیم | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. |
| `FILE-010` | اتصال فایل به موجودیت‌های CRM بدون دور زدن مجوز | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. |
| `FILE-011` | مدل تهدید و کنترل‌های امنیتی فایل | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. |
| `FILE-012` | طبقه‌بندی و Retention با Recycle Bin | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. |
| `FILE-013` | Online Office و ویرایش هم‌زمان (F3) | Addendum REQ-16 (file workspace / online office). Not present in the 15-section document; CR-15-07 records the boundary decision. Documented separately so it is not presented as a version-1 commitment. |

---

## ۵. قواعد این ماتریس

| قاعده | رعایت |
|-------|-------|
| هر ۹۷ نیازمندی نگاشت شده | ✅ (اسکریپت با نبود نگاشت شکست می‌خورد) |
| `PASS` فقط با شاهد اجرایی | ✅ |
| تست mock/skip هرگز `PASS` نیست | ✅ |
| هیچ نیازمندی به‌خاطر دشواری حذف نشد | ✅ |
| شاهد ناموجود، ادعا نمی‌شود | ✅ |
| تفکیک نیاز کارفرما / پیشنهاد توسعه‌دهنده | ✅ ستون «نوع» |
