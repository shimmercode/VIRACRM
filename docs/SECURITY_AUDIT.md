# ممیزی امنیتی — یافته‌های واقعی

**SHA مبنا:** `b962f76` → اصلاحات: `ba35ef2`, `1a20c41`
**روش:** بازرسی ایستای کد + اجرای سوئیت‌های موجود. هیچ اجرای HTTP واقعی ممکن نشد (بدون `vendor/`).

---

## ۱. احراز هویت و نشست

| مورد | یافته | وضعیت |
|---|---|---|
| Session fixation | `session()->regenerate()` در `LoginController:110` و `PasswordController:65` | ✅ |
| چرخش توکن | `regenerateToken()` در `LoginController:145` (logout) | ✅ |
| `http_only` | پیش‌فرض `true` — `config/session.php:23` | ✅ |
| `same_site` | پیش‌فرض `lax` — `config/session.php:40` | ✅ |
| `secure` | پیش‌فرض `APP_ENV === 'production'` — `config/session.php:185` | ✅ |
| عمر نشست | ۱۲۰ دقیقه قابل‌تنظیم | ✅ |
| هش کردن رمز | `Hash::make` / `Hash::check` (بدون override → bcrypt پیش‌فرض فریم‌ورک) | ✅ |
| brute force | `throttle:10,1` روی `POST /login` | ✅ |

## ۲. مجوزدهی

| مورد | یافته |
|---|---|
| مسیرهای دارای `permission:` | **۱۵۵ از ۱۶۱** |
| مسیرهای دارای `->middleware` | **۱۵۷ از ۱۶۱** |
| بدون هیچ middleware | **۴** — همه توجیه‌شده |

**۴ مسیر بدون middleware و توجیه هرکدام:**

| مسیر | توجیه |
|---|---|
| `POST /logout` | داخل گروه `auth` |
| `GET /password` | داخل `auth`، عمداً بیرون از `password.settled` تا کاربر در حلقه نماند |
| `PUT /password` | همان |
| `GET /` (dashboard) | داخل `auth` + `password.settled`؛ شمارنده‌های درونش per-area مجوز دارند |

**معماری:** CRM **تک‌سازمانی** است (`tenant`/`organization_id` در مدل‌ها وجود ندارد). دسترسی سازمانی است و توسط `permission:` محدود می‌شود. برای یک CRM تک‌شرکتی طراحی معتبر است — **اما به این معناست که IDOR فقط به معنای «افقی» نیست؛ دسترسی نقش‌محور است، نه مالکیت‌محور.**

## ۳. تزریق SQL و XSS

| مورد | یافته |
|---|---|
| `DB::raw` / `whereRaw` / `selectRaw` / `orderByRaw` | **۰ مورد بدون binding** |
| `{!! !!}` در Blade | **۳ مورد — همه امن** |

**سه مورد `{!!`:**

| فایل | منبع | حکم |
|---|---|---|
| `components/icon.blade.php:66` | `$paths[$name]` از آرایهٔ ثابت | امن — ورودی کاربر نفوذ ندارد |
| `customers/_form.blade.php:75` | `$errState()` با نام فیلد hardcode‌شده | امن |
| `settings/index.blade.php:106` | `PdfTemplates::tokensFor()` — ثابت‌های برنامه | امن |

## ۴. آپلود فایل — `REQ-10.06` (P0)

`app/Services/Files/AttachmentService.php`:

- MIME از **محتوا** خوانده می‌شود (`getMimeType`), نه از نام فایل
- پسوند ذخیره‌شده از MIME تأییدشده مشتق می‌شود، نه از نام کلاینت
- allow-list صریح (`const ALLOWED`)
- دیسک خصوصی (`storage/app/private`), نه مسیر عمومی
- مسیر `{category}/{yyyy}/{mm}/{uuid}.{ext}`
- `sha256` و سقف حجم ثبت می‌شوند
- کنترلر per-parent مجوز می‌دهد

**✅ پیاده‌سازی کامل — ولی تست `AttachmentStorageTest` BLOCKED است، پس PARTIAL.**

## ۵. رمزگذاری PDF

`app/Services/Pdf/PdfPassword.php`:

```
password = base32(HMAC-SHA256(key, "pdf:v1:<docType>:<subjectId>"))[0:20]
```

- کلید فقط از `env('VIRA_PDF_KEY')` — `config/vira.php:56`
- مشتق‌سازی per-type + per-id (یک رمز برای هر سند)
- چرخش کلید مستند — `docs/PDF_SECURITY_POLICY.md §۵.۲`
- بدون کلید → `PdfProtectedException`, **نه** سند بدون رمز

**اعتبارسنجی `/R 3`:** تست `pdf-flow.mjs` واقعاً `/R` را از **بایت‌های PDF** می‌خواند (`/\/Encrypt/`, `/R (\d)/`) نه از پارامتر — طراحی درست.
**اما این تست در این محیط BLOCKED است** (نیاز به سرور HTTP + DB). پس `/R 3` **در این نشست تأیید نشده است**.

## ۶. Audit trail

`app/Models/AuditLog.php` → `FORBIDDEN_FRAGMENTS` با ۱۴ الگو:
`password, passwd, secret, token, api_key, apikey, ciphertext, private_key, encryption_key, remember_token, credential, authorization, cookie`

`AuditRecorder` همهٔ رکوردها را از این مسیر می‌گذراند تا redaction از قلم نیفتد. مجوز `audit.view` به هیچ نقش seed‌شده‌ای داده نمی‌شود.

**مسیر حذف وجود ندارد** — «audit log‌ای که مدیر بتواند اصلاح کند، شاهد نیست».

## ۷. سایر بررسی‌ها

| مورد | نتیجه |
|---|---|
| رمز hardcode‌شده | **۰** |
| `.env` در مخزن | فقط `.env.example` |
| مسیر debug/test در routes | **۰** |
| `unserialize` / `eval` | **۰** |
| open redirect | **۰** |
| mass assignment باز (`$guarded = []`) | **۰** — ۴۶ مدل `fillable` |
| فرم‌های POST/PUT/DELETE بدون `@csrf` | **۰** (۸۴ استفاده از `@csrf`) |

## ۸. آنچه تأیید نشده

| مورد | دلیل |
|---|---|
| `/R 3` در PDF واقعی | `pdf-flow` BLOCKED — بدون vendor |
| نشت بین مشتریان در جستجو | `global-search` BLOCKED — بدون DB |
| IDOR در مسیرهای HTTP | `flow-authz` BLOCKED — بدون DB |
| rate limit واقعی | فقط unit — بدون HTTP |
| audit trail در عمل | `AuditRedactionTest` BLOCKED |

**این‌ها «مشکل» نیستند — «تأیید نشده» هستند. تفاوت مهم است.**
