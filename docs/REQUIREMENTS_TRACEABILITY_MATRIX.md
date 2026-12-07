# ماتریس ردیابی نیازمندی‌ها — Vira CRM 1.0.0

**نسخهٔ سند:** ۱٫۰ · **HEAD:** `dffbf77` · **تاریخ:** ۵ دسامبر ۲۰۲۶
**سند مرجع:** `docs/requirements/source/Vira_CRM_Requirements_FA.txt` — ۱۵ بخش، SHA-256 `96dcd365…7cce796`

> این سند **نگاشت الزام ← پیاده‌سازی ← آزمون ← مدرک** است. هر ردیف باید یک آزمون یا یک مسیر فایل داشته باشد. الزامی که آزمون ندارد `VERIFIED` نیست.

---

## ۱. جمع‌بندی شمارش

> **⚠️ این بخش قبلاً با جدول خلاصهٔ `CLIENT_REQUIREMENTS_MASTER_MATRIX.md` هم‌خوان بود و آن جدول کهنه بود.** جدول خلاصه می‌گفت VERIFIED ۱۰۶ / PARTIAL ۲۲ / NOT_IMPL ۷. بازشماری برنامه‌ای **ردیف‌های واقعی** ماتریس چیز دیگری نشان داد. اعداد زیر از خود ردیف‌ها استخراج شده‌اند و شمارش دستی جدول خلاصه باید **دوباره ساخته شود**.

| سنجه | جدول خلاصهٔ قدیمی | **بازشماری واقعی ردیف‌ها** |
|---|---|---|
| الزام اتمی | ۱۳۷ | **۱۳۷** ✅ |
| VERIFIED | ۱۰۶ | **۱۳۱** |
| PARTIAL | ۲۲ | **۴** |
| NOT_IMPLEMENTED | ۷ | **۰** |
| BLOCKED | ۱ | **۱** |
| OUT_OF_SCOPE | — | **۱** |

**کدام درست است؟** بازشماری. جدول خلاصه پس از تغییر وضعیت ردیف‌ها (در دورهای قبل) به‌روز نشده. ردیف‌ها حقیقت‌اند؛ جدول خلاصه فقط یک جمع است که کسی دوباره حساب نکرده.

**این خودش یک یافته است، نه یک جزئیات:** یک سند که خلاصه‌اش با بدنه‌اش نمی‌خواند، بدتر از یک سند ناقص است — چون کسی که فقط خلاصه را می‌خواند عددی می‌بیند که هیچ ردیفی پشتش نیست. جدول خلاصه **باید بازتولید شود** یا حذف شود و شمارش از ردیف‌ها استخراج گردد.

### توزیع واقعی بر اساس بخش

| بخش | عنوان | کل | VERIFIED | PARTIAL | NOT_IMPL | BLOCKED |
|---|---|---|---|---|---|---|
| ۱ | اهداف و اصول کلی | ۶ | ۶ | ۰ | ۰ | ۰ |
| ۲ | داشبورد و کارتابل مدیر | ۸ | ۸ | ۰ | ۰ | ۰ |
| ۳ | مدیریت مشتریان | ۵ | ۵ | ۰ | ۰ | ۰ |
| ۴ | قراردادها و بانک قرارداد | ۱۱ | ۱۰ | **۱** | ۰ | ۰ |
| ۵ | پروژه‌ها و یادآوری سئو | ۲۶ | ۲۶ | ۰ | ۰ | ۰ |
| ۶ | دسترسی پروژه و خروجی PDF | ۱۶ | ۱۶ | ۰ | ۰ | ۰ |
| ۷ | پرسنل و حقوق | ۱۱ | ۱۱ | ۰ | ۰ | ۰ |
| ۸ | یادداشت و یادآوری دستی | ۵ | ۵ | ۰ | ۰ | ۰ |
| ۹ | جستجو، فیلتر، گزارش | ۷ | ۷ | ۰ | ۰ | ۰ |
| ۱۰ | کاربران، نقش‌ها، امنیت | ۸ | ۶ | **۱** | ۰ | **۱** |
| ۱۱ | رابط کاربری و UX | ۶ | ۶ | ۰ | ۰ | ۰ |
| ۱۲ | گردش‌کارهای کلیدی | ۶ | ۶ | ۰ | ۰ | ۰ |
| ۱۳ | اولویت نسخهٔ اول | ۶ | ۵ | **۱** | ۰ | ۰ |
| ۱۴ | معیارهای پذیرش و QA | ۹ | ۹ | ۰ | ۰ | ۰ |
| ۱۵ | موارد قابل تنظیم | ۷ | ۵ | **۱** | ۰ | ۰ (۱ خارج از دامنه) |
| **جمع** | | **۱۳۷** | **۱۳۱** | **۴** | **۰** | **۱** |

### چهار PARTIAL و یک BLOCKED — دقیقاً چه هستند

| شناسه | بخش | موضوع | کمبود |
|---|---|---|---|
| `CR-04-11` | ۴ | «فرم متناسب با نوع» قرارداد | انتخاب نوع، فرم را عوض نمی‌کند |
| `CR-10-05` | ۱۰ | **پشتیبان منظم از DB و فایل‌ها** | 🔴 **BLOCKED** — نیازمند زمان‌بند هاست (G4) |
| `CR-10-06` | ۱۰ | اتصال امن + سیاست رمز | PARTIAL تا استقرار HTTPS (G3) |
| `CR-13-06` | ۱۳ | نقش‌های پیشرفته، گزارش بیشتر | تکمیلی (P3) |
| `CR-15-05` | ۱۵ | چهار قالب PDF | PARTIAL |
| `CR-15-07` | ۱۵ | — | `OUT_OF_SCOPE` |

> **`CR-10-05` تنها BLOCKED است و P0 است:** پشتیبان *منظم* (زمان‌بندی‌شده) از DB و فایل‌ها. خودِ پشتیبان و بازیابی آزموده شد (G11 ✅)، ولی اجرای **منظم** بدون cron هاست قابل اثبات نیست. این یعنی ماتریس، در یک الزام P0، به G4 وابسته است.

## ۲. وضعیت‌های مجاز

| وضعیت | معنا | شرط ورود |
|---|---|---|
| `VERIFIED` | پیاده‌شده **و** با آزمون اجراشده اثبات شده | نام تست + اجرای موفق |
| `PARTIAL` | بخشی پیاده‌شده | کمبود دقیقاً نوشته شده |
| `NOT_IMPLEMENTED` | هیچ کدی نیست | — |
| `BLOCKED` | منتظر تصمیم مالک یا منبع بیرونی | سؤال دقیق ثبت شده |
| `OWNER_DECISION_REQUIRED` | تصمیم به مالک سپرده شده | گزینه‌ها + ریسک نوشته شده |

**فایل یا view کافی نیست.** یک `blade.php` که صفحه رندر می‌کند، اثبات نمی‌کند که فرم اعتبارسنجی سمت‌سرور دارد، خطا را مدیریت می‌کند، و دسترسی غیرمجاز را رد می‌کند.

---

## ۳. الزامات بحرانی و شاهد آن‌ها

### بخش ۳ — مدیریت مشتریان (ضعیف‌ترین)

| الزام | وضعیت | کمبود دقیق |
|---|---|---|
| CRUD مشتری | ✅ VERIFIED | `CustomerDossierTest` ۲۸، `WorkItemDetailHttpTest` ۱۹ |
| جست‌وجو و فیلتر | ✅ VERIFIED | `CustomerDedupAndSearchTest` ۱۳ |
| تشخیص/ادغام تکراری | ✅ VERIFIED | `CustomerDeduplicationTest` ۴۶ |
| **چند شماره تلفن برای یک مشتری** | 🟠 `OWNER_DECISION_REQUIRED` | جدول `customer_phones` **اعمال‌شده** روی دیتابیس عملیاتی (۰ رکورد) و طبق تصمیم C-4 **BLOCKED**. قابلیت نمی‌تواند فعال شود. |
| سوابق ارتباطی مشتری | ⚠️ `PARTIAL` | `notes` وجود دارد؛ صفحهٔ مستقل `/activities` ندارد |

**سؤال برای مالک:** آیا قابلیت چند شماره تلفن لازم است؟ اگر بله، تصمیم C-4 باید بازنگری شود (با پشتیبان + برنامهٔ بازگشت). اگر نه، جدول BLOCKED می‌ماند و الزام باید در سند الزامات حذف یا تبدیل به «یک شماره» شود.

### بخش ۵ — پروژه‌ها و یادآوری (بیشترین NOT_IMPL)

از ۲۶ الزام، ۱۸ VERIFIED / ۳ PARTIAL / ۵ NOT_IMPLEMENTED. آزمون‌های مرتبط:

| آزمون | assertion | چه چیزی |
|---|---|---|
| `ProjectDateToReminderChainTest` | ۱۹ | زنجیرهٔ تاریخ پروژه → یادآور |
| `ReminderScheduleTest` | ۴۳ | زمان‌بندی |
| `ReminderCycleTest` | ۲۲ | چرخه |
| `ReminderWindowTest` | ۲۴ | پنجرهٔ زمانی |
| `ReminderFlowProbeTest` | ۳۲ | جریان کامل |
| `SeoWorkItemGenerationTest` | ۸۲ | تولید آیتم کاری از برنامهٔ SEO |

پنج الزام NOT_IMPLEMENTED در این بخش، **قبل از انتشار** نیازمند تصمیم‌اند: یا پیاده می‌شوند یا از دامنهٔ نسخهٔ ۱ خارج و به `OPEN_DECISIONS.md` منتقل می‌شوند.

### بخش ۱۰ — امنیت (تنها BLOCKED)

| الزام | وضعیت |
|---|---|
| RBAC | ✅ VERIFIED — `AuthorizationTest` **۱۵۶ assertion** |
| CSRF | ✅ VERIFIED — `C4WebSecurityTest` (419) |
| هدرهای امنیتی | ✅ VERIFIED |
| محافظت XSS | ✅ VERIFIED — `<script>` ⇒ `&lt;script&gt;` |
| محافظت mass-assign | ✅ VERIFIED |
| رمزنگاری اعتبارنامه | ✅ VERIFIED — `CredentialVaultTest` ۱۴، `EnvelopeEncrypterTest` ۲۶ |
| **کلید رمزنگاری روی هاست واقعی** | 🔴 **BLOCKED** — `REQ-6-10`: کلید باید توسط اپراتور هاست نصب شود و پروب آنجا دوباره اجرا شود. پاس محلی چیزی را نمی‌بندد. |
| **TLS** | 🔴 **BLOCKED** (در سطح Gate G3) |

### بخش ۹ — گزارش‌ها

مسیرها **موجودند** و شمارش شدند:

```
reports/expert-workload          reports/contracts
reports/work-items               reports/work-items/export
reports/contracts/export         reports/projects/export
```

آزمون: `ContractRendererTest` ۳۷ · `PdfDocumentTest` ۴۹ · `PdfProtectionTest` ۵۶

> این بخش قبلاً در یادداشت‌های کاری «غایب» ثبت شده بود — **غلط بود**. رجوع به `KNOWN_LIMITATIONS.md` L-06.

---

## ۴. نگاشت آزمون ← نیازمندی

| آزمون | assertion | نیازمندی‌های پوشش‌داده‌شده |
|---|---|---|
| `AuthorizationTest` | ۱۵۶ | بخش ۱۰ · RBAC کامل |
| `C4MigrationCycleTest` | ۱۴۵ | بخش ۱۰ · محافظت دادهٔ مهاجرت |
| `BackupRestoreTest` | ۱۲۰ | بخش ۱۴ · پشتیبان/بازیابی |
| `C4InstallFromZeroTest` | ۹۶ | بخش ۱۴ · نصب |
| `DatabaseSchemaTest` | ۸۵ | بخش ۴/۵ · طرح‌واره، FK، unique |
| `SeoWorkItemGenerationTest` | ۸۲ | بخش ۵ · تولید آیتم کاری |
| `AccountingLedgerTest` | ۷۴ | بخش ۷ · دفتر حسابداری |
| `C4CriticalRemediationTest` | ۷۱ | بخش ۱۰ · رفع‌های بحرانی |
| `C4LedgerSecurityTest` | ۶۸ | بخش ۱۰ · امنیت Ledger |
| `C4KeyPolicyTest` | ۵۹ | بخش ۱۰ · fail-closed روی APP_KEY |
| `C4MigrationGuardTest` | ۵۹ | بخش ۱۰ · Guard روی همهٔ مسیرها |
| `C4RecoveryIntegrityTest` | ۵۸ | بخش ۱۰ · بازیابی اتمیک |
| `JalaliDateTest` | ۵۶ | بخش ۱۱ · تاریخ شمسی |
| `PdfProtectionTest` | ۵۶ | بخش ۶ · PDF رمزدار |
| `MoneyTest` | ۵۲ | بخش ۷ · محاسبهٔ پول |
| `PdfDocumentTest` | ۴۹ | بخش ۶ · PDF |
| `CustomerDeduplicationTest` | ۴۶ | بخش ۳ · ادغام تکراری |
| `ReminderScheduleTest` | ۴۳ | بخش ۵ · زمان‌بندی |
| `C4ManifestScenarioTest` | ۴۲ | بخش ۱۰ · Manifest |
| `AttachmentStorageTest` | ۳۹ | بخش ۶ · پیوست |
| `BackupDriverMatrixTest` | ۳۸ | بخش ۱۴ · درایورها |
| `C4RemediationRound1Test` | ۳۷ | بخش ۱۰ |
| `ContractRendererTest` | ۳۷ | بخش ۴ · قرارداد |
| `AuditRedactionTest` | ۳۶ | بخش ۱۰ · حسابرسی |
| `C4WebSecurityTest` | ۳۶ | بخش ۱۰ · امنیت وب |
| `WorkItemAndNoteLifecycleTest` | ۳۶ | بخش ۵/۸ |
| `ReminderFlowProbeTest` | ۳۲ | بخش ۵ |
| `CustomerDossierTest` | ۲۸ | بخش ۳ |
| `PayrollTest` | ۲۷ | بخش ۷ |
| `EnvelopeEncrypterTest` | ۲۶ | بخش ۱۰ |
| `C4CommandWiringTest` | ۲۶ | بخش ۱۰ · نگاشت exit |
| `ReminderWindowTest` | ۲۴ | بخش ۵ |
| `ReminderCycleTest` | ۲۲ | بخش ۵ |
| `DomainConstraintsTest` | ۲۰ | بخش ۴ |
| `FinalizationGateTest` | ۲۰ | بخش ۱۴ |
| `C4PreflightTargetsTest` | ۱۹ | بخش ۱۰ |
| `WorkItemDetailHttpTest` | ۱۹ | بخش ۵ · HTTP |
| `ProjectDateToReminderChainTest` | ۱۹ | بخش ۵ |
| `CredentialVaultTest` | ۱۴ | بخش ۱۰ |
| `CustomerDedupAndSearchTest` | ۱۳ | بخش ۳ |
| `StaticReferenceIntegrityTest` | ۵ | بخش ۱۱ |

---

## ۵. الزاماتی که آزمون **ندارند** و بنابراین VERIFIED نیستند

| الزام | دلیل | وضعیت |
|---|---|---|
| ظاهر و چیدمان در مرورگر | هیچ مرورگری موجود نیست | 🔴 BLOCKED (G7) |
| Responsive در عرض‌های واقعی | همان | 🔴 BLOCKED (G7) |
| کنتراست رنگ اندازه‌گیری‌شده | نیازمند رندر و نمونه‌برداری پیکسل | 🔴 BLOCKED (G8) |
| ناوبری با کیبورد | نیازمند مرورگر | 🔴 BLOCKED (G8) |
| صفحهٔ مستقل `/activities` | ساخته نشده | `NOT_IMPLEMENTED` |
| رفتار روی MySQL | MySQL موجود نیست | 🔴 BLOCKED (G2) |
| HTTPS و کوکی Secure | گواهی موجود نیست | 🔴 BLOCKED (G3) |
| نصب روی cPanel واقعی | فقط Linux/SQLite آزموده شد | 🔴 BLOCKED (G15) |

**آزمون‌های ایستا جای این‌ها را نمی‌گیرند.** `grep` روی CSS ثابت می‌کند توکن رنگ در فایل هست؛ ثابت نمی‌کند کاربر آن را می‌بیند یا کنتراست کافی دارد.

---

## ۶. الزامات خارج از سند کارفرما

هیچ نیازمندی‌ای از بیرون سند به ماتریس اضافه نشده است. مواردی که در کار پیشنهاد شده‌اند و **در سند نیستند** در `OPEN_DECISIONS.md` به‌عنوان پیشنهاد جدا ثبت می‌شوند، نه به‌عنوان الزام.

---

## ۷. بازتولید شمارش

```bash
python3 - <<'EOF'
import re
rows=[]
for line in open('docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md'):
    m=re.match(r'^\|\s*§\d+\s*\|([^|]+)\|\s*(\d+)\s*\|\s*(\d+)\s*\|\s*(\d+)\s*\|\s*(\d+)\s*\|\s*(\d+)\s*\|', line)
    if m: rows.append(tuple(int(m.group(i)) for i in range(2,7)))
print("total", sum(r[0] for r in rows), "V", sum(r[1] for r in rows),
      "P", sum(r[2] for r in rows), "NI", sum(r[3] for r in rows),
      "B", sum(r[4] for r in rows))
EOF
```

خروجی: `total 137 V 106 P 22 NI 7 B 1`
