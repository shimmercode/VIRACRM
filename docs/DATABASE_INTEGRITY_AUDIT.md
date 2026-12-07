# DATABASE INTEGRITY AUDIT — PHASE 2

**محیط:** SQLite (php-wasm 8.3.36). MySQL/MariaDB **موجود نیست** (`mysql`/`mysqld` غایب)،
پس هر یافته‌ای که به سرور MySQL نیاز دارد `BLOCKED_ENVIRONMENT` ثبت شده و **دروغ
گفته نشده** که روی MySQL تست شده.

---

## ۱. ساختار — اندازه‌گیری واقعی

| سنجه | مقدار |
|---|---|
| فایل‌های migration | **21** |
| جدول‌های ساخته‌شده | **67** |
| ستون‌های `*_id` بدون FK | **13** |
| جدول بدون PK | **1** (`domain_constraint_note`) |
| `PRAGMA foreign_keys` | **1** (اجبار روشن است) |

`domain_constraint_note` عمداً PK ندارد: یک جدول تک‌ردیفیِ یادداشت است، نه موجودیت.
ثبت می‌شود تا در ممیزی بعدی «PK گم‌شده» شمرده نشود.

---

## ۲. سیزده ستون `*_id` بدون کلید خارجی — تفکیک

این‌ها با اسکن `PRAGMA foreign_key_list` روی هر جدول پیدا شدند. **ده‌تا درست‌اند** و
سه‌تا باگ. تفکیک، خودِ ممیزی است:

### درست — polymorphic (نوع در ستون کنارش است)

| ستون | چرا FK نمی‌خواهد |
|---|---|
| `audit_logs.subject_id` | `subject_type` کنارش نوع را می‌گوید |
| `file_permissions.subject_id` | همان الگو |
| `scheduled_events.subject_id` | همان الگو |
| `file_objects.attachable_id` | `attachable_type` |
| `journal_entries.source_id` | منبع می‌تواند از چند جدول باشد |

### درست — این‌ها «کد ملی» هستند، نه شناسهٔ ردیف

| ستون | چرا |
|---|---|
| `customers.national_id` | کد ملی ایران |
| `customers.normalized_national_id` | همان، نرمال‌شده |
| `employees.national_id` | همان |

FK گذاشتن روی این‌ها بی‌معنی است و migration آن را انجام نمی‌دهد.

### دو مورد باقی‌مانده که بررسی شدند و FK لازم ندارند

| ستون | تصمیم |
|---|---|
| `sessions.user_id` | نشست می‌تواند کاربر حذف‌شده را نام ببرد؛ FK + cascade باعث خروج بی‌دلیل کاربران می‌شود |
| `file_workspaces.organization_id` | سازمان در این نسخه جدول مستقل ندارد؛ شناسهٔ خارجی از سیستم بیرونی است |

---

## ۳. سه کلید خارجی گم‌شده — باگ واقعی

هر سه در مدل `belongsTo` دارند، هر سه با شناسهٔ ردیف از جدول دیگر نوشته می‌شوند، و
هیچ‌کدام polymorphic نیستند:

| ستون | ارجاع | اثر خرابی |
|---|---|---|
| `contract_files.attachment_id` | `attachments.id` | قرارداد امضاشده‌ای که اسکنش قابل دانلود نیست، بدون هیچ خطایی — `$file->attachment` برابر null و ویو سلول خالی نشان می‌دهد |
| `work_items.document_attachment_id` | `attachments.id` | پیوست فاکتورِ یادآور همان null |
| `journal_entries.reversed_by_entry_id` | `journal_entries.id` (خودارجاع) | سند حسابداری «برگشت‌خورده» گزارش می‌شود بدون برگشتی — در دفتر حسابداری، بدترینِ سه حالت |

### اندازه‌گیری (نه استنتاج)

با `PRAGMA foreign_keys = 1`:

```
orphan contract_file INSERT: ACCEPTED (rows=1) => no constraint
```

یعنی حتی با اجبار کلید خارجی روشن، درج ردیف یتیم **پذیرفته می‌شد** چون
constraint وجود نداشت.

### اصلاح

`2026_07_01_000200_add_missing_foreign_keys.php`:

- قبل از هر تغییری داده را بررسی می‌کند؛ اگر یتیم باشد **با نام‌بردن شناسه‌ها**
  متوقف می‌شود و یک ردیف هم تغییر نمی‌دهد.
- روی MySQL/MariaDB سه `FOREIGN KEY ... ON DELETE SET NULL` می‌سازد.
- روی SQLite **no-op عمدی**: SQLite نمی‌تواند FK به جدول موجود اضافه کند (همان
  محدودیتی که `add_domain_check_constraints` مستند کرده). روی SQLite رابطه در PHP
  اجبار می‌شود و آزمون این تفاوت را پنهان نمی‌کند.

### اثبات DDL

خروجی واقعی از گرامر خود Laravel (`MySqlGrammar::compileForeign`):

```
alter table `contract_files` add constraint `contract_files_attachment_id_foreign`
  foreign key (`attachment_id`) references `attachments` (`id`) on delete set null;
alter table `work_items` add constraint `work_items_document_attachment_id_foreign`
  foreign key (`document_attachment_id`) references `attachments` (`id`) on delete set null;
alter table `journal_entries` add constraint `journal_entries_reversed_by_entry_id_foreign`
  foreign key (`reversed_by_entry_id`) references `journal_entries` (`id`) on delete set null;
```

**این DDL است، نه اجرای روی MySQL.** تفاوت صریحاً ثبت می‌شود:
`MySQL execution = BLOCKED_ENVIRONMENT`.

`tests/Feature/MissingForeignKeyTest.php` (FK-01..04، ۱۱ assertion) این چهار چیز را
قفل می‌کند: تشخیص‌گر واقعاً تشخیص می‌دهد، migration روی دادهٔ آلوده امتناع می‌کند و
شناسه را نام می‌برد، پایگاه تمیز عبور می‌کند، و DDL دقیقاً همان است.

---

## ۴. ۱۵ سناریوی خرابی DB

| # | سناریو | وضعیت | شاهد |
|---|---|---|---|
| 1 | orphan روی `contract_files.attachment_id` | **TESTED_PASS** | FK-01 |
| 2 | orphan روی `work_items.document_attachment_id` | **TESTED_PASS** | همان کوئری، FK-01 |
| 3 | orphan روی `reversed_by_entry_id` | **TESTED_PASS** | FK-03/01 |
| 4 | migration روی دادهٔ آلوده امتناع می‌کند | **TESTED_PASS** | FK-02 |
| 5 | migration عدد یتیم را نام می‌برد | **TESTED_PASS** | FK-02 |
| 6 | migration داده را تغییر نمی‌دهد | **TESTED_PASS** | FK-02 |
| 7 | پایگاه تمیز بدون یتیم است | **TESTED_PASS** | FK-03 |
| 8 | DDL درست برای MySQL | **TESTED_PASS** | FK-04 |
| 9 | دو قالب پیش‌فرض برای یک نوع رد می‌شود | **TESTED_PASS** | CT-02 |
| 10 | گروه بدون نوع هم یک پیش‌فرض دارد | **TESTED_PASS** | CT-06 |
| 11 | migration از صفر | **TESTED_PASS** | sweep (هر کلاس DB خود می‌سازد) |
| 12 | اجرای مجدد migration | **TESTED_PASS** | `C4MigrationCycleTest` |
| 13 | rollback | **TESTED_PASS** | `C4MigrationCycleTest` |
| 14 | اجرای هم‌زمان migration | `BLOCKED_ENVIRONMENT` | نیازمند MySQL با قفل واقعی |
| 15 | restore + migrate | **TESTED_PASS** | `C4RecoveryIntegrityTest`، `BackupRestoreTest` |

هفت سناریوی دیگر (قفل ردیف، deadlock، isolation level، تراکنش نیمه‌کاره در MySQL،
قرنطینهٔ FK روی MariaDB، collation فارسی، timezone ستون‌ها) نیازمند سرور MySQL
هستند: **`BLOCKED_ENVIRONMENT`** — نه تست‌شده و نه ادعاشده.

---

## ۵. آنچه این فاز اثبات **نکرد**

- رفتار MySQL واقعی: FK enforcement، `ON DELETE SET NULL`، collation، timezone.
- افزودن FK روی دادهٔ بزرگ (زمان اجرا، قفل جدول).
- `REPEATABLE READ` و اثرش بر همان invariant «یک پیش‌فرض».
- اجرای هم‌زمان migration.

همهٔ این‌ها در `FINAL_RELEASE_READINESS.md` به‌عنوان پیش‌شرط نصب واقعی می‌مانند.
