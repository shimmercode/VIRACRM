# گزارش پذیرش بصری — صفحه‌به‌صفحه، با شاهد

> تولیدشده توسط `tools/reconciliation/visual-report.mjs` از پرونده‌های بازبینی و
> اندازه‌گیری‌های واقعی. این ابزار هیچ صفحه‌ای را ACCEPTED نمی‌کند.

## دو عدد «صفحه» که هر دو درست‌اند

| عدد | معنا | منبع |
|---:|---|---|
| **42** | صفحه‌هایی که با دنبال‌کردن لینک از داشبورد قابل دسترسی‌اند، بدون شناسه در نشانی | `docs/design/PAGE_INVENTORY.md` |
| **63** | مسیرهای متمایزی که بازبینی شده‌اند، شامل 21 مسیر پارامتری | `docs/design/visual-audit/reviews/` |

این دو را نباید جمع زد. `42 + 21 = 63` حساب روی دو جامعهٔ هم‌پوشان است. صفحهٔ
`/customers/1` یک «صفحهٔ» دیگر نیست؛ یک نمایش از `/customers` است. ولی جدا بازبینی
شد، چون یک صفحهٔ جزئیات می‌تواند خراب باشد در حالی که فهرستش سالم است —
ستون کناریِ جاافتاده در پروندهٔ مشتری با نگاه به فهرست دیده نمی‌شود.

## ⚠️ آنچه تصویر ندارد

**0 مسیر از 63 مسیر، هیچ تصویری ندارند.**
این‌ها مسیرهای پارامتری‌اند (شناسه در نشانی): پروندهٔ مشتری، قرارداد، کارمند،
ویرایش هر کدام. بازبینی آن‌ها بر پایهٔ اندازه‌گیری و مشاهدهٔ مستقیم ثبت شده، نه بر
پایهٔ اسکرین‌شات — و این تفاوت باید صریح گفته شود، نه در پانویس.

| مسیرهای بدون تصویر |
|---|

تصاویر موجود: **520 فایل** برای **63 مسیر**، هشت عرض هر کدام.
نسخهٔ کامل با `tools/checks/visual-audit-render.mjs` بازتولید می‌شود.

## جمع‌بندی

| سنجه | مقدار |
|---|---:|
| مسیرهای بازبینی‌شده | 63 |
| صفحهٔ لینک‌پذیر | 42 |
| مسیر پارامتری | 21 |
| `REVIEWED` | 63 |
| `ACCEPTED` | **0** |
| `NEEDS_FIX` | 0 |
| `NOT_REVIEWED` | 0 |
| با اندازه‌گیری HTTP 200 در همهٔ عرض‌ها | 63 |
| با سرریز افقی صفر در همهٔ عرض‌ها | 63 |
| با صفر نقص کنتراست | 63 |
| نقص ثبت‌شده | 17 در 16 شناسهٔ متمایز |
| مسیرهای با تصویر | 63 |
| **مسیرهای بدون تصویر** | **0** |
| فایل تصویر روی دیسک | 520 |

**`ACCEPTED` صفر است و صفر می‌ماند.** واژگان پروژه `REVIEWED` را «دیده شد، نقص باز
ندارد» تعریف می‌کند و `ACCEPTED` را «صریحاً پذیرفته شد». پذیرش صریح را مالک محصول
می‌دهد، نه این ابزار. هیچ صفحه‌ای به‌جای شما پذیرفته نشد.

## صفحه‌های لینک‌پذیر (42)

| مسیر | وضعیت | viewportهای بررسی‌شده | capture | سرریز | کنتراست | نقص بسته‌شده | شاهد |
|---|---|---|---:|---:|---:|---|---|
| `/` | REVIEWED | 390, 768, 1440 | 8 | 0 | 0 | — | `undefined` |
| `/accounting/balance-sheet` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/accounting/chart` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/accounting/journal` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/accounting/payments` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/accounting/periods` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/accounting/profit-loss` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/accounting/trial-balance` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/audit` | REVIEWED | 1440 | 8 | 0 | 0 | V-12 | `undefined` |
| `/contracts` | REVIEWED | 390, 768, 1440 | 8 | 0 | 0 | V-10 | `undefined` |
| `/contracts/create` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/contracts/templates` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/contracts/templates/create` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/customers` | REVIEWED | 390, 768, 1440 | 8 | 0 | 0 | V-01 | `undefined` |
| `/customers/create` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/employees` | REVIEWED | 390, 768, 1440 | 8 | 0 | 0 | V-05 | `undefined` |
| `/employees/create` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/invoices` | REVIEWED | 390, 768, 1440 | 8 | 0 | 0 | — | `undefined` |
| `/invoices/create` | REVIEWED | 360, 390, 1440 | 8 | 0 | 0 | V-08 | `undefined` |
| `/notes` | REVIEWED | 390, 768, 1440 | 8 | 0 | 0 | — | `undefined` |
| `/notes/create` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/organization` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/payroll` | REVIEWED | 1440 | 8 | 0 | 0 | V-06 | `undefined` |
| `/projects` | REVIEWED | 390, 768, 1440 | 8 | 0 | 0 | V-11 | `undefined` |
| `/projects/create` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/reports/contracts` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/reports/expert-workload` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/reports/work-items` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/settings` | REVIEWED | 1440 | 8 | 0 | 0 | V-09 | `undefined` |
| `/settings/access-requirements` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/settings/access-requirements/create` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/settings/contract-types` | REVIEWED | 1440 | 8 | 0 | 0 | V-14, V-15, V-16 | `undefined` |
| `/settings/contract-types/create` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/settings/payroll-rules` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/settings/payroll-rules/create` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/settings/project-types` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/settings/project-types/create` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/settings/roles` | REVIEWED | 390, 768, 1440 | 8 | 0 | 0 | — | `undefined` |
| `/settings/roles/create` | REVIEWED | 390, 768, 1440 | 8 | 0 | 0 | V-04 | `undefined` |
| `/settings/seo-packages` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/settings/seo-packages/create` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |
| `/work-items` | REVIEWED | 1440 | 8 | 0 | 0 | — | `undefined` |

## مسیرهای پارامتری (21)

| مسیر | وضعیت | viewportها | نقص بسته‌شده | شاهد |
|---|---|---|---|---|
| `/contracts/1` | REVIEWED | 390, 768, 1440 | — | `undefined` |
| `/contracts/1/edit` | REVIEWED | 768 | — | `undefined` |
| `/contracts/templates/1/edit` | REVIEWED | 390, 768, 1440 | — | `undefined` |
| `/customers/1` | REVIEWED | 390, 768, 1440 | V-02 | `undefined` |
| `/customers/1/edit` | REVIEWED | 768 | — | `undefined` |
| `/employees/1` | REVIEWED | 390, 768, 1440 | V-13 | `undefined` |
| `/employees/1/edit` | REVIEWED | 768 | — | `undefined` |
| `/notes/1/edit` | REVIEWED | 390, 768, 1440 | — | `undefined` |
| `/payroll/payslips/1` | REVIEWED | 1440 | — | `undefined` |
| `/payroll/periods/1` | REVIEWED | 360, 390, 430, 576, 768, 1024, 1280, 1440 | V-07 | `undefined` |
| `/projects/1` | REVIEWED | 390, 768, 1440 | — | `undefined` |
| `/projects/1/credentials` | REVIEWED | 1440 | — | `undefined` |
| `/projects/1/credentials/create` | REVIEWED | 1440 | — | `undefined` |
| `/projects/1/edit` | REVIEWED | 1440 | — | `undefined` |
| `/settings/access-requirements/1/edit` | REVIEWED | 390, 768, 1440 | — | `undefined` |
| `/settings/contract-types/1/edit` | REVIEWED | 1440 | — | `undefined` |
| `/settings/payroll-rules/1/edit` | REVIEWED | 768 | — | `undefined` |
| `/settings/project-types/1/edit` | REVIEWED | 1440 | — | `undefined` |
| `/settings/roles/1/edit` | REVIEWED | 390, 768, 1440 | V-04 | `undefined` |
| `/settings/seo-packages/1/edit` | REVIEWED | 1440 | — | `undefined` |
| `/work-items/1` | REVIEWED | 1440 | V-03 | `undefined` |

## نقص‌های بسته‌شده

| شناسه | مسیر | مشکل | اصلاح | شاهد |
|---|---|---|---|---|
| `V-12` | `/audit` | The timestamp column called ->format('Y-m-d H:i') directly and printed a Gregorian date (2026-11-22) on a screen where every other page shows a Jalali one (۱۴۰۵/۰۹/۰۱). | Fixed in dc4e145: x-fa-date with with-time, so the calendar decision stays in the one component that owns it. | captures/audit__1440.png |
| `V-10` | `/contracts` | The date-range cell wrapped the whole range in dir="ltr", so in a right-to-left page the start date landed on the LEFT and the reader met the expiry date first. Measured on contract 3 (start 2026-10-03, end 2027-05-11): visual order was the end date at x=614 then the start date at x=549. | Fixed in dc4e145: each date is isolated, the range stays in the reading direction. Proven with an A/B rendered inside the live page at 3x — before: end\|start, after: start\|—\|end, both read from the DOM, not from a screenshot. | /tmp/date-ab.png |
| `V-02` | `/customers/1` | The delete control sat flush against «قرارداد جدید» in the page action row. In RTL the last child is the leftmost control, exactly where the eye lands reaching for the primary action; one mis-aimed click opened a delete confirmation. | Fixed in 006bdd2: a rule plus gap separates the destructive control from the working cluster, dropped below 576px where the row wraps. | before: captures/customers-1__1440.png (pre-fix) · after: /tmp/cust-detail-after.png |
| `V-01` | `/customers` | REFUTED BY MEASUREMENT. The record claimed the عملیات column sat cramped with two icon buttons flush against the table edge at 768 and 1024. Measured at all three widths: the action cell occupies x 32–126 with the two 30×30 buttons at x 78–110 and 55–78, and the table's right edge is at 751 — the cell is 625px from that edge, and the buttons have roughly 46px of clearance from the cell's own border. Nothing is flush. The impression came from the column being last, which in a right-to-left table is the leftmost, and being narrow (94px) beside wide text columns. | No fix needed. Recorded as refuted so the Phase 7 table-density work does not start from a false premise. | measured at 768/1024/1440: cellW 94px, buttons 30×30 at x 78–110 and 55–78, tableRight 751, gapToTableEdge 609–1025px |
| `V-13` | `/employees/1` | The contract upload form rendered «No file chosen» and «Choose File» in English. | Fixed in 006bdd2 by the same x-file-field component used for the invoice file. This capture predates the fix and is kept as the before image rather than re-shot, so the before state stays visible in the record. | before: captures/employees-1__1440.png |
| `V-05` | `/employees` | REFUTED. The record claimed the page ended after one row with ~450px of empty background "and no guidance". Measured: the document is 951px tall, the single row ends at y=384, and the page carries a primary «کارمند جدید» action in the page header plus a lead sentence — «۱ پروندهٔ پرسنلی، ۱ نفر شاغل. حقوق از این پرونده نمی‌آید؛ از فیش ماهانهٔ «حقوق و دستمزد» محاسبه می‌شود.» — directly under the title. The next step is present and in the conventional place. The remaining space is a short page, which is not a defect. | No fix needed. Recorded as refuted. | measured at 1440: rows 1, docH 951px, lastRowBottom 384px, page action «کارمند جدید» present in .v-pagehead__actions |
| `V-08` | `/invoices/create` | The three line-item inputs had no accessible name. Column headers are <th>, which an input inside a <td> does not inherit, so a screen reader announced all three as “edit text”. | Fixed in 6a9c60f: aria-label on description, quantity and unit price. Verified on the initial row and on a row cloned by app.js, which inherits the attribute. | a11y suite T-ACCESS-NAME now reports all visible controls named |
| `V-07` | `/payroll/periods/1` | 17px of document-level horizontal overflow at 768px. Below the 1023px shell breakpoint .v-content stopped being the scroll container and the breakpoint set overflow:visible on both axes, so a table that genuinely needs 784px leaked its width to the document. | Fixed in dd1756d: only the block axis is relaxed at that breakpoint. Document overflow is now 0 at all eight widths; the table still scrolls horizontally where it should and still becomes cards at 390. | before: captures/payroll-periods-1__768.png · after: /tmp/v7/payroll-periods-1__768.png |
| `V-06` | `/payroll` | The payroll rule row printed its title and then its method label, and for the only shipped method those are the same sentence with a different parenthetical — «حقوق ثابت + اقلام دستی (تصمیم OD-16)» above «مصوب OD-16». The second line repeated the first instead of saying anything the reader did not already have. | Fixed in d990ac0: the second line now states whether the rule is active and what that means on this screen — «فعال — حقوق ماهانه از فیش‌های همین قاعده ساخته می‌شود». | measured on /payroll: rule lines are «قواعد حقوق», «حقوق ثابت + اقلام دستی (تصمیم OD-16)», «فعال — حقوق ماهانه از فیش‌های همین قاعده ساخته می‌شود», «مصوب»; the old تصمیم OD-16 / مصوب OD-16 pair no longer appears (duplicatePair false) |
| `V-11` | `/projects` | Same reversed date range as the contracts list: dir="ltr" around the whole start/end pair. | Fixed in dc4e145 with the same reasoning. | /tmp/date-ab.png |
| `V-14` | `/settings/contract-types` | The delete button rendered as a solid saturated red block. `.v-btn--danger` comes after `.v-btn--ghost` in the stylesheet, so the `ghost danger` pair lost the ghost treatment and every row ended in the loudest possible element for the least reversible action. | Fixed in 81f3986: `.v-btn--ghost.v-btn--danger` restores the transparent background and soft hover, so the two modifiers stay composable. Contrast measured: 6.21:1 on the soft danger tint, 7.14:1 on white. | /tmp/ct-card.png |
| `V-15` | `/settings/contract-types` | The action cell carried class `v-table__num` — the number cell's class, which right-aligns and applies tabular figures. Same in all six settings tables. | Fixed in 81f3986: all six corrected to `v-table__actions`. | grep -rn 'v-table__actions' resources/views/settings/*/index.blade.php |
| `V-16` | `/settings/contract-types` | After the first two fixes, «ویرایش» and «حذف» still stacked onto two lines because a <form> is a block box. The first attempt at this — making the td a flex container — collapsed the two controls on top of each other, because a td with width:1% stops being a table-cell and 1% then resolves against the wrong basis. | Fixed in 81f3986 by flattening only the form to display:inline, keeping the cell a table-cell. Verified by computed style (tdDisplay=table-cell) and by looking at the 2x crop. | /tmp/ct-card.png |
| `V-04` | `/settings/roles/1/edit` | The permission form nested 16 area groups inside the «مجوزها» fieldset and both levels used the same legend style. Every one of the 18 headings measured 16px/600, so a section and its subsection were visually identical and the form had no hierarchy at all. | A nested .v-fsection is now a subsection: 13px/500, secondary colour, a hairline rule above it, and no card padding or border of its own. | measured: distinct legend sizes are now 16px/600 and 13px/500; sameStyleAcrossDepths false; doc height 1251px, overflow 0px |
| `V-04` | `/settings/roles/create` | The permission form nested 16 area groups inside the «مجوزها» fieldset and both levels used the same legend style. Every one of the 18 headings measured 16px/600, so a section and its subsection were visually identical and the form had no hierarchy at all. | A nested .v-fsection is now a subsection: 13px/500, secondary colour, a hairline rule above it, and no card padding or border of its own. | measured: distinct legend sizes are now 16px/600 and 13px/500; sameStyleAcrossDepths false; doc height 1251px, overflow 0px |
| `V-09` | `/settings` | Two settings rows were editable and changed nothing. «فاصلهٔ یادآوری فاکتور» was a number field whose help text and the page introduction both said it controlled when reminders are sent, but nothing in the application read the key — WorkItem::REMINDER_DAYS was the real rule. «general.company_name» had the same shape: editable, saved, read by nothing. An administrator could change either value, see no effect, and have no way to find out why. | Fixed in 2a3c09f and 8e1f6f5. The reminder key is no longer presented as editable: the row states the value the system actually uses, so the number on screen is the number in force. general.company_name now has a reader — it drives the brand string on the login page instead of that string being spelled out by hand in two places. | measured: zero .v-badge--muted elements remain and both out-of-scope badges use .v-badge--neutral; the settings screen renders 2 neutral badges and no dead editable field |
| `V-03` | `/work-items/1` | The attach-file form on a کارتابل item rendered the browser's own file control, so a Persian RTL page read «No file chosen» and «Choose File». | Fixed in 006bdd2: the shared file-field component replaces the native control, and the input carries aria-label «فایل صورت‌حساب». | measured: neither "Choose File" nor "No file chosen" appears on /work-items/1, /contracts/1 or /invoices/create; the input renders inside .v-filefield with a Persian accessible name |

## مسیر شاهدها

تصاویر با الگوی `docs/design/visual-audit/captures/accounting-balance-sheet__<width>.png` ثبت می‌شوند، برای
هشت عرض: ۳۶۰، ۳۹۰، ۴۳۰، ۵۷۶، ۷۶۸، ۱۰۲۴، ۱۲۸۰، ۱۴۴۰.

هر پروندهٔ بازبینی در `docs/design/visual-audit/reviews/` مسیر تصاویر و
`defects[].evidence` خودش را دارد. آن مسیرها در ستون آخر جدول‌های بالا آمده‌اند.

## قید

captureها اسکرین‌شات viewport هستند، نه تمام‌صفحه. محتوای زیر خط دید اندازه‌گیری
شده (سرریز، کنتراست) ولی با چشم دیده نشده. کنتراست از رنگ‌های حل‌شده محاسبه
می‌شود، پس متن داخل generated content را نمی‌بیند. و «درست به نظر می‌رسد» یک
قضاوت انسانی است که این سند ثبت می‌کند، نمی‌سازد.

