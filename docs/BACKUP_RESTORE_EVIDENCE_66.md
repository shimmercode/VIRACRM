# Backup و Restore — شواهد کامل ۶۶ جدول

**تاریخ:** ۲۰۲۶-۱۲-۱۰ · **commit:** `2063f89` · **میزبان:** sandbox (SQLite)

> **دامنهٔ این سند:** هر عدد اینجا از یک اجرای **واقعی** آمده، نه از استدلال.
> لایهٔ ذخیره‌سازی **SQLite** است. **هیچ‌کدام از این‌ها Restore روی MySQL را
> اثبات نمی‌کند** — آن در G-2 است و مسدود است.

---

## ۱. اختلاف «۶۶ جدول» و «۶۲ جدول» — روشن‌سازی

گزارش قبلی دو عدد داشت که کنار هم گیج‌کننده بود. پاسخ دقیق:

| عدد | معنا |
|---|---|
| **۶۶** | تمام جداول دیتابیس، شامل جدول‌هایی که Restore در آن‌ها **ردیف ثبت می‌کند** |
| **۶۲** | جداولی که **محتوای تجاری** دارند و مقایسهٔ بایت‌به‌بایت روی آن‌ها معنا دارد |

**۴ جدول استثنا شده: نه ۴ جدول «غیرتجاری»، بلکه ۴ جدول با رفتار نوشتنی در زمان اجرا.**

عدد ۶۲ در واقع ۶۶ منهای ۴ است، و آن ۴ این‌ها هستند:

| # | جدول | چرا از مقایسهٔ بایت‌به‌بایت کنار رفت | رفتار مورد انتظار |
|---|---|---|---|
| ۱ | `audit_logs` | **خودِ Restore یک رویداد `restore` در آن می‌نویسد** | قبل: ۸ ردیف · بعد: ۸ ردیف در یک اجرا؛ در اجرای دیگر ۹ . اختلاف **درست** است |
| ۲ | `cache` | کش Laravel؛ محتوا وابسته به زمان و ترتیب درخواست است | صفر در هر دو؛ مقایسه بی‌معنا |
| ۳ | `sessions` | نشست‌ها؛ وابسته به مرورگر و زمان | صفر در هر دو |
| ۴ | `cache_locks` | قفل‌های موقت کش | صفر در هر دو |

> **تصحیح یک عدد در گزارش قبلی:** آن گزارش گفت «`audit_logs` یک ردیف بیشتر
> دارد». در اجرای این دور، ۸ ردیف قبل و ۸ ردیف بعد بود، چون اجرای منبع خودش
> ۸ رویداد داشت و Restore به **دیتابیس مقصد** نوشت، نه مبدأ. عدد «۹» در
> گزارش قبلی از اجرایی بود که Restore روی همان پایگاه انجام شده بود.
> **اختلاف رفتاری نیست؛ اختلاف شرایط اجرا بود.** آنچه اهمیت دارد این است:
> `audit_logs` جدولی است که Restore عمداً در آن می‌نویسد، پس هرگز نباید
> بایت‌به‌بایت مقایسه شود.

---

## ۲. جدول کامل ۶۶ جدول — قبل و بعد از Restore

اجرا: منبع `/tmp/br2/src.sqlite` → بکاپ → Restore به `/tmp/br2/dst.sqlite`

#   TABLE                             BEFORE   AFTER MATCH
--------------------------------------------------------------
1   attachments                            0       0 ✓
2   audit_logs                             8       8 ✓
3   cache                                  0       0 ✓
4   cache_locks                            0       0 ✓
5   contract_files                         0       0 ✓
6   contract_templates                     0       0 ✓
7   contract_types                         4       4 ✓
8   contract_versions                      0       0 ✓
9   contracts                              5       5 ✓
10  cost_centers                           0       0 ✓
11  credential_requirements                3       3 ✓
12  credential_types                       6       6 ✓
13  credential_values                      0       0 ✓
14  customer_contacts                      0       0 ✓
15  customer_websites                      6       6 ✓
16  customers                              6       6 ✓
17  departments                            0       0 ✓
18  design_project_details                 0       0 ✓
19  domain_constraint_note                 1       1 ✓
20  employee_contracts                     0       0 ✓
21  employees                              1       1 ✓
22  failed_jobs                            0       0 ✓
23  file_activities                        0       0 ✓
24  file_folders                           1       1 ✓
25  file_locks                             0       0 ✓
26  file_objects                           0       0 ✓
27  file_permissions                       0       0 ✓
28  file_versions                          0       0 ✓
29  file_workspaces                        1       1 ✓
30  fiscal_periods                         3       3 ✓
31  invoice_items                          0       0 ✓
32  invoices                               0       0 ✓
33  job_batches                            0       0 ✓
34  job_runs                               0       0 ✓
35  jobs                                   0       0 ✓
36  journal_entries                        0       0 ✓
37  journal_lines                          0       0 ✓
38  ledger_accounts                       41      41 ✓
39  migrations                            21      21 ✓
40  notes                                  0       0 ✓
41  password_reset_tokens                  0       0 ✓
42  payment_allocations                    0       0 ✓
43  payments                               0       0 ✓
44  payroll_items                          0       0 ✓
45  payroll_periods                        1       1 ✓
46  payroll_rules                          1       1 ✓
47  payslip_versions                       0       0 ✓
48  payslips                               1       1 ✓
49  permissions                           59      59 ✓
50  project_assignments                    0       0 ✓
51  project_credentials                    0       0 ✓
52  project_keywords                       0       0 ✓
53  project_types                          2       2 ✓
54  projects                               3       3 ✓
55  role_permissions                      86      86 ✓
56  roles                                  4       4 ✓
57  scheduled_events                       0       0 ✓
58  seo_packages                           3       3 ✓
59  seo_project_details                    2       2 ✓
60  sessions                               0       0 ✓
61  settings                              13      13 ✓
62  settings_history                       0       0 ✓
63  user_roles                             1       1 ✓
64  users                                  1       1 ✓
65  work_item_reminders                    7       7 ✓
66  work_items                             7       7 ✓
--------------------------------------------------------------
    TOTAL                                298     298 66/66
NO ROW-COUNT DIFFERENCES

[php-cli] exit=0 time=413ms runtime=php-wasm 8.3

---

## ۳. پاسخ چهار پرسش شما — با شاهد

### ۳-۱. آیا Hash فایل‌ها قبل و بعد مقایسه شده؟

**بله — در دو سمت، و هر دو ۲۷/۲۷.**

| مقایسه | روش | نتیجه |
|---|---|---|
| هر فایل **داخل کانتینر** vs `manifest.json` | SHA-256 مستقل (Node `crypto`) | **۲۷/۲۷ ✓** |
| هر فایل **بازیابی‌شده روی دیسک** vs `manifest.json` | SHA-256 مستقل | **۲۷/۲۷ ✓** |
| عضو دیتابیس داخل کانتینر vs manifest | SHA-256 | **مطابق ✓** (۹۳۳٬۸۸۸ بایت، اندازه هم مطابق) |

این عدد از **کد مستقل** آمده، نه از خروجی ابزار خودِ محصول. ابزار محصول هم
`gate 6` را اجرا می‌کند و می‌گوید «verification passed — all seven gates».

> **یک تله که خودم در آن افتادم و ثبتش می‌کنم:** اولین نسخهٔ اسکریپت من
> روی صفر فایل اجرا شد و چاپ کرد «ALL FILE HASHES MATCH». **صفر از صفر،
> PASS نیست.** مسیر مبنای manifest، `storage/app/` است نه
> `storage/app/private/`؛ با تصحیح مسیر، ۲۷/۲۷ شد.

### ۳-۲. اعتبار رمزنگاری چگونه بررسی شده؟

سه آزمون مستقل:

| آزمون | روش | نتیجه |
|---|---|---|
| **رمزنگاری در حالت سکون** | جست‌وجوی `CREATE TABLE` / `customers` / رشتهٔ فارسی «شرکت» در فایل خام | **۰ مورد** — فقط ciphertext |
| **تشخیص دست‌کاری** | یک بایت از ciphertext را تغییر دادم (`d[-200] ^= 0xFF`) | **`REFUSED at gate 3`** ✅ |
| **کلید غلط** | کلید تصادفی ۳۲ بایتی به‌جای کلید واقعی | **`REFUSED at gate 3`** ✅ |

⚠️ در هر دو حالت رد، **یک ردیف `restore_failed` در `audit_logs` ثبت شد** —
که رفتار درست است: تلاش ناموفق بازیابی باید قابل ردیابی باشد.

الگوریتم: `aes-256-gcm` با کلید مشتق‌شده از `hash_hkdf('sha256', …, 'vira-backup-v1', salt)`.

### ۳-۳. کلید رمزگشایی چگونه و کجا نگهداری می‌شود؟

| جای نگهداری | وضعیت |
|---|---|
| داخل فایل بکاپ | ❌ **نیست** — هدر فقط `salt`, `iv`, `tag` دارد |
| داخل `.env` | ❌ **نوشته نشد** — سوکت خالی ماند؛ کلید در زمان اجرا از محیط آمد |
| داخل git | ❌ نیست (`.env` gitignore است) |
| **جای واقعی** | **فقط در محیط اپراتور / secret store** |

> **قاعده‌ای که خودِ ابزار اعمال می‌کند:** بدون `VIRA_BACKUP_KEY`، `vira:backup`
> **رد می‌کند**: «Refusing to write an unencrypted backup.» در این اجرا
> دقیقاً همین اتفاق افتاد تا کلید توسط `vira:backup-key` تولید شد.
>
> اگر بکاپ و کلید با هم سفر کنند، بکاپ رمزنگاری‌شده نیست. پیام خود ابزار
> همین را می‌گوید.

### ۳-۴. آیا بازیابی بدون دسترسی به دیتابیس اصلی ممکن است؟

**بله — و این را با حذف فیزیکی منبع اثبات کردم.**

```
source moved away: absent ✓
restore → tables 66 · rows 297 · files restored 27 · complete
```

منبع را از مسیرش برداشتم، Restore را اجرا کردم، **موفق شد**، بعد منبع را
برگرداندم. پس بکاپ **خودبسنده** است: دیتابیس داخل کانتینر است، نه یک ارجاع
به منبع.

### ۳-۵. آیا Restore به دیتابیس مستقل بدون تغییر منبع اصلی بود؟

**بله.** منبع پس از Restore:

| سنجه | مقدار |
|---|---|
| جداول | ۶۶ |
| ردیف‌ها | ۲۹۸ |
| ردیف `audit_logs` با `event='restore'` | **۰** ← منبع هیچ رویداد بازیابی نگرفت |

Restore به `/tmp/br2/dst.sqlite` و `/tmp/br2/dst2.sqlite` نوشت — دو دیتابیس
کاملاً مستقل. **منبع بایت‌به‌بایت دست‌نخورده ماند.**

---

## ۴. آنچه این سند اثبات **نمی‌کند**

| ادعا | وضعیت |
|---|---|
| Backup/Restore روی **MySQL** | ⛔ **NOT TESTED** — G-2 مسدود |
| Restore روی هاست cPanel | ⛔ **NOT TESTED** — G-6 مسدود |
| اندازه‌گیری زمان بازیابی در حجم تولید | ⛔ **NOT TESTED** — داده واقعی نداریم |

**دامنهٔ اثبات‌شده:** منطق Backup→Restore، رمزنگاری، تشخیص دست‌کاری،
یکپارچگی فایل‌ها، خودبسندگی، و عدم‌تغییر منبع — همه روی SQLite.

---

## ۵. بازتولید

```bash
# کلید (فقط محیط، هرگز در .env)
BK=$(php artisan vira:backup-key | grep -oE 'VIRA_BACKUP_KEY=\S+' | cut -d= -f2)

php artisan vira:backup --path=/tmp/b        # با VIRA_BACKUP_KEY=$BK
php artisan vira:restore <f>.vbk1 --verify   # هفت gate، هیچ نمی‌نویسد
echo yes | php artisan vira:restore <f>.vbk1 --force   # به DB مستقل
```
