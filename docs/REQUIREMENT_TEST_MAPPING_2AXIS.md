| req | title | TEST axis | IMPLEMENTATION axis | ids declared | ids implemented | suites |
|---|---|---|---|---:|---:|---|
| `REQ-01.01` | استقلال کامل نرم‌افزار از وردپرس | **VERIFIED** | lifecycle says designed; all 2 named files exist | 3 | 0 | composer-integrity |
| `REQ-01.02` | دیتابیس مستقل و ساب‌دامین مستقل | **VERIFIED** | lifecycle says designed; all 2 named files exist | 1 | 0 | — |
| `REQ-01.03` | فایل‌های حساس خارج از Document Root | **PARTIAL** | lifecycle says designed; no file named as evidence | 1 | 0 | — |
| `REQ-01.04` | تاب‌آوری CRM در قطعی سایت اصلی | **NOT_VERIFIED** | lifecycle says designed; no file named as evidence | 0 | 0 | — |
| `REQ-02.01` | شاخص‌های داشبورد | **PARTIAL** | lifecycle says in-analysis; no file named as evidence | 3 | 0 | — |
| `REQ-02.02` | کارتابل تفکیک‌شده | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 4 | 0 | run-all, work-item-flow |
| `REQ-02.03` | ناوبری مستقیم از اعلان به رکورد | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 1 | 0 | phase4-integration |
| `REQ-02.04` | هشدار انقضای قرارداد با آستانه قابل تنظیم | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 0 | — |
| `REQ-02.05` | داشبورد خلوت و کاربردی | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 0 | work-item-flow, work-item-report |
| `REQ-03.01` | پرونده مشتری حقیقی | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 0 | — |
| `REQ-03.02` | پرونده مشتری حقوقی | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 0 | — |
| `REQ-03.03` | فرم پویا بر اساس نوع شخص | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 0 | customer-create |
| `REQ-03.04` | چرخه عمر مشتری | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 0 | customer-create |
| `REQ-03.05` | جلوگیری از ثبت مشتری تکراری | **PARTIAL** | lifecycle says in-analysis; no file named as evidence | 1 | 0 | — |
| `REQ-03.06` | جستجوی مشتری بر اساس نام/تماس/شناسه/دامنه | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 3 | 0 | global-search |
| `REQ-03.07` | پرونده مرکزی مشتری 360° | **PARTIAL** | lifecycle says in-analysis; all 3 named files exist | 1 | 0 | crud-flow |
| `REQ-03.08` | یک‌بار ثبت اطلاعات مشتری | **PARTIAL** | lifecycle says in-analysis; no file named as evidence | 1 | 1 | — |
| `REQ-04.01` | مدل داده قرارداد | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 1 | — |
| `REQ-04.02` | وضعیت‌های قرارداد | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 1 | contract-report |
| `REQ-04.03` | چند قرارداد برای یک مشتری + اتصال به پرونده | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 1 | — |
| `REQ-04.04` | بانک قالب قرارداد | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 1 | contracts-flow |
| `REQ-04.05` | موتور Template قرارداد | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 1 | — |
| `REQ-04.06` | ویرایش متن قرارداد پیش از نهایی‌سازی | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 1 | 1 | contracts-flow |
| `REQ-04.07` | تثبیت نسخه نهایی قرارداد | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 2 | — |
| `REQ-04.08` | تاریخچه و نسخه‌های قرارداد | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 3 | 3 | contracts-flow |
| `REQ-04.09` | جستجو و فیلتر قرارداد | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 1 | contracts-flow |
| `REQ-04.10` | ثبت تمدید قرارداد | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 1 | contracts-flow |
| `REQ-05.01` | اتصال پروژه به مشتری و قرارداد + فرم نوع‌محور | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 2 | project-flow |
| `REQ-05.02` | فیلدهای پروژه سئو | **VERIFIED** | lifecycle says in-analysis; all 4 named files exist | 2 | 2 | migration-safety, seo-website |
| `REQ-05.03` | مدیریت ساختارمند کلمات کلیدی | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 1 | project-keyword |
| `REQ-05.04` | فیلدهای پروژه طراحی سایت | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 2 | project-flow |
| `REQ-05.05` | تخصیص مسئول/کارشناس به پروژه | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 1 | expert-workload, project-assignment |
| `REQ-06.01` | مدیریت دسترسی‌های پروژه | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 1 | credential-flow |
| `REQ-06.02` | فهرست دسترسی‌های اجباری سئو | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 2 | — |
| `REQ-06.03` | رمزنگاری رمزها (AES-256-GCM) | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 4 | 3 | — |
| `REQ-06.04` | Audit مشاهده و دریافت خروجی محرمانه | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 2 | audit-log-page |
| `REQ-06.05` | PDF محرمانه دسترسی‌ها | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 4 | 2 | credential-export-audit |
| `REQ-06.06` | جداسازی اطلاعات عمومی و محرمانه پروژه | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 2 | 1 | — |
| `REQ-06.07` | هشدار محرمانگی روی فایل حاوی رمز | **PARTIAL** | lifecycle says in-analysis; all 1 named files exist | 1 | 1 | pdf-flow |
| `REQ-07.01` | پرونده پرسنل | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 0 | payroll-flow |
| `REQ-07.02` | قواعد قابل تنظیم حقوق (بدون فرمول خودساخته) | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 2 | — |
| `REQ-07.03` | فیش حقوقی ماهانه (PDF فارسی RTL) | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 3 | 3 | — |
| `REQ-07.04` | تاریخچه و تثبیت فیش‌ها | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 2 | payroll-flow |
| `REQ-07.05` | دسترسی مستقل اطلاعات حقوقی | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 1 | — |
| `REQ-08.01` | مدل یادداشت | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 0 | — |
| `REQ-08.02` | چرخه عمر یادداشت | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 3 | 0 | — |
| `REQ-09.01` | جستجوی سراسری | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 0 | global-search |
| `REQ-09.02` | فیلترهای قرارداد و پروژه | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 2 | 2 | contracts-flow |
| `REQ-09.03` | گزارش فاکتور و گزارش | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 0 | accounting-flow |
| `REQ-09.04` | گزارش قراردادها و پرسنل | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 2 | 0 | work-item-report |
| `REQ-09.05` | خروجی PDF الزامی | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 4 | 3 | pdf-flow |
| `REQ-09.06` | خروجی Excel تکمیلی | **PARTIAL** | lifecycle says not-started; all 3 named files exist | 3 | 0 | xlsx-flow |
| `REQ-10.01` | نسخه اول: فقط مدیر اصلی | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 0 | login-flow |
| `REQ-10.02` | نقش‌های نمونه آینده (فعال‌سازی با تأیید کارفرما) | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 0 | admin-config |
| `REQ-10.03` | مجوزهای مستقل به تفکیک حوزه | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 0 | — |
| `REQ-10.09` | نسخه پشتیبان منظم از پایگاه داده و فایل‌های بارگذاری‌شده | **BLOCKED** | lifecycle says implemented; all 3 named files exist | 3 | 2 | — |
| `REQ-10.04` | Audit Log رویدادهای مهم | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 3 | 1 | audit-log-page |
| `REQ-10.05` | الزامات امنیتی پایه | **PARTIAL** | lifecycle says in-analysis; all 2 named files exist | 7 | 0 | security-headers |
| `REQ-10.06` | امنیت فایل‌های آپلودی و IDOR | **PARTIAL** | lifecycle says in-analysis; all 2 named files exist | 3 | 0 | attachments-flow |
| `REQ-10.07` | سیاست رمز و مدیریت نشست | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 0 | security-deployment |
| `REQ-11.01` | UI فارسی RTL اختصاصی | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 0 | ui-modules |
| `REQ-11.02` | Design System مشترک | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 1 | 0 | design-system |
| `REQ-11.03` | فونت فارسی پایدار و قانونی | **VERIFIED** | lifecycle says designed; no file named as evidence | 1 | 0 | — |
| `REQ-11.04` | تاریخ شمسی ورود/نمایش + ذخیره استاندارد | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 10 | 0 | — |
| `REQ-11.05` | حالت‌های Loading/Empty/Success/Error و اعتبارسنجی | **PARTIAL** | lifecycle says in-analysis; no file named as evidence | 2 | 0 | — |
| `REQ-12.01` | یادآوری فاکتور دو روز تقویمی قبل | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 0 | accounting-flow |
| `REQ-12.02` | یادآوری روز سررسید فاکتور و عقب‌افتادگی | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 2 | 0 | accounting-flow |
| `REQ-12.03` | ثبت انجام فاکتور | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 1 | 0 | — |
| `REQ-12.04` | یادآوری گزارش سئو (۲ روز قبل + روز موعد + عقب‌افتادگی) | **VERIFIED** | lifecycle says in-analysis; all 2 named files exist | 3 | 0 | — |
| `REQ-12.05` | استقلال یادآوری فاکتور و گزارش + چند دوره | **PARTIAL** | lifecycle says in-analysis; no file named as evidence | 3 | 0 | — |
| `REQ-12.06` | تغییر تاریخ: بازمحاسبه بدون تکرار، حفظ سوابق | **PARTIAL** | lifecycle says in-analysis; no file named as evidence | 3 | 0 | — |
| `REQ-12.07` | زمان‌بندی واقعی، Idempotent و قابل مشاهده | **BLOCKED** | lifecycle says in-analysis; all 3 named files exist | 5 | 0 | reminder-e2e, scheduler-flow |
| `REQ-12.08` | تعریف روز تقویمی و Timezone | **BLOCKED** | lifecycle says in-analysis; all 3 named files exist | 5 | 0 | — |
| `REQ-12.09` | ثبت مشخصات و فایل فاکتور پس از ارسال | **PARTIAL** | lifecycle says in-analysis; no file named as evidence | 1 | 0 | — |
| `REQ-09.07` | گزارش تعداد پروژه‌های فعال هر کارشناس | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 1 | 0 | expert-workload |
| `REQ-13.01` | مرحله‌بندی و گیت تأیید | **VERIFIED** | lifecycle says designed; all 1 named files exist | 0 | 0 | — |
| `REQ-13.02` | بازبینی و تأیید هاست مقصد | **BLOCKED** | lifecycle says in-analysis; no file named as evidence | 2 | 0 | — |
| `REQ-14.01` | تست واقعی، بدون Pass صوری | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 1 | 0 | phase4-integration |
| `REQ-14.02` | Requirements Traceability Matrix | **VERIFIED** | lifecycle says designed; all 1 named files exist | 1 | 0 | — |
| `REQ-15.01` | تنظیمات مدیریتی سامانه | **PARTIAL** | lifecycle says in-analysis; all 1 named files exist | 5 | 3 | admin-config |
| `REQ-15.02` | Backup و Restore تست‌شده | **VERIFIED** | lifecycle says in-analysis; all 1 named files exist | 7 | 0 | — |
| `REQ-15.03` | Installer امن | **OUT_OF_SCOPE** | not built — out of scope | 2 | 0 | — |
| `REQ-15.04` | مهاجرت و نسخه‌بندی | **PARTIAL** | lifecycle says designed; all 1 named files exist | 1 | 0 | — |
| `REQ-15.05` | تنظیمات محیطی (بدون Hardcode) | **PARTIAL** | lifecycle says designed; no file named as evidence | 2 | 1 | — |
| `REQ-15.06` | بسته مستندات فنی و کاربری | **PARTIAL** | lifecycle says in-analysis; no file named as evidence | 0 | 0 | — |
| `REQ-16.01` | فضای کاری سازمانی به‌عنوان دامنهٔ اصلی محصول | **OUT_OF_SCOPE** | not built — out of scope | 0 | 0 | — |
| `REQ-16.02` | File Explorer با تمام قابلیت‌های ناوبری و عملیات | **OUT_OF_SCOPE** | not built — out of scope | 0 | 0 | — |
| `REQ-16.03` | مجوزهای Granular با وراثت و Deny/Allow صریح | **OUT_OF_SCOPE** | not built — out of scope | 0 | 0 | — |
| `REQ-16.04` | نسخه‌بندی غیرمخرب با هش و Restore به‌صورت نسخهٔ جدید | **OUT_OF_SCOPE** | not built — out of scope | 0 | 0 | — |
| `REQ-16.05` | قفل‌گذاری واقعی و سرور-محور بدون Lost Update | **OUT_OF_SCOPE** | not built — out of scope | 0 | 0 | — |
| `REQ-16.06` | WebDAV روی VPS مستقل با CRM به‌عنوان تنها مرجع مجوز | **BLOCKED** | lifecycle says in-analysis; no file named as evidence | 0 | 0 | — |
| `REQ-16.07` | Storage جدا از CRM با Backend قابل تعویض | **OUT_OF_SCOPE** | not built — out of scope | 0 | 0 | — |
| `REQ-16.08` | آپلود تکه‌ای/قابل ادامه با تأیید هش و بدون فایل یتیم | **OUT_OF_SCOPE** | not built — out of scope | 0 | 0 | — |
| `REQ-16.09` | اتصال فایل به موجودیت‌های CRM بدون دور زدن مجوز | **OUT_OF_SCOPE** | not built — out of scope | 0 | 0 | — |
| `REQ-16.10` | مدل تهدید و کنترل‌های امنیتی فایل | **OUT_OF_SCOPE** | not built — out of scope | 0 | 0 | — |
| `REQ-16.11` | طبقه‌بندی و Retention با Recycle Bin | **OUT_OF_SCOPE** | not built — out of scope | 0 | 0 | — |
| `REQ-16.12` | Online Office و ویرایش هم‌زمان (F3) | **OUT_OF_SCOPE** | not built — out of scope | 0 | 0 | — |

| TEST axis | requirements |
|---|---:|
| BLOCKED | 5 |
| NOT_VERIFIED | 1 |
| OUT_OF_SCOPE | 12 |
| PARTIAL | 17 |
| VERIFIED | 62 |
| **total** | **97** |
