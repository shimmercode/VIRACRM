# پوشش تست الزامات — ۹۳ ردیف بدون تست

> تولیدشده توسط `tools/reconciliation/test-coverage-matrix.mjs` از
> `REQUIREMENT_STATUS_SPLIT.json`، `TEST_SUITE_EVIDENCE.json` و `decisions.json`.
> هیچ ردیفی PASS یا پوشش‌یافته علامت نمی‌خورد؛ این‌ها الزاماً همان ردیف‌هایی‌اند
> که تست اجراشده ندارند.

## خلاصه

| سنجه | مقدار |
|---|---:|
| ردیف بدون تست | 93 |
| با متن الزام از منبع | 38 |
| با ردیف CR قابل ارجاع | 38 |
| بدون ردیف CR (ردیابی ناقص در پاس‌های قبل) | 55 |
| مسدود | 2 |

### به ترتیب اولویت شما

| اولویت | حوزه | تعداد |
|---|---|---:|
| 1 — قراردادها | | 10 |
| 3 — پروژه‌ها و گردش‌کار سئو | | 7 |
| 4 — یادآوری‌ها | | 6 |
| 5 — دسترسی‌ها و فایل‌های محرمانه | | 6 |
| 5 — اسناد و PDF | | 7 |
| 6 — حقوق و فیش حقوقی | | 5 |
| 7 — کاربران، مجوزها و امنیت | | 4 |
| 8 — اصول عمومی | | 6 |
| 8 — رابط کاربری | | 6 |
| 8 — بومی‌سازی | | 6 |
| 8 — معیار پذیرش | | 9 |
| 8 — پیکربندی | | 6 |
| 8 — داشبورد | | 8 |
| 8 — یادداشت‌ها | | 5 |
| 8 — جمع‌بندی | | 2 |

## جدول کامل

ستون «اجرا» عمداً `NOT_RUN` است: این ردیف‌ها همان‌هایی‌اند که تست اجراشده ندارند.
نوشتن هر چیز دیگری در آن ستون، همان خطایی است که این پاس برای حذفش انجام می‌شود.

| # | اولویت | REQ | CR | متن الزام | پیاده‌سازی | مسیر کد | سطح لازم | اجرا | ریسک | دلیل اجرا نشدن |
|---:|---:|---|---|---|---|---|---|---|---|---|
| 1 | 1 | `REQ-4-01` | `CR-04-01` | ثبت چند قرارداد برای یک مشتری و اتصال به پرونده | PRESENT | `Contract.php`<br>`Customer.php`<br>`CustomerContact.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 2 | 1 | `REQ-4-02` | `CR-04-02` | تعریف عنوان، نوع، طرف اول، طرف دوم، مبلغ، تاریخ شروع/پایان،  | PRESENT | `Contract.php`<br>`Project.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 3 | 1 | `REQ-4-03` | `CR-04-03` | وضعیت‌ها: پیش‌نویس، فعال، در آستانه انقضا، پایان‌یافته، تمدی | PRESENT | `ContractStatus.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 4 | 1 | `REQ-4-04` | `CR-04-04` | تعریف قالب‌های قراردادی قابل ویرایش و استفادهٔ مجدد | PRESENT | `ContractTemplateController.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 5 | 1 | `REQ-4-05` | `CR-04-05` | جایگذاری خودکار اطلاعات مشتری (نام، مشخصات هویتی، نشانی) | PRESENT | `ContractRenderer.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 6 | 1 | `REQ-4-06` | `CR-04-06` | ویرایش متن پیش از نهایی‌سازی و ذخیره نسخهٔ نهایی | PRESENT | `ContractFinalizer.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 7 | 1 | `REQ-4-07` | `CR-04-07` | خروجی PDF مرتب و رسمی با پشتیبانی کامل فارسی و راست‌چین | PRESENT | `ContractPdf.php`<br>`PdfEngine.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 8 | 1 | `REQ-4-08` | `CR-04-08` | بارگذاری فایل اسکن‌شده یا نسخهٔ امضاشدهٔ قرارداد و نگهداری د | PRESENT | _نامشخص_ | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 9 | 1 | `REQ-4-09` | `CR-04-09` | فهرست یکپارچه با جستجو و فیلتر بر اساس مشتری، نوع، وضعیت، تا | PRESENT | `Contract.php`<br>`Project.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 10 | 1 | `REQ-4-10` | `CR-04-10` | نمایش سوابق تمدید و تغییرات بدون از بین رفتن نسخه‌های قبلی | PRESENT | `Contract.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 11 | 3 | `REQ-5-03` | `CR-05-03` | قرارداد مرتبط و پکیج یا سطح خدمات | PRESENT | `SeoProjectDetail.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 12 | 3 | `REQ-5-04` | `CR-05-04` | مبلغ قرارداد و توضیحات مالی | PRESENT | `SeoProjectDetail.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 13 | 3 | `REQ-5-06` | `CR-05-06` | فهرست کلمات کلیدی هدف و تعداد کلمات | PRESENT | `ProjectKeyword.php`<br>`SeoProjectDetail.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 14 | 3 | `REQ-5-21` | `CR-05-21` | ثبت نام پروژه، مشتری، دامنه، نوع وب‌سایت و شرح خدمات | PRESENT | `DesignProjectDetail.php` | Feature | NOT_RUN | MEDIUM | NOT_WRITTEN |
| 15 | 3 | `REQ-5-22` | `CR-05-22` | اتصال به قرارداد و ثبت مبلغ، تاریخ شروع/پایان و وضعیت | PRESENT | `Contract.php`<br>`Project.php` | Feature | NOT_RUN | MEDIUM | NOT_WRITTEN |
| 16 | 3 | `REQ-5-23` | `CR-05-23` | ثبت اطلاعات و دسترسی‌های موردنیاز مانند وردپرس، هاست، دامنه  | PRESENT | `DesignProjectDetail.php`<br>`Project.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 17 | 3 | `REQ-5-24` | `CR-05-24` | امکان ثبت مسئول پروژه، یادداشت‌ها و اطلاعات تکمیلی | PRESENT | _نامشخص_ | Feature | NOT_RUN | MEDIUM | NOT_WRITTEN |
| 18 | 4 | `REQ-12-01` | — | — (ردیف CR ندارد) | PRESENT | `Customer.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 19 | 4 | `REQ-12-02` | — | — (ردیف CR ندارد) | PRESENT | `Customer.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 20 | 4 | `REQ-12-03` | — | — (ردیف CR ندارد) | PRESENT | `Invoice.php`<br>`ReminderSchedule.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 21 | 4 | `REQ-12-04` | — | — (ردیف CR ندارد) | PRESENT | `WorkItem.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 22 | 4 | `REQ-12-05` | — | — (ردیف CR ندارد) | PRESENT | `Contract.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 23 | 4 | `REQ-12-06` | — | — (ردیف CR ندارد) | PRESENT | `Employee.php`<br>`PayrollCalculator.php`<br>`PayslipPdf.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 24 | 5 | `REQ-6-03` | `CR-06-03` | دسترسی هاست: نشانی پنل، نام کاربری، رمز، توضیحات | PRESENT | `ProjectCredential.php`<br>`User.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 25 | 5 | `REQ-6-04` | `CR-06-04` | دسترسی دامنه و پنل ثبت‌کنندهٔ دامنه | PRESENT | _نامشخص_ | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 26 | 5 | `REQ-6-06` | `CR-06-06` | اطلاعات دسترسی یا دعوت‌نامه Google Analytics | PRESENT | _نامشخص_ | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 27 | 5 | `REQ-6-07` | `CR-06-07` | سایر دسترسی‌ها و سرویس‌ها به‌صورت فیلد قابل تعریف | PRESENT | _نامشخص_ | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 28 | 5 | `REQ-6-08` | `CR-06-08` | تعریف فهرست دسترسی‌های ضروری و جلوگیری از نهایی‌سازی تا تکمی | PRESENT | `FinalizationGate.php` | Feature | NOT_RUN | HIGH | NOT_WRITTEN |
| 29 | 5 | `REQ-6-10` | `CR-06-12` | رمزنگاری رمزها در پایگاه داده | BLOCKED | `CredentialVault.php`<br>`EnvelopeEncrypter.php` | Feature | NOT_RUN | HIGH | BLOCKED |
| 30 | 5 | `REQ-9-01` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 31 | 5 | `REQ-9-02` | — | — (ردیف CR ندارد) | PRESENT | `Contract.php`<br>`Project.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 32 | 5 | `REQ-9-03` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 33 | 5 | `REQ-9-04` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 34 | 5 | `REQ-9-05` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 35 | 5 | `REQ-9-06` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 36 | 5 | `REQ-9-07` | — | — (ردیف CR ندارد) | PRESENT | `Contract.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 37 | 6 | `REQ-7-02` | `CR-07-02` | سمت، تاریخ شروع همکاری و وضعیت همکاری | PRESENT | _نامشخص_ | Unit+Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 38 | 6 | `REQ-7-03` | `CR-07-03` | اطلاعات حقوق پایه و روش محاسبهٔ حقوق | PRESENT | _نامشخص_ | Unit+Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 39 | 6 | `REQ-7-05` | `CR-07-05` | ثبت پروژه‌های تخصیص‌یافته و تعداد پروژه‌های فعال | PRESENT | `Project.php` | Unit+Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 40 | 6 | `REQ-7-06` | `CR-07-06` | تعریف مبلغ پرداختی هر پروژه یا ضریب/قاعدهٔ محاسبه بر اساس تع | PRESENT | `Payment.php`<br>`PayrollCalculator.php` | Unit+Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 41 | 6 | `REQ-7-07` | `CR-07-07` | ثبت پاداش، اضافه‌کاری، کسورات، مساعده و سایر اقلام حقوقی | PRESENT | `Contract.php`<br>`Payslip.php` | Unit+Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 42 | 7 | `REQ-10-01` | `CR-10-01` | تعریف مدیر کل و کاربران داخلی با نام کاربری اختصاصی | PRESENT | _نامشخص_ | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 43 | 7 | `REQ-10-02` | `CR-10-02` | سطح دسترسی جداگانه برای مشتریان، قراردادها، پروژه‌ها، دسترسی | PRESENT | _نامشخص_ | Feature | NOT_RUN | HIGH | NOT_WRITTEN |
| 44 | 7 | `REQ-10-03` | `CR-10-03` | محدود کردن مشاهده/ویرایش اطلاعات مالی و رمزهای دسترسی | PRESENT | `Money.php` | Feature | NOT_RUN | HIGH | NOT_WRITTEN |
| 45 | 7 | `REQ-10-06` | `CR-10-06` | استفاده از اتصال امن، سیاست رمز عبور مناسب | BLOCKED | `ContractTemplate.php`<br>`ContractType.php`<br>`CostCenter.php` | Integration (blocked) | NOT_RUN | HIGH | BLOCKED |
| 46 | 8 | `REQ-1-01` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 47 | 8 | `REQ-1-02` | — | — (ردیف CR ندارد) | PRESENT | `Contract.php`<br>`Customer.php`<br>`CustomerContact.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 48 | 8 | `REQ-1-03` | — | — (ردیف CR ندارد) | PRESENT | `AttachmentController.php`<br>`WorkItemController.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 49 | 8 | `REQ-1-04` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 50 | 8 | `REQ-1-05` | — | — (ردیف CR ندارد) | PRESENT | `Role.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 51 | 8 | `REQ-1-06` | — | — (ردیف CR ندارد) | PRESENT | `CredentialVault.php`<br>`EnvelopeEncrypter.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 52 | 8 | `REQ-11-01` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NEEDS_A_BROWSER |
| 53 | 8 | `REQ-11-02` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NEEDS_A_BROWSER |
| 54 | 8 | `REQ-11-03` | — | — (ردیف CR ندارد) | PARTIAL | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | PARTIAL |
| 55 | 8 | `REQ-11-04` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NEEDS_A_BROWSER |
| 56 | 8 | `REQ-11-05` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NEEDS_A_BROWSER |
| 57 | 8 | `REQ-11-06` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NEEDS_A_BROWSER |
| 58 | 8 | `REQ-13-01` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 59 | 8 | `REQ-13-02` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 60 | 8 | `REQ-13-03` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 61 | 8 | `REQ-13-04` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 62 | 8 | `REQ-13-05` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 63 | 8 | `REQ-13-06` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 64 | 8 | `REQ-14-01` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 65 | 8 | `REQ-14-02` | — | — (ردیف CR ندارد) | PRESENT | `WorkItem.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 66 | 8 | `REQ-14-03` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 67 | 8 | `REQ-14-04` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 68 | 8 | `REQ-14-05` | — | — (ردیف CR ندارد) | PRESENT | `FinalizationGate.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 69 | 8 | `REQ-14-06` | — | — (ردیف CR ندارد) | PRESENT | `Contract.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 70 | 8 | `REQ-14-07` | — | — (ردیف CR ندارد) | PRESENT | `Contract.php`<br>`PdfEngine.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 71 | 8 | `REQ-14-08` | — | — (ردیف CR ندارد) | PARTIAL | `Permission.php` | Feature | NOT_RUN | LOW-MEDIUM | PARTIAL |
| 72 | 8 | `REQ-14-09` | — | — (ردیف CR ندارد) | PRESENT | `Customer.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 73 | 8 | `REQ-15-01` | `CR-15-01` | مدت و تعداد هشدارهای پیش از انقضای قرارداد | PARTIAL | _نامشخص_ | Feature | NOT_RUN | MEDIUM-HIGH | PARTIAL |
| 74 | 8 | `REQ-15-02` | `CR-15-02` | فاصلهٔ یادآوری فاکتور و گزارش؛ پیش‌فرض دو روز قبل | PRESENT | _نامشخص_ | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 75 | 8 | `REQ-15-03` | `CR-15-03` | تعریف انواع قرارداد، انواع پروژه، پکیج‌های سئو و فهرست دسترس | PRESENT | `Contract.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 76 | 8 | `REQ-15-04` | `CR-15-04` | نحوهٔ محاسبهٔ حقوق و مبالغ مرتبط با تعداد پروژه‌ها | PRESENT | `PayrollCalculator.php` | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 77 | 8 | `REQ-15-05` | `CR-15-05` | قالب PDF قرارداد، پروژه، دسترسی و فیش حقوقی | PARTIAL | _نامشخص_ | Feature | NOT_RUN | MEDIUM-HIGH | PARTIAL |
| 78 | 8 | `REQ-15-06` | `CR-15-06` | نقش‌ها و مجوزهای کاربران | PRESENT | _نامشخص_ | Feature | NOT_RUN | MEDIUM-HIGH | NOT_WRITTEN |
| 79 | 8 | `REQ-2-01` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 80 | 8 | `REQ-2-02` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 81 | 8 | `REQ-2-03` | — | — (ردیف CR ندارد) | PARTIAL | `Contract.php` | Feature/E2E | NOT_RUN | LOW-MEDIUM | PARTIAL |
| 82 | 8 | `REQ-2-04` | — | — (ردیف CR ندارد) | PRESENT | `ReminderSchedule.php` | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 83 | 8 | `REQ-2-05` | — | — (ردیف CR ندارد) | PRESENT | `Invoice.php`<br>`Note.php` | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 84 | 8 | `REQ-2-06` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 85 | 8 | `REQ-2-07` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 86 | 8 | `REQ-2-08` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature/E2E | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 87 | 8 | `REQ-8-01` | — | — (ردیف CR ندارد) | PRESENT | `NoteController.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 88 | 8 | `REQ-8-02` | — | — (ردیف CR ندارد) | PRESENT | `Note.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 89 | 8 | `REQ-8-03` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 90 | 8 | `REQ-8-04` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 91 | 8 | `REQ-8-05` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 92 | 8 | `REQ-ج-01` | — | — (ردیف CR ندارد) | PRESENT | _نامشخص_ | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |
| 93 | 8 | `REQ-ج-02` | — | — (ردیف CR ندارد) | PRESENT | `Invoice.php` | Feature | NOT_RUN | LOW-MEDIUM | NOT_WRITTEN |


## وابستگی‌های لازم برای نوشتن این تست‌ها

همهٔ ردیف‌ها به یک دیتابیس مهاجرت‌داده‌شده نیاز دارند (`tests/run.php` می‌سازد).
علاوه بر آن:

- a finalized contract and a contract PDF engine — 10 ردیف
- a project whose SEO dates are set — 9 ردیف
- a user with each permission the dashboard reads — 8 ردیف
- a project with SEO detail dates, which is what generates obligations — 7 ردیف
- the PDF engine and a seeded template for each document kind — 7 ردیف
- every step of the chain before it in this table — 6 ردیف
- an encrypted credential and VIRA_CREDENTIAL_KEY set in the environment — 6 ردیف
- the private-files disk writable — 6 ردیف
- two customer records to compare — 6 ردیف
- a browser at the widths the visual record uses — 6 ردیف
- the sections it prioritises — 6 ردیف
- a settings row per configurable value — 6 ردیف
- a payroll rule and one issued payslip — 5 ردیف
- a user with a role that grants only the permission under test — 4 ردیف

## دلیل اجرا نشدن تست، در چهار دسته

- `NOT_WRITTEN` — 81 ردیف
- `NEEDS_A_BROWSER` — 5 ردیف
- `PARTIAL` — 5 ردیف
- `BLOCKED` — 2 ردیف


## 44 ردیفی که مسیر کدشان مکانیکی پیدا نشد

این‌ها الزاماتی دربارهٔ یک enum، یک مقدار lookup بذرشده، یا یک عنصر رابط
کاربری‌اند: نه روت‌اند، نه نام کلاس، نه مجموعه‌ای از ستون‌های مدل. پیدا کردنشان
با یک `grep` چند ثانیه است، ولی نوشتن مسیر حدسی در ستون بازبینی یعنی شمارهٔ
فایلی که کسی دوباره بررسی نمی‌کند. `UNRESOLVED` صادقانه است.

- `REQ-۴-08` — بارگذاری فایل اسکن‌شده یا نسخهٔ امضاشدهٔ قرارداد و نگهداری در پرونده
- `REQ-۵-24` — امکان ثبت مسئول پروژه، یادداشت‌ها و اطلاعات تکمیلی
- `REQ-۶-04` — دسترسی دامنه و پنل ثبت‌کنندهٔ دامنه
- `REQ-۶-06` — اطلاعات دسترسی یا دعوت‌نامه Google Analytics
- `REQ-۶-07` — سایر دسترسی‌ها و سرویس‌ها به‌صورت فیلد قابل تعریف
- `REQ-۹-01` — (بدون ردیف CR)
- `REQ-۹-03` — (بدون ردیف CR)
- `REQ-۹-04` — (بدون ردیف CR)
- `REQ-۹-05` — (بدون ردیف CR)
- `REQ-۹-06` — (بدون ردیف CR)
- `REQ-۷-02` — سمت، تاریخ شروع همکاری و وضعیت همکاری
- `REQ-۷-03` — اطلاعات حقوق پایه و روش محاسبهٔ حقوق
- …و 32 ردیف دیگر

## آنچه این جدول نمی‌گوید

نمی‌گوید این الزامات کار نمی‌کنند. بیشترشان کد دارند و شاهد منبع دارند؛
می‌گوید **هیچ تست اجراشده‌ای آن رفتار را نسنجیده**، و این با «کار می‌کند»
یکی نیست.

ستون «مسیر کد» از نام کلاس‌های داخل متن شاهد پیدا شده، نه از نگاشت دستی.
اگر خالی است یعنی در متن شاهد نام کلاسی نبوده که در `app/` وجود داشته باشد —
نه اینکه کدی وجود ندارد.

