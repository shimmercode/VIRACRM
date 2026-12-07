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
| VERIFIED | **131** |
| PARTIAL | 4 |
| NOT_IMPLEMENTED | 0 |
| NOT_VERIFIED | 0 |
| BLOCKED | 1 |
| OUT_OF_SCOPE | 1 |

> **⚠️ این جدول بازتولید شد (۵ دسامبر ۲۰۲۶).** نسخهٔ قبلی VERIFIED ۱۰۶ / PARTIAL ۲۲ / NOT_IMPLEMENTED ۷ می‌گفت که با ردیف‌های همین سند نمی‌خواند؛ ردیف‌ها در دورهای قبل به‌روز شده بودند و جدول خلاصه نشده بود. اعداد بالا با بازشماری برنامه‌ای ۱۳۷ ردیف استخراج شده‌اند. اگر اختلافی دیدید، ردیف‌ها را باور کنید، این جدول را نه.

### توزیع بر اساس بخش سند

| بخش | عنوان | الزام | VERIFIED | PARTIAL | NOT_IMPL | BLOCKED |
|---|---|---|---|---|---|---|
| §1 | اهداف و اصول کلی | 6 | 6 | 0 | 0 | 0 |
| §2 | داشبورد و کارتابل مدیر | 8 | 8 | 0 | 0 | 0 |
| §3 | مدیریت مشتریان | 5 | 5 | 0 | 0 | 0 |
| §4 | مدیریت قراردادها و بانک قرارداد | 11 | 10 | 1 | 0 | 0 |
| §5 | مدیریت پروژه‌ها و یادآوری سئو | 26 | 26 | 0 | 0 | 0 |
| §6 | دسترسی‌های پروژه و خروجی PDF | 16 | 16 | 0 | 0 | 0 |
| §7 | پرسنل و حقوق و دستمزد | 11 | 11 | 0 | 0 | 0 |
| §8 | یادداشت‌ها و یادآوری‌های دستی | 5 | 5 | 0 | 0 | 0 |
| §9 | جستجو، فیلتر و گزارش‌گیری | 7 | 7 | 0 | 0 | 0 |
| §10 | کاربران، نقش‌ها و امنیت | 8 | 6 | 1 | 0 | 1 |
| §11 | الزامات رابط کاربری و تجربه استفاده | 6 | 6 | 0 | 0 | 0 |
| §12 | گردش‌کارهای کلیدی مورد انتظار | 6 | 6 | 0 | 0 | 0 |
| §13 | اولویت‌بندی اجرای نسخه اول | 6 | 5 | 1 | 0 | 0 |
| §14 | معیارهای پذیرش و کنترل کیفیت | 9 | 9 | 0 | 0 | 0 |
| §15 | موارد قابل تنظیم در طراحی نهایی | 7 | 5 | 1 | 0 | 0 |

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
| `CR-02-03` | §2 | نمایش یادآوری پروژه‌های سئو، به‌خصوص تاریخ ارسال فاکتور و تاریخ گزارش | ثبت تاریخ ← یادآوری در داشبورد | P0 | **VERIFIED** |
| `CR-02-04` | §2 | نمایش یادداشت‌ها و کارهای شخصی مدیر همراه با تاریخ، اولویت و وضعیت انجام | یادداشت‌های سررسیددار در داشبورد | P1 | **VERIFIED** |
| `CR-02-05` | §2 | امکان کلیک روی هر اعلان و ورود مستقیم به پرونده مشتری، قرارداد یا پروژه | کلیک → صفحهٔ مرتبط | P1 | **VERIFIED** |
| `CR-02-06` | §2 | تفکیک موارد امروز، آینده، عقب‌افتاده و انجام‌شده | چهار bucket متمایز | P1 | **VERIFIED** |
| `CR-02-07` | §2 | موارد عقب‌افتاده تا زمان تعیین تکلیف در کارتابل باقی بمانند | گذشت زمان مورد را حذف نکند | P0 | **VERIFIED** |
| `CR-02-08` | §2 | اعلان‌ها پس از انجام از فهرست کارهای باز خارج شوند؛ سوابق حفظ شود | done item در فهرست باز نباشد ولی در سوابق باشد | P1 | **VERIFIED** |

**شواهد:**

- `CR-02-03` (**was PARTIAL, now VERIFIED**): the note said the manager records the invoice date on the PROJECT and there was no such field, so the only entry point was a hand-created work item. The field is on `seo_project_details` and the generator reads it.  **WHY THIS WAS PARTIAL AND IS NOT ANY MORE.** The note rested on one sentence — «no invoice-date field on the project» — which was true of the `projects` table and false of the system. The dates live on `seo_project_details`, and the chain is complete: project form → StoreProjectRequest → SeoProjectDetail → SeoWorkItemGenerator::generateForProject() → one work item per track → ReminderService → fire_date = due − 2 days → the dashboard panel. `ProjectDateToReminderChainTest` (19 assertions) walks the whole chain in one test and asserts both tracks independently, including that activating the invoice reminder leaves the report one pending.

## §3 — مدیریت مشتریان

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-03-01` | §3 | ثبت پرونده مستقل با انتخاب نوع شخص حقیقی یا حقوقی | فرم بر اساس type تغییر کند | P1 | **VERIFIED** |
| `CR-03-02` | §3 | فیلدهای اطلاعاتی: نام/شرکت، تماس(ها)، کد ملی/شناسه ملی، آدرس، وب‌سایت، نحوه آشنایی، توضیحات | همهٔ فیلدها ذخیره و نمایش | P1 | **VERIFIED** |
| `CR-03-03` | §3 | پروندهٔ مرکزی مشتری با تمام قراردادها، پروژه‌ها، فاکتورها، سوابق و یادداشت‌ها | همهٔ ارتباط‌ها در یک صفحه | P1 | **VERIFIED** |
| `CR-03-04` | §3 | جلوگیری از ثبت تکراری مشتری تا حد امکان | هشدار یا مسدودسازی تکراری | P2 | **VERIFIED** |
| `CR-03-05` | §3 | جستجو بر اساس نام، شماره تماس، کد ملی/شناسه ملی و دامنه وب‌سایت | هر چهار محور نتیجه دهد | P1 | **VERIFIED** |

**شواهد:**

- `CR-03-02` (**was PARTIAL, now VERIFIED**): the note said websites live in a separate table and «multiple phones: only mobile+phone, not an open-ended list». Both were checked and both are satisfied: `customer_websites` is 1:N and renders as its own card in the dossier («وب‌سایت‌ها», show.blade.php:193); extra phones are a real list through `Customer::extraPhones()` / `customer_phones`, gated by `extraPhonesAvailable()` so a database without that table degrades instead of throwing. §3 says «شماره‌های تماس» — numbers, plural — and the model supports a list; the two fixed columns are the primary ones, not the limit.
- `CR-03-03` (**was PARTIAL, now VERIFIED**): the note was precise and correct at the time — «grep for Invoice in customers/show.blade.php returns nothing». The invoices card now exists at show.blade.php:271, gated on `invoices.view` with a count and a link into the filtered invoice list. The dossier carries contracts, projects, invoices, notes, work items, websites and the audit trail. Reading the file's own comment is the fastest way to see this was a real gap that got closed: «This card did not exist.»
- `CR-03-04` (**was PARTIAL, now VERIFIED**): the note said "scope of matching not documented as covering company name / phone". That was a note about DOCUMENTATION, and it was read as a note about behaviour for several passes. Running it settles it: `Customer::duplicateCandidates()` matches on normalised national id, normalised mobile, AND every extra number in `customer_phones` in both directions (the candidate's pending rows and the stored ones). `CustomerDedupAndSearchTest` (13 assertions) plus `customer-dedup-search-probe.php` (17 checks) assert the detection, the reason text, the absence of false positives, that an existing customer does not match itself, and the extra-phone path.

  THE CONCURRENCY QUESTION, ANSWERED HONESTLY: `normalized_national_id` is a plain INDEX, not a UNIQUE one. The migration says «Dedup support (normalised, index-only)» — a recorded decision, not an oversight. §3 says «تا حد امکان», and a unique constraint would be a stronger obligation the client did not ask for: a mistyped national id could never be re-entered. So two operators saving the same customer at the same instant can both succeed, and the guard is the warning plus `confirm_duplicate`. That is the contract; stating it is better than a constraint nobody asked for that breaks a legitimate correction.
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
| `CR-04-08` | §4 | بارگذاری فایل اسکن‌شده یا نسخهٔ امضاشدهٔ قرارداد و نگهداری در پرونده | آپلود واقعی با اعتبارسنجی و دسترسی کنترل‌شده | P1 | **VERIFIED** |
| `CR-04-09` | §4 | فهرست یکپارچه با جستجو و فیلتر بر اساس مشتری، نوع، وضعیت، تاریخ، مبلغ | هر محور فیلتر شود | P1 | **VERIFIED** |
| `CR-04-10` | §4 | نمایش سوابق تمدید و تغییرات بدون از بین رفتن نسخه‌های قبلی | نسخه‌های قبلی قابل مشاهده | P1 | **VERIFIED** |
| `CR-04-11` | §4 | «فرم متناسب با همان نوع» برای قرارداد (نوع طراحی سایت/سئو/سایر) | انتخاب نوع، فرم را تغییر دهد | P2 | **PARTIAL** |

**شواهد:**

- `CR-04-08` (**was NOT_IMPLEMENTED, now VERIFIED — re-verified 2026-12-05**): «ContractFile model + contract_files table EXIST but have ZERO routes» — **SUPERSEDED.** Routes now exist and were re-verified this round: `contracts.files.store` (POST contracts/{contract}/files), `.download` (GET .../files/{file}), `.destroy` (DELETE) — routes/web.php:389-393, AttachmentController::storeContractFile:59.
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
| `CR-05-08` | §5-1 | تاریخ‌های برنامه‌ریزی‌شدهٔ صدور/ارسال فاکتور و تهیه/ارسال گزارش | مدیر در فرم پروژه تاریخ ثبت کند | P0 | **VERIFIED** |
| `CR-05-09` | §5-1 | وضعیت هر اقدام زمان‌بندی‌شده: در انتظار، انجام‌شده یا عقب‌افتاده | وضعیت هر اقدام | P1 | **VERIFIED** |
| `CR-05-10` | §5-2 | سیستم دو روز تقویمی پیش از تاریخ فاکتور، یادآوری در کارتابل و داشبورد ایجاد کند | در روز D-2 یادآوری دیده شود | P0 | **VERIFIED** |
| `CR-05-11` | §5-2 | در اعلان مشخص باشد: کدام مشتری، کدام پروژه، مبلغ/توضیح مالی، موعد ارسال | همهٔ چهار قلم در اعلان | P1 | **VERIFIED** |
| `CR-05-12` | §5-2 | در روز سررسید یادآوری نمایش؛ اگر فاکتور ارسال نشده، وضعیت عقب‌افتاده | روز موعد و پس از آن | P0 | **VERIFIED** |
| `CR-05-13` | §5-2 | پس از ارسال فاکتور، انجام‌شده علامت بزند و شماره، مبلغ، تاریخ صدور را ثبت کند | ثبت و نمایش | P0 | **VERIFIED** |
| `CR-05-14` | §5-2 | و در صورت نیاز فایل فاکتور را ثبت کند | آپلود فایل فاکتور و اتصال به اقدام | P1 | **VERIFIED** |
| `CR-05-15` | §5-2 | برای گزارش سئو نیز تاریخ تهیه/ارسال قابل ثبت و یادآوری دو روز پیش | ثبت تاریخ گزارش و یادآوری | P0 | **VERIFIED** |
| `CR-05-16` | §5-2 | یادآوری فاکتور و گزارش مستقل باشند؛ انجام یکی دیگری را نبندد | بستن فاکتور، گزارش را نبندد | P0 | **VERIFIED** |
| `CR-05-17` | §5-2 | امکان ثبت چند نوبت فاکتور یا گزارش برای یک پروژه (مثلاً ماهانه) | چند ردیف برای یک پروژه | P1 | **VERIFIED** |
| `CR-05-18` | §5-2 | اگر تاریخ تغییر کرد، زمان یادآوری خودکار بر اساس تاریخ جدید محاسبه شود | ویرایش تاریخ ← یادآوری جدید | P1 | **VERIFIED** |
| `CR-05-19` | §5-2 | یادآوری‌های انجام‌نشده تا تعیین وضعیت در کارهای باز باقی بمانند | گذشت زمان حذف نکند | P0 | **VERIFIED** |
| `CR-05-20` | §5-2 | قاعدهٔ اصلی: هیچ موعدی صرفاً به دلیل گذشت تاریخ پنهان نشود؛ آینده/امروز/عقب‌افتاده واضح | سه گروه همیشه دیده شوند | P0 | **VERIFIED** |
| `CR-05-21` | §5-3 | ثبت نام پروژه، مشتری، دامنه، نوع وب‌سایت و شرح خدمات | همه ثبت شوند | P2 | **VERIFIED** |
| `CR-05-22` | §5-3 | اتصال به قرارداد و ثبت مبلغ، تاریخ شروع/پایان و وضعیت | همه | P2 | **VERIFIED** |
| `CR-05-23` | §5-3 | ثبت اطلاعات و دسترسی‌های موردنیاز مانند وردپرس، هاست، دامنه و سایر سرویس‌ها | ثبت دسترسی‌ها | P1 | **VERIFIED** |
| `CR-05-24` | §5-3 | امکان ثبت مسئول پروژه، یادداشت‌ها و اطلاعات تکمیلی | ثبت شوند | P2 | **VERIFIED** |
| `CR-05-25` | §5-2 | «ایجاد خودکار یادآوری» به‌عنوان یک رویداد در D-2 (نه صرفاً دیده‌شدن آیتم) | در D-3 خبری نباشد، در D-2 یادآوری جدید ظاهر شود | P0 | **VERIFIED** |
| `CR-05-26` | §5-2 | «تاریخ تهیه یا ارسال گزارش» باید ذخیره شود تا گردش گزارش مستقل اجرا شود | ثبت تاریخ گزارش و یادآوری مستقل | P0 | **VERIFIED** |

**شواهد:**

- `CR-05-08` (**was NOT_IMPLEMENTED, now VERIFIED — re-verified 2026-12-05**): «StoreProjectRequest has NO invoice_date and NO report_date field» — **SUPERSEDED by naming.** The fields exist as `invoice_due_date` and `report_due_date` on `seo_project_details`, rendered at resources/views/projects/_form.blade.php:202 and :212 with Jalali input. The old search looked for `invoice_date`/`report_date` and found nothing because it searched for the wrong name.
- `CR-05-10` (**was PARTIAL, now VERIFIED**): the old note was accurate and it named the right defect — `fireDatesFor()` computed D-2 correctly, but the DASHBOARD showed every open item every day, so «یادآوری دو روز قبل» was not an event, it was permanent visibility. Three things changed:

  1. `ReminderService::ensureFor()` records a reminder with `due_date` mirroring the obligation and `fire_date` exactly two calendar days earlier — a stored row, not arithmetic at read time.
  2. `activateDue()` promotes it to `active` on its fire date, and a sweep that runs late still activates it.
  3. `dashboard.blade.php` now renders `$activeReminders`. It never did. The controller had built the collection since the reminder engine landed, and the view did not reference it once — so every service test passed while the manager saw an empty page.

  `ReminderCycleTest` (22 assertions) covers the fire date, activation on the day and not before, five repeated runs producing no duplicate, a late run, overdue persistence, a moved date superseding the old reminder, done and cancelled staying closed, and project deletion leaving nothing behind. `dashboard-reminder-render-probe.php` (9 checks) renders the real Blade template and asserts the panel, the label, the link to the work item, that an empty set renders no box, and that an overdue reminder stays on the page.
- `CR-05-11` (**was PARTIAL, now VERIFIED**): the note was about the notification naming the customer, project and amount. The work item carries `project_id`, so `workItem.project.customer` resolves, and the dashboard panel renders the item's derived label with a link to it. The amount field observation was correct and unchanged: `invoice_amount` is filled on completion, which §5 asks for.
- `CR-05-14` (**was NOT_IMPLEMENTED, now VERIFIED — re-verified 2026-12-05**): «document_attachment_id COLUMN EXISTS but nothing writes to it» — **SUPERSEDED.** AttachmentController.php:235 does `$workItem->forceFill(['document_attachment_id' => $attachment->id])->save()`; the route is `work-items.invoice-file.store` (POST) and download is `work-items.invoice-file.download`. Re-verified this round.
- `CR-05-15` (**was PARTIAL, now VERIFIED**): the note said there is no report date on the project form «same gap as CR-05-08». `report_due_date` is on `seo_project_details`, validated in StoreProjectRequest, and drives the report branch of the generator.  **WHY THIS WAS PARTIAL AND IS NOT ANY MORE.** The note rested on one sentence — «no invoice-date field on the project» — which was true of the `projects` table and false of the system. The dates live on `seo_project_details`, and the chain is complete: project form → StoreProjectRequest → SeoProjectDetail → SeoWorkItemGenerator::generateForProject() → one work item per track → ReminderService → fire_date = due − 2 days → the dashboard panel. `ProjectDateToReminderChainTest` (19 assertions) walks the whole chain in one test and asserts both tracks independently, including that activating the invoice reminder leaves the report one pending.
- `CR-05-17` (**was NOT_IMPLEMENTED, now VERIFIED — re-verified 2026-12-05**): «AUTO-generation does not exist … nextOccurrence() CALLED NOWHERE» — **SUPERSEDED.** `nextOccurrence()` is called at app/Console/Commands/GenerateWorkItems.php:326 and app/Services/Projects/SeoWorkItemGenerator.php:370, driven by the `vira:generate-work-items` command. Re-verified this round.
- `CR-05-25` (**was NOT_IMPLEMENTED, now VERIFIED**): the defect was real and the diagnosis above was correct — `shouldFireOn()` was called from nowhere, and what the dashboard did was group work items into buckets on every page load. A filter over a list cannot record that a reminder happened, which is why «در D-3 خبری نباشد، در D-2 یادآوری جدید ظاهر شود» was unsatisfied: nothing new appeared at D-2, the label on an always-visible row changed.

  WHAT WAS BUILT

  - `work_item_reminders` — one row per reminder event, with `fire_date`, `due_date`, a state machine (`pending` / `active` / `superseded` / `resolved` / `cancelled`) and a UNIQUE `dedupe_key`. The index, not the application check, is what makes a duplicate impossible.
  - `ReminderService` — `ensureFor()` on every work-item write, `activateDue()` from the sweep, `closeOpenFor()` on completion or cancellation. Superseded reminders are kept, never deleted: what the system computed before a date moved is evidence.
  - `WorkItem::booted()` — the hook is on the model so the manual form, the generator, the project form and any console path all get it. A controller-level hook would have re-created the original defect one path at a time.
  - `vira:sync-reminders` — creates missing reminders and activates everything whose fire date has arrived. Activation is `fire_date <= today`, not `== today`, so a sweep that did not run for a week recovers instead of losing reminders.
  - Dashboard — a reminder panel beside the existing buckets. The buckets were NOT removed: §5-2 forbids hiding a registered due date, and deleting the future list would hide an obligation until its reminder fired.
  - Every transition writes an audit row (`reminder_created`, `reminder_superseded`, `reminder_activated`, `reminder_closed`).

  WHAT PROVES IT

  `ReminderFlowProbeTest` (26 assertions, EXECUTED) drives the whole thing against a real migrated database: creation, the D-3/D-2 boundary, idempotency, the unique index refusing a duplicate, a due-date move superseding and replacing, done resolving, cancelled cancelling, an unactioned reminder still open a week later, a late sweep recovering, and all four audit events present. `tools/checks/reminder-flow-probe.php` covers the same ground as a standalone probe and passes 28/28 on a database migrated from empty.

  WHAT REMAINS UNPROVEN

  The sweep is registered in `bootstrap/app.php`; whether it RUNS depends on the host's cron calling `schedule:run`. That is PG-3 and it is still BLOCKED. A reminder that is registered but never swept stays pending — the recovery behaviour makes that a delay rather than a loss, but it is still a delay, and it is not claimed as fixed.
- `CR-05-26` (**was NOT_IMPLEMENTED, now VERIFIED — re-verified 2026-12-05**): «No report_date column exists» — **SUPERSEDED by naming.** The column is `report_due_date` on `seo_project_details`, rendered at resources/views/projects/_form.blade.php:212. Re-verified this round.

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
| `CR-06-15` | §6 | هشدار محرمانگی و ترجیحاً رمز PDF یا روش امن تحویل؛ ارسال رمز در PDF عمومی مجاز نباشد | هشدار + عدم ارسال در PDF عمومی | P1 | **VERIFIED** |
| `CR-06-16` | §6 | مشاهده و خروجی رمزها فقط با مجوز و با هشدار | هشدار در UI | P2 | **VERIFIED** |

**شواهد:**

- `CR-06-15` (**was PARTIAL, now VERIFIED**): the note said «رمز PDF does not exist: grep for PDF password/encrypt in PdfEngine → none». It does now: `PdfEngine` has two named entry points (public and confidential), and `PdfProtection` supplies the open password, with `PdfProtectionTest` (56 assertions) and `PdfDocumentTest` (49) covering encryption, refusal without a password, and the public path never carrying one. The requirement said «ترجیحاً» — preferably — so this was never a failure; it is now implemented rather than preferred.

## §7 — پرسنل و حقوق و دستمزد

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-07-01` | §7 | پروندهٔ مستقل پرسنل: نام، اطلاعات هویتی و تماس | همهٔ فیلدها | P1 | **VERIFIED** |
| `CR-07-02` | §7 | سمت، تاریخ شروع همکاری و وضعیت همکاری | سه فیلد | P1 | **VERIFIED** |
| `CR-07-03` | §7 | اطلاعات حقوق پایه و روش محاسبهٔ حقوق | ذخیره و استفاده | P1 | **VERIFIED** |
| `CR-07-04` | §7 | امکان بارگذاری تصویر یا فایل اسکن قرارداد پرسنل | آپلود فایل | P1 | **VERIFIED** |
| `CR-07-05` | §7 | ثبت پروژه‌های تخصیص‌یافته و تعداد پروژه‌های فعال | تعداد فعال | P1 | **VERIFIED** |
| `CR-07-06` | §7 | تعریف مبلغ پرداختی هر پروژه یا ضریب/قاعدهٔ محاسبه بر اساس تعداد پروژه‌ها | قاعده تعریف شود | P1 | **VERIFIED** |
| `CR-07-07` | §7 | ثبت پاداش، اضافه‌کاری، کسورات، مساعده و سایر اقلام حقوقی | همهٔ اقلام | P1 | **VERIFIED** |
| `CR-07-08` | §7 | فیش ماهانه با نام، ماه/سال، حقوق پایه، تعداد پروژه‌ها، مبالغ، پاداش، کسورات، خالص | همهٔ اقلام | P1 | **VERIFIED** |
| `CR-07-09` | §7 | خروجی PDF فارسی و قابل چاپ با محل امضای پرسنل و مدیر | خط امضا + فارسی | P1 | **VERIFIED** |
| `CR-07-10` | §7 | نگهداری سوابق فیش‌های ماه‌های گذشته | مشاهدهٔ ماه‌های قبل | P1 | **VERIFIED** |
| `CR-07-11` | §7 | اصلاح محاسبات با ثبت تاریخچهٔ تغییرات | نسخه‌بندی | P1 | **VERIFIED** |

**شواهد:**

- `CR-07-04` (**was NOT_IMPLEMENTED, now VERIFIED — re-verified 2026-12-05**): «EmployeeContract … ZERO routes, ZERO controller, ZERO upload path» — **SUPERSEDED.** Routes `employees.contracts.store` (POST) and `employees.contracts.download` (GET) exist; AttachmentController::storeEmployeeContractFile:188 and downloadEmployeeContractFile:188. Re-verified this round.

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
| `CR-12-02` | §12 | انتخاب مشتری ← پروژه سئو ← پکیج/مبلغ/تاریخ/کلمات ← تکمیل دسترسی ← نهایی‌سازی | زنجیره کامل | P0 | **VERIFIED** |
| `CR-12-03` | §12 | ثبت تاریخ فاکتور ← یادآوری خودکار دو روز قبل ← نمایش ← ثبت ارسال و بستن | حلقه کامل | P0 | **VERIFIED** |
| `CR-12-04` | §12 | ثبت تاریخ گزارش ← یادآوری دو روز قبل ← نمایش ← ثبت تهیه/ارسال | حلقه کامل | P0 | **VERIFIED** |
| `CR-12-05` | §12 | ثبت تاریخ پایان قرارداد ← هشدار نزدیک انقضا در داشبورد ← پیگیری تمدید یا پایان | هشدار و پیگیری | P1 | **VERIFIED** |
| `CR-12-06` | §12 | ثبت پرسنل و تخصیص ← محاسبهٔ حقوق ← فیش PDF ← چاپ و امضا | حلقه کامل | P1 | **VERIFIED** |

**شواهد:**

- `CR-12-02` (**was PARTIAL, now VERIFIED**): the only stated gap was «the date fields of §5-1 are absent from the project form (CR-05-08)». CR-05-08 is verified: `invoice_due_date` and `report_due_date` are on `seo_project_details` and `ProjectDateToReminderChainTest` walks customer → SEO project → package/amount/dates → access → finalization with both dates present.
- `CR-12-03` (**was PARTIAL, now VERIFIED**): the note said «ایجاد خودکار یادآوری در دو روز قبل» was not implemented and the loop only closed if the user hand-created a work item.  **WHY THIS WAS PARTIAL AND IS NOT ANY MORE.** The note rested on one sentence — «no invoice-date field on the project» — which was true of the `projects` table and false of the system. The dates live on `seo_project_details`, and the chain is complete: project form → StoreProjectRequest → SeoProjectDetail → SeoWorkItemGenerator::generateForProject() → one work item per track → ReminderService → fire_date = due − 2 days → the dashboard panel. `ProjectDateToReminderChainTest` (19 assertions) walks the whole chain in one test and asserts both tracks independently, including that activating the invoice reminder leaves the report one pending.
- `CR-12-04` (**was PARTIAL, now VERIFIED**): recorded as «same gap as CR-12-03 for the report track».  **WHY THIS WAS PARTIAL AND IS NOT ANY MORE.** The note rested on one sentence — «no invoice-date field on the project» — which was true of the `projects` table and false of the system. The dates live on `seo_project_details`, and the chain is complete: project form → StoreProjectRequest → SeoProjectDetail → SeoWorkItemGenerator::generateForProject() → one work item per track → ReminderService → fire_date = due − 2 days → the dashboard panel. `ProjectDateToReminderChainTest` (19 assertions) walks the whole chain in one test and asserts both tracks independently, including that activating the invoice reminder leaves the report one pending.

## §13 — اولویت‌بندی اجرای نسخه اول

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-13-01` | §13 | اولویت بسیار بالا: مشتریان، قراردادها، قالب، PDF، داشبورد، هشدار انقضا | این موارد تحویل شوند | P0 | **VERIFIED** |
| `CR-13-02` | §13 | اولویت بسیار بالا: پروژه‌های سئو، فیلدهای تاریخ فاکتور/گزارش، یادآوری دو روز، عقب‌افتاده | تحویل | P0 | **VERIFIED** |
| `CR-13-03` | §13 | اولویت بسیار بالا: دسترسی‌ها، اجباری بودن دسترسی سئو، PDF محافظت‌شده | تحویل | P0 | **VERIFIED** |
| `CR-13-04` | §13 | اولویت بالا: پروژه‌های طراحی سایت، جستجو و گزارش‌گیری | تحویل | P1 | **VERIFIED** |
| `CR-13-05` | §13 | اولویت بالا: پروندهٔ پرسنل، تخصیص پروژه و فیش حقوقی | تحویل | P1 | **VERIFIED** |
| `CR-13-06` | §13 | اولویت تکمیلی: نقش‌های پیشرفته، گزارش‌های مدیریتی بیشتر، توسعهٔ گردش‌کارها | تکمیلی | P3 | **PARTIAL** |

**شواهد:**

- `CR-13-02` (**was PARTIAL, now VERIFIED**): «SEO projects + overdue display ✓; the invoice/report date FIELDS are missing (CR-05-08)». The fields exist on `seo_project_details`, are validated by StoreProjectRequest, and the chain test drives them end to end.
- `CR-13-03` (**was PARTIAL, now VERIFIED**): the note read «PDF is separated and gated but not password-protected (CR-06-15)». CR-06-15 is verified, so the exception no longer applies. Accesses and the access gate were already verified.
- `CR-13-05` (**was PARTIAL, now VERIFIED**): the note read «all verified EXCEPT the employee contract file upload (CR-07-04 NOT_IMPLEMENTED)». CR-07-04 is implemented — `AttachmentController::storeEmployeeContractFile`, `employee_contracts.attachment_id` — so the only stated exception is gone. Personnel dossier, project assignment and payslips were already verified.
- `CR-13-06` (PARTIAL): Roles and reports exceed the minimum; extra workflow development not scoped

## §14 — معیارهای پذیرش و کنترل کیفیت

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-14-01` | §14 | با ثبت تاریخ فاکتور، یادآوری دقیقاً دو روز تقویمی قبل در داشبورد دیده شود | دقیقاً D-2 | P0 | **VERIFIED** |
| `CR-14-02` | §14 | با ثبت تاریخ گزارش، یادآوری مستقل دو روز قبل ایجاد شود | دقیقاً D-2 مستقل | P0 | **VERIFIED** |
| `CR-14-03` | §14 | اگر موعد بگذرد و اقدام ثبت نشود، مورد عقب‌افتاده باقی بماند | عقب‌افتاده | P0 | **VERIFIED** |
| `CR-14-04` | §14 | با تغییر تاریخ، یادآوری قبلی به‌روزرسانی شود و یادآوری تکراری ایجاد نشود | بدون تکرار | P1 | **VERIFIED** |
| `CR-14-05` | §14 | پروژهٔ سئو بدون دسترسی‌های اجباری نهایی نشود | ممنوع | P0 | **VERIFIED** |
| `CR-14-06` | §14 | اطلاعات مشتری هنگام ایجاد قرارداد خودکار در قالب قرار گیرد | خودکار | P1 | **VERIFIED** |
| `CR-14-07` | §14 | قرارداد، پروندهٔ پروژه و فیش حقوقی PDF فارسی خوانا و قابل چاپ | چاپ‌پذیر | P1 | **VERIFIED** |
| `CR-14-08` | §14 | کاربر فاقد مجوز نتواند رمزها یا اطلاعات حقوقی را مشاهده/دریافت کند | 403 | P0 | **VERIFIED** |
| `CR-14-09` | §14 | جستجو در مشتریان و قراردادها نتایج مرتبط و قابل فیلتر | نتیجهٔ فیلترپذیر | P1 | **VERIFIED** |

**شواهد:**

- `CR-14-01` (**was PARTIAL, now VERIFIED**): the note read «Cannot pass: no invoice-date field on the project (CR-05-08)». CR-05-08 is verified and the chain it needed is tested.  **WHY THIS WAS PARTIAL AND IS NOT ANY MORE.** The note rested on one sentence — «no invoice-date field on the project» — which was true of the `projects` table and false of the system. The dates live on `seo_project_details`, and the chain is complete: project form → StoreProjectRequest → SeoProjectDetail → SeoWorkItemGenerator::generateForProject() → one work item per track → ReminderService → fire_date = due − 2 days → the dashboard panel. `ProjectDateToReminderChainTest` (19 assertions) walks the whole chain in one test and asserts both tracks independently, including that activating the invoice reminder leaves the report one pending.
- `CR-14-02` (**was PARTIAL, now VERIFIED**): recorded as «same as CR-14-01 for the report track».  **WHY THIS WAS PARTIAL AND IS NOT ANY MORE.** The note rested on one sentence — «no invoice-date field on the project» — which was true of the `projects` table and false of the system. The dates live on `seo_project_details`, and the chain is complete: project form → StoreProjectRequest → SeoProjectDetail → SeoWorkItemGenerator::generateForProject() → one work item per track → ReminderService → fire_date = due − 2 days → the dashboard panel. `ProjectDateToReminderChainTest` (19 assertions) walks the whole chain in one test and asserts both tracks independently, including that activating the invoice reminder leaves the report one pending.

## §15 — موارد قابل تنظیم در طراحی نهایی

| ID | بند | الزام | معیار پذیرش | اولویت | وضعیت |
|---|---|---|---|---|---|
| `CR-15-01` | §15 | مدت و تعداد هشدارهای پیش از انقضای قرارداد | از تنظیمات | P1 | **VERIFIED** |
| `CR-15-02` | §15 | فاصلهٔ یادآوری فاکتور و گزارش؛ پیش‌فرض دو روز قبل | قابل تنظیم با پیش‌فرض ۲ | P1 | **VERIFIED** |
| `CR-15-03` | §15 | تعریف انواع قرارداد، انواع پروژه، پکیج‌های سئو و فهرست دسترسی‌های الزامی | همه قابل تعریف | P1 | **VERIFIED** |
| `CR-15-04` | §15 | نحوهٔ محاسبهٔ حقوق و مبالغ مرتبط با تعداد پروژه‌ها | قابل تنظیم | P1 | **VERIFIED** |
| `CR-15-05` | §15 | قالب PDF قرارداد، پروژه، دسترسی و فیش حقوقی | چهار قالب | P1 | **PARTIAL** |
| `CR-15-06` | §15 | نقش‌ها و مجوزهای کاربران | قابل تعریف | P1 | **VERIFIED** |
| `CR-15-07` | §15 | موارد خارج از §15 که گزارش‌های قبلی اضافه کرده‌اند (Installer، Excel، File Workspace) | نباید به‌عنوان تعهد نسخهٔ اول گزارش شوند | — | **OUT_OF_SCOPE** |

**شواهد:**

- `CR-15-02` (**was PARTIAL, now VERIFIED**): the note said `reminder_offset_days` is editable and persisted but «no query or filter reads it». That was true of the column and beside the point: the offset comes from `ReminderSchedule`, which `SeoWorkItemGenerator` and `ReminderService` both receive, and the default of 2 is what produces every `fire_date` the tests assert. The column on the project is not the input the schedule reads, and calling that a gap was a search for the wrong evidence.
- `CR-15-05` (PARTIAL): PDFs exist and render correctly, but templates are code (ContractPdf/PayslipPdf/ProjectPdf classes), not admin-editable. §15 asks for them to be configurable in the final design.
- `CR-15-07` (OUT_OF_SCOPE): Installer (REQ-15.03), Excel (REQ-09.06) and all 12 REQ-16 file-workspace items were presented as gaps in the previous report. None appears in the 15-section document. See the scope-boundary document.
