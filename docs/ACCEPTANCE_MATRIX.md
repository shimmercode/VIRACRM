# ماتریس پذیرش

**مبنا:** HEAD `b962f76` · **منبع:** سند ۱۵ بخشی کارفرما
**قاعده:** پیاده‌سازی ≠ تأیید · هر ادعا باید شاهد قابل‌اجرا داشته باشد

این فایل **با اسکریپت از دادهٔ واقعی تولید می‌شود**، نه دست‌نویس.
`node tools/checks/acceptance-matrix.mjs > docs/ACCEPTANCE_MATRIX.md`

---

## ۱. وضعیت واقعی ۸۱ سوئیت

| نتیجه | تعداد |
|---|---:|
| PASS | 13 |
| BLOCKED | 67 |
| FAIL | 0 |
| SKIPPED | 0 |
| **جمع** | **80** |

### سوئیت‌های PASS — شاهد قابل‌اجرا

| سوئیت | نتیجه |
|---|---|
| `composer-lock` | PASS |
| `contrast` | PASS |
| `css-audit` | PASS |
| `css-built` | PASS |
| `cutover-runbook` | PASS |
| `decision-audit` | PASS |
| `decision-pack` | PASS |
| `lock-concurrency` | PASS |
| `review-integrity` | PASS |
| `review-report` | PASS |
| `tokens` | PASS |
| `unstyled` | PASS |
| `xlsx-format` | PASS |

### سوئیت‌های BLOCKED — دلیل، نه شکست

**67 سوئیت** به دلیل نبود پیش‌نیاز محیطی اجرا نشدند:

- نبود `vendor/` (Laravel) → تمام تست‌های PHPUnit
- نبود `database.sqlite` → تست‌های نیازمند DB
- نبود Chromium → اسکرین‌شات‌ها

**این‌ها شکست محصول نیستند، و PASS هم نیستند.**

---

## ۲. فایل‌های تست PHP موجود — وضعیت اجرا

| فایل | وجود | اجرا |
|---|---|---|
| `tests/Feature/AccountingLedgerTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/AttachmentStorageTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/AuthorizationTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/BackupDriverMatrixTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/BackupRestoreTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/ContractRendererTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/CredentialVaultTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/CustomerDeduplicationTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/CustomerDossierTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/DatabaseSchemaTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/DomainConstraintsTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/FinalizationGateTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/PayrollTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/PdfDocumentTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/PdfProtectionTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/ReminderWindowTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/SeoWorkItemGenerationTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/StaticReferenceIntegrityTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Feature/WorkItemAndNoteLifecycleTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Unit/AuditRedactionTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Unit/EnvelopeEncrypterTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Unit/JalaliDateTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Unit/MoneyTest.php` | ✓ | BLOCKED (no vendor) |
| `tests/Unit/ReminderScheduleTest.php` | ✓ | BLOCKED (no vendor) |

**نکتهٔ مهم:** وجود یک فایل تست، اثبات اجرای آن نیست.
24 فایل تست PHP در مخزن هست؛ **۰ مورد** در این محیط اجرا شده‌اند.

---

## ۳. قاعدهٔ صداقت

هر ردیف `VERIFIED` نیاز دارد به:

1. Test ID
2. دستور اجرا
3. exit code
4. SHA
5. نتیجه
6. مسیر شاهد

اگر یکی نباشد → `PARTIALLY_VERIFIED` یا `BLOCKED`. **هرگز `VERIFIED`.**

---

## ۴. آنچه این ماتریس انجام نمی‌دهد

این ماتریس **نگاشت نیازمندی↔تست را ادعا نمی‌کند.**

دلیل: نگاشت باید از سند واقعی استخراج شود و در
`docs/REQUIREMENTS_RECONCILIATION.md` لایه C ثبت شده است.
ماتریس اتمی ۱۳۷ ردیف دارد و تنها **۷۵** ردیف نگاشت مستند دارند.
ادعای نگاشت برای ۶۱ ردیف باقی‌مانده، جعل شاهد می‌بود.

