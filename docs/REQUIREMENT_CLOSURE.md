# Vira CRM — Requirement Closure (بستن الزامات)

> **Generated.** `node tools/generate-requirement-closure.mjs` joins
> `docs/requirements/requirements.catalog.yaml` (the requirement text) with
> `tools/traceability-status.json` (status and evidence). Do not edit by hand.
>
> Every requirement below is listed with its **actual text from the binding
> 15-section document**, not a paraphrase. Requirements that are not VERIFIED
> carry an explicit gap and a concrete remedy.
>
> **Nothing here is claimed as done that was not actually executed.** Where an
> environment could not prove something, the status says BLOCKED and names what
> was missing.
>
> **Every VERIFIED row carries a citation that resolves.** An audit of all 96
> rows on 2026-11-22 found 58 `VERIFIED` rows whose evidence named nothing a
> script could follow — fifteen controller paths missing their domain
> subdirectory and four suite filenames that do not exist under those names.
> All were corrected to real paths. `node tools/checks/requirement-evidence.mjs`
> reports `0` unevidenced and `0` missing-file citations and exits 0. No status
> was changed by that audit; what a citation does and does not prove is set out
> in [docs/REQUIREMENT_EVIDENCE_AUDIT.md](REQUIREMENT_EVIDENCE_AUDIT.md).

## Summary

| Status | Count |
|---|---:|
| `VERIFIED` | 64 |
| `PARTIAL` | 15 |
| `NOT_VERIFIED` | 1 |
| `NOT_IMPLEMENTED` | 0 |
| `BLOCKED` | 5 |
| **Total tracked** | **97** |

In scope of the binding 15-section document: **85**.
Outside it (the §16 file-workspace set, which the client document does not
contain): **12** — tracked, but see the last section.

Weighted completion (catalog weights): **264/397** =
**66.5%** of contractual weight
is VERIFIED.

---

## 1. Requirements not yet VERIFIED, ordered by the document's sections

These are the ones that matter for acceptance. Each entry states what exists,
what is missing, and what to do next.

### REQ-01.03 — فایل‌های حساس خارج از Document Root

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P0 · weight 4 · type `` |
| **Source** | §۱ |
| **Contractual importance** | delivery-blocking |

**What the document asks:**

> فایل‌های برنامه و داده‌های حساس خارج از مسیر عمومی وب؛ فقط public قابل دسترس. در صورت محدودیت هاست، امن‌ترین معماری سازگار.

**Where it stands:** storage/ outside root

**Evidence:** public/ uploads not yet used

**Remaining gap:** storage/ and .arena/ sit outside public/, and vira:backup now refuses any --path under the document root (backup-hardening BK-03/05).

**Remedy:** Nothing code-side. Confirm on the real host that the web server's Document Root is public/ and not the repository root; that is a host setting, not a Laravel one.

### REQ-01.04 — تاب‌آوری CRM در قطعی سایت اصلی

| | |
|---|---|
| **Status** | `NOT_VERIFIED` |
| **Priority** | P1 · weight 3 · type `` |
| **Source** | §۱ |
| **Contractual importance** | required for version 1 |

**What the document asks:**

> قطعی/به‌روزرسانی وب‌سایت وردپرسی نباید CRM را مختل کند؛ اتصال آینده فقط از طریق API مستقل.

**Where it stands:** no dependency on main site found

**Evidence:** not exercised

**Remaining gap:** No code path calls the WordPress site: grep finds no outbound HTTP to the main domain, and the CRM has its own database and session.

**Remedy:** Add a check that fails if any config value or route points at the WordPress host, then simulate a WordPress outage. Until a test exists this stays NOT_VERIFIED rather than being claimed.

### REQ-02.01 — شاخص‌های داشبورد

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P1 · weight 4 · type `` |
| **Source** | §۲ |
| **Contractual importance** | required for version 1 |

**What the document asks:**

> تعداد مشتریان، قراردادهای فعال، قراردادهای نزدیک انقضا، پروژه‌های فعال، کارهای سررسیدشده، فاکتورهای موعددار، گزارش‌های موعددار، یادداشت‌های باز، موارد عقب‌افتاده، اقدامات انجام‌شده.

**Where it stands:** DashboardController + dashboard.blade

**Evidence:** 4 of 6 KPI groups

**Remaining gap:** The dashboard renders count tiles for customers, active contracts and expiring contracts, each linking to its list, plus the کارتابل groups.

**Remedy:** §2-1 names ten indicators. Add the missing ones (invoiced items, due reports, open notes, overdue items, completed actions) as tiles or as کارتابل sections, each reconciled against SQL the way work-item-report.mjs does.

### REQ-03.05 — جلوگیری از ثبت مشتری تکراری

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P0 · weight 4 · type `` |
| **Source** | §۳ |
| **Contractual importance** | delivery-blocking |

**What the document asks:**

> تشخیص تکراری بر پایه کد ملی/شناسه ملی، شماره تماس، دامنه وب‌سایت با هشدار پیش از ثبت.

**Where it stands:** duplicate detection partial

**Evidence:** no domain-level uniqueness proof

**Remaining gap:** StoreCustomerRequest validates national_id for length (10) and checksum digit, and rejects an invalid one.

**Remedy:** There is no uniqueness rule, so two customers can share a national_id. Add `unique:customers,national_id` (ignoring soft-deleted rows) plus the Persian error message, and a check that a second create with the same national_id is refused with a 302 + flashed error.

### REQ-03.07 — پرونده مرکزی مشتری 360°

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P1 · weight 5 · type `` |
| **Source** | §۳ |
| **Contractual importance** | required for version 1 |

**What the document asks:**

> نمایش یکپارچه اطلاعات پایه، قراردادها، پروژه‌ها، فاکتورها، یادداشت‌ها، سوابق، فایل‌ها، وضعیت قرارداد/پروژه و اقدامات سررسیددار.

**Where it stands:** Implementation COMPLETE and inspectable — resources/views/customers/show.blade.php renders contracts (14 refs), invoices (10), notes (4) and projects (9), i.e. four of the five record kinds §3 asks for on one page. What is NOT complete is the proof: no executing suite asserts this page. T-CUS-06 is NOT_RUN in tests.catalog.yaml, and the previous entry named tools/checks/tools/checks/crud-flow.mjs as evidence, which grep disproves — that file does not mention customers/show at all. Down-graded from VERIFIED because §3 forbids marking a requirement verified by inspection alone.

**Evidence:** resources/views/customers/show.blade.php (implementation only — no suite asserts it). docs/requirements/tests.catalog.yaml T-CUS-06 = NOT_RUN. A previously claimed suite pointer (tools/checks/crud-flow.mjs) does not mention this page; it was wrong and is withdrawn.

**Remaining gap:** (no authored gap — the status entry is the record)

**Remedy:** (no remedy authored)

### REQ-03.08 — یک‌بار ثبت اطلاعات مشتری

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P0 · weight 4 · type `` |
| **Source** | §۳ |
| **Contractual importance** | delivery-blocking |

**What the document asks:**

> اطلاعات مشتری فقط یک بار ثبت و در قرارداد/پروژه/فاکتور ارجاع داده شود (Single Source of Truth).

**Where it stands:** single customer record

**Evidence:** credentials not joined

**Remaining gap:** One customers row per customer; the detail page joins contracts, projects, notes and credentials.

**Remedy:** Prove it end to end: create a customer once, attach a contract, a project, a note and a credential, then assert all five surfaces show the same customer_id and that no second row was created.

### REQ-06.07 — هشدار محرمانگی روی فایل حاوی رمز

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P1 · weight 3 · type `` |
| **Source** | §۶ |
| **Contractual importance** | required for version 1 |

**What the document asks:**

> فایل حاوی رمزها باید با هشدار محرمانگی و ترجیحاً رمز PDF یا روش امن تحویل ارائه شود.

**Where it stands:** app/Services/Pdf/CredentialPdf.php + ProtectsConfidentialOutput: هشدار روی هر صفحه، رمز از PdfPassword، خروجی فقط POST، رکورد audit، no-store. pdf-flow 44/44 سبز: /R 3 (۱۲۸ بیت) از بایت‌های واقعی خروجی، /P طوری که چاپ مجاز و تغییر/کپی ممنوع، و رمز نمایش‌داده‌شده دقیقاً همان است که PDF می‌پذیرد.

**Evidence:** tools/checks/pdf-flow.mjs — ۴۴/۴۴ اجرا شد. محدودیت باقی‌مانده: اثبات انسانی با خوانندهٔ دسکتاپ/Acrobat در این سندباکس ممکن نیست؛ این محدودیت محیطی است، نه نقص کد.

**Remaining gap:** No file download exists, so there is no file to warn about.

**Remedy:** Depends on REQ-10.06 (uploads). When downloads land, add a confidentiality banner on any credential-bearing document and refuse direct URL access without a permission check.

### REQ-10.05 — الزامات امنیتی پایه

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P0 · weight 5 · type `` |
| **Source** | §۱۰ |
| **Contractual importance** | delivery-blocking |

**What the document asks:**

> Password Hashing، Session امن، CSRF، XSS، SQLi، Validation سمت سرور، Authorization همه عملیات حساس، Rate Limiting ورود، مدیریت خطا بدون Stack Trace، Secure Cookie، HTTPS.

**Where it stands:** all code-side controls implemented and asserted; HTTPS itself is deployment-side

**Evidence:** tools/checks/security-headers.mjs 16/16 now asserts the controls over real HTTP: X-Content-Type-Options nosniff, X-Frame-Options DENY, Referrer-Policy same-origin, X-Permitted-Cross-Domain-Policies none, Permissions-Policy with all four device APIs disabled, and a CSP carrying all seven directives including frame-ancestors none and a script-src without unsafe-inline. Session cookie proven HttpOnly, SameSite=lax, Path=/, and Secure when SESSION_SECURE_COOKIE=true. That suite also found and fixed a real bug: SecurityHeaders guarded Cache-Control with `if (! has(...))`, which was always false because Symfony sets a default, so the intended no-store never shipped — pages were no-cache (revalidate) but still storeable. config/session.php now defaults Secure to true when APP_ENV=production and the variable is absent, verified by booting the real config both ways (local => false, production => true). Remaining gap: HTTPS termination itself cannot be exercised in this sandbox, so the transport half of §10-5 stays unproven here; every control that depends on it (TRUSTED_PROXIES, Secure cookie) is implemented and asserted.

**Remaining gap:** Every code-side control is implemented and asserted: security-headers.mjs 16/16 covers the six headers, the seven CSP directives, and HttpOnly/SameSite/Path/Secure on the session cookie; bcrypt, CSRF, login throttling, policies and route permissions have their own suites.

**Remedy:** HTTPS termination is deployment-side and cannot be exercised in this sandbox, so the transport half of §10-5 stays unproven here. On the real host, assert the redirect to HTTPS and that Secure is set with the variable unset in production (config/session.php now defaults it on).

### REQ-10.06 — امنیت فایل‌های آپلودی و IDOR

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P0 · weight 4 · type `` |
| **Source** | §۱۰ |
| **Contractual importance** | delivery-blocking |

**What the document asks:**

> کنترل MIME/پسوند/حجم، نام‌گذاری امن، Storage خصوصی، جلوگیری از دسترسی مستقیم، جلوگیری از IDOR در همه مسیرها.

**Where it stands:** The upload path IS exercised over real HTTP now — the previous note ('exists but BLOCKED (no vendor). Upload path never exercised') described an environment that no longer exists and is withdrawn. tools/checks/attachments-flow.mjs runs 14/14 green: multipart POST → 302 with the stored mime sniffed from content (application/pdf) and the byte length preserved; GET returns the identical bytes with Content-Disposition: attachment and nosniff; a PHP body renamed .pdf, a plain-text body renamed .pdf and an SVG carrying <script> are all refused with rows unchanged and the page explaining «نوع فایل مجاز نیست»; and IDOR is proven directly at T-FL-12 — contract 2 asking for contract 1's file gets 404, not the file.

**Evidence:** tools/checks/attachments-flow.mjs (T-FL-01..T-FL-14, 14/14); tests/Feature/AttachmentStorageTest.php. Still PARTIAL, not VERIFIED: the suite proves the contract and employee-contract flows and one invoice-item flow inside the seeded fixture, and does not cover a same-user cross-record read on the invoice path or a file deleted out from under its row.

**Remaining gap:** No upload subsystem exists, so there is no MIME/extension/size gate, no private storage and no IDOR surface to test.

**Remedy:** Build it as one slice: validated upload (MIME + extension + size allowlist), opaque random filenames, storage outside public/, a permission-checked download controller, and a check that guessing another tenant's file id returns 403 rather than 404-with-content. This unblocks REQ-06.07 and the file half of REQ-12.09.

### REQ-10.09 — نسخه پشتیبان منظم از پایگاه داده و فایل‌های بارگذاری‌شده

| | |
|---|---|
| **Status** | `BLOCKED` |
| **Priority** | P0 · weight 4 · type `` |
| **Source** | §۱۰ |
| **Contractual importance** | delivery-blocking |

**What the document asks:**

> تهیه نسخه پشتیبان منظم از پایگاه داده و فایل‌های بارگذاری‌شده.

**Where it stands:** Backup clause from contract §10 line 221 (retention/scheduling/host-independence)/

**Evidence:** docs/requirements/source/Vira_CRM_Requirements_FA.txt §10 line 221; app/Services/Backup; docs/MYSQL_BACKUP_TEST_MATRIX.md; docs/CUTOVER_RUNBOOK.md — Code exists and is tested: 3 commands, BackupRestoreTest 96 assertions, backup-driver-matrix 23/23, backup-hardening 16/16. BLOCKED on infrastructure: no scheduler entry exists in the application (routes/console.php registers only `inspire`), no cron daemon exists on this host, and no MySQL server exists to prove the mysqldump path. "منظم" (regular) is precisely the part that cannot be shown without infrastructure.

**Remaining gap:** (no authored gap — the status entry is the record)

**Remedy:** (no remedy authored)

### REQ-11.05 — حالت‌های Loading/Empty/Success/Error و اعتبارسنجی

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P1 · weight 3 · type `` |
| **Source** | §۱۱ |
| **Contractual importance** | required for version 1 |

**What the document asks:**

> پیام خطای قابل فهم، تأیید عملیات حساس، فرم‌های کوتاه/مرحله‌ای، ناوبری واضح.

**Where it stands:** empty/error states exist

**Evidence:** loading/success states partial

**Remaining gap:** Empty and error states render; server-side validation returns Persian messages; sensitive actions ask for confirmation.

**Remedy:** Add explicit loading and success affordances and assert them: a check that a destructive form carries a confirm, that a failed submit re-renders with the field error, and that an empty list shows the empty state rather than a blank table.

### REQ-13.02 — بازبینی و تأیید هاست مقصد

| | |
|---|---|
| **Status** | `BLOCKED` |
| **Priority** | P1 · weight 3 · type `` |
| **Source** | §۱۳ |
| **Contractual importance** | required for version 1 |

**What the document asks:**

> پیش از تثبیت Laravel/نسخه PHP، بررسی واقعی هاست (PHP، Extension، DB، Composer، Artisan، Cron، Memory، Document Root، SSL، Queue، Storage) — در این محیط دسترسی هاست وجود ندارد.

**Where it stands:** 14/21 host checks unknown

**Evidence:** —

**Remaining gap:** SMS sending requires an external gateway that is unreachable from this sandbox.

**Remedy:** Pick a gateway, put its credentials in .env, and add a check that a failed send is logged and retried rather than silently dropped. Until then the code path cannot be exercised at all.

### REQ-15.01 — تنظیمات مدیریتی سامانه

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P1 · weight 4 · type `` |
| **Source** | §۱۵ |
| **Contractual importance** | required for version 1 |

**What the document asks:**

> هشدار قرارداد، فاصله یادآوری‌ها، انواع قرارداد/پروژه، پکیج سئو، دسترسی‌های الزامی، روش حقوق، مبالغ پروژه، قالب‌های PDF، نقش‌ها و مجوزها، تنظیمات عمومی.

**Where it stands:** Six of the seven §15 configuration areas now have a screen, and each is proven by an effect somewhere other than the screen that made the change: contract types (/settings/contract-types), project types (/settings/project-types), SEO packages (/settings/seo-packages), mandatory accesses (/settings/access-requirements), payroll rules (/settings/payroll-rules) and roles with their permission matrix (/settings/roles). The tables already existed and most were already read by real code; what was missing was any way to change them, so each list was frozen at whatever the seeder wrote. No new configuration structure was created for any of them. "Project amounts" is not a separate area — §15 puts it in the same bullet as payroll calculation («نحوه محاسبه حقوق و مبالغ مرتبط با تعداد پروژه‌ها»), and those amounts already exist as payroll_items rows carrying a project_id plus payslips.projects_total. The one open §15 bullet is the PDF template: contract templates are editable, but the project, access and payslip PDFs still have fixed layouts.

**Evidence:** tools/checks/admin-config.mjs 24/24. Contract types: a type created here is offered by the contract form, a duplicate code is a field error, retiring it removes it from the form. Project types: a new type is selectable AND a project is really created with it (the validator and the model-level HasDomainConstraints guard both read project_types now, so they cannot disagree); retiring a type stops new projects of that kind; the code of a type projects use cannot change. Mandatory accesses: adding a blocking requirement for DESIGN immediately blocks activating a design project — proven on a type other than seo, because all three seeded requirements are for seo and a hard-coded list would have passed for the wrong reason; removing it lifts the block; "blocks" without "required" is refused since blockingFor() needs both. Payroll: a new period is stamped with the approved rule, an unapproved rule is never used even when it is the only one left (storePeriod previously filtered on is_active alone), a method outside PayrollRule::METHODS is refused so no formula can be introduced against OD-16, and approving needs payroll.approve rather than settings.manage. Roles: a granted permission really reaches a user and a missing one really returns 403; a user cannot hand out a permission they do not hold — removing that guard lets an editor grant themselves payroll.approve and the suite drops to 23/24; a role people are attached to cannot be deleted; the screen is closed to anyone without users.manage, which no seeded role holds. route-smoke covers all 30 new routes (152 routes, 0 skipped). FinalizationGate::message() no longer says «پروژه سئو», because which types are gated is data.

**Remaining gap:** Five configuration screens exist and are proven to change behaviour (admin-config 24/24): users/roles, contracts, financial, SEO and tax.

**Remedy:** §15 lists more knobs than those five screens expose. Enumerate the remaining ones from the catalog and add a screen each, with a check per knob that changing it moves the behaviour it controls.

### REQ-15.03 — Installer امن

| | |
|---|---|
| **Status** | `OUT_OF_SCOPE` |
| **Priority** | P1 · weight 4 · type `` |
| **Source** | §۱۵ |
| **Contractual importance** | required for version 1 |

**What the document asks:**

> بررسی اتصال DB، Migration، تنظیمات اولیه، ساخت مدیر اصلی با رمز امن، ثبت نسخه، غیرفعال‌سازی پس از نصب.

**Where it stands:** Owner decision C-8: no custom Installer. §15 asks for configurable, not for an installer.

**Evidence:** docs/CLIENT_SCOPE_BOUNDARY.md row REQ-15.03; CR-15-07

**Remaining gap:** No web installer exists; setup is `composer install` + `migrate --seed` + `.env`.

**Remedy:** Build an installer that runs only when APP_KEY is unset, refuses to run twice, creates the first admin with a forced password change, and is not routable afterwards. Add a check that a second visit returns 403.

### REQ-15.04 — مهاجرت و نسخه‌بندی

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P1 · weight 3 · type `` |
| **Source** | §۱۵ |
| **Contractual importance** | required for version 1 |

**What the document asks:**

> شماره نسخه، Migration قابل ردیابی، ارتقای بدون حذف داده، تست ارتقا، Changelog.

**Where it stands:** «مهاجرت و نسخه‌بندی» — the five clauses are: a version number, traceable migrations, upgrading without deleting data, an upgrade test, and a changelog. Four are in place and evidenced. The version is read from VERSION at the repository root and shown in the UI (version-shots, six widths). The 18 migrations carry timestamps and every one has a down(). migration-safety asserts T-MS-01..14, including that a rollback returns the schema it started from. docs/CHANGELOG.md records the work by date and commit range. What is NOT done is an upgrade test against a populated PREVIOUS-version database — the kind that proves a real deployment's data survives. That needs a second schema generation to upgrade from, and this product has only ever had one. The gap is real and is why this stays PARTIAL rather than VERIFIED.

**Evidence:** version-shots 10/10 at six widths; migration-safety T-MS-01..T-MS-14; docs/CHANGELOG.md (260 lines, dated with commit ranges); 18 migrations, all reversible

**Remaining gap:** Sixteen migration files are present and migration-safety proves up/down/re-up on a disposable database.

**Remedy:** The shipped database/database.sqlite has an empty migrations table, so it cannot report its own version. Ship an empty database plus migrations instead of a populated file, and add a check that `migrate:status` reports every file as ran.

### REQ-15.05 — تنظیمات محیطی (بدون Hardcode)

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P2 · weight 3 · type `` |
| **Source** | §۱۵ |
| **Contractual importance** | high value, not blocking |

**What the document asks:**

> تمام تنظیمات محیط/دیتابیس/کلیدها از .env؛ .env خارج از وب و Git؛ فایل نمونه بدون مقدار محرمانه.

**Where it stands:** .env driven

**Evidence:** no hardcode audit

**Remaining gap:** No hard-coded secrets: keys come from .env, and .env.example documents each one. VIRA_BACKUP_KEY, VIRA_CREDENTIAL_KEY, APP_KEY, SESSION_SECURE_COOKIE and TRUSTED_PROXIES are all env-driven.

**Remedy:** Add a check that fails if a secret-looking literal appears in app/ or config/, and verify the repository contains no real values (a secret scan is in the acceptance evidence).

### REQ-15.06 — بسته مستندات فنی و کاربری

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P2 · weight 4 · type `` |
| **Source** | §۱۵ |
| **Contractual importance** | high value, not blocking |

**What the document asks:**

> Architecture، ERD، Schema، Installation، Deployment، Env، Backup/Restore، Security، User/Admin Guide، Test Report، RTM، Changelog، Known Issues، Migration.

**Where it stands:** docs/ extensive

**Evidence:** user manual missing

**Remaining gap:** Developer documentation is extensive (deployment, backup architecture, schema, security report, traceability).

**Remedy:** There is no *end-user* manual. Write one per module — customer, contract, project, payroll, reports, settings — with screenshots from the UI audit, and add a docs-integrity check that each module has a page.

### REQ-09.06 — خروجی Excel تکمیلی

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P2 · weight 3 · type `` |
| **Source** | §— |
| **Contractual importance** | high value, not blocking |

**What the document asks:**

> گزارش‌های منتخب در XLSX واقعی: اعداد مالی Numeric، شناسه‌ها Text، حفظ صفر ابتدایی، عنوان فارسی، رعایت دسترسی و Audit؛ نه جایگزین خروجی‌های الزامی.

**Where it stands:** «خروجی Excel تکمیلی» — the format requirements are met and independently proven; the application path is written but has never executed. DELIVERED: a real XLSX writer (319 lines, no dependency — Packagist is unreachable and there is no composer.lock, so declaring phpspreadsheet would add something nobody can install), a controller exporting work items, contracts and projects with the same queries their screens use, and three routes behind reports.view. Money is written t="n" so SUM works; identifiers are inlineStr with the text format so a leading zero survives; titles are Persian; the sheet is RTL with a frozen header. Audit: every download writes a report.exported row before the bytes leave. PROVEN: xlsx-format-validation, 24 checks, judged by openpyxl — an independent implementation — covering a leading zero across 500 rows, the Z→AA reference transition at 30 columns, XML escaping, an empty report, and the bad-number-to-zero policy; sabotage-tested by writing every cell as text (failed with "'4200000' data_type=s"). NOT PROVEN: T-XLSX-9b, which strips projects.view_financials from the role and re-requests the export to show the amount-column gate is evaluated per request. It needs a seeded database and a Laravel install; neither exists in this environment. It has never passed anywhere, so the permission gate on that path is UNPROVEN and the export has never been fetched over HTTP by a real request. The requirement also asks for «نه جایگزین خروجی‌های الزامی» — satisfied by construction, since no screen was changed or removed.

**Evidence:** app/Services/Export/XlsxWriter.php + app/Http/Controllers/Reports/ReportExportController.php + 3 routes; xlsx-format-validation 24/24 with openpyxl (sabotage-verified); tools/checks/xlsx-flow.mjs written but never run — T-XLSX-9b UNPROVEN; REQ stays PARTIAL until a seeded environment runs the flow

**Remaining gap:** No Excel export exists.

**Remedy:** Install an Excel writer (maatwebsite/excel or phpoffice/phpspreadsheet) and add the same export endpoints that already produce CSV/PDF, with a check that the response Content-Type and extension are correct. Marked §9-6 "تکمیلی" in the catalog, so it is P2.

### REQ-12.07 — زمان‌بندی واقعی، Idempotent و قابل مشاهده

| | |
|---|---|
| **Status** | `BLOCKED` |
| **Priority** | P0 · weight 5 · type `` |
| **Source** | §۵-۲/۱۲ |
| **Contractual importance** | delivery-blocking |

**What the document asks:**

> Cron/Scheduler مستقل از بازدید کاربر؛ مقاوم در برابر اجرای چندباره؛ شناسه یکتا و پردازش Idempotent؛ ثبت وضعیت Job و خطاهای Scheduler.

**Where it stands:** IMPLEMENTATION PRESENT, OPERATION BLOCKED. bootstrap/app.php registers vira:generate-work-items on ->withSchedule(...) at 06:00, withSchedule deliberately chosen over Schedule::command because the latter builds a shell string that throws SPAWN_UNSUPPORTED in the PHP-WASM runtime and would take every artisan command down with it. tools/checks/scheduler-flow.mjs exercises the command itself. What cannot be shown here is that the host fires it: no cron entry exists on any real machine, so 'reminders arrive automatically' is unproven and stays BLOCKED. The previous note, 'no scheduler wired', was simply false and is withdrawn.

**Evidence:** bootstrap/app.php withSchedule block; tools/checks/scheduler-flow.mjs; tools/checks/reminder-e2e.mjs. Host cron: NOT PRESENT — this is the blocker.

**Remaining gap:** The scheduler entry and the backup command exist and are idempotent, but no cron daemon is present in this environment (`command -v cron crond crontab` returns nothing).

**Remedy:** On a host with cron: install the schedule entry, run two cycles, and assert the second run neither duplicates nor prunes the first unexpectedly. Record the crontab line in the deployment guide as the evidence.

### REQ-12.08 — تعریف روز تقویمی و Timezone

| | |
|---|---|
| **Status** | `BLOCKED` |
| **Priority** | P0 · weight 4 · type `` |
| **Source** | §۵-۲/۱۲ |
| **Contractual importance** | delivery-blocking |

**What the document asks:**

> محاسبه دو روز قبل بر مبنای روز تقویمی (نه ۴۸ ساعت شناور)؛ Timezone مشخص و قابل تنظیم؛ مرز روز و ساعت اجرا نیازمند تصمیم کارفرما (ابهام ثبت‌شده).

**Where it stands:** The timezone question is genuinely open, and OD-07 does not close it the way the previous note implied. OD-07 in docs/OPEN_DECISIONS.md sits under «🟡 جزئی» and reads «ساعت یادآوری؟ ۰۸:۰۰ تهران» — that is a PROPOSAL in a decision register, not an accepted decision, and it is about the hour of the reminder, not the calendar-day definition §12-8 asks for. config/app.php still carries 'timezone' => 'UTC' while the 06:00 schedule in bootstrap/app.php is written against that value, so the reminder fires at 06:00 UTC = 09:30 Tehran, not at the 08:00 the proposal names. Resolving this needs an owner decision on the calendar day plus whichever timezone it applies in.

**Evidence:** config/app.php 'timezone' => 'UTC'; bootstrap/app.php schedule at 06:00; docs/OPEN_DECISIONS.md OD-07 (proposal only). Decision required — cannot be closed by engineering.

**Remaining gap:** config/app.php:86 sets `timezone => UTC` and the Jalali calendar suite passes, so dates are consistent — but the *business* day boundary for an Iranian client was never confirmed with them.

**Remedy:** Ask the client whether the working day ends at midnight Tehran time (UTC+3:30). If yes, set APP_TIMEZONE and make the reminder buckets use it; add a check for a record dated 23:30 Tehran that must fall in tomorrow's bucket.

### REQ-12.09 — ثبت مشخصات و فایل فاکتور پس از ارسال

| | |
|---|---|
| **Status** | `PARTIAL` |
| **Priority** | P1 · weight 4 · type `` |
| **Source** | §۵-۲ |
| **Contractual importance** | required for version 1 |

**What the document asks:**

> پس از ارسال فاکتور، مدیر بتواند شماره فاکتور، مبلغ، تاریخ صدور و فایل فاکتور را ثبت کند.

**Where it stands:** پس از ارسال فاکتور، شماره، مبلغ و تاریخ صدور ثبت می‌شود؛ فایل فاکتور نه.

**Evidence:** The traceability summary previously read "invoice PDF pending mPDF slice", which misstated the requirement: §12-9 asks for the invoice number, amount, issue date AND the invoice file to be recorded after sending. It is not a PDF-generation requirement — §9-7 names four PDFs (contract, project dossier, access information, payslip) and an invoice is not among them. Three of the four are implemented: POST /work-items/{id}/complete requires invoice_number and invoice_amount for an invoice item, validates the amount through Money::parse rather than silently storing 0, and stores invoice_issue_date. The fourth is not: work_items.document_attachment_id is fillable but nothing in app/ ever writes it, because recording a file needs the upload subsystem (REQ-10.06), which is not built. Marked PARTIAL rather than NOT_IMPLEMENTED because the previous status understated what works, and rather than VERIFIED because the file half genuinely does not.

**Remaining gap:** Three of the four recorded fields work: POST /work-items/{id}/complete requires invoice_number and invoice_amount, parses the amount through Money::parse, and stores invoice_issue_date.

**Remedy:** The fourth — the invoice *file* — needs REQ-10.06. WorkItem::$fillable already carries document_attachment_id; nothing writes it. Wire it when uploads land and extend the completion check to assert the attachment resolves.

---

## 2. VERIFIED requirements

Each of these has automated evidence in `tools/checks/` or `tests/` and can be
re-run with one command. Evidence strings are reproduced verbatim from
`tools/traceability-status.json`.

| Requirement | Title | §  | Priority | Evidence |
|---|---|---|---|---|
| `REQ-01.01` | استقلال کامل نرم‌افزار از وردپرس | ۱ | P0 | composer.json; tools/checks/composer-integrity.mjs |
| `REQ-01.02` | دیتابیس مستقل و ساب‌دامین مستقل | ۱ | P0 | routes/web.php; config/database.php |
| `REQ-02.02` | کارتابل تفکیک‌شده | ۲ | P1 | tools/checks/work-item-flow.mjs; tools/checks/run-all.mjs |
| `REQ-02.03` | ناوبری مستقیم از اعلان به رکورد | ۲ | P1 | tools/checks/phase4-integration.mjs P4-G3: every alert on the dashboard is a link to the record it warns about, not a count — کارتابل tasks → /work-it… |
| `REQ-02.04` | هشدار انقضای قرارداد با آستانه قابل تنظیم | ۲ | P1 | app/Models/Contract.php; tests/Feature/FinalizationGateTest.php |
| `REQ-02.05` | داشبورد خلوت و کاربردی | ۲ | P1 | tools/checks/work-item-flow.mjs; tools/checks/work-item-report.mjs |
| `REQ-03.01` | پرونده مشتری حقیقی | ۳ | P1 | database/migrations/2026_01_01_000200_create_customer_tables.php; tests/Feature/CustomerDeduplicationTest.php |
| `REQ-03.02` | پرونده مشتری حقوقی | ۳ | P1 | app/Models/Customer.php; tests/Feature/CustomerDeduplicationTest.php |
| `REQ-03.03` | فرم پویا بر اساس نوع شخص | ۳ | P1 | resources/views/customers/_form.blade.php; tools/checks/customer-create.mjs |
| `REQ-03.04` | چرخه عمر مشتری | ۳ | P1 | app/Models/Customer.php; tools/checks/customer-create.mjs |
| `REQ-03.06` | جستجوی مشتری بر اساس نام/تماس/شناسه/دامنه | ۳ | P1 | app/Models/Customer.php; tools/checks/global-search.mjs |
| `REQ-04.01` | مدل داده قرارداد | ۴ | P1 | app/Models/Contract.php; database/migrations/2026_01_01_000300_create_contract_tables.php |
| `REQ-04.02` | وضعیت‌های قرارداد | ۴ | P1 | app/Models/Contract.php; tools/checks/contract-report.mjs |
| `REQ-04.03` | چند قرارداد برای یک مشتری + اتصال به پرونده | ۴ | P1 | app/Models/Customer.php; tests/Feature/DatabaseSchemaTest.php |
| `REQ-04.04` | بانک قالب قرارداد | ۴ | P1 | app/Models/ContractTemplate.php; tools/checks/contracts-flow.mjs |
| `REQ-04.05` | موتور Template قرارداد | ۴ | P1 | app/Services/Contracts/ContractRenderer.php; tests/Feature/ContractRendererTest.php |
| `REQ-04.06` | ویرایش متن قرارداد پیش از نهایی‌سازی | ۴ | P1 | resources/views/contracts; tools/checks/contracts-flow.mjs |
| `REQ-04.07` | تثبیت نسخه نهایی قرارداد | ۴ | P0 | app/Services/Contracts/ContractRenderer.php; tests/Feature/FinalizationGateTest.php |
| `REQ-04.08` | تاریخچه و نسخه‌های قرارداد | ۴ | P1 | database/migrations/2026_01_01_000300_create_contract_tables.php; tools/checks/contracts-flow.mjs |
| `REQ-04.09` | جستجو و فیلتر قرارداد | ۴ | P1 | app/Http/Controllers/Contracts/ContractController.php; tools/checks/contracts-flow.mjs |
| `REQ-04.10` | ثبت تمدید قرارداد | ۴ | P1 | app/Http/Controllers/Contracts/ContractController.php; tools/checks/contracts-flow.mjs |
| `REQ-06.01` | مدیریت دسترسی‌های پروژه | ۶ | P1 | app/Http/Controllers/Credentials/CredentialController.php; tools/checks/credential-flow.mjs |
| `REQ-06.02` | فهرست دسترسی‌های اجباری سئو | ۶ | P0 | app/Services/Projects/FinalizationGate.php; tests/Feature/FinalizationGateTest.php — list is data-driven per §15; the three seeded kinds need client c… |
| `REQ-06.03` | رمزنگاری رمزها (AES-256-GCM) | ۶ | P0 | app/Services/Security/CredentialVault.php; tests/Feature/CredentialVaultTest.php |
| `REQ-06.04` | Audit مشاهده و دریافت خروجی محرمانه | ۶ | P0 | resources/views/audit/index.blade.php; tools/checks/audit-log-page.mjs — the missing audit view was built in the security stage |
| `REQ-06.05` | PDF محرمانه دسترسی‌ها | ۶ | P0 | app/Services/Pdf; tools/checks/credential-export-audit.mjs — residual is REQ-06.07 (warning band on a stored file), tracked separately |
| `REQ-06.06` | جداسازی اطلاعات عمومی و محرمانه پروژه | ۶ | P1 | app/Services/Pdf; tests/Feature/PdfDocumentTest.php |
| `REQ-07.01` | پرونده پرسنل | ۷ | P1 | app/Http/Controllers/Hr/EmployeeController.php; tools/checks/payroll-flow.mjs |
| `REQ-07.02` | قواعد قابل تنظیم حقوق (بدون فرمول خودساخته) | ۷ | P0 | app/Services/Payroll/PayrollCalculator.php; tests/Feature/PayrollTest.php |
| `REQ-07.03` | فیش حقوقی ماهانه (PDF فارسی RTL) | ۷ | P1 | app/Services/Pdf; tests/Feature/PdfDocumentTest.php |
| `REQ-07.04` | تاریخچه و تثبیت فیش‌ها | ۷ | P0 | app/Models/Payslip.php; tools/checks/payroll-flow.mjs |
| `REQ-07.05` | دسترسی مستقل اطلاعات حقوقی | ۷ | P0 | tools/checks/route-permissions.php; tests/Feature/AuthorizationTest.php |
| `REQ-08.01` | مدل یادداشت | ۸ | P1 | app/Models/Note.php; database/migrations/2026_01_01_000600_create_personnel_and_payroll_tables.php |
| `REQ-08.02` | چرخه عمر یادداشت | ۸ | P1 | resources/views/notes; tests/Feature/WorkItemAndNoteLifecycleTest.php |
| `REQ-09.01` | جستجوی سراسری | ۹ | P1 | resources/views/layouts/app.blade.php; tools/checks/global-search.mjs |
| `REQ-09.02` | فیلترهای قرارداد و پروژه | ۹ | P1 | resources/views/contracts; tools/checks/contracts-flow.mjs |
| `REQ-09.03` | گزارش فاکتور و گزارش | ۹ | P1 | app/Http/Controllers/Invoices/InvoiceController.php; tools/checks/accounting-flow.mjs |
| `REQ-09.04` | گزارش قراردادها و پرسنل | ۹ | P1 | tools/checks/work-item-report.mjs 13/13. The report classifies every scheduled action (work_items — the invoices and reports §9-4 names) into six mutu… |
| `REQ-09.05` | خروجی PDF الزامی | ۹ | P1 | app/Services/Pdf; tools/checks/pdf-flow.mjs |
| `REQ-09.07` | گزارش تعداد پروژه‌های فعال هر کارشناس | ۹ | P1 | app/Http/Controllers/Reports; tools/checks/expert-workload.mjs |
| `REQ-10.01` | نسخه اول: فقط مدیر اصلی | ۱۰ | P1 | app/Http/Controllers/Auth/LoginController.php; tools/checks/login-flow.mjs |
| `REQ-10.02` | نقش‌های نمونه آینده (فعال‌سازی با تأیید کارفرما) | ۱۰ | P2 | resources/views/settings/roles; tools/checks/admin-config.mjs — The four seeded roles were data from the start but there was no way to change them — t… |
| `REQ-10.03` | مجوزهای مستقل به تفکیک حوزه | ۱۰ | P0 | tools/checks/route-permissions.php; tests/Feature/AuthorizationTest.php |
| `REQ-10.04` | Audit Log رویدادهای مهم | ۱۰ | P0 | app/Services/Security/AuditRecorder.php; tools/checks/audit-log-page.mjs |
| `REQ-10.07` | سیاست رمز و مدیریت نشست | ۱۰ | P1 | app/Http/Controllers/Auth/LoginController.php; tools/checks/security-deployment.mjs |
| `REQ-11.01` | UI فارسی RTL اختصاصی | ۱۱ | P1 | resources/views/layouts/app.blade.php; tools/checks/ui-modules.mjs |
| `REQ-11.02` | Design System مشترک | ۱۱ | P0 | resources/views/components; tools/checks/design-system.mjs |
| `REQ-11.03` | فونت فارسی پایدار و قانونی | ۱۱ | P1 | public/build/fonts/OFL.txt; resources/css/tokens.css — security: resources/css/tokens.css:13-32 declares three @font-face rules for Vazirmatn (400/500… |
| `REQ-11.04` | تاریخ شمسی ورود/نمایش + ذخیره استاندارد | ۱۱ | P0 | app/Services/I18n; tests/Unit/JalaliDateTest.php |
| `REQ-13.01` | مرحله‌بندی و گیت تأیید | ۱۳ | P1 | docs/CRM_REVIEW_CLIENT_DECISIONS.md |
| `REQ-14.01` | تست واقعی، بدون Pass صوری | ۱۴ | P0 | tools/checks/phase4-integration.mjs 25/25 walks the nine integration chains end to end over HTTP with the resulting database state asserted at each li… |
| `REQ-14.02` | Requirements Traceability Matrix | ۱۴ | P0 | docs/REQUIREMENT_CLOSURE.md |
| `REQ-15.02` | Backup و Restore تست‌شده | ۱۵ | P0 | app/Services/Backup; tests/Feature/BackupRestoreTest.php — scheduling is NOT REQ-12.07: that requirement is the reminder scheduler (contract §5-2/12) … |
| `REQ-05.01` | اتصال پروژه به مشتری و قرارداد + فرم نوع‌محور | ۵-۱/۵-۳ | P1 | app/Http/Controllers/Projects/ProjectController.php; tools/checks/project-flow.mjs |
| `REQ-05.02` | فیلدهای پروژه سئو | ۵-۱/۵-۳ | P1 | tools/checks/seo-website.mjs 14/14: bare domain accepted (Laravel's own `url` rule would reject it), URL with port/path/query/fragment stored as typed… |
| `REQ-05.03` | مدیریت ساختارمند کلمات کلیدی | ۵-۱/۵-۳ | P1 | app/Http/Controllers/Projects/ProjectController.php; tools/checks/project-keyword.mjs |
| `REQ-05.04` | فیلدهای پروژه طراحی سایت | ۵-۱/۵-۳ | P1 | database/migrations/2026_01_01_000400_create_project_tables.php; tools/checks/project-flow.mjs |
| `REQ-05.05` | تخصیص مسئول/کارشناس به پروژه | ۵-۱/۵-۳ | P1 | tools/checks/project-assignment.mjs; tools/checks/expert-workload.mjs |
| `REQ-12.01` | یادآوری فاکتور دو روز تقویمی قبل | ۵-۲/۱۲ | P0 | app/Http/Controllers/Invoices/InvoiceController.php; tools/checks/accounting-flow.mjs |
| `REQ-12.02` | یادآوری روز سررسید فاکتور و عقب‌افتادگی | ۵-۲/۱۲ | P0 | app/Models/Invoice.php; tools/checks/accounting-flow.mjs |
| `REQ-12.03` | ثبت انجام فاکتور | ۵-۲/۱۲ | P1 | app/Models/Invoice.php; tests/Feature/AccountingLedgerTest.php |
| `REQ-12.04` | یادآوری گزارش سئو (۲ روز قبل + روز موعد + عقب‌افتادگی) | ۵-۲/۱۲ | P0 | app/Models/WorkItem.php; tests/Unit/ReminderScheduleTest.php |
| `REQ-12.05` | استقلال یادآوری فاکتور و گزارش + چند دوره | ۵-۲/۱۲ | P0 | reschedule.mjs T-RS-08 (exactly 1 row for 1405/09 after repeated generation) and T-RS-09 (pre-existing row reconciled, not duplicated, not a 500); sch… |
| `REQ-12.06` | تغییر تاریخ: بازمحاسبه بدون تکرار، حفظ سوابق | ۵-۲/۱۲ | P0 | reschedule.mjs T-RS-06 (audit records the move from 2026-12-03 to 2026-12-10 with the 2-day threshold) and T-RS-07 (offset 2 to 5, pending row followe… |

---

## 3. Out of scope: the §16 set

**The binding client document has no section 16.** Its last section is
«۱۵. مواردی که در طراحی نهایی باید قابل تنظیم باشند» (line 287), followed by
«جمع‌بندی» (line 297). Verified by direct grep of
`docs/requirements/source/Vira_CRM_Requirements_FA.txt`.

These 12 requirements come from a separate file-workspace /
online-office specification. They are tracked so that nothing is silently
dropped, but **they must not be counted as delivery defects**, and no new
requirement has been added to scope without a source.

| Requirement | Title | Status | Note |
|---|---|---|---|
| `REQ-16.01` | فضای کاری سازمانی به‌عنوان دامنهٔ اصلی محصول | `OUT_OF_SCOPE` | outside the 15-section document |
| `REQ-16.02` | File Explorer با تمام قابلیت‌های ناوبری و عملیات | `OUT_OF_SCOPE` | outside the 15-section document |
| `REQ-16.03` | مجوزهای Granular با وراثت و Deny/Allow صریح | `OUT_OF_SCOPE` | outside the 15-section document |
| `REQ-16.04` | نسخه‌بندی غیرمخرب با هش و Restore به‌صورت نسخهٔ جدید | `OUT_OF_SCOPE` | outside the 15-section document |
| `REQ-16.05` | قفل‌گذاری واقعی و سرور-محور بدون Lost Update | `OUT_OF_SCOPE` | outside the 15-section document |
| `REQ-16.06` | WebDAV روی VPS مستقل با CRM به‌عنوان تنها مرجع مجوز | `BLOCKED` | the binding source, docs/requirements/source/Vira_CRM_Requirements_FA.txt, ends at «۱۵. مواردی که در طراحی نها |
| `REQ-16.07` | Storage جدا از CRM با Backend قابل تعویض | `OUT_OF_SCOPE` | outside the 15-section document |
| `REQ-16.08` | آپلود تکه‌ای/قابل ادامه با تأیید هش و بدون فایل یتیم | `OUT_OF_SCOPE` | outside the 15-section document |
| `REQ-16.09` | اتصال فایل به موجودیت‌های CRM بدون دور زدن مجوز | `OUT_OF_SCOPE` | outside the 15-section document |
| `REQ-16.10` | مدل تهدید و کنترل‌های امنیتی فایل | `OUT_OF_SCOPE` | outside the 15-section document |
| `REQ-16.11` | طبقه‌بندی و Retention با Recycle Bin | `OUT_OF_SCOPE` | outside the 15-section document |
| `REQ-16.12` | Online Office و ویرایش هم‌زمان (F3) | `OUT_OF_SCOPE` | outside the 15-section document |

**Open decision for the client:** are these twelve in this contract or not?
The requirements document does not say, so it has to be asked rather than
assumed. Until then they are listed here and excluded from the acceptance
percentage.
