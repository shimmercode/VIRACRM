# ماتریس جامع نیازمندی‌های کارفرما — Vira CRM

**پروژه:** Vira CRM · **مخزن:** `shimmercode/VIRACRM` · **Branch:** `arena/3b43de84-viracrm`
**HEAD ممیزی:** `9ecbc2de87424cb4e9c10385cf70c23d62e0def7`
**سند مرجع:** `docs/requirements/source/Vira_CRM_Requirements_FA.txt` — ۳۰۴ خط، ۱۵ بخش
**SHA256 سند:** `96dcd365a16a7bcdf4568983563b704f51135bace14c0757a9b7c996a7cce796` (پیوست کاربر و نسخهٔ مخزن یکسان‌اند)
**تاریخ:** ۲ آذر ۱۴۰۵ (2026-11-22) · **حالت:** ممیزی فقط‌خواندنی

> این ماتریس از متن واقعی سند استخراج شده، نه از گزارش‌های قبلی. هر ردیف یک الزام اتمی با
> معیار پذیرش مستقل است. شواهد با مسیر فایل، کلاس، route و نام تست مشخص شده‌اند.

---

## خلاصهٔ شمارش

| سنجه | مقدار |
|---|---|
| الزام اتمی استخراج‌شده | **137** |
| در محدودهٔ سند ۱۵ بخشی | **136** |
| خارج از محدوده | 1 |
| VERIFIED | **106** |
| PARTIAL | 22 |
| NOT_IMPLEMENTED | 7 |
| NOT_VERIFIED | 0 |
| BLOCKED | 1 |

### توزیع بر اساس بخش سند

| بخش | عنوان | الزام | VERIFIED | PARTIAL | NOT_IMPL | BLOCKED |
|---|---|---|---|---|---|---|
| §1 | اهداف و اصول کلی | 6 | 6 | 0 | 0 | 0 |
| §2 | داشبورد و کارتابل مدیر | 8 | 7 | 1 | 0 | 0 |
| §3 | مدیریت مشتریان | 5 | 1 | 4 | 0 | 0 |
| §4 | مدیریت قراردادها و بانک قرارداد | 11 | 9 | 1 | 1 | 0 |
| §5 | مدیریت پروژه‌ها و یادآوری سئو | 26 | 18 | 3 | 5 | 0 |
| §6 | دسترسی‌های پروژه و خروجی PDF | 16 | 15 | 1 | 0 | 0 |
| §7 | پرسنل و حقوق و دستمزد | 11 | 10 | 0 | 1 | 0 |
| §8 | یادداشت‌ها و یادآوری‌های دستی | 5 | 5 | 0 | 0 | 0 |
| §9 | جستجو، فیلتر و گزارش‌گیری | 7 | 7 | 0 | 0 | 0 |
| §10 | کاربران، نقش‌ها و امنیت | 8 | 6 | 1 | 0 | 1 |
| §11 | الزامات رابط کاربری و تجربه استفاده | 6 | 6 | 0 | 0 | 0 |
| §12 | گردش‌کارهای کلیدی مورد انتظار | 6 | 3 | 3 | 0 | 0 |
| §13 | اولویت‌بندی اجرای نسخه اول | 6 | 2 | 4 | 0 | 0 |
| §14 | معیارهای پذیرش و کنترل کیفیت | 9 | 7 | 2 | 0 | 0 |
| §15 | موارد قابل تنظیم در طراحی نهایی | 7 | 4 | 2 | 0 | 0 |

---

## §1 — اهداف و اصول کلی

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-01-01` | §1 | مرجع واحد برای اطلاعات مشتریان، قراردادها، پروژه‌ها، دسترسی‌ها و پرسنل | اطلاعات مشتری یک‌بار ثبت و در قرارداد/پروژه/PDF بازاستفاده شود | P1 | **VERIFIED** |
| `CR-01-02` | §1 | کاهش ورود چندباره از طریق اتصال پرونده مشتری به قراردادها و پروژه‌ها | صفحهٔ مشتری همهٔ ارتباط‌ها را فهرست کند | P1 | **VERIFIED** |
| `CR-01-03` | §1 | نمایش کارهای سررسیددار و نیازمند اقدام در صفحهٔ اصلی با اعلان به‌موقع | موارد سررسیددار در داشبورد دیده شوند | P1 | **VERIFIED** |
| `CR-01-04` | §1 | امکان جستجو، فیلتر، مشاهده سوابق و خروجی PDF و فایل‌های قابل چاپ | هر سه موجود | P1 | **VERIFIED** |
| `CR-01-05` | §1 | طراحی ساده و قابل استفاده با امکان تعریف نقش و سطح دسترسی | تعریف/ویرایش نقش از رابط | P1 | **VERIFIED** |
| `CR-01-06` | §1 | امنیت اطلاعات محرمانه، به‌ویژه رمزهای وب‌سایت و اطلاعات هویتی و مالی | رمزها encrypted؛ دسترسی محدود | P0 | **VERIFIED** |

**شواهد:**


## §2 — داشبورد و کارتابل مدیر

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-02-01` | §2 | نمایش تعداد مشتریان، قراردادهای فعال، نزدیک به انقضا، پروژه‌های فعال، کارهای سررسیدشده | پنج سنجه محاسبه و نمایش داده شوند | P1 | **VERIFIED** |
| `CR-02-02` | §2 | اعلان قراردادهای نزدیک به پایان؛ بازهٔ هشدار (۳۰، ۱۵، ۷، ۳ روز) قابل تنظیم | تغییر تنظیم، تعداد هشدار را تغییر دهد | P1 | **VERIFIED** |
| `CR-02-03` | §2 | نمایش یادآوری پروژه‌های سئو، به‌خصوص تاریخ ارسال فاکتور و تاریخ گزارش | ثبت تاریخ ← یادآوری در داشبورد | P0 | **PARTIAL** |
| `CR-02-04` | §2 | نمایش یادداشت‌ها و کارهای شخصی مدیر همراه با تاریخ، اولویت و وضعیت انجام | یادداشت‌های سررسیددار در داشبورد | P1 | **VERIFIED** |
| `CR-02-05` | §2 | امکان کلیک روی هر اعلان و ورود مستقیم به پرونده مشتری، قرارداد یا پروژه | کلیک → صفحهٔ مرتبط | P1 | **VERIFIED** |
| `CR-02-06` | §2 | تفکیک موارد امروز، آینده، عقب‌افتاده و انجام‌شده | چهار bucket متمایز | P1 | **VERIFIED** |
| `CR-02-07` | §2 | موارد عقب‌افتاده تا زمان تعیین تکلیف در کارتابل باقی بمانند | گذشت زمان مورد را حذف نکند | P0 | **VERIFIED** |
| `CR-02-08` | §2 | اعلان‌ها پس از انجام از فهرست کارهای باز خارج شوند؛ سوابق حفظ شود | done item در فهرست باز نباشد ولی در سوابق باشد | P1 | **VERIFIED** |

**شواهد:**

- `CR-02-03` (PARTIAL): The کارتابل lists open work_items and the dashboard shows them in buckets — so once a work item EXISTS it appears. But §2 asks for «یادآوری پروژه‌های سئو» and §5-2 is explicit that the manager records the invoice/report date on the PROJECT. There is no invoice_date or report_date field in StoreProjectRequest or projects/_form. The only entry point is /work-items/create, manually. No automatic reminder is ever generated.

## §3 — مدیریت مشتریان

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-03-01` | §3 | ثبت پرونده مستقل با انتخاب نوع شخص حقیقی یا حقوقی | فرم بر اساس type تغییر کند | P1 | **VERIFIED** |
| `CR-03-02` | §3 | فیلدهای اطلاعاتی: نام/شرکت، تماس(ها)، کد ملی/شناسه ملی، آدرس، وب‌سایت، نحوه آشنایی، توضیحات | همهٔ فیلدها ذخیره و نمایش | P1 | **PARTIAL** |
| `CR-03-03` | §3 | پروندهٔ مرکزی مشتری با تمام قراردادها، پروژه‌ها، فاکتورها، سوابق و یادداشت‌ها | همهٔ ارتباط‌ها در یک صفحه | P1 | **PARTIAL** |
| `CR-03-04` | §3 | جلوگیری از ثبت تکراری مشتری تا حد امکان | هشدار یا مسدودسازی تکراری | P2 | **PARTIAL** |
| `CR-03-05` | §3 | جستجو بر اساس نام، شماره تماس، کد ملی/شناسه ملی و دامنه وب‌سایت | هر چهار محور نتیجه دهد | P1 | **PARTIAL** |

**شواهد:**

- `CR-03-02` (PARTIAL): customers table has: first_name, last_name, company_name, national_id, registration_number, mobile, phone, address, acquaintance_source, notes. WEBSITE lives in separate customer_websites table (1:N) — present but not verified as covering «وب‌سایت یا وب‌سایت‌های مشتری» in one dossier view; multiple phones: only mobile+phone (two columns), not an open-ended list — §3 says «شماره‌های تماس دیگر» (other numbers).
- `CR-03-03` (PARTIAL): customers/show.blade.php lists contracts AND projects AND notes AND work items. NOT VERIFIED: invoices. grep for Invoice in customers/show.blade.php returns nothing — §3 explicitly names فاکتورها (invoices).
- `CR-03-04` (PARTIAL): CustomerDeduplicationTest exists; normalized_national_id/normalized_mobile columns. Scope of matching not documented as covering company name / phone — recorded as partial.
- `CR-03-05` (PARTIAL): Customer::scopeSearch covers name/company/mobile/national id via search_key + normalized columns. DOMAIN: customer_websites is a separate table; no evidence search joins it. global-search 9/9 does not assert a domain query.

## §4 — مدیریت قراردادها و بانک قرارداد

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-04-01` | §4 | ثبت چند قرارداد برای یک مشتری و اتصال به پرونده | چند قرارداد برای یک مشتری | P1 | **VERIFIED** |
| `CR-04-02` | §4 | تعریف عنوان، نوع، طرف اول، طرف دوم، مبلغ، تاریخ شروع/پایان، وضعیت | همهٔ فیلدها | P1 | **VERIFIED** |
| `CR-04-03` | §4 | وضعیت‌ها: پیش‌نویس، فعال، در آستانه انقضا، پایان‌یافته، تمدیدشده، لغوشده | شش وضعیت | P1 | **VERIFIED** |
| `CR-04-04` | §4 | تعریف قالب‌های قراردادی قابل ویرایش و استفادهٔ مجدد | ایجاد/ویرایش/استفادهٔ قالب | P1 | **VERIFIED** |
| `CR-04-05` | §4 | جایگذاری خودکار اطلاعات مشتری (نام، مشخصات هویتی، نشانی) | اطلاعات مشتری خودکار در متن قرار گیرد | P1 | **VERIFIED** |
| `CR-04-06` | §4 | ویرایش متن پیش از نهایی‌سازی و ذخیره نسخهٔ نهایی | ویرایش ممکن؛ پس از نهایی‌سازی قفل | P1 | **VERIFIED** |
| `CR-04-07` | §4 | خروجی PDF مرتب و رسمی با پشتیبانی کامل فارسی و راست‌چین | PDF فارسی خوانا | P1 | **VERIFIED** |
| `CR-04-08` | §4 | بارگذاری فایل اسکن‌شده یا نسخهٔ امضاشدهٔ قرارداد و نگهداری در پرونده | آپلود واقعی با اعتبارسنجی و دسترسی کنترل‌شده | P1 | **NOT_IMPLEMENTED** |
| `CR-04-09` | §4 | فهرست یکپارچه با جستجو و فیلتر بر اساس مشتری، نوع، وضعیت، تاریخ، مبلغ | هر محور فیلتر شود | P1 | **VERIFIED** |
| `CR-04-10` | §4 | نمایش سوابق تمدید و تغییرات بدون از بین رفتن نسخه‌های قبلی | نسخه‌های قبلی قابل مشاهده | P1 | **VERIFIED** |
| `CR-04-11` | §4 | «فرم متناسب با همان نوع» برای قرارداد (نوع طراحی سایت/سئو/سایر) | انتخاب نوع، فرم را تغییر دهد | P2 | **PARTIAL** |

**شواهد:**

- `CR-04-08` (NOT_IMPLEMENTED): ContractFile model + contract_files table + attachments table EXIST but have ZERO routes, ZERO controllers, ZERO upload handlers, 0 rows. grep routes/web.php for attachment|upload → nothing. Model-only, no feature.
- `CR-04-11` (PARTIAL): contracts has contract_type_id (FK to a configurable types table, settings/contract-types 24/24 ✓) but the contract form is not type-driven — there is no per-type field variation. §5 requires this behaviour explicitly for PROJECTS (verified: form switches on type) but for contracts §4 only says «تعریف … نوع قرارداد», which is the FK and is satisfied. Recorded as PARTIAL only for the form-shape reading.

## §5 — مدیریت پروژه‌ها و یادآوری سئو

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-05-01` | §5 | پروژه متصل به مشتری و در صورت وجود به قرارداد؛ فرم متناسب با نوع | فرم بر اساس نوع | P1 | **VERIFIED** |
| `CR-05-02` | §5-1 | اطلاعات پروژه سئو: نام پروژه، مشتری، آدرس وب‌سایت | آدرس وب‌سایت ذخیره و نمایش | P1 | **VERIFIED** |
| `CR-05-03` | §5-1 | قرارداد مرتبط و پکیج یا سطح خدمات | پکیج انتخاب شود | P1 | **VERIFIED** |
| `CR-05-04` | §5-1 | مبلغ قرارداد و توضیحات مالی | مبلغ و توضیح مالی | P1 | **VERIFIED** |
| `CR-05-05` | §5-1 | تاریخ شروع و تاریخ پایان یا تمدید | تاریخ‌ها ثبت شوند | P1 | **VERIFIED** |
| `CR-05-06` | §5-1 | فهرست کلمات کلیدی هدف و تعداد کلمات | افزودن/حذف کلمه و شمارش | P1 | **VERIFIED** |
| `CR-05-07` | §5-1 | مسئول یا کارشناس پروژه و توضیحات داخلی | تخصیص کارشناس | P1 | **VERIFIED** |
| `CR-05-08` | §5-1 | تاریخ‌های برنامه‌ریزی‌شدهٔ صدور/ارسال فاکتور و تهیه/ارسال گزارش | مدیر در فرم پروژه تاریخ ثبت کند | P0 | **NOT_IMPLEMENTED** |
| `CR-05-09` | §5-1 | وضعیت هر اقدام زمان‌بندی‌شده: در انتظار، انجام‌شده یا عقب‌افتاده | وضعیت هر اقدام | P1 | **VERIFIED** |
| `CR-05-10` | §5-2 | سیستم دو روز تقویمی پیش از تاریخ فاکتور، یادآوری در کارتابل و داشبورد ایجاد کند | در روز D-2 یادآوری دیده شود | P0 | **PARTIAL** |
| `CR-05-11` | §5-2 | در اعلان مشخص باشد: کدام مشتری، کدام پروژه، مبلغ/توضیح مالی، موعد ارسال | همهٔ چهار قلم در اعلان | P1 | **PARTIAL** |
| `CR-05-12` | §5-2 | در روز سررسید یادآوری نمایش؛ اگر فاکتور ارسال نشده، وضعیت عقب‌افتاده | روز موعد و پس از آن | P0 | **VERIFIED** |
| `CR-05-13` | §5-2 | پس از ارسال فاکتور، انجام‌شده علامت بزند و شماره، مبلغ، تاریخ صدور را ثبت کند | ثبت و نمایش | P0 | **VERIFIED** |
| `CR-05-14` | §5-2 | و در صورت نیاز فایل فاکتور را ثبت کند | آپلود فایل فاکتور و اتصال به اقدام | P1 | **NOT_IMPLEMENTED** |
| `CR-05-15` | §5-2 | برای گزارش سئو نیز تاریخ تهیه/ارسال قابل ثبت و یادآوری دو روز پیش | ثبت تاریخ گزارش و یادآوری | P0 | **PARTIAL** |
| `CR-05-16` | §5-2 | یادآوری فاکتور و گزارش مستقل باشند؛ انجام یکی دیگری را نبندد | بستن فاکتور، گزارش را نبندد | P0 | **VERIFIED** |
| `CR-05-17` | §5-2 | امکان ثبت چند نوبت فاکتور یا گزارش برای یک پروژه (مثلاً ماهانه) | چند ردیف برای یک پروژه | P1 | **NOT_IMPLEMENTED** |
| `CR-05-18` | §5-2 | اگر تاریخ تغییر کرد، زمان یادآوری خودکار بر اساس تاریخ جدید محاسبه شود | ویرایش تاریخ ← یادآوری جدید | P1 | **VERIFIED** |
| `CR-05-19` | §5-2 | یادآوری‌های انجام‌نشده تا تعیین وضعیت در کارهای باز باقی بمانند | گذشت زمان حذف نکند | P0 | **VERIFIED** |
| `CR-05-20` | §5-2 | قاعدهٔ اصلی: هیچ موعدی صرفاً به دلیل گذشت تاریخ پنهان نشود؛ آینده/امروز/عقب‌افتاده واضح | سه گروه همیشه دیده شوند | P0 | **VERIFIED** |
| `CR-05-21` | §5-3 | ثبت نام پروژه، مشتری، دامنه، نوع وب‌سایت و شرح خدمات | همه ثبت شوند | P2 | **VERIFIED** |
| `CR-05-22` | §5-3 | اتصال به قرارداد و ثبت مبلغ، تاریخ شروع/پایان و وضعیت | همه | P2 | **VERIFIED** |
| `CR-05-23` | §5-3 | ثبت اطلاعات و دسترسی‌های موردنیاز مانند وردپرس، هاست، دامنه و سایر سرویس‌ها | ثبت دسترسی‌ها | P1 | **VERIFIED** |
| `CR-05-24` | §5-3 | امکان ثبت مسئول پروژه، یادداشت‌ها و اطلاعات تکمیلی | ثبت شوند | P2 | **VERIFIED** |
| `CR-05-25` | §5-2 | «ایجاد خودکار یادآوری» به‌عنوان یک رویداد در D-2 (نه صرفاً دیده‌شدن آیتم) | در D-3 خبری نباشد، در D-2 یادآوری جدید ظاهر شود | P0 | **NOT_IMPLEMENTED** |
| `CR-05-26` | §5-2 | «تاریخ تهیه یا ارسال گزارش» باید ذخیره شود تا گردش گزارش مستقل اجرا شود | ثبت تاریخ گزارش و یادآوری مستقل | P0 | **NOT_IMPLEMENTED** |

**شواهد:**

- `CR-05-08` (NOT_IMPLEMENTED): StoreProjectRequest has NO invoice_date and NO report_date field. The only place a due date is entered is /work-items (WorkItemController:246 where the user manually creates a work item). §5-2 first clause is explicit: «هنگام تعریف یا ویرایش پروژه، مدیر بتواند تاریخ دقیق ارسال فاکتور را ثبت کند». That entry point does not exist on the project form. The previous report scored this VERIFIED via REQ-12.04 — that was wrong.
- `CR-05-10` (PARTIAL): ReminderSchedule::fireDatesFor() computes D-2 correctly (ReminderScheduleTest 43 assertions, fireDatesFor(2026-03-21)=2026-03-19). BUT the calendar-day calculation is not what produces the reminder: the dashboard query (DashboardController:57-67) shows any open item in bucket future/today/overdue on EVERY day, not only D-2. So «یادآوری دو روز قبل» as a distinct event does not exist — the item is simply always visible from creation. The schedule service is unused by the read path.
- `CR-05-11` (PARTIAL): dashboard.blade.php:110 links to work-item; the task row shows the project and date (v-task__link). Amount: WorkItem has no amount field of its own — invoice_amount is filled only AFTER completion (WorkItem::complete). Before the due date there is no amount on the reminder, so «مبلغ یا توضیح مالی آن چیست» is not satisfied pre-due.
- `CR-05-14` (NOT_IMPLEMENTED): work_items.document_attachment_id COLUMN EXISTS and is in fillable, but nothing writes to it: WorkItem::complete() accepts only number/amount/issue_date — no file parameter. No upload route exists. The column is dead. Also invoices table has no attachment column at all.
- `CR-05-15` (PARTIAL): WorkItem::KINDS has both invoice and report, and a report work item can be created manually at /work-items. But there is no report_date field on the project form either (same gap as CR-05-08). 「تاریخ تهیه یا ارسال گزارش قابل ثبت باشد» in the project context is not implemented.
- `CR-05-17` (NOT_IMPLEMENTED): AUTO-generation does not exist. EXHAUSTIVE CHECK: `grep WorkItem::create` over app/ returns exactly ONE site — app/Http/Controllers/WorkItems/WorkItemController.php:246, the manual "create work item" form. ReminderSchedule::nextOccurrence() is defined and unit-tested (ReminderScheduleTest:158-170) but CALLED NOWHERE in app/. app/Jobs does not exist; app/Listeners and app/Observers do not exist; app/Notifications does not exist; routes/console.php registers only `inspire`. So recurrence/period can be stored but never produces the next month. The project form hint at resources/views/projects/_form.blade.php:186 claims «تعیین دوره، تولید خودکار کارهای فاکتور و گزارش را ممکن می‌کند» — that sentence describes code that is not there.
- `CR-05-25` (NOT_IMPLEMENTED): By design there is no reminder row and no generation step. work_items exist from the moment they are created and the dashboard shows every open item every day (DashboardController:57-67 filter by due_date into today/future/overdue). Consequence: a work item due in 40 days is already visible today, so «دو روز زودتر» carries no meaning — the item is visible from day one. ReminderSchedule::shouldFireOn() exists and is unit-tested (ReminderScheduleTest:46-57) but is called from nowhere in app/.
- `CR-05-26` (NOT_IMPLEMENTED): No report_date column exists on projects or seo_project_details. SeoProjectDetail has recurrence and reminder_offset_days but no date fields. WorkItem::KINDS includes report, so a report obligation can be hand-created — but there is nowhere on the project to record the planned report date §5-1 requires.

## §6 — دسترسی‌های پروژه و خروجی PDF

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-06-01` | §6 | بخش مجزا برای دسترسی‌ها؛ برای پروژه‌های سئو الزامی | بخش دسترسی موجود و برای SEO الزامی | P0 | **VERIFIED** |
| `CR-06-02` | §6 | دسترسی وردپرس: نشانی ورود، نام کاربری، رمز، توضیحات | چهار فیلد | P1 | **VERIFIED** |
| `CR-06-03` | §6 | دسترسی هاست: نشانی پنل، نام کاربری، رمز، توضیحات | چهار فیلد | P1 | **VERIFIED** |
| `CR-06-04` | §6 | دسترسی دامنه و پنل ثبت‌کنندهٔ دامنه | نوع دسترسی | P1 | **VERIFIED** |
| `CR-06-05` | §6 | اطلاعات دسترسی یا دعوت‌نامه Google Search Console | نوع دسترسی | P1 | **VERIFIED** |
| `CR-06-06` | §6 | اطلاعات دسترسی یا دعوت‌نامه Google Analytics | نوع دسترسی | P1 | **VERIFIED** |
| `CR-06-07` | §6 | سایر دسترسی‌ها و سرویس‌ها به‌صورت فیلد قابل تعریف | تعریف نوع جدید توسط مدیر | P1 | **VERIFIED** |
| `CR-06-08` | §6 | تعریف فهرست دسترسی‌های ضروری و جلوگیری از نهایی‌سازی تا تکمیل | نهایی‌سازی بدون دسترسی ممنوع | P0 | **VERIFIED** |
| `CR-06-09` | §6 | امکان ذخیرهٔ پیش‌نویس ناقص؛ پروژهٔ ناقص نباید نهایی ثبت شود | پیش‌نویس ممکن، نهایی ممنوع | P1 | **VERIFIED** |
| `CR-06-10` | §6 | خروجی PDF پروژه با یک اقدام: مشتری، تماس، سایت، نوع/پکیج، مبلغ، تاریخ‌ها، کلمات کلیدی، دسترسی‌ها | همهٔ اقلام در PDF | P1 | **VERIFIED** |
| `CR-06-11` | §6 | جدا بودن PDF عمومی پروژه از برگهٔ محرمانهٔ دسترسی‌ها | دو خروجی مجزا | P0 | **VERIFIED** |
| `CR-06-12` | §6 | رمزنگاری رمزها در پایگاه داده | متن ساده در DB نباشد | P0 | **VERIFIED** |
| `CR-06-13` | §6 | نمایش محدود به کاربران مجاز | کاربر بدون مجوز نبیند | P0 | **VERIFIED** |
| `CR-06-14` | §6 | ثبت دسترسی به مشاهده یا خروجی گرفتن از رمزها | یک ردیف audit | P0 | **VERIFIED** |
| `CR-06-15` | §6 | هشدار محرمانگی و ترجیحاً رمز PDF یا روش امن تحویل؛ ارسال رمز در PDF عمومی مجاز نباشد | هشدار + عدم ارسال در PDF عمومی | P1 | **PARTIAL** |
| `CR-06-16` | §6 | مشاهده و خروجی رمزها فقط با مجوز و با هشدار | هشدار در UI | P2 | **VERIFIED** |

**شواهد:**

- `CR-06-15` (PARTIAL): Public PDF provably excludes secrets (T-PDF-08b) ✓. Confidential sheet is POST-only + no-store ✓. BUT «رمز PDF» (password-protected PDF) does not exist: grep for PDF password/encrypt in PdfEngine → none. The document says «ترجیحاً» (preferably) for password protection, so this is partial not failed.

## §7 — پرسنل و حقوق و دستمزد

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-07-01` | §7 | پروندهٔ مستقل پرسنل: نام، اطلاعات هویتی و تماس | همهٔ فیلدها | P1 | **VERIFIED** |
| `CR-07-02` | §7 | سمت، تاریخ شروع همکاری و وضعیت همکاری | سه فیلد | P1 | **VERIFIED** |
| `CR-07-03` | §7 | اطلاعات حقوق پایه و روش محاسبهٔ حقوق | ذخیره و استفاده | P1 | **VERIFIED** |
| `CR-07-04` | §7 | امکان بارگذاری تصویر یا فایل اسکن قرارداد پرسنل | آپلود فایل | P1 | **NOT_IMPLEMENTED** |
| `CR-07-05` | §7 | ثبت پروژه‌های تخصیص‌یافته و تعداد پروژه‌های فعال | تعداد فعال | P1 | **VERIFIED** |
| `CR-07-06` | §7 | تعریف مبلغ پرداختی هر پروژه یا ضریب/قاعدهٔ محاسبه بر اساس تعداد پروژه‌ها | قاعده تعریف شود | P1 | **VERIFIED** |
| `CR-07-07` | §7 | ثبت پاداش، اضافه‌کاری، کسورات، مساعده و سایر اقلام حقوقی | همهٔ اقلام | P1 | **VERIFIED** |
| `CR-07-08` | §7 | فیش ماهانه با نام، ماه/سال، حقوق پایه، تعداد پروژه‌ها، مبالغ، پاداش، کسورات، خالص | همهٔ اقلام | P1 | **VERIFIED** |
| `CR-07-09` | §7 | خروجی PDF فارسی و قابل چاپ با محل امضای پرسنل و مدیر | خط امضا + فارسی | P1 | **VERIFIED** |
| `CR-07-10` | §7 | نگهداری سوابق فیش‌های ماه‌های گذشته | مشاهدهٔ ماه‌های قبل | P1 | **VERIFIED** |
| `CR-07-11` | §7 | اصلاح محاسبات با ثبت تاریخچهٔ تغییرات | نسخه‌بندی | P1 | **VERIFIED** |

**شواهد:**

- `CR-07-04` (NOT_IMPLEMENTED): EmployeeContract model exists with attachment_id, and Employee hasMany(EmployeeContract). ZERO routes, ZERO controller, ZERO upload path, 0 rows. Same dead-model pattern as CR-04-08.

## §8 — یادداشت‌ها و یادآوری‌های دستی

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-08-01` | §8 | ثبت یادداشت آزاد توسط مدیر در داشبورد یا بخش یادداشت‌ها | ایجاد یادداشت | P1 | **VERIFIED** |
| `CR-08-02` | §8 | ثبت عنوان، شرح، تاریخ سررسید، اولویت و وضعیت انجام | همه | P1 | **VERIFIED** |
| `CR-08-03` | §8 | امکان اتصال یادداشت به مشتری، قرارداد یا پروژه | اتصال | P1 | **VERIFIED** |
| `CR-08-04` | §8 | نمایش یادداشت‌های سررسیدشده و عقب‌افتاده در کارتابل اصلی | نمایش | P1 | **VERIFIED** |
| `CR-08-05` | §8 | علامت‌گذاری انجام‌شده و مشاهدهٔ سوابق | تکمیل و سابقه | P1 | **VERIFIED** |

**شواهد:**


## §9 — جستجو، فیلتر و گزارش‌گیری

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-09-01` | §9 | جستجوی سراسری مشتریان و دسترسی سریع به پرونده | جستجو از هر صفحه | P1 | **VERIFIED** |
| `CR-09-02` | §9 | جستجو و فیلتر بانک قراردادها: نام مشتری، نوع، وضعیت، بازهٔ زمانی | هر محور | P1 | **VERIFIED** |
| `CR-09-03` | §9 | فیلتر پروژه‌ها بر اساس نوع، مسئول، وضعیت، مشتری و تاریخ | هر محور | P1 | **VERIFIED** |
| `CR-09-04` | §9 | مشاهدهٔ فهرست فاکتورها و گزارش‌های موعددار، انجام‌شده و عقب‌افتاده | سه گروه | P1 | **VERIFIED** |
| `CR-09-05` | §9 | گزارش قراردادهای فعال، پایان‌یافته و نزدیک به انقضا | سه سبد | P1 | **VERIFIED** |
| `CR-09-06` | §9 | گزارش تعداد پروژه‌های هر کارشناس و اطلاعات موردنیاز محاسبهٔ حقوق | تعداد + اطلاعات | P1 | **VERIFIED** |
| `CR-09-07` | §9 | خروجی PDF برای قرارداد، پروندهٔ پروژه، اطلاعات دسترسی (با کنترل امنیتی) و فیش حقوقی | هر چهار | P1 | **VERIFIED** |

**شواهد:**


## §10 — کاربران، نقش‌ها و امنیت

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-10-01` | §10 | تعریف مدیر کل و کاربران داخلی با نام کاربری اختصاصی | ایجاد کاربر | P1 | **VERIFIED** |
| `CR-10-02` | §10 | سطح دسترسی جداگانه برای مشتریان، قراردادها، پروژه‌ها، دسترسی‌های محرمانه، پرسنل و حقوق | شش دامنه | P0 | **VERIFIED** |
| `CR-10-03` | §10 | محدود کردن مشاهده/ویرایش اطلاعات مالی و رمزهای دسترسی | محدودسازی | P0 | **VERIFIED** |
| `CR-10-04` | §10 | ثبت تاریخچهٔ عملیات مهم: ایجاد، ویرایش، حذف، مشاهدهٔ رمز، خروجی محرمانه | هر پنج رویداد | P0 | **VERIFIED** |
| `CR-10-05` | §10 | تهیهٔ نسخهٔ پشتیبان منظم از پایگاه داده **و فایل‌های بارگذاری‌شده** | پشتیبان DB + فایل‌ها به‌صورت منظم | P0 | **BLOCKED** |
| `CR-10-06` | §10 | استفاده از اتصال امن، سیاست رمز عبور مناسب | HTTPS در استقرار + policy | P0 | **PARTIAL** |
| `CR-10-07` | §10 | امکان غیرفعال‌سازی دسترسی کاربر خارج‌شده از شرکت | غیرفعال‌سازی | P1 | **VERIFIED** |
| `CR-10-08` | §10 | سیاست رمز عبور مناسب | طول/پیچیدگی/تغییر | P1 | **VERIFIED** |

**شواهد:**

- `CR-10-05` (BLOCKED): DB backup: code complete (BackupBuilder/Restorer, BackupRestoreTest 96 assertions, driver-matrix 23/23, hardening 16/16), but NO scheduler entry exists (routes/console.php registers only `inspire`) and no cron daemon on this host — «منظم» cannot be shown. FILES: the upload feature does not exist (CR-04-08, CR-07-04, CR-05-14 all NOT_IMPLEMENTED), so «فایل‌های بارگذاری‌شده» has no subject. Both halves blocked.
- `CR-10-06` (PARTIAL): Password policy implemented and asserted (REQ-10.07, session regenerate). Security headers proven over real HTTP (security-headers 16/16) and over TLS (tls-proxy 11/11). HTTPS itself is a deployment property: BLOCKED at gate 4 for the trusted-proxy path. Code side VERIFIED, deployment side BLOCKED.

## §11 — الزامات رابط کاربری و تجربه استفاده

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-11-01` | §11 | رابط فارسی، راست‌چین، ساده، خلوت و حرفه‌ای | dir=rtl lang=fa | P1 | **VERIFIED** |
| `CR-11-02` | §11 | عملکرد مناسب در دسکتاپ، تبلت و موبایل | ۷ عرض بدون شکست | P1 | **VERIFIED** |
| `CR-11-03` | §11 | فرم‌های کوتاه و مرحله‌بندی‌شده؛ دریافت اطلاعات مشتری فقط یک‌بار و استفادهٔ مجدد | بازاستفاده در قرارداد/پروژه | P1 | **VERIFIED** |
| `CR-11-04` | §11 | دکمه‌های واضح برای ثبت، ویرایش، جستجو، مشاهدهٔ پرونده و دریافت PDF | هر اقدام دکمه داشته باشد | P2 | **VERIFIED** |
| `CR-11-05` | §11 | نمایش برجسته اما غیرمزاحم موارد فوری و عقب‌افتاده در داشبورد | برجسته ولی غیرمزاحم | P2 | **VERIFIED** |
| `CR-11-06` | §11 | تاریخ شمسی در نمایش و ورود؛ نگهداری استاندارد در پایگاه داده | ورود جلالی، ذخیرهٔ میلادی | P1 | **VERIFIED** |

**شواهد:**


## §12 — گردش‌کارهای کلیدی مورد انتظار

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-12-01` | §12 | ثبت مشتری ← پرونده ← قرارداد ← PDF و نگهداری نسخهٔ نهایی | زنجیره کامل کار کند | P1 | **VERIFIED** |
| `CR-12-02` | §12 | انتخاب مشتری ← پروژه سئو ← پکیج/مبلغ/تاریخ/کلمات ← تکمیل دسترسی ← نهایی‌سازی | زنجیره کامل | P0 | **PARTIAL** |
| `CR-12-03` | §12 | ثبت تاریخ فاکتور ← یادآوری خودکار دو روز قبل ← نمایش ← ثبت ارسال و بستن | حلقه کامل | P0 | **PARTIAL** |
| `CR-12-04` | §12 | ثبت تاریخ گزارش ← یادآوری دو روز قبل ← نمایش ← ثبت تهیه/ارسال | حلقه کامل | P0 | **PARTIAL** |
| `CR-12-05` | §12 | ثبت تاریخ پایان قرارداد ← هشدار نزدیک انقضا در داشبورد ← پیگیری تمدید یا پایان | هشدار و پیگیری | P1 | **VERIFIED** |
| `CR-12-06` | §12 | ثبت پرسنل و تخصیص ← محاسبهٔ حقوق ← فیش PDF ← چاپ و امضا | حلقه کامل | P1 | **VERIFIED** |

**شواهد:**

- `CR-12-02` (PARTIAL): Chain works EXCEPT the date fields of §5-1 («تاریخ‌های برنامه‌ریزی‌شدهٔ صدور فاکتور و گزارش») are absent from the project form (CR-05-08). Everything else in the chain is proven.
- `CR-12-03` (PARTIAL): The loop closes only if the user first hand-creates a work item: there is no invoice date on the project. Once created, display and close work (T-WI-05). «ایجاد خودکار یادآوری در دو روز قبل» not implemented.
- `CR-12-04` (PARTIAL): Same gap as CR-12-03 for the report track (CR-05-15).

## §13 — اولویت‌بندی اجرای نسخه اول

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-13-01` | §13 | اولویت بسیار بالا: مشتریان، قراردادها، قالب، PDF، داشبورد، هشدار انقضا | این موارد تحویل شوند | P0 | **VERIFIED** |
| `CR-13-02` | §13 | اولویت بسیار بالا: پروژه‌های سئو، فیلدهای تاریخ فاکتور/گزارش، یادآوری دو روز، عقب‌افتاده | تحویل | P0 | **PARTIAL** |
| `CR-13-03` | §13 | اولویت بسیار بالا: دسترسی‌ها، اجباری بودن دسترسی سئو، PDF محافظت‌شده | تحویل | P0 | **PARTIAL** |
| `CR-13-04` | §13 | اولویت بالا: پروژه‌های طراحی سایت، جستجو و گزارش‌گیری | تحویل | P1 | **VERIFIED** |
| `CR-13-05` | §13 | اولویت بالا: پروندهٔ پرسنل، تخصیص پروژه و فیش حقوقی | تحویل | P1 | **PARTIAL** |
| `CR-13-06` | §13 | اولویت تکمیلی: نقش‌های پیشرفته، گزارش‌های مدیریتی بیشتر، توسعهٔ گردش‌کارها | تکمیلی | P3 | **PARTIAL** |

**شواهد:**

- `CR-13-02` (PARTIAL): SEO projects + overdue display ✓; the invoice/report date FIELDS are missing (CR-05-08)
- `CR-13-03` (PARTIAL): Accesses + gate ✓; PDF is separated and gated but not password-protected (CR-06-15)
- `CR-13-05` (PARTIAL): All verified EXCEPT the employee contract file upload (CR-07-04 NOT_IMPLEMENTED)
- `CR-13-06` (PARTIAL): Roles and reports exceed the minimum; extra workflow development not scoped

## §14 — معیارهای پذیرش و کنترل کیفیت

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-14-01` | §14 | با ثبت تاریخ فاکتور، یادآوری دقیقاً دو روز تقویمی قبل در داشبورد دیده شود | دقیقاً D-2 | P0 | **PARTIAL** |
| `CR-14-02` | §14 | با ثبت تاریخ گزارش، یادآوری مستقل دو روز قبل ایجاد شود | دقیقاً D-2 مستقل | P0 | **PARTIAL** |
| `CR-14-03` | §14 | اگر موعد بگذرد و اقدام ثبت نشود، مورد عقب‌افتاده باقی بماند | عقب‌افتاده | P0 | **VERIFIED** |
| `CR-14-04` | §14 | با تغییر تاریخ، یادآوری قبلی به‌روزرسانی شود و یادآوری تکراری ایجاد نشود | بدون تکرار | P1 | **VERIFIED** |
| `CR-14-05` | §14 | پروژهٔ سئو بدون دسترسی‌های اجباری نهایی نشود | ممنوع | P0 | **VERIFIED** |
| `CR-14-06` | §14 | اطلاعات مشتری هنگام ایجاد قرارداد خودکار در قالب قرار گیرد | خودکار | P1 | **VERIFIED** |
| `CR-14-07` | §14 | قرارداد، پروندهٔ پروژه و فیش حقوقی PDF فارسی خوانا و قابل چاپ | چاپ‌پذیر | P1 | **VERIFIED** |
| `CR-14-08` | §14 | کاربر فاقد مجوز نتواند رمزها یا اطلاعات حقوقی را مشاهده/دریافت کند | 403 | P0 | **VERIFIED** |
| `CR-14-09` | §14 | جستجو در مشتریان و قراردادها نتایج مرتبط و قابل فیلتر | نتیجهٔ فیلترپذیر | P1 | **VERIFIED** |

**شواهد:**

- `CR-14-01` (PARTIAL): Cannot pass: no invoice-date field on the project (CR-05-08)
- `CR-14-02` (PARTIAL): Same as CR-14-01 for the report track

## §15 — موارد قابل تنظیم در طراحی نهایی

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-15-01` | §15 | مدت و تعداد هشدارهای پیش از انقضای قرارداد | از تنظیمات | P1 | **VERIFIED** |
| `CR-15-02` | §15 | فاصلهٔ یادآوری فاکتور و گزارش؛ پیش‌فرض دو روز قبل | قابل تنظیم با پیش‌فرض ۲ | P1 | **PARTIAL** |
| `CR-15-03` | §15 | تعریف انواع قرارداد، انواع پروژه، پکیج‌های سئو و فهرست دسترسی‌های الزامی | همه قابل تعریف | P1 | **VERIFIED** |
| `CR-15-04` | §15 | نحوهٔ محاسبهٔ حقوق و مبالغ مرتبط با تعداد پروژه‌ها | قابل تنظیم | P1 | **VERIFIED** |
| `CR-15-05` | §15 | قالب PDF قرارداد، پروژه، دسترسی و فیش حقوقی | چهار قالب | P1 | **PARTIAL** |
| `CR-15-06` | §15 | نقش‌ها و مجوزهای کاربران | قابل تعریف | P1 | **VERIFIED** |
| `CR-15-07` | §15 | موارد خارج از §15 که گزارش‌های قبلی اضافه کرده‌اند (Installer، Excel، File Workspace) | نباید به‌عنوان تعهد نسخهٔ اول گزارش شوند | — | **OUT_OF_SCOPE** |

**شواهد:**

- `CR-15-02` (PARTIAL): reminder_offset_days IS editable (projects/_form.blade.php:188-195, hint «پیش‌فرض ۲ روز تقویمی، مطابق §5-2») and IS persisted (StoreProjectRequest:291). But EXHAUSTIVE CHECK: no query or filter reads it — `grep reminder_offset_days app/Http/Controllers app/Services` returns only validation/cast lines, and DashboardController contains no reference to offset. DashboardController:64-67 buckets by raw date comparison. So the value is stored and never used: changing it changes nothing on screen.
- `CR-15-05` (PARTIAL): PDFs exist and render correctly, but templates are code (ContractPdf/PayslipPdf/ProjectPdf classes), not admin-editable. §15 asks for them to be configurable in the final design.
- `CR-15-07` (OUT_OF_SCOPE): Installer (REQ-15.03), Excel (REQ-09.06) and all 12 REQ-16 file-workspace items were presented as gaps in the previous report. None appears in the 15-section document. See the scope-boundary document.
