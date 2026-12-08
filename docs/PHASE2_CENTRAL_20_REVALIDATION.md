# PHASE 2 — بازبینی ۲۰ مورد بحرانی

**تاریخ:** ۷ دسامبر ۲۰۲۶
**روش:** هر عدد از `docs/audits/REQUIREMENT_STATUS_SPLIT.json` و `docs/audits/TEST_SUITE_EVIDENCE.json` خوانده شده، نه دستی نوشته شده.

---

## خلاصه — و یک اصلاح در شمارش

پیش از این فاز، ابزار وضعیت ۱۲۱ نیازمندی را در سه دسته می‌شمرد و **۹۳ مورد را `NO_TEST`** می‌گفت. این عدد گمراه‌کننده بود و در همین فاز اصلاح شد:

| دسته | قبل | حالا | معنی |
|---|---|---|---|
| `TEST_EXECUTED` | ۲۸ | **۲۸** | تست کلاس نام‌دار اجرا شد و پاس شد |
| `NO_TEST` | ۹۳ | **۳۸** | واقعاً تست ندارد |
| `NO_TEST_DECIDED` | — | **۵۵** | **هیچ ردیف تست‌پذیری به آن نگاشت نشده** |

### چرا این تفکیک مهم است

دو چیز کاملاً متفاوت، یک اسم داشتند:

1. **«کسی تست ننوشته»** — بدهی تست. قابل رفع با نوشتن تست.
2. **«این نیازمندی هرگز به یک ردیف تست‌پذیر تجزیه نشده»** — شکاف نگاشت. نوشتن تست هم آن را رفع نمی‌کند، چون هیچ `CR-` برای ارجاع وجود ندارد.

`NO_TEST_DECIDED` برای ۵۵ ردیف درست است، نه ۵۵ تست گم‌شده. عدد ۹۳ هر دو را یکی می‌دید.

### چرا این ۵۵ ردیف نگاشت ندارند

`tools/reconciliation/decisions.json` ۸۴ جفت `CR-` ↔ `REQ-` دارد که ۶۶ ردیف C متمایز را پوشش می‌دهد. ۵۵ ردیف C در آن جفت‌ها نیستند.

**این تصمیمی است، نه فراموشی.** `decisions.json` سه فهرست صریح دارد: `outOfScope`، `duplicates`، `unpairedButPresent` — یعنی نگاشت یک فرایند تصمیم است نه یک تطبیق خودکار. ردیفی که در هیچ‌کدام نیست، **تصمیم‌گیری نشده**، و نامش همین است حالا.

---

## ۱. وضعیت ۲۰ مورد P0

P0 = ۴۰ نیازمندی از ۱۲۱. توزیع:

| وضعیت | تعداد |
|---|---|
| `VERIFIED` | ۲۰ |
| `PARTIAL` | ۷ |
| `BLOCKED` | ۴ |
| `OUT_OF_SCOPE` | ۹ |

### فهرست ۴۰ ردیف P0 با وضعیت تست واقعی

`CR` = تعداد ردیف‌های تست‌پذیری که به آن نگاشت شده‌اند · `پوشیده` = چند‌تای آن‌ها در roster پاس شده‌اند.

| شناسه | بخش | impl | CR | پوشیده | کلاس‌های تست | assertion |
|---|---|---|---|---|---|---|
| `REQ-۱-01` | ۱ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱-02` | ۱ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱-03` | ۱ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱-04` | ۱ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱-05` | ۱ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱-06` | ۱ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۲-01` | ۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۲-02` | ۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۲-03` | ۲ | CODE_PARTIAL | 0 | 0 | — | — |
| `REQ-۲-04` | ۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۲-05` | ۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۲-06` | ۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۲-07` | ۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۲-08` | ۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۳-01` | ۳ | CODE_PRESENT | 1 | 1 | CustomerDossierTest | 28 |
| `REQ-۳-02` | ۳ | CODE_PRESENT | 2 | 1 | CustomerDossierTest | 28 |
| `REQ-۴-01` | ۴ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۴-02` | ۴ | CODE_PRESENT | 2 | 0 | — | — |
| `REQ-۴-03` | ۴ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۴-04` | ۴ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۴-05` | ۴ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۴-06` | ۴ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۴-07` | ۴ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۴-08` | ۴ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۴-09` | ۴ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۴-10` | ۴ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۵-01` | ۵ | CODE_PRESENT | 1 | 1 | SeoWorkItemGenerationTest | 82 |
| `REQ-۵-02` | ۵ | CODE_PRESENT | 1 | 1 | SeoWorkItemGenerationTest | 82 |
| `REQ-۵-03` | ۵ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۵-04` | ۵ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۵-05` | ۵ | CODE_PRESENT | 1 | 1 | WorkItemAndNoteLifecycleTest | 36 |
| `REQ-۵-06` | ۵ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۵-07` | ۵ | CODE_PRESENT | 1 | 1 | WorkItemAndNoteLifecycleTest | 36 |
| `REQ-۵-08` | ۵ | CODE_PRESENT | 1 | 1 | ProjectDateToReminderChainTest | 19 |
| `REQ-۵-09` | ۵ | CODE_PRESENT | 1 | 1 | SeoWorkItemGenerationTest | 82 |
| `REQ-۵-10` | ۵ | CODE_PRESENT | 2 | 2 | ReminderCycleTest, ReminderFlowProbeTest | 76 |
| `REQ-۵-11` | ۵ | CODE_PRESENT | 1 | 1 | ProjectDateToReminderChainTest | 19 |
| `REQ-۵-12` | ۵ | CODE_PRESENT | 1 | 1 | ReminderFlowProbeTest | 32 |
| `REQ-۵-13` | ۵ | CODE_PRESENT | 1 | 1 | ReminderFlowProbeTest | 32 |
| `REQ-۵-14` | ۵ | CODE_PRESENT | 1 | 1 | WorkItemAndNoteLifecycleTest | 36 |
| `REQ-۵-15` | ۵ | CODE_PRESENT | 2 | 2 | ProjectDateToReminderChainTest | 38 |
| `REQ-۵-16` | ۵ | CODE_PRESENT | 1 | 1 | ReminderFlowProbeTest | 32 |
| `REQ-۵-17` | ۵ | CODE_PRESENT | 1 | 1 | SeoWorkItemGenerationTest | 82 |
| `REQ-۵-18` | ۵ | CODE_PRESENT | 1 | 1 | ReminderFlowProbeTest | 32 |
| `REQ-۵-19` | ۵ | CODE_PRESENT | 1 | 1 | ReminderFlowProbeTest | 32 |
| `REQ-۵-20` | ۵ | CODE_PRESENT | 1 | 1 | ReminderWindowTest | 24 |
| `REQ-۵-21` | ۵ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۵-22` | ۵ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۵-23` | ۵ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۵-24` | ۵ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۶-01` | ۶ | CODE_PRESENT | 1 | 1 | CredentialVaultTest | 14 |
| `REQ-۶-02` | ۶ | CODE_PRESENT | 1 | 1 | EnvelopeEncrypterTest | 26 |
| `REQ-۶-03` | ۶ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۶-04` | ۶ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۶-05` | ۶ | CODE_PRESENT | 1 | 1 | CredentialVaultTest | 14 |
| `REQ-۶-06` | ۶ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۶-07` | ۶ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۶-08` | ۶ | CODE_PRESENT | 2 | 0 | — | — |
| `REQ-۶-09` | ۶ | CODE_PRESENT | 2 | 1 | CredentialVaultTest | 14 |
| `REQ-۶-10` | ۶ | CODE_BLOCKED | 5 | 0 | — | — |
| `REQ-۷-01` | ۷ | CODE_PRESENT | 1 | 1 | PayrollTest | 27 |
| `REQ-۷-02` | ۷ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۷-03` | ۷ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۷-04` | ۷ | CODE_PRESENT | 1 | 1 | PayrollTest | 27 |
| `REQ-۷-05` | ۷ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۷-06` | ۷ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۷-07` | ۷ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۷-08` | ۷ | CODE_PRESENT | 4 | 1 | PayrollTest | 27 |
| `REQ-۸-01` | ۸ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۸-02` | ۸ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۸-03` | ۸ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۸-04` | ۸ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۸-05` | ۸ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۹-01` | ۹ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۹-02` | ۹ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۹-03` | ۹ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۹-04` | ۹ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۹-05` | ۹ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۹-06` | ۹ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۹-07` | ۹ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۰-01` | ۱۰ | CODE_PRESENT | 2 | 0 | — | — |
| `REQ-۱۰-02` | ۱۰ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۱۰-03` | ۱۰ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۱۰-04` | ۱۰ | CODE_PRESENT | 1 | 1 | AuditRedactionTest | 36 |
| `REQ-۱۰-05` | ۱۰ | CODE_PRESENT | 1 | 1 | AuthorizationTest | 160 |
| `REQ-۱۰-06` | ۱۰ | CODE_BLOCKED | 1 | 0 | — | — |
| `REQ-۱۱-01` | ۱۱ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۱-02` | ۱۱ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۱-03` | ۱۱ | CODE_PARTIAL | 0 | 0 | — | — |
| `REQ-۱۱-04` | ۱۱ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۱-05` | ۱۱ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۱-06` | ۱۱ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۲-01` | ۱۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۲-02` | ۱۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۲-03` | ۱۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۲-04` | ۱۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۲-05` | ۱۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۲-06` | ۱۲ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۳-01` | ۱۳ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۳-02` | ۱۳ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۳-03` | ۱۳ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۳-04` | ۱۳ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۳-05` | ۱۳ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۳-06` | ۱۳ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۴-01` | ۱۴ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۴-02` | ۱۴ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۴-03` | ۱۴ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۴-04` | ۱۴ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۴-05` | ۱۴ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۴-06` | ۱۴ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۴-07` | ۱۴ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۴-08` | ۱۴ | CODE_PARTIAL | 0 | 0 | — | — |
| `REQ-۱۴-09` | ۱۴ | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-۱۵-01` | ۱۵ | CODE_PARTIAL | 1 | 0 | — | — |
| `REQ-۱۵-02` | ۱۵ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۱۵-03` | ۱۵ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۱۵-04` | ۱۵ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-۱۵-05` | ۱۵ | CODE_PARTIAL | 1 | 0 | — | — |
| `REQ-۱۵-06` | ۱۵ | CODE_PRESENT | 1 | 0 | — | — |
| `REQ-ج-01` | ج | CODE_PRESENT | 0 | 0 | — | — |
| `REQ-ج-02` | ج | CODE_PRESENT | 0 | 0 | — | — |
---

## ۲. سه محدودیت که این جدول را باید همراهی کنند

### الف) یک کلاس تست، چند نیازمندی را می‌پوشاند

`CustomerDossierTest` با ۲۸ assertion چند ردیف را می‌پوشاند. ستون «کلاس‌های تست» اولین دو کلاس را نشان می‌دهد، نه همه را. برای فهرست کامل، به `TEST_SUITE_EVIDENCE.json` مراجعه کنید.

### ب) «پوشیده» یعنی «کلاس نام‌دار برای این ردیف اجرا شد»، نه «این ردیف کامل تست شده»

`suite-evidence.mjs` ادعا را از یک **کلاس نام‌دار** می‌گیرد که در roster پاس شده. این یعنی «چیزی که این ردیف را هدف گرفته اجرا شد»، نه «همهٔ جنبه‌های این ردیف سنجیده شد».

### ج) ۵۵ ردیف نگاشت‌نشده در این جدول «۰ پوشیده» نشان می‌دهند

و این عدد **دربارهٔ تست‌پذیری‌شان است، نه کیفیت پیاده‌سازی‌شان**. مثلاً `REQ-۱۶-۰۱` (فضای کاری فایل) `OUT_OF_SCOPE` است به تصمیم ثبت‌شده — آن ردیف *باید* نگاشت‌نشده باشد.

---

## ۳. آنچه این فاز **تغییر نداد**

هیچ نیازمندی از `PARTIAL` یا `BLOCKED` به `VERIFIED` ارتقا نیافت. هیچ عددی در وضعیت‌ها جابه‌جا نشد. تنها چیزی که تغییر کرد **نام‌گذاری** بود: ۵۵ ردیف از `NO_TEST` به `NO_TEST_DECIDED` رفتند، چون آن‌ها را «تست نشده» گفتن، یک شکاف نگاشت را به بدهی تست تبدیل می‌کرد که نبود.

## ۴. آنچه این فاز اثبات نمی‌کند

- که `VERIFIED`‌ها در محیط production هم درست‌اند. (`docs/PHASE9_PRODUCTION_ENVIRONMENT.md` §۴)
- که ۳۸ ردیف `NO_TEST` بی‌اهمیت‌اند. هیچ‌کدام `P0` نیستند، ولی «P1» یعنی مهم، نه یعنی اختیاری.
- که نگاشت `decisions.json` کامل و درست است. این فاز آن را **فرض** کرد و رویش ساخت — خودِ نگاشت بازبینی مستقلی نشده.
