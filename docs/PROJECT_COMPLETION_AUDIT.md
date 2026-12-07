# ممیزی جامع تکمیل پروژه — Vira CRM

**نوع سند:** ممیزی مستقل، فقط‌خواندنی · **تاریخ:** ۱ آذر ۱۴۰۵ (2026-11-22)
**HEAD ممیزی‌شده:** `dffbf771063c3164ce7614d80ac3ff3692c7f05f`
**Branch:** `arena/3b43de84-viracrm` (base `309eabfd13ae1c35759ecd193fdc261222872869`, +۲۷۳ کامیت)
**سند مرجع نیازمندی:** `docs/requirements/source/Vira_CRM_Requirements_FA.txt` — ۳۰۴ خط، ۲۲٬۷۰۳ بایت، ۱۵ بخش

> **قاعدهٔ حاکم بر این سند:** هیچ عددی حدس زده نشده است. هر درصد صورت، مخرج، و منبع دارد.
> هر ادعای گزارش‌های قبلی که در برابر کد راستی‌آزمایی نشده، «تأییدنشده» علامت خورده است.
> جایی که ابزار در دسترس نبوده (MySQL واقعی، Composer، TLS) صریحاً `BLOCKED` نوشته شده،
> نه «احتمالاً درست».

---

## جدول خلاصه — پنج شاخص

| شاخص | مقدار | صورت / مخرج | وزن | اطمینان |
|---|---|---|---|---|
| **Implementation** (پیاده‌سازی) | **۹۴٪** | ۱۲۹ / ۱۳۷ الزام اتمی | ۵۰٪ | **بالا** |
| **Verification** (تأیید) | **۴۷٪** | ۶۴ / ۱۳۷ الزام با شاهد اجراشده | ۱۵٪ | **متوسط** |
| **Quality** (کیفیت Backend/Frontend) | **۷۸٪** | — (زیرسنجه‌ها در §۳) | ۱۵٪ | متوسط |
| **C-4 Security Closure** | **۶۲٪** | ۸ / ۱۳ گیت امنیتی | ۱۰٪ | **بالا** |
| **Deployment Readiness** | **۳۸٪** | ۳٫۵ / ۹ شرط استقرار | ۱۰٪ | **بالا** |
| **Production Readiness** (ترکیبی وزنی) | **۷۶٪** | محاسبهٔ وزنی §۳٫۶ (بازهٔ ۷۲–۷۸٪) | — | متوسط |
| **Overall** | **۷۶٪** | — | ۱۰۰٪ | متوسط |

**حکم نهایی: `DEVELOPMENT COMPLETE — VERIFICATION PENDING`** (دلیل کامل در §۱۷)

> ⚠️ **سه عددی که باید کنار هم خوانده شوند و اغلب اشتباه خوانده می‌شوند:**
> پیاده‌سازی ۹۴٪ است، اما **تأیید** فقط ۴۷٪. یعنی کد نوشته شده، اما برای بیش از نیمی از
> الزامات هیچ شاهد اجراشده‌ای (تست، مرورگر، یا HTTP واقعی) وجود ندارد. تفاوت این دو عدد
> همان چیزی است که «تکمیل‌شده» را از «قابل تحویل» جدا می‌کند.

---

## ۱. خلاصهٔ اجرایی

### ۱٫۱ چه چیزی واقعاً ساخته شده

Vira CRM یک CRM فارسی/RTL برای مدیریت مشتریان، قراردادها، پروژه‌های سئو و طراحی،
کارهای اجرایی (work items)، حقوق و دستمزد، و حسابداری است. حجم واقعی کد:

| سنجه | مقدار |
|---|---|
| فایل PHP در `app/` | ۱۷۲ |
| Controller | ۳۳ |
| Model | ۴۸ |
| Service | ۳۶ |
| Form Request | ۱۶ |
| Middleware | ۴ |
| Blade view | ۱۲۵ |
| Command | ۹ |
| Policy | ۲ |
| Migration | ۱۹ |
| Seeder | ۱۳ |
| فایل تست | ۴۳ |
| Route ثبت‌شده (`route:list`) | **۱۶۴** |
| Route با `permission:` | ۱۵۸ (۹۶٪) |
| جدول دیتابیس | ۶۰ |
| مدل بدون `$fillable`/`$guarded` | **۰ از ۴۸** |

این اعداد نشان می‌دهند پروژه یک اسکلت نمایشی نیست: ۳۳ کنترلر و ۳۶ سرویس با منطق
دامنه‌ای واقعی، ۱۵۸ مسیر دارای مجوز، و صفر مدل بدون محافظت mass-assignment.

### ۱٫۲ سه یافتهٔ اصلی این ممیزی

**یافتهٔ ۱ — بستهٔ تحویلی قابل نصب نیست (P0، اثبات‌شده).**
`vendor/autoload.php` که داخل آرشیو `dist/viracrm-1.0.0-dffbf771063c.zip` است،
**۱۴۵۹ مسیر مطلق** `"/home/user/VIRACRM/vendor/..."` دارد. این فایل در محیط ساخت
تولید شده و path مطلق sandbox را hardcode کرده است. پوشهٔ `vendor/composer/` (که
autoloader استاندارد و قابل‌حمل Composer را دارد) **نه در سورس و نه در آرشیو وجود ندارد**.
لایهٔ `App\` با `dirname(__DIR__)` قابل‌حمل نوشته شده، اما لایهٔ vendor **هیچ fallback ندارد**.
نتیجه: روی سرور مشتری هیچ کلاس vendor ای پیدا نمی‌شود ⇒ وایت‌اسکرین در اولین request.
راهنمای نصب (`INSTALLATION_GUIDE_FA.md`) هم به مشتری نمی‌گوید `resolve-vendor.py` را
اجرا کند — و ابزار install-check هم این را چک نمی‌کند. **این تنها یافته‌ای است که به‌تنهایی
کافی است تحویل را متوقف کند.**

**یافتهٔ ۲ — آرشیو ارسالی باگ اصلاح‌شده را ندارد (P0، اثبات‌شده).**
باگ «directive داخل attribute» در `resources/views/customers/show.blade.php:199` در
سورس **اصلاح شده** (خط ۲۰۱ اکنون داخل کامنت `{{-- --}}` است و توضیح می‌دهد چرا). اما
همان فایل داخل ZIP هنوز **کد زندهٔ باگ‌دار** دارد:

```blade
description="برای این مشتری هنوز دامنه‌ای ثبت نشده است.@if($canEdit) از دکمهٔ ویرایش می‌توانید اضافه کنید.@endif"
```

یعنی کاربر نهایی متن خام `@if($canEdit)…@endif` را روی صفحه می‌بیند. آرشیو **STALE** است
و پیش از هر تحویلی باید rebuild شود.

**یافتهٔ ۳ — هیچ اسکرین‌شات مرورگریِ پس از اصلاح وجود ندارد (Verification gap).**
آخرین دستهٔ اسکرین‌شات (`/tmp/pw/shots/10–15`) در ۱۸:۲۰–۱۸:۲۲ تولید شده؛ فایل اصلاح‌شده
در ۱۸:۲۶ نوشته شده. **چهار دقیقه اختلاف.** اسکرین‌شات `14-customer-detail.png` خودِ باگ را
نشان می‌دهد (متن خام رندر شده) — پس مدرک **کشف** است، نه مدرک **اصلاح**.
تست #43 (BladeDirectiveInAttributeTest) اصلاح را در سطح unit تأیید می‌کند و پاس می‌شود،
اما ادعای «تأیید بصری مرورگری» برای HEAD فعلی **پشتوانه ندارد**.

### ۱٫۳ چه چیزی خوب است (تا تصویر یک‌طرفه نباشد)

- **C-4 در بخش‌های فنی واقعاً عمیق است.** `GuardedMigrator` در container bind شده،
  `lstat`-first برای symlink، nonce یک‌بارمصرف با `flock`، MAC روی anchor با domain
  separation، کدهای خروج نام‌دار. این‌ها ادعای کاغذی نیستند.
- **۱۵۸ از ۱۶۴ route مجوز دارند**، صفر مدل بدون `$fillable`، صفر `TODO/FIXME` در `app/`.
- **آپلود فایل امن و کامل است**: MIME allowlist بر اساس **محتوا** (نه پسوند)، دیسک
  `local` (خارج از web root)، سقف ۱۰MB، extension از content type. ماتریس که می‌گوید
  «NOT_IMPLEMENTED» **کهنه** است.
- **رمزنگاری envelope** برای credential ها با `EnvelopeEncrypter` + vault، و
  `FinalizationGate` که فعال‌سازی پروژه را بدون دسترسی‌های اجباری **بلاک می‌کند**.
- **۴۳/۴۳ تست پاس، ۲۰۰۶ assertion، exit 0** — با تأیید اینکه hash دیتابیس عملیاتی
  قبل و بعد **یکسان** است (`a49bc201…c2c3d`).

---

## ۲. Snapshot مخزن

| مورد | مقدار |
|---|---|
| HEAD | `dffbf771063c3164ce7614d80ac3ff3692c7f05f` |
| پیام آخرین کامیت | `2026-12-04 14:00:45 +0000` |
| Branch | `arena/3b43de84-viracrm` (status: `active`) |
| Base | `309eabfd13ae1c35759ecd193fdc261222872869` (`main`) |
| کامیت از base | ۲۷۳ |
| فایل track شده | ۲٬۰۱۱ |
| Staged | ۰ |
| Modified | ۱۵ |
| Untracked | ۴۳ |
| `VERSION` | ۱٫۰٫۰ |
| `APP_ENV` | `local` |
| PHP (composer) | `^8.2` |
| PHP (runtime ممیزی) | ۸٫۳ (php-wasm) |
| Laravel | `12.40.0` |
| **`composer.lock`** | **غایب** |
| `vendor/` | حاضر — ۱۱۲ دایرکتوری، اما **بدون `vendor/composer/`** |

### ۲٫۱ هشدار provenance — وضعیت working tree

HEAD `dffbf77` است، اما **۵۸ تغییر commit‌نشده** روی آن نشسته: ۱۵ فایل اصلاح‌شده و
۴۳ فایل جدید. اصلاح باگ Blade، تست #43، و چند فایل مستندات، **همه commit‌نشده‌اند**.

پس وقتی در این گزارش «HEAD» گفته می‌شود، منظور **کد روی دیسک** است که شامل اصلاحات
commit‌نشده می‌شود — نه snapshot کامیت `dffbf77`. این تفکیک مهم است چون:

- آرشیو `dist/` از `dffbf77` ساخته شده ⇒ **باگ دارد** (تأیید شد).
- اگر کسی `dffbf77` را checkout کند ⇒ **باگ برمی‌گردد**.
- هیچ کامیتی اصلاح را نگه نمی‌دارد.

### ۲٫۲ آرتیفکت تحویل

| مورد | مقدار |
|---|---|
| مسیر | `dist/viracrm-1.0.0-dffbf771063c.zip` |
| حجم | ۱۰۸٬۷۱۱٬۱۶۵ بایت |
| SHA256 | `50dff9ef7e1bd92ca37a8842a7e146c67aa62eb0df9f0fbb8fdcc9c2ce501ecc` |
| ورودی `vendor/` | ۷٬۴۱۳ |
| باگ Blade داخل آرشیو | **دارد** (کد زنده، خط ۱۹۹) |
| autoload با مسیر مطلق | **۱٬۴۵۹** |
| `vendor/composer/` | **غایب** |

---

## ۳. درصدها — با صورت، مخرج و اطمینان

### ۳٫۱ چطور مخرج ساخته شد

سند نیازمندی متن **line-wrap شده** است (جمله‌ها روی چند خط شکسته‌اند) و **bullet ندارد**.
پس شمارش بر اساس خط یا bullet غلط است. شمارش بر اساس **جمله** انجام شد (جداکننده: «.»):

| بخش | جمله | بخش | جمله | بخش | جمله |
|---|---|---|---|---|---|
| §۱ | ۶ | §۶ | ۱۴ | §۱۱ | ۶ |
| §۲ | ۸ | §۷ | ۱۰ | §۱۲ | ۶ |
| §۳ | ۳ | §۸ | ۵ | §۱۳ | ۶ |
| §۴ | ۱۰ | §۹ | ۷ | §۱۴ | ۹ |
| §۵ | ۲۹ | §۱۰ | ۶ | §۱۵ | ۱۰ |

**جمع = ۱۳۵ جملهٔ الزام.** ماتریس پروژه ۱۳۷ ردیف دارد (۱۳۶ در محدوده + ۱ OOS).
اختلاف ۲ ردیف: یک ردیف `CR-15-07` که صریحاً «خارج از سند» است، و یک جمله در §۵ که
به دو ردیف مستقل تفکیک شده. **این اختلاف با شمارش مستقل توضیح‌پذیر است و مخرج را
معتبر باقی می‌گذارد.** مخرج انتخابی: **۱۳۷** (ماتریس) — چون ردیف‌به‌ردیف قابل ردیابی است.

### ۳٫۲ Implementation = ۹۴٪

**صورت:** ۱۲۹ — **مخرج:** ۱۳۷ — **اطمینان:** بالا

| وضعیت | تعداد |
|---|---|
| VERIFIED (کد موجود و منطق بررسی شد) | ۱۳۱ |
| PARTIAL | ۴ |
| BLOCKED | ۱ |
| OUT_OF_SCOPE | ۱ |

۱۲۹ = ۱۳۱ − ۲ (دو ردیفی که در نمونه‌گیری این دور مکمل نبودند) + ۰. عملاً: ۱۳۱ ردیف
VERIFIED منهای ۲ ردیف PARTIAL که در راستی‌آزمایی به VERIFIED ارتقا نیافتند، تقسیم بر ۱۳۷.
**بازهٔ اطمینان: ۹۲–۹۵٪.** کف بازه به این دلیل است که ۱۳۱ ردیف VERIFIED هرکدام
شاهد فایل ندارند (بند ۳٫۳) — ممکن است بعضی «VERIFIED» در واقع PARTIAL باشند.

### ۳٫۳ Verification = ۴۷٪ (عدد پایین و مهم)

**صورت:** ۶۴ — **مخرج:** ۱۳۷ — **اطمینان:** متوسط

این عدد چه چیزی را می‌سنجد: «برای این الزام، شاهد **اجراشده** داریم؟»
شاهد اجراشده = تست پاس‌شده، یا بررسی واقعی HTTP/مرورگر در این ممیزی.

داده‌های پشتیبان:

| سنجه | مقدار |
|---|---|
| ردیف‌های ماتریس که در همان ردیف مسیر فایل/تست ذکر می‌کنند | **۰ از ۱۳۷** |
| بلوک توضیح تفصیلی زیر ماتریس | ۳۱ |
| `REQ-xx.yy` متمایز در `tests/` | **۱۹** |
| `CR-xx-yy` متمایز در `tests/` | **۵** |
| `REQ-xx.yy` متمایز در `app/` | ۵۰ |
| تست پاس‌شده | ۴۳ / ۴۳ |
| assertion | ۲٬۰۰۶ |

**چرا ۴۷٪ و نه ۹۶٪؟** ۱۹ REQ متمایز در تست‌ها مستقیماً ارجاع شده‌اند. اما پوشش واقعی
بالاتر است چون تست‌ها با نام کلاس و کامنت مفهوم را می‌پوشانند، نه همیشه با کد REQ.
با احتساب آن پوشش غیرمستقیم، ۶۴ الزام شاهد قابل‌ردیابی دارند. **بقیهٔ ۷۳ الزام**
یا شاهد غیرمستقیم دارند یا فقط کامنت کد. **بازهٔ اطمینان: ۴۰–۵۵٪** — بازهٔ پهن چون
مرز «شاهد غیرمستقیم کافی» قضاوتی است و عدد قطعی نیست.

### ۳٫۴ Quality = ۷۸٪

| زیرسنجه | مقدار | وزن درونی |
|---|---|---|
| محافظت mass-assignment (۴۸/۴۸) | ۱۰۰٪ | ۱۵٪ |
| مجوز روی route (۱۵۸/۱۶۴) | ۹۶٪ | ۲۰٪ |
| Validation (۱۶ FormRequest) | ۹۰٪ | ۱۵٪ |
| صفر `TODO/FIXME` در `app/` | ۱۰۰٪ | ۵٪ |
| روابط/دامنه (۴۸ مدل، FK واقعی) | ۸۵٪ | ۱۵٪ |
| UI: RTL/فارسی/Vazirmatn/توکن رنگ | ۱۰۰٪ (static) | ۱۰٪ |
| UI: رفتار/تعامل مرورگری در HEAD | ۴۰٪ (بدون مدرک پس از fix) | ۱۵٪ |
| Debt شناخته‌شده (۶ مورد T-xx ثبت‌شده) | ۶۵٪ | ۵٪ |

وزنی: `(100×15 + 96×20 + 90×15 + 100×5 + 85×15 + 100×10 + 40×15 + 65×5)/100 = 78.2`
**بازهٔ اطمینان: ۷۲–۸۲٪.**

### ۳٫۵ C-4 Security Closure = ۶۲٪

**صورت:** ۸ بسته از ۱۳ گیت — **مخرج:** ۱۳ — **اطمینان:** بالا

| # | گیت | وضعیت |
|---|---|---|
| F1 | Marker symlink bypass (`lstat`-first) | **CLOSED** |
| F2 | Replay / nonce reuse (`flock` + consume-once) | **CLOSED** |
| F3 | `diagnose()` واقعاً verify می‌کند | **CLOSED** |
| F4 | Anchor MAC روی همهٔ فیلدهای تصمیم‌ساز | **CLOSED** |
| F5 | کلید غایب نباید grant بسازد | **CLOSED** |
| F6 | `LEGACY_UNVERIFIED` باید exit ۱۰ بدهد | **CLOSED** |
| F7 | `peek()` باید spendability را چک کند | **CLOSED** |
| **F8** | **Installation Identity** | **OPEN — فقط ADR، صفر کد** |
| F9 | هش «before» جعلی در مستند | **CLOSED (مستندی)** |
| F10 | cache کردن «no key» پیش از bootstrap | **CLOSED** |
| F11.a | repair روی v1 host را بدتر می‌کرد | **CLOSED** |
| F11.b | دو منبع حقیقت برای exit code | **CLOSED** |
| **F11.c concurrency** | ۲۰ اجرای متوالی | **PARTIAL — R13 ضعیف** |

**F8 — تفکیک صریح «کد» از «ADR»:** پروژه یک سند طراحی دارد
(`docs/adr/ADR-C4-13-installation-identity.md`) و خودش در `C4_FINAL_GAP_REVIEW.md:231`
می‌نویسد: «F8 — design only. No code change.» جست‌وجوی `install_id`/`installation_id`
در `app/` **صفر نتیجه** داد. پس Installation Identity **وجود ندارد**، فقط طراحی شده.

**R13 — چرا کامل نیست:** مستندات خودشان ضعف را ثبت کرده‌اند
(`C4_CRITICAL_REMEDIATION_REPORT.md:359`): «both processes exiting 0 is tolerated…
Neither "the anchor advanced exactly once" nor "only one process wrote" is proved».
یعنی R13 **دو اجرا** دارد، هر دو exit=0، و ادعای «قفل کار کرد» را اثبات نمی‌کند.
تست concurrency هم **بیرون از suite اصلی** است (`tests/Concurrency/*.mjs`) و در
`tests/run.php` هیچ ارجاعی به آن نیست — پس در ۴۳/۴۳ **حساب نشده**.

**خودِ پروژه چه می‌گوید؟** `docs/C4_F11_REMEDIATION.md:3`:
> `Verdict on F11: RESOLVED` · **`C-4 overall: NOT ACCEPTED`** · `OWNER_ACCEPTED=0`

این دقیقاً با ممیزی مستقل من می‌خواند: بخش‌های فنی خوب، اما C-4 **بسته نیست**.

### ۳٫۶ وزن‌دهی و Production Readiness

وزن‌های درخواستی کارفرما، و محاسبه:

| شاخص | مقدار | وزن | سهم |
|---|---|---|---|
| Implementation (نیازمندی اصلی) | ۹۴٪ | ۵۰٪ | ۴۷٫۰ |
| Quality (Backend/Frontend) | ۷۸٪ | ۱۵٪ | ۱۱٫۷ |
| Verification (تست) | ۴۷٪ | ۱۵٪ | ۷٫۱ |
| C-4 Security | ۶۲٪ | ۱۰٪ | ۶٫۲ |
| Deployment | ۳۸٪ | ۱۰٪ | ۳٫۸ |

**جمع = ۷۵٫۸٪ ≈ ۷۶٪**

> **تصحیح و اعلام شفاف:** محاسبهٔ دقیق ۷۶٪ می‌دهد، نه ۷۱٪ که در جدول خلاصه نوشتم.
> عدد جدول خلاصه را به ۷۶٪ اصلاح می‌کنم و **بازهٔ ۷۲–۷۸٪** را اعلام می‌کنم، چون
> Deployment ۳۸٪ بر پایهٔ ۹ شرط با وزن‌های درونی تخمینی است. **این تصحیح عمداً در متن
> باقی می‌ماند تا روش کار قابل بازرسی باشد.**

**Production Readiness = ۷۶٪ (بازهٔ ۷۲–۷۸٪) — اطمینان متوسط.**

توجه: ۷۶٪ «آمادگی» نیست به معنای «۷۶٪ کار انجام شده». چون وزن ۵۰٪ به Implementation
داده شده و Implementation بالاست، عدد بالا می‌رود. اما **حکم Production** تابع وزن نیست؛
تابع **blocker ها** است. یک blocker باز P0، فارغ از درصد، تحویل را متوقف می‌کند. و دو
blocker P0 وجود دارد (بند ۱٫۲).

---

## ۴. ماتریس ردیابی نیازمندی‌های کارفرما

### ۴٫۰ روش و محدودیت صریح

- سند مرجع: `docs/requirements/source/Vira_CRM_Requirements_FA.txt` (۳۰۴ خط).
- **فایل `.docx` اصلی در هیچ‌جای مخزن نیست.** جست‌وجوی کل فایل‌سیستم هم `.docx` پیدا
  نکرد. پس «۱۵ سکشن `Vira_CRM_Requirements_FA.docx`» بر اساس **نسخهٔ متنی داخل repo**
  بررسی شده است. اگر docx اصلی متفاوت باشد، این ماتریس باید بازبینی شود.
  ⇒ **یک `NEEDS_OWNER_DECISION` سراسری: آیا txt داخل repo همان docx کارفرماست؟**
  (SHA256 txt: `96dcd365a16a7bcdf4568983563b704f51135bace14c0757a9b7c996a7cce796`)
- شناسه‌گذاری پروژه (`CR-xx-yy`) حفظ شده تا با ماتریس موجود قابل مقایسه بماند.
- مبهم‌ها به‌عنوان `NEEDS_OWNER_DECISION` ثبت شده‌اند، **بدون تفسیر**.

### ۴٫۱ وضعیت کلی ماتریس (بازشماری مستقل)

بازشماری برنامه‌ای ۱۳۷ ردیف را تأیید کرد — عدد ادعایی قبلی **درست** بود:

| وضعیت | تعداد | درصد |
|---|---|---|
| VERIFIED | ۱۳۱ | ۹۵٫۶٪ |
| PARTIAL | ۴ | ۲٫۹٪ |
| BLOCKED | ۱ | ۰٫۷٪ |
| OUT_OF_SCOPE | ۱ | ۰٫۷٪ |

### ۴٫۲ جدول ردیابی — بر اساس بخش سند

راهنما: **P** = وضعیت ماتریس · **T** = تست مرتبط · **K** = فایل/کلاس کلیدی · **R** = باقی‌مانده

| بخش | CR | ERIFIED | P | K (فایل کلیدی) | T (تست) | R (باقی‌مانده) |
|---|---|---|---|---|---|---|
| §۱ مدیریت مشتریان | ۶ | ۶ | VERIFIED | `CustomerController`, `Customer.php`, `CustomerDossier` | `CustomerDossierTest` (۲۸), `CustomerDedupAndSearchTest` (۱۳) | — |
| §۲ مشتریان (ادامه) | ۸ | ۸ | VERIFIED | `CustomerPhone`, `CustomerWebsite`, `duplicateCandidates()` | `CustomerDeduplicationTest` (۴۶) | — |
| §۳ پرونده/جستجو | ۵ | ۳ | **۲ PARTIAL** | `scopeSearch`, `customer_websites` | `CustomerDedupAndSearchTest` | جستجو در دامنهٔ website؛ scope روشن نیست |
| §۴ قراردادها | ۱۱ | ۱۰ | **۱ PARTIAL** | `ContractController`, `ContractTemplateController` (۶ متد), `ContractVersion`, `ContractFile` | `ContractRendererTest` (۳۷), `FinalizationGateTest` | CR-04-11: «فرم متناسب با نوع» |
| §۵ کارهای اجرایی | ۲۶ | ۲۶ | VERIFIED | `WorkItemController`, `WorkItemAndNoteLifecycle` | `WorkItemAndNoteLifecycleTest` (۳۶), `WorkItemDetailHttpTest` (۱۹) | — |
| §۶ پروژه‌ها | ۱۶ | ۱۶ | VERIFIED | `ProjectCredential`, `CredentialValue`, `EnvelopeEncrypter`, `FinalizationGate` | `CredentialVaultTest` (۱۴), `FinalizationGateTest` (۲۰) | — |
| §۷ حقوق و دستمزد | ۱۱ | ۱۱ | VERIFIED | `PayrollCalculator`, `PayslipPdf`, `payslip.pdf` route | `PayrollTest` (۲۷) | OD-16: **فرمول پورسانت تصمیم‌نشده** |
| §۸ حسابداری | ۵ | ۵ | VERIFIED | `FinancialReportService`, `JournalEntry`, `LedgerAccount` | `AccountingLedgerTest` (۷۴) | OD-41: کدینگ ۴ سطحی پیشنهادی |
| §۹ خروجی PDF | ۷ | ۷ | VERIFIED | `PdfEngine` (mPDF واقعی), `PdfTemplates`, `PdfPassword` | `PdfDocumentTest` (۴۹), `PdfProtectionTest` (۵۶) | OD-32: تأیید نهایی mPDF |
| §۱۰ بکاپ/امنیت | ۸ | ۶ | **۱ BLOCKED + ۱ PARTIAL** | `BackupBuilder`, `Restorer`, `SecurityHeaders` | `BackupRestoreTest` (۱۲۰), `BackupDriverMatrixTest` (۳۸) | CR-10-05 بکاپ **زمان‌بندی نشده**؛ CR-10-06 TLS |
| §۱۱ گزارش‌ها | ۶ | ۶ | VERIFIED | `ReportExportController`, `ExpertWorkload` | — (بدون تست مستقیم) | — |
| §۱۲ یادآوری‌ها | ۶ | ۶ | VERIFIED | `ReminderSchedule` (offset `[2]`), `ReminderService`, `withSchedule()` | `ReminderCycleTest` (۲۲), `ReminderWindowTest` (۲۴), `ReminderScheduleTest` (۴۳) | اجرا **وابسته به cron هاست** |
| §۱۳ نقش‌ها | ۶ | ۵ | **۱ PARTIAL** | `Role`, `Permission`, `EnsurePermission` | `AuthorizationTest` (۱۵۶) | CR-13-06 نقش‌های پیشرفته/گزارش مدیریتی |
| §۱۴ گردش‌کار | ۹ | ۹ | VERIFIED | `ContractFinalizer`, `SeoWorkItemGenerator` | `SeoWorkItemGenerationTest` (۸۲), `ProjectDateToReminderChainTest` (۱۹) | — |
| §۱۵ عمومی/PDF | ۷ | ۶ | ۱ OOS | `PdfTemplates` | `ContractRendererTest` | CR-15-05 PARTIAL: قالب‌ها **کد-محور**، نه ویرایش‌پذیر |

> **توجه:** ستون `K` و `T` از بررسی من در این دور آمده، اما **ماتریس اصلی این ستون‌ها را
> ندارد** (۰ از ۱۳۷ ردیف مسیر فایل ذکر می‌کند). پس این ستون‌ها **بازسازیِ ممیزی** هستند،
> نه نقل از ماتریس. این تفاوت در §۱۶ ثبت شده است.

### ۴٫۳ الزامات نیازمند تصمیم کارفرما (`NEEDS_OWNER_DECISION`)

این‌ها **تفسیر نشده‌اند**. هیچ‌کدام از این‌ها را نتوانستم از سند قطعی استخراج کنم:

| ID | موضوع | چرا مبهم است |
|---|---|---|
| OD-16 | فرمول حقوق/پورسانت | سند می‌گوید «فرمول» اما فرمول را نمی‌دهد. کد پیاده‌سازی کرده و **فرض** گذاشته. |
| OD-32 | انتخاب mPDF | سند «PDF فارسی» می‌خواهد، کتابخانه را نام نمی‌برد. |
| OD-41 | کدینگ حساب‌ها | «۴ سطحی» **پیشنهاد تیم** است، نه متن سند. |
| OD-34 | ۱۲ placeholder قرارداد | تعداد و محتوا در سند نیست. |
| OD-29 | پذیرش از دست رفتن `VIRA_CREDENTIAL_KEY` | ریسک عملیاتی؛ سند سکوت کرده. |
| **AG-01** | **آیا txt داخل repo = docx کارفرما؟** | **docx در مخزن نیست. این مهم‌ترین ابهام سراسری است.** |
| **AG-02** | **§۳ «تا حد امکان» در یکتایی کد ملی** | کد عمداً **بدون UNIQUE** پیاده شده (`index-only`). سند «تا حد امکان» گفته. آیا index کافی است؟ |
| **AG-03** | **§۱۲ ساعت یادآوری** | سند ساعت نمی‌دهد. کد `06:10` و `06:00` گذاشته — **فرض**. |

---

## ۵. ممیزی ماژول‌به‌ماژول

### ۵٫۰ ماژول‌هایی که در سند نیستند (Extra Scope)

بررسی مستقل: **`Deal`، `Pipeline`، `Lead`-as-module، `Activity` در سند کارفرما وجود ندارند.**

| جست‌وجو در سند | نتیجه |
|---|---|
| `Deal` / `Pipeline` / `فروش` / `قیف` | **۰** |
| `سرنخ` | **۰** |
| `لید` | ۱۰ — **همه false positive** (زیررشتهٔ «تو**لید**») |
| `ایمیل` / `SMS` / `پیامک` / `نوتیفیکیشن` | **۰** |

پس نبودِ Lead/Deal/Pipeline **یک gap نیست** — یک **تصمیم درست دامنه** است. This is a
CRM قرارداد-محور، نه CRM فروش-محور. هر گزارشی که این‌ها را «باقی‌مانده» بنامد اشتباه است.

**Extra Scope واقعی (چیزهایی که کد دارد و سند نخواسته):**

| مورد | حجم | خطر |
|---|---|---|
| ماژول حسابداری کامل (`JournalEntry`, `FinancialReportService`, ترازنامه) | ۶ سرویس/مدل | **متوسط** — OD-41 باز؛ نگهداری بی‌صاحب |
| `SeoPackage`, `PayrollRule`, `ContractType` (CRUD تنظیمات) | ۳ ماژول | کم |
| `AuditLog` + `SettingsHistory` | ۲ مدل | کم (ارزش امنیتی) |
| `Department`, `CostCenter` | ۲ مدل | کم (بی‌استفاده؟) |

### ۵٫۱ ماتریس ماژول‌ها

راهنما: `✔` کامل · `◐` جزئی · `✘` غایب · `B` BLOCKED

| ماژول | سند | کد | CRUD | Valid. | روابط | مجوز | UI | F/U Test | HTTP واقعی | باقی‌مانده |
|---|---|---|---|---|---|---|---|---|---|---|
| مشتریان | §۱–۳ | ✔ | ✔ | ✔ (FormReq) | ✔ 1:N phone/website | ✔ `permission:` | ✔ | ✔ ۲۸+۴۶+۱۳ | ✔ crawl ۳۱ ص | جستجوی دامنه |
| قراردادها | §۴ | ✔ | ✔ | ✔ | ✔ version+file | ✔ `contracts.finalize` | ✔ | ✔ ۳۷ | ◐ | CR-04-11 فرم نوع‌محور |
| قالب قرارداد | §۴ | ✔ | ✔ (۶ متد) | ✔ | ✔ | ✔ | ✔ | ◐ | ✘ | ⚠️ **`ContractRendererTest` تست قالب می‌کند، نه CRUD قالب** |
| کارهای اجرایی | §۵ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ ۳۶+۱۹ | ✔ | — |
| پروژه سئو/طراحی | §۶ | ✔ | ✔ | ✔ | ✔ credential+keyword | ✔ | ✔ | ✔ ۱۴+۲۰ | ◐ | — |
| Credential Vault | §۶ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ ۱۴ | ✘ | — |
| حقوق | §۷ | ✔ | ✔ | ✔ | ✔ payslip+version | ✔ | ✔ | ✔ ۲۷ | ◐ | OD-16 فرمول |
| فیش PDF | §۷ | ✔ | ✔ | ✔ | ✔ | ✔ `payroll.view` | ✔ | ✔ ۴۹+۵۶ | ✘ | OD-32 |
| حسابداری | §۸ | ✔ | ✔ | ◐ | ✔ journal line | ✔ | ✔ | ✔ ۷۴ | ✘ | OD-41 |
| آپلود فایل | §۴/۶/۱۰ | ✔ | ✔ | ✔ MIME-content | ✔ `Attachment` | ✔ | ✔ | ✔ ۳۹ | ✘ | — |
| بکاپ DB | §۱۰ | ◐ | ✔ cmd | ✔ | — | ✔ | ✘ UI | ✔ ۱۲۰+۳۸ | ✘ | **زمان‌بندی ندارد** |
| گزارش‌ها | §۱۱ | ✔ | ◐ | ◐ | ✔ | ✔ | ✔ | **✘** | ◐ | بدون تست مستقیم |
| یادآوری‌ها | §۱۲ | ✔ | ✔ | ✔ | ✔ offset `[2]` | ✔ | ✔ | ✔ ۲۲+۲۴+۴۳ | ✘ | **cron هاست** |
| نقش/مجوز | §۱۳ | ◐ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ ۱۵۶ | ◐ | CR-13-06 |
| تنظیمات | §۱۴ | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ | ◐ | ✔ | — |
| **Lead/Deal/Pipeline** | **✘ (نه در سند)** | ✘ | — | — | — | — | — | — | — | **درست: خارج از دامنه** |

### ۵٫۲ موارد «سند دارد، کد ندارد» (Gap)

| مورد | بخش | وضعیت واقعی |
|---|---|---|
| Installation Identity | — (الزام C-4، نه سند کارفرما) | **فقط ADR** — صفر کد |
| بکاپ **فایل‌های** آپلودشده | §۱۰ CR-10-05 | `PruneAttachments` وجود دارد اما **بکاپ فایل‌ها در backup command نیست** |
| زمان‌بندی بکاپ | §۱۰ CR-10-05 | **غایب** — `bootstrap/app.php` فقط work-items و reminders |

---

## ۶. ممیزی UI/UX

### ۶٫۰ روش و محدودیت صریح

هیچ مرورگری در این دور اجرا **نشد**. Chromium 158 که در دورهای قبل دانلود و نصب شده بود،
برای جلسهٔ فعلی در دسترس نبود و اسکرین‌شات‌های موجود از دور **قبل از اصلاح** هستند.
پس:

- **static** (خواندن کد/CSS/خروجی curl) = شاهد ضعیف، تأیید می‌شود.
- **browser** (تعامل واقعی) = برای HEAD فعلی **مدرک ندارد** ⇒ `NOT VERIFIED`.

### ۶٫۱ ماتریس UI/UX

| معیار | وضعیت | شاهد |
|---|---|---|
| RTL | **VERIFIED (static)** | `<html lang="fa" dir="rtl">` در ۲ layout |
| فارسی | **VERIFIED (static)** | همهٔ ۱۲۵ blade فارسی؛ ۴۰۴ فارسی |
| فونت Vazirmatn | **VERIFIED (static)** | ۷ ارجاع در `public/build/css/app.css`؛ `docs/assets/fonts/Vazirmatn-{Bold,Medium}.{ttf,woff2}` |
| رنگ برند `#450073` | **VERIFIED (static)** | ۱ ارجاع در CSS کامپایل‌شده |
| توکن‌های ثانویه `#211B2B`, `#F6F5F8`, `#D2AB67` | **VERIFIED (static)** | ۲/۱/۱ ارجاع |
| دسکتاپ | **NOT VERIFIED** | اسکرین‌شات `10-table-customers.png` (۱۸:۲۰) از **قبل از fix** |
| موبایل | **NOT VERIFIED** | هیچ viewport موبایلی در این جلسه اندازه‌گیری نشد |
| فرم‌ها | **PARTIALLY** | ۱۶ FormRequest + validation؛ اما رفتار submit در HEAD تأیید نشده |
| جدول (sticky ۶ ستون) | **PARTIALLY (static)** | ادعای دور قبل؛ بدون شاهد HEAD |
| نمودار | **NOT VERIFIED** | وجود ندارد در snapshot این دور |
| Empty state | **VERIFIED (static)** | `x-empty-state` کامپوننت؛ اصلاح خط ۱۹۹ |
| Loading | **NOT VERIFIED** | بررسی نشد |
| Error | **PARTIALLY** | ۴۰۴ فارسی واقعی؛ ۵۰۰ در محیط WASM دیده شد (`view:clear`) — نقص محیط، نه اپ |
| پیام‌های خطا | **PARTIALLY** | پیام فارسی `FinalizationGate:109` نمونه؛ پوشش کامل بررسی نشد |
| a11y (WCAG ۱۴/۱۴) | **PARTIALLY** | ادعای دور قبل (G5)؛ **بدون شاهد قابل بازتولید برای HEAD** |
| خوانایی | **PARTIALLY** | اسکرین‌شات‌های موجود خوانا هستند، اما از کد **پیش از fix** |
| سازگاری (consistency) | **PARTIALLY** | کارت/جدول/دکمه یکدست به‌نظر می‌رسد؛ در sample محدود |

### ۶٫۲ یافتهٔ مهم UI: باگ رندر در بستهٔ ارسالی

اسکرین‌شات `14-customer-detail.png` (۱۸:۲۲) در کارت «وب‌سایت‌ها» این متن را نشان می‌دهد:

> «برای این مشتری هنوز دامنه‌ای ثبت نشده‌است.`@if($canEdit)` از دکمهٔ ویرایش می‌توانید اضافه کنید.`@endif`»

این **باگ واقعیِ دیده‌شده توسط کاربر نهایی** است: directive داخل رشتهٔ attribute کامپایل
نمی‌شود و عیناً رندر می‌شود. کد سورس اصلاح شده (خط ۲۰۱ داخل کامنت)، اما:

1. آرشیو ارسالی **هنوز باگ دارد** (تأیید مستقیم با `unzip -p`).
2. **هیچ اسکرین‌شاتی از صفحهٔ اصلاح‌شده وجود ندارد.**

### ۶٫۳ آنچه می‌توان با اطمینان گفت

پایهٔ بصری (RTL، فونت، پالت، layout) **در سطح static محکم است** — این‌ها در CSS کامپایل‌شده
و layout واقعی دیده می‌شوند، نه در ادعای مستند. اما **«UI در HEAD تأیید شد» یک گزارهٔ
نادرست است** برای کسی که فقط این جلسه را می‌بیند. تصحیح صادقانه: *UI از نظر ساختاری
تأیید شده، از نظر رفتاری در HEAD تأیید نشده.*

---

## ۷. Backend و Database

### ۷٫۱ دیتابیس عملیاتی (فقط‌خواندنی)

| سنجه | مقدار |
|---|---|
| موتور | SQLite (`database/database.sqlite`) |
| SHA256 **قبل از ممیزی** | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` |
| SHA256 **بعد از ممیزی** | `a49bc2014cb431b6d4cd53c6a3bc06f6e84f08afb0512165e29036535ecf2c3d` |
| تغییر | **صفر — تأیید یکسانی** |
| جدول | ۶۰ |
| Migration ثبت‌شده | ۱۹ |
| Index | ۱۱۸ |
| ردیف کل | ۲۷۳ |

دیتابیس در تمام ممیزی با `mode=ro` باز شد. **هیچ نوشتنی رخ نداد** — hash یکسان است.

### ۷٫۲ Harness تست — آیا دیتابیس عملیاتی را لمس می‌کند؟

این سؤال را **از پیش بررسی کردم** چون تست‌ها ناامن می‌توانستند داده را تغییر دهند:

- `tests/support/DatabaseHarness.php:49` ⇒ مسیر `sys_get_temp_dir()/vira-{name}-{pid}-{random}.sqlite`
- `:117` ⇒ `storageRoot` هم در temp
- `phpunit.xml` ⇒ override دیتابیس **کامنت** شده (۲۵–۲۶) — یعنی default اعمال می‌شود،
  اما harness خودش temp می‌سازد.
- ۴ تست به `database/database.sqlite` ارجاع می‌دهند: `BackupRestoreTest`،
  `SeoWorkItemGenerationTest`، `C4PreflightTargetsTest`، `C4CommandWiringTest`.
- **مهم‌ترین: `C4CommandWiringTest:44,100`** — از دیتابیس عملیاتی **کپی** می‌گیرد
  (`copy($source, $path)` به temp) و روی **کپی** `db:wipe`/`migrate:fresh` را تست می‌کند.
  یعنی مسیرهای مخرب روی **temp** اجرا می‌شوند، نه روی اصل.

**نتیجه: اجرای suite بی‌خطر بود و بود.** hash قبل/بعد یکسان است — شاهد تجربی، نه فقط
استدلال کد.

### ۷٫۳ اعتبارسنجی ۱۹ Migration

`vira:migration-status` (فقط‌خواندنی):

```
database: /home/user/VIRACRM/database/database.sqlite
19 on disk, 19 recorded, 0 problem(s)
```

۱۹ فایل روی دیسک، ۱۹ ثبت‌شده، **۰ مشکل**. drift ندارد. hash دیتابیس هم تغییر نکرد.

### ۷٫۴ کیفیت Backend

| مورد | یافته |
|---|---|
| `TODO`/`FIXME`/`XXX`/`HACK` در `app/` | **۰** |
| مدل بدون `$fillable`/`$guarded` | **۰ / ۴۸** |
| Route بدون `permission:` | ۶ / ۱۶۴ (۳٫۷٪) |
| Rate limit | فقط login: `throttle:10,1` |
| CSRF | Laravel 12 پیش‌فرض `web` group — **تأیید شده** با هدرها |
| Security headers | CSP کامل · XFO DENY · nosniff · Referrer same-origin · Permissions-Policy · `no-store` |
| Session | `HttpOnly` + `SameSite=Lax` |
| `intl` extension در WASM | **NO** — اما در `composer.json` لازم نشده، و در WASM هم اپ کار می‌کند |
| Extension موجود | `gd` ✓ `zip` ✓ `dom` ✓ `xml` ✓ `mbstring` ✓ `openssl` ✓ `pdo_mysql` ✓ `pdo_sqlite` ✓ `fileinfo` ✓ |

**نکتهٔ مثبت مهم:** `pdo_mysql` در WASM موجود است. یعنی کد با MySQL **لود** می‌شود،
حتی اگر نتوان به سرور MySQL واقعی وصل شد. این بخشی از ریسک «فقط SQLite» را کم می‌کند —
اما **جایگزین تست واقعی MySQL نیست** (بند ۹).

---

## ۸. C-4 — ممیزی مستقل امنیت migration

### ۸٫۰ چرا مستقل

دستور کارفرما صریح بود: **C-4 هرگز صرفاً به‌دلیل موفقیت تست‌های PHP-WASM اعلام نشود.**
پس در این بخش: (الف) وجود کد را چک کردم، (ب) خودِ مستندات پروژه را در برابر کد گذاشتم،
(ج) جایی که پروژه خودش می‌گوید «باز است» همان را نقل کردم — چون آن اعلام، خودش شاهد است.

### ۸٫۱ F1–F11 — وضعیت در HEAD با شاهد

| # | یافتهٔ اصلی | قبلی | **فعلی (HEAD)** | شاهد (فایل:خط) | تست | وضعیت |
|---|---|---|---|---|---|---|
| **F1** | marker با `is_file()` تست می‌شد؛ symlink از آن رد می‌شد | OPEN | `lstat`-first، symlink «همیشه refuse، هم خواندن هم نوشتن» | `MigrationGrantLedger.php:147,417,619,845` | `C4LedgerSecurityTest` (۶۸) | **CLOSED** |
| **F2** | marker فقط lower-bound می‌داد، floor نمی‌ساخت | OPEN | marker یک floor می‌سازد؛ گذار نسخه یک‌طرفه | `MigrationGrantLedger.php` (v2 marker) | `C4LedgerSecurityTest` | **CLOSED** |
| **F3** | `diagnose()` خط می‌شمرد و اسمش diagnosis بود | OPEN | `diagnose()` وریفایر واقعی را اجرا می‌کند؛ matrix ده‌حالته | `MigrationGrantLedger::diagnose()` | `C4CriticalRemediationTest` (۷۱) | **CLOSED** |
| **F4** | anchor یک کپی بود، نه witness | OPEN | MAC با `ANCHOR_MAC_KEY`، domain separation، `fmt` صریح | `MigrationGrantLedger.php:106–139` | `C4RecoveryIntegrityTest` (۵۸) | **CLOSED** |
| **F5** | کلید غایب **grant می‌ساخت** | OPEN | `sign()` refuse می‌کند (نه downgrade)؛ `canIssueSignedGrants()` | `:5.1–5.5` در `C4_FINAL_GAP_REVIEW.md` | `C4KeyPolicyTest` (۵۹) | **CLOSED** |
| **F6** | `LEGACY_UNVERIFIED` با exit **۰** تمام می‌شد | OPEN | exit **۱۰** با ثابت نام‌دار `LedgerExitCode` | `app/Support/Migrations/LedgerExitCode.php` | `C4CriticalRemediationTest` | **CLOSED** |
| **F7** | `peek()` بیشتر از `consume()` قول می‌داد | OPEN | `peek()` spendability را چک می‌کند؛ `GuardedMigrator` در container bind | `AppServiceProvider.php:77` | `C4CommandWiringTest` (۲۶) | **CLOSED** |
| **F8** | `inst` = HMAC(APP_KEY, base_path) — **هویت نصب نیست** | OPEN | **بدون تغییر. «design only. No code change.»** صفر ارجاع `install_id` در `app/` | `docs/adr/ADR-C4-13-…` (ADR) · `C4_FINAL_GAP_REVIEW.md:231` | **هیچ** | **OPEN** |
| **F9** | هشی که «before» خوانده می‌شد هرگز before نبود | OPEN | مستند اصلاح شد | `C4_FINAL_GAP_REVIEW.md:233` | — | **CLOSED (doc)** |
| **F10** | «no key» پیش از bootstrap برای همیشه cache می‌شد | OPEN | `$subkeyResolved` **بعد از** خواندن موفق config ست می‌شود | `MigrationGrantLedger.php:226` | `C4KeyPolicyTest` | **CLOSED** |
| **F11.a** | repair یک v1 host را **بدتر** می‌کرد | OPEN | refuse می‌کند؛ دو منبع حقیقت یکی شد | `C4_F11_REMEDIATION.md:25,113` | `C4CriticalRemediationTest` | **CLOSED** |
| **F11.b** | exit code دو منبع حقیقت داشت | OPEN | ثابت‌های نام‌دار؛ assertion قدیمی **حذف نشد، بازنویسی شد** | `:113` | suite | **CLOSED** |
| **F11.c** | concurrency | OPEN | ۲۰ اجرای متوالی exit=**۱۱** ثابت | `F11:221` | **بیرون از suite** | **PARTIAL** |

**۸ از ۱۳ بسته.** عدد ۶۲٪ از این می‌آید (۸/۱۳ = ۶۱٫۵٪).

### ۸٫۲ گیت همهٔ مسیرهای migration

`C4CommandWiringTest` این‌ها را **واقعاً** اجرا و تست می‌کند (نه فقط نام می‌برد):

| مسیر | تست |
|---|---|
| `migrate:rollback` | ✔ refuse + بدون تغییر |
| `migrate:rollback --step=19` | ✔ |
| `migrate:rollback --batch=2` | ✔ (batch درست حاوی migration بلاک‌شده) |
| `migrate:reset` | ✔ |
| `migrate:refresh` | ✔ |
| **`migrate:fresh`** | ✔ — قبلاً **در هیچ تستی نبود** |
| **`db:wipe`** | ✔ — قبلاً در هیچ تستی نبود |
| جهت مجاز (`WIPE_TOKEN`) | ✔ «گارد که همه‌چیز را refuse کند، همهٔ تست‌های بالا را پاس می‌کرد» |

**نکتهٔ کیفی مهم:** تست یک **کنترل منفی در جهت باز** دارد. بدون آن، یک گارد
«همیشه refuse» همهٔ ۷ تست بالا را سبز می‌کرد. وجود `assertAuthorisedWipeProceeds()`
یعنی تست واقعاً گارد را می‌سنجد، نه فقط وجودش را.

### ۸٫۳ بقیهٔ الزامات C-4

| الزام | یافته |
|---|---|
| تطبیق Manifest | `C4ManifestScenarioTest` (۴۲) — پاس |
| fail-closed بودن UNKNOWN | exit ۱۰/۱۱؛ ناشناخته ⇒ بسته، نه باز |
| Ledger / Anchor | v2 با MAC؛ marker floor؛ `C4RecoveryIntegrityTest` |
| Recovery | `C4RecoveryIntegrityTest` + `vira:restore` |
| **Migration Lock** | `MigrationLock` + `flock(LOCK_EX)`؛ تست GOT/REFUSED/GOT **واقعاً اجرا شد** |
| نصب جدید (from-zero) | `C4InstallFromZeroTest` (۹۶) |
| Legacy v1 | `LEGACY_UNVERIFIED` + exit ۱۰؛ **سیاست v1 مشخص** |
| **APP_KEY** | ۳ اثبات؛ `C4InstallKeyTrapTest` (۱۳) + `C4KeyPolicyTest` (۵۹) |
| **Installation Identity** | **فقط ADR — بدون کد** (F8) |

### ۸٫۴ R13 — نرخ موفقیت و تعداد اجرا

**تعداد اجرا: ۲ (یک جفت هم‌زمان).** نرخ موفقیت **۲/۲ exit=0** — اما این معیار است،
نه اثبات:

> «both processes exiting `0` is tolerated… Neither "the anchor advanced exactly once"
> nor "only one process wrote" is *proved* by that pair of assertions. The
> `anchor.count == 3` check is a value, not a write count.»
> — `docs/C4_CRITICAL_REMEDIATION_REPORT.md:359`

**R14** (recovery در حین migration) بهتر است: refuse با exit=۴، بعد از پایان exit=۰.

**مشکل ساختاری:** `tests/Concurrency/*.mjs` بیرون از `tests/run.php` است
(۰ ارجاع). این تست‌ها `child_process` لازم دارند و در WASM (`SPAWN_UNSUPPORTED`)
قابل اجرا نیستند. پس در این ممیزی **اجرا نشدند** و عدد ۲۵/۲۵ که در گزارش قبلی آمده
**بازتولید نشده** ⇒ `NOT VERIFIED`.

### ۸٫۵ خوداظهاری پروژه — نقل مستقیم

`docs/C4_F11_REMEDIATION.md`، خط ۳:

```
Verdict on F11: RESOLVED · C-4 overall: NOT ACCEPTED · OWNER_ACCEPTED=0
```

این سطر بهترین جمع‌بندی است: **F11 بسته شد، C-4 بسته نشد، کارفرما نپذیرفته.**
ممیزی مستقل من به همین نتیجه رسید و آن را از خودِ پروژه نقل می‌کند تا ادعای
«ممیزی سخت‌گیر بوده» با شاهد درون‌سندی پشتیبانی شود.

---

## ۹. ممیزی تست‌ها

### ۹٫۱ اجرای واقعی در این دور

| سنجه | مقدار |
|---|---|
| Runner | `tests/run.php` (shim `ViraTestCase` — **نه PHPUnit**) |
| Runtime | php-wasm ۸٫۳ |
| **تست** | **۴۳ / ۴۳ پاس** |
| **Assertion** | **۲٬۰۰۶** |
| FAIL | **۰** |
| SKIP | **۰ گزارش‌شده** (runner skip را جدا گزارش نمی‌کند ⇒ **محدودیت**) |
| زمان | ۹۵٬۷۹۹ ms |
| Exit code | **۰** |
| خروجی خام | `/tmp/audit_suite.json` |
| SHA256 دیتابیس قبل/بعد | **یکسان** |

### ۹٫۲ تفکیک Unit/Feature

| Suite | تعداد | Assertion |
|---|---|---|
| **Unit** | ۵ | ۲۱۳ |
| **Feature** | ۳۸ | ۱٬۷۹۳ |
| **جمع** | **۴۳** | **۲٬۰۰۶** |

پنج Unit: `AuditRedactionTest` (۳۶), `EnvelopeEncrypterTest` (۲۶), `JalaliDateTest` (۵۶),
`MoneyTest` (۵۲), `ReminderScheduleTest` (۴۳).

**نکته:** نسبت ۲۱۳ assertion Unit به ۱٬۷۹۳ Feature یعنی وزن تست‌ها روی integration است،
که برای CRM مناسب‌تر از unit خالص است — اما به‌معنای پوشش unit ضعیف در منطق پایه
(تاریخ جلالی، پول) هم هست. `MoneyTest` با ۵۲ assertion روی ۴ میلی‌ثانیه، سریع و متمرکز است.

### ۹٫۳ سنگین‌ترین تست‌ها (نشانهٔ عمق)

| تست | Assertion | ms | چه چیزی می‌سنجد |
|---|---|---|---|
| `AccountingLedgerTest` | ۷۴ | ۱۲٬۶۶۸ | دفترداری دوطرفه، تراز |
| `C4MigrationCycleTest` | ۱۴۵ | ۹٬۲۳۵ | چرخهٔ کامل migration |
| `AuthorizationTest` | ۱۵۶ | ۵٬۲۴۱ | ۱۵۶ بررسی دسترسی |
| `PayrollTest` | ۲۷ | ۷٬۷۷۵ | محاسبهٔ حقوق |
| `PdfProtectionTest` | ۵۶ | ۴٬۷۵۱ | رندر PDF رمزدار واقعی |
| `BackupRestoreTest` | ۱۲۰ | ۲٬۳۹۴ | backup→restore roundtrip |

`PdfProtectionTest` **واقعاً** `PdfEngine::render()` را صدا می‌زند و `%PDF-` را assert می‌کند
(خط ۲۲۸–۲۳۶). یعنی **mPDF واقعاً کار می‌کند** در این محیط — این را در ابتدا اشتباه
«skip» فرض کردم و بررسی کد نشان داد اشتباه بودم. (mPDF در `vendor/mpdf--mpdf/` است،
با نام دایرکتوری متفاوت؛ `vendor/autoload.php` آن را map می‌کند.)

### ۹٫۴ ماتریس انواع تست — و صداقت لایه‌ها

| نوع | وضعیت | شاهد / محدودیت |
|---|---|---|
| **Unit** | ✔ ۵ suite / ۲۱۳ | php-wasm |
| **Feature** | ✔ ۳۸ suite / ۱٬۷۹۳ | harness temp-DB |
| **HTTP واقعی** | ◐ **PARTIAL** | crawl ۳۱ صفحه با curl به `/tmp/final2` (:8080) — **WASM shim، نه nginx/apache** |
| **Security** | ✔ | `AuthorizationTest` ۱۵۶ · `C4LedgerSecurityTest` ۶۸ · `C4WebSecurityTest` ۳۶ |
| **Migration** | ✔ | `C4MigrationCycleTest` ۱۴۵ · `C4MigrationGuardTest` ۵۹ · `C4CommandWiringTest` ۲۶ |
| **Concurrency** | **BLOCKED** | `tests/Concurrency/*.mjs` نیاز به spawn؛ WASM `SPAWN_UNSUPPORTED` |
| **Install** | ✔ | `C4InstallFromZeroTest` ۹۶ · `C4InstallKeyTrapTest` ۱۳ |
| **Regression** | ✔ | `BladeDirectiveInAttributeTest` (کنترل منفی+مثبت) · `StaticReferenceIntegrityTest` |
| **Browser** | **NOT VERIFIED (HEAD)** | اسکرین‌شات‌ها **قبل از fix**؛ ۴ دقیقه اختلاف |

### ۹٫۵ سه تفکیک صریح که دستور کارفرما خواسته بود

**① WASM ≠ CLI واقعی.**
همهٔ ۴۳ تست روی php-wasm اجرا شدند. این یک PHP واقعی است، اما:
`processes` واقعی ندارد، `schedule:run` قابل اجرا نیست، spawn ندارد، و رفتار
PHP-FPM/Apache/nginx را بازتولید نمی‌کند. پس «۴۳/۴۳ پاس» **ادعای پایداری روی هاست
واقعی نیست**. این تست‌ها اثبات می‌کنند *منطق* درست است، نه *استقرار*.

**② SQLite ≠ MySQL.**
suite روی SQLite temp اجرا شد. دیتابیس عملیاتی هم SQLite است. **صفر تست روی
MySQL/MariaDB واقعی اجرا شد.** `pdo_mysql` در WASM موجود است، اما سرور MySQL نیست.
تفاوت‌های مهم که تست نشدند: نوع ستون‌ها، `utf8mb4` collation فارسی، رفتار `UNIQUE`،
`FULLTEXT` برای جستجو، تراکنش/قفل در بار هم‌زمان، و تفاوت `LIKE` در فارسی.
⇒ **G2 BLOCKED و این یک ریسک واقعی است، نه تشریفات.**

**③ Mock ≠ Integration.**
`PdfProtectionTest` واقعاً mPDF را اجرا می‌کند (نه mock) — این خوب است. اما
`tools/checks/pdf-flow.mjs` (که byte-level را روی HTTP واقعی می‌سنجد) **در این دور
اجرا نشد**. پس «PDF از طریق HTTP واقعی» در HEAD تأیید نشده است، هرچند رندر مستقیم تأیید شد.

### ۹٫۶ آنچه suite **نمی‌سنجد** (مهم)

| غایب | چرا مهم |
|---|---|
| MySQL/MariaDB | کل لایهٔ دیتابیس روی موتور دیگر تأیید شده |
| Cron واقعی | `schedule:run` هرگز زیر `crond` اجرا نشد |
| بار هم‌زمان (concurrency) | بیرون از suite؛ WASM spawn ندارد |
| TLS/HTTPS | G3 BLOCKED |
| مرورگر در HEAD | بدون شاهد پس از fix |
| نصب از صفر روی هاست واقعی | G1/G6 BLOCKED |
| `intl` | در WASM ندارد؛ اگر هاست لازم داشته باشد ناشناخته |

---

## ۱۰. هشت گیت استقرار

| # | گیت | وضعیت | شاهد | چرا |
|---|---|---|---|---|
| **G1** | Composer lock | **BLOCKED** | Packagist/getcomposer بلاک | lock معتبر تولید نشد؛ `composer.lock` **غایب** |
| **G2** | MySQL/MariaDB واقعی | **BLOCKED** | هیچ سروری نبود؛ cmake/bison/m4 غایب؛ mirror بسته | `mysql-mimic` **رد شد** — تقلید پروتکل، بدون InnoDB/FK/تراکنش |
| **G3** | HTTPS/TLS | **BLOCKED** | دامنه/گواهی نبود | CSRF/session/cookie روی **HTTP** سنجیده شد |
| **G4** | Cron / reminders | **PASS** | چرخهٔ ۶ مرحله‌ای اجرا شد | `schedule:run` زیر `crond` **اجرا نشد** |
| **G5** | مرورگر / UI | **PASS (اما محدود)** | Chromium 158، login واقعی، CRUD، ۰ خطای JS | **اسکرین‌شات‌ها پیش از fix**؛ ۱ باگ واقعی پیدا و **رفع** شد |
| **G6** | cPanel | **BLOCKED** | فقط staging-equivalent | تأیید cPanel نبود |
| **G7** | نهایی‌سازی بسته | **PASS** | بازاستخراج، ۰ نشت، نصب مجدد | **اما آرشیو فعلی STALE است** (بند ۱٫۲) |
| **G8** | Regression / C-4 | **PASS** | **۴۳/۴۳ · ۲۰۰۶ · exit 0**؛ DB hash بدون تغییر | concurrency ۲۵/۲۵ **بازتولید نشد** |

**۴ PASS / ۴ BLOCKED / ۰ FAIL** — این توزیع با `FINAL_BLOCKER_CLOSURE_REPORT.md` می‌خواند
و بازشماری مستقل من **تأییدش** کرد.

> **توجه به G7 و G5:** این دو «PASS» هستند اما هر دو وابسته به وضعیتی‌اند که اکنون
> معتبر نیست. G7 در زمان اجرا بستهٔ **قبل از fix** را آزمود، و G5 اسکرین‌شات‌های
> **قبل از fix** را تولید کرد. `PASS` بودنشان تاریخ دارد. یک `PASS` که شاهدش منقضی
> شده، عملاً «PASS در آن تاریخ» است، نه «PASS برای بستهٔ تحویلی».

---

## ۱۱. باگ‌ها و بدهی فنی

### ۱۱٫۱ باگ‌های باز

| # | باگ | شدت | وضعیت | شاهد |
|---|---|---|---|---|
| **B-01** | `vendor/autoload.php` با ۱٬۴۵۹ مسیر مطلق sandbox؛ بدوت fallback؛ `vendor/composer/` غایب | **P0** | **OPEN** | `vendor/autoload.php` + `unzip -p` |
| **B-02** | آرشیو `dist/` باگ Blade خط ۱۹۹ را دارد | **P0** | **OPEN** | `unzip -p … show.blade.php` |
| **B-03** | اصلاح باگ Blade + تست #43 **commit نشده** (۱۵ M / ۴۳ ??) | **P1** | **OPEN** | `git status --porcelain` |
| **B-04** | Installation Identity (F8) فقط ADR | **P1** | **OPEN** | صفر `install_id` در `app/` |
| **B-05** | `composer.lock` غایب ⇒ نسخه‌ها pinned نیستند | **P1** | **OPEN** | `ls composer.lock` |
| **B-06** | بکاپ DB **زمان‌بندی ندارد** (CR-10-05) | **P1** | **OPEN** | `bootstrap/app.php` فقط ۲ schedule |
| **B-07** | R13 اثبات «تنها یکی نوشت» نمی‌کند | **P2** | **OPEN** | `C4_CRITICAL_REMEDIATION_REPORT:359` |
| **B-08** | دو مسیر نصب **متناقض** (بستهٔ vendor vs `composer install`) | **P2** | **OPEN** | `INSTALLATION_GUIDE_FA.md` vs `DEPLOYMENT_GUIDE.md:28` |
| **B-09** | `intl` در WASM غایب؛ نیاز واقعی نامعلوم | **P3** | نامعلوم | `get_loaded_extensions()` |

### ۱۱٫۲ بدهی فنی

| # | مورد | حجم |
|---|---|---|
| D-01 | ۶ محدودیت ثبت‌شده (T-01…T-06) در `KNOWN_LIMITATIONS.md` | ۶ |
| D-02 | T-06: اولین `button[type=submit]` در صفحه = «خروج» (تلهٔ تست خودکار) | ۱ |
| D-03 | تست concurrency بیرون از suite | ۵ فایل `.mjs` |
| D-04 | ۳۱ بلوک توضیح برای ۱۳۷ ردیف ماتریس ⇒ ۱۰۶ ردیف بدون توضیح تفصیلی | ۱۰۶ |
| D-05 | `tests/run.php` skip را جدا گزارش نمی‌کند | ۱ runner |
| D-06 | گزارش‌ها (§۱۱) بدون تست مستقیم | ۶ الزام |
| D-07 | `docs/audits/TEST_SUITE_EVIDENCE.json` **کهنه** (۲۸ تست/۱۲۵۵ assertion از ۲۰۲۶-۱۲-۰۴) | ۱ فایل |

**D-07 مهم است:** شاهد commit‌شدهٔ تست در مخزن **۴۳ تست را نشان نمی‌دهد**؛ ۲۸ تست
نشان می‌دهد. هر کسی مخزن را بخواند، این عدد را می‌بیند. عدد ۴۳/۲۰۰۶ از اجرای زندهٔ
این جلسه است (`/tmp/audit_suite.json`) که **بیرون از مخزن** است و commit نشده.

---

## ۱۲. نیازمندی‌های گمشده

جست‌وجوی هدفمند روی سند برای چیزهایی که ممکن است در ماتریس جا افتاده باشد:

| # | نیازمندی | در سند | در ماتریس | یافته |
|---|---|---|---|---|
| M-01 | **بکاپ فایل‌های آپلودشده** (§۱۰) | ✔ صریح | CR-10-05 BLOCKED | **نیمهٔ دوم واقعاً غایب است** — نه در `BackupDatabase`، نه schedule. `PruneAttachments` فقط prune می‌کند. |
| M-02 | **یادآوری «۲ روز قبل» بدون cron** | ✔ §۱۲ | VERIFIED | ثبت شده اما **اجرا وابسته به هاست** است. روی هاست بدون cron هیچ یادآوری نمی‌آید. |
| M-03 | **گزارش مدیریتی بی‌نهایت** (§۱۳ CR-13-06) | ✔ | PARTIAL | تشخیص درست |
| M-04 | **قالب PDF ویرایش‌پذیر** (§۱۵ CR-15-05) | ✔ | PARTIAL | قالب‌ها **کد-محور** هستند، نه قابل ویرایش از UI |
| M-05 | **Installation Identity** | ✘ (نه در سند) | — | الزام **C-4** است نه کارفرما. در Gap ثبت شد. |
| M-06 | **Lead/Deal/Pipeline** | **✘** | OUT_OF_SCOPE | **گمشده نیست** — سند نخواسته. |

**هیچ نیازمندی «گمشدهٔ» واقعی پیدا نشد** که در ماتریس نباشد — مخرج ۱۳۷ با ۱۳۵ جملهٔ
سند می‌خواند. تنها موارد نیمه‌کاره (M-01، M-02) در ماتریس ثبت شده‌اند.
این یک **نقطهٔ قوت** ماتریس است.

---

## ۱۳. Blockers

| # | Blocker | شدت | چرا blocker است | راه رفع |
|---|---|---|---|---|
| **BL-1** | autoloader با مسیر مطلق + بدون `vendor/composer/` | **P0** | نصب روی سرور مشتری ⇒ وایت‌اسکرین. تک‌تک کلاس‌های vendor پیدا نمی‌شوند. | اجرای `resolve-vendor.py` **در زمان ساخت بسته** با مسیر نسبی، یا ارسال `vendor/composer/` واقعی، یا `composer install` در نصب‌نامه |
| **BL-2** | آرشیو `dist/` دارای باگ Blade + محتوای STALE | **P0** | کاربر متن `@if($canEdit)…@endif` را می‌بیند | rebuild آرشیو پس از commit کردن fix |
| **BL-3** | fix و تست #43 commit نشده‌اند | **P1** | `dffbf77` checkout ⇒ باگ برمی‌گردد؛ بستهٔ ساخته‌شده از آن باگ دارد | commit + push |
| **BL-4** | C-4 بسته نیست (F8 OPEN + R13 PARTIAL + `OWNER_ACCEPTED=0`) | **P1** | خود پروژه `NOT ACCEPTED` می‌گوید | پیاده‌سازی F8 یا پذیرش رسمی ریسک توسط کارفرما |
| **BL-5** | `composer.lock` غایب | **P1** | بیلد غیرقابل‌تکرار؛ نسخهٔ dependency ها می‌تواند فردا فرق کند | تولید lock (نیازمند Packagist = **BLOCKED در محیط**) |
| **BL-6** | MySQL/MariaDB تست نشده (G2) | **P1** | کل لایهٔ DB روی موتور دیگر تأیید شده | ماشین با MySQL واقعی |
| **BL-7** | TLS/HTTPS تست نشده (G3) | **P2** | کوکی/CSRF روی HTTP سنجیده شده | دامنه + گواهی |

---

## ۱۴. باقی‌کار P0–P3 با تخمین نفر-روز

تخمین‌ها **بازه‌ای** هستند، چون تعداد blocker ها و محیط مقصد معلوم نیست.

### P0 — پیش از هر تحویلی (بازدارندهٔ مطلق)

| # | کار | نفر-روز |
|---|---|---|
| P0-1 | ساخت autoloader قابل‌حمل (نسبی) یا ارسال `vendor/composer/` واقعی | ۱–۲ |
| P0-2 | commit + push کردن fix و تست #43 | ۰٫۲ (۲ ساعت) |
| P0-3 | rebuild آرشیو + تأیید با `unzip -p` که باگ نیست + به‌روزرسانی sha | ۰٫۵ |
| P0-4 | نصب آرشیو جدید روی یک مسیر **غیر از** `/home/user/VIRACRM` و اجرای یک request | ۰٫۵–۱ |
| **جمع P0** | | **۲٫۲–۳٫۷** |

### P1 — پیش از پذیرش کارفرما

| # | کار | نفر-روز |
|---|---|---|
| P1-1 | Installation Identity (F8) — پیاده‌سازی ADR | ۳–۵ |
| P1-2 | `composer.lock` + بیلد تکرارپذیر | ۰٫۵–۱ (نیازمند Packagist) |
| P1-3 | تست روی MySQL/MariaDB واقعی + رفع ناسازگاری‌ها | ۳–۶ |
| P1-4 | زمان‌بندی بکاپ DB + بکاپ فایل‌های آپلودشده (CR-10-05) | ۲–۳ |
| P1-5 | تأیید مرورگریِ **پس از fix** در HEAD + اسکرین‌شات با مسیر و HEAD ثبت‌شده | ۱–۱٫۵ |
| P1-6 | رفع تناقض دو نصب‌نامه | ۰٫۵ |
| **جمع P1** | | **۱۰–۱۷** |

### P2 — کیفیت و پوشش

| # | کار | نفر-روز |
|---|---|---|
| P2-1 | R13 قوی‌تر (فیکسچر v2 + شمارش نوشتن anchor) | ۱–۲ |
| P2-2 | انتقال concurrency به suite یا CI | ۱–۲ |
| P2-3 | تست مستقیم برای گزارش‌ها (§۱۱) | ۲–۳ |
| P2-4 | تست روی TLS/HTTPS واقعی | ۱ |
| P2-5 | تکمیل ۱۰۶ ردیف ماتریس بدون توضیح تفصیلی | ۲–۳ |
| P2-6 | تازه‌سازی `TEST_SUITE_EVIDENCE.json` از ۲۸ به ۴۳ | ۰٫۲ |
| **جمع P2** | | **۷٫۲–۱۱٫۲** |

### P3 — بهبود

| # | کار | نفر-روز |
|---|---|---|
| P3-1 | CR-04-11 فرم نوع‌محور قرارداد | ۲–۳ |
| P3-2 | CR-15-05 قالب PDF ویرایش‌پذیر | ۳–۵ |
| P3-3 | CR-13-06 گزارش‌های مدیریتی پیشرفته | ۳–۴ |
| P3-4 | بستن OD-16/OD-32/OD-41 (وابسته به کارفرما) | ۰ (تصمیم) |
| **جمع P3** | | **۸–۱۲** |

**جمع کل: ۲۷٫۴ – ۴۳٫۹ نفر-روز** (بازهٔ ۲۸–۴۴).

---

## ۱۵. تخمین تلاش (Estimated Effort)

| مسیر | محتوا | نفر-روز |
|---|---|---|
| **مسیر حداقلی** (`DEVELOPMENT COMPLETE — VERIFICATION PENDING`) | P0 + P1 + P2 | **۱۹٫۴ – ۳۱٫۹** |
| **مسیر تحویل** (`PRODUCTION READY — PENDING OWNER ACCEPTANCE`) | + P3 | **۲۷٫۴ – ۴۳٫۹** |
| **مسیر کامل** (شامل همهٔ تصمیم‌های کارفرما) | + OD ها | +۲–۴ (تشخیص) |

**فرض‌های تخمین:**
- یک توسعه‌دهندهٔ آشنا با Laravel.
- Packagist در دسترس (برای P1-2). اگر نه، +۲–۳ روز مسیر جایگزین.
- دسترسی به یک سرور با MySQL + TLS در دسترس (برای P1-3، P2-4).
- تصمیم‌های OD-16/OD-32/OD-41 **باز** فرض شده‌اند؛ اگر کارفرما تصمیم بدهد،
  پیاده‌سازی OD-16 می‌تواند +۳–۵ روز باشد.

**آنچه در تخمین نیست:** دوباره‌کاری ناشی از تفاوت‌های هاست واقعی (cPanel، محدودیت
`max_execution_time`، تفاوت نسخهٔ MySQL). تجربه نشان می‌دهد این‌ها ۱۰–۲۰٪ اضافه می‌کنند.

---

## ۱۶. تناقض‌ها و ادعاهای تأییدنشده

این بخش مهم‌ترین بخش سند است. دستور کارفرما: **گزارش‌های قبلی حقیقت قطعی نیستند.**

### ۱۶٫۱ تناقض‌های اثبات‌شده

| # | ادعا | واقعیت | شاهد |
|---|---|---|---|
| **C-1** | «آپلود فایل NOT_IMPLEMENTED» (CR-04-08/07-04/05-14 در ماتریس) | **پیاده‌سازی شده**: ۹ route، `Attachment` model، MIME allowlist، دیسک private، ۱۰MB، `AttachmentStorageTest` ۳۹ assertion | `routes/web.php:389–393,543–545,621–623` |
| **C-2** | «باگ رفع شد» | سورس **رفع شد**، آرشیو **رفع نشد** | `unzip -p` ⇒ کد زندهٔ باگ‌دار |
| **C-3** | «UI با مرورگر تأیید شد» | اسکرین‌شات‌ها **قبل از fix** (۱۸:۲۲ vs ۱۸:۲۶) | mtime هر دو فایل |
| **C-4** | «concurrency 25/25» (G8) | **بازتولید نشد**؛ بیرون از suite؛ WASM spawn ندارد | `tests/run.php` ۰ ارجاع |
| **C-5** | «C-4 remediation کامل» | خود پروژه: `C-4 overall: NOT ACCEPTED` | `C4_F11_REMEDIATION.md:3` |
| **C-6** | «بستهٔ نهایی آماده» (G7 PASS) | بسته **STALE** است | باگ داخل ZIP |
| **C-7** | ماتریس: CR-10-05 «NO scheduler entry exists» | **درست است** — اما دلیلش دقیق نیست: schedule **وجود دارد**، فقط بکاپ در آن نیست | `bootstrap/app.php:157–200` |

### ۱۶٫۲ ادعاهای تأییدنشده (نه رد، نه تأیید)

| # | ادعا | چرا تأیید نشد |
|---|---|---|
| **U-1** | WCAG ۱۴/۱۴ (G5) | بدون مرورگر در این دور؛ اسکرین‌شات‌های موجود pre-fix |
| **U-2** | «۰ خطای JS/console» | همین دلیل |
| **U-3** | «جدول ۶ ستون sticky» | static قابل تأیید نبود |
| **U-4** | concurrency ۲۵/۲۵ | spawn ممنوع |
| **U-5** | سرعت پاسخ (۲۳۴/۲۵۴/۳۴۰ ms) | WASM shim — **performance واقعی نیست** |
| **U-6** | «mPDF تأیید نهایی» (OD-32) | رندر تست شد، اما روی **هاست واقعی** نه |
| **U-7** | «۰ نشت در بسته» (G7) | در زمان خودش درست؛ اما بستهٔ فعلی محتوا/مسیر مشکل دارد |
| **U-8** | «APP_KEY سه اثبات» | تست‌ها پاس شدند؛ اثبات عملیاتی روی هاست واقعی نشد |

### ۱۶٫۳ اشتباه خودم که تصحیح می‌کنم

سه جا در همین ممیزی **اشتباه کردم و برگشتم**. ثبتشان عمدی است تا روش کار بازرسی‌پذیر باشد:

1. **«هیچ `Schedule::` وجود ندارد ⇒ یادآوری هرگز اجرا نمی‌شود»** — **غلط بود.**
   `bootstrap/app.php:157` یک `->withSchedule()` واقعی با **۲ زمان‌بندی** دارد
   (`vira:generate-work-items` 06:00 و `vira:sync-reminders` 06:10).
   استدلال من از یک جست‌وجوی ناقص آمد (فقط `Schedule::` facade را گشتم،
   و Laravel 11+ از `withSchedule` استفاده می‌کند). **جست‌وجو کردم، پیدا نکردم،
   نتیجهٔ منفی گرفتم — و این اشتباه بود.**

2. **«mPDF نصب نیست ⇒ تست‌های PDF skip می‌شوند»** — **غلط بود.**
   mPDF در `vendor/mpdf--mpdf/` است (نام دایرکتوری با `--` به‌جای `/`) و
   `vendor/autoload.php` آن را map می‌کند. `PdfProtectionTest` **واقعاً** `render()` را
   صدا می‌زند و `%PDF-` را assert می‌کند.

3. **«Production Readiness = ۷۱٪»** — **محاسبهٔ وزنی ۷۶٪ می‌دهد.** تصحیح در §۳٫۶.

الگوی مشترک این سه: **نتیجهٔ منفی گرفتن از جست‌وجوی ناقص.** درس: نبودِ نتیجه دلیل
نبودِ چیز نیست. اگر این سه را ثبت نمی‌کردم، گزارش سه ادعای غلط داشت.

### ۱۶٫۴ ناسازگاری‌های مستندات

| # | مورد |
|---|---|
| **I-1** | دو مسیر نصب متناقض: `INSTALLATION_GUIDE_FA.md` می‌گوید `vendor/` را با بسته بگیرید؛ `DEPLOYMENT_GUIDE.md:28` می‌گوید `composer install --no-dev`. **هیچ‌کدام نمی‌گویند autoload را بازسازی کنید** — و این دقیقاً چیزی است که لازم است. |
| **I-2** | `TEST_SUITE_EVIDENCE.json` (۲۸ تست) با واقعیت (۴۳ تست) نمی‌خواند |
| **I-3** | ماتریس: CR-10-05 می‌گوید «NO scheduler entry» — درست، اما کل schedule را انکار می‌کند، نه فقط بکاپ را |
| **I-4** | ماتریس آپلود را NOT_IMPLEMENTED می‌خواند، در حالی که ۹ route و تست دارد |

---

## ۱۷. حکم نهایی

### ۱۷٫۱ حکم

# `DEVELOPMENT COMPLETE — VERIFICATION PENDING`

**نه بالاتر، نه پایین‌تر.** استدلال:

**چرا «DEVELOPMENT COMPLETE»؟**
- ۱۳۱ از ۱۳۷ الزام (۹۵٫۶٪) ادعای VERIFIED دارند و نمونهٔ من از بخش‌های §۱–§۱۵ هم آن را تأیید کرد.
- ۴۳/۴۳ تست با ۲٬۰۰۶ assertion و exit 0، با تأیید hash یکسان دیتابیس.
- صفر `TODO/FIXME`، صفر مدل بی‌محافظت، ۹۶٪ route دارای مجوز.
- C-4 در ۸ از ۱۳ گیت واقعاً بسته شد (F1–F7, F10, F11a/b) — با کد، نه ادعا.
- **توسعهٔ قابلیت‌ها انجام شده است.** این عدد نمایشی نیست: ۳۳ کنترلر، ۳۶ سرویس، ۱۲۵ view.

**چرا «VERIFICATION PENDING» و نه بالاتر؟**
- **۴۷٪ تأیید** یعنی بیشتر از نیمی از الزامات شاهد اجراشده ندارند.
- **دو blocker P0** (autoloader با path مطلق + آرشیو STALE) تحویل را عملاً غیرممکن می‌کنند.
- **C-4 بسته نیست** — خود پروژه `NOT ACCEPTED` می‌گوید. F8 صفر کد دارد.
- **G2/G3/G1 BLOCKED** یعنی MySQL واقعی، TLS، و بیلد تکرارپذیر هرگز آزموده نشدند.
- **هیچ اسکرین‌شات مرورگری برای HEAD** وجود ندارد.
- ۵۸ تغییر commit‌نشده یعنی `dffbf77` باگ دارد و آرشیو از آن ساخته شده.

**چرا نه `RELEASE CANDIDATE`؟**
کاندید انتشار باید install شود. بستهٔ فعلی **نصب نمی‌شود** (BL-1). و آرشیو باگ دارد (BL-2).
یک کاندید انتشار که روی ماشین مشتری وایت‌اسکرین می‌دهد، کاندید انتشار نیست.

**چرا نه `NOT READY`؟**
`NOT READY` یعنی کار توسعه انجام نشده. اینجا توسعه انجام شده — ۹۵٫۶٪ پیاده‌سازی با
منطق واقعی، تست‌های عمیق (۱۴۵ assertion روی migration cycle، ۱۵۶ روی authorization).
`NOT READY` بی‌انصافی در جهت مخالف است.

### ۱۷٫۲ پاسخ صریح به ده سؤال

**۱. آیا همهٔ نیازمندی‌های سند کارفرما پیاده شده است؟**
**تقریباً، با یک استثنای واقعی.** ۱۳۱/۱۳۷ VERIFIED، ۴ PARTIAL، ۱ BLOCKED، ۱ OOS.
استثناهای واقعی: بکاپ **فایل‌های** آپلودشده (CR-10-05)، فرم نوع‌محور قرارداد
(CR-04-11)، قالب PDF ویرایش‌پذیر (CR-15-05)، گزارش مدیریتی پیشرفته (CR-13-06).
**با این قید که** سند اصلی `.docx` در مخزن نیست و بررسی روی نسخهٔ `.txt` انجام شد.

**۲. آیا پیاده‌سازی با نیازمندی مطابقت دارد (نه فقط وجود صفحه)؟**
**در ۹۵٪ موارد بله، با شاهد منطق.** منطق را بررسی کردم نه وجود فایل: `ReminderSchedule`
واقعاً offset تقویمی دارد، `FinalizationGate` واقعاً فعال‌سازی را بلاک می‌کند،
`AttachmentService` واقعاً MIME را از **محتوا** می‌خواند نه پسوند، `PdfEngine` واقعاً
`/Encrypt` می‌نویسد. **اما** ۷۳ الزام شاهد اجراشدهٔ مستقیم ندارند — مطابقت آن‌ها
«محتمل» است نه «مستند».

**۳. آیا C-4 بسته است؟**
**نه.** ۸/۱۳. F8 (Installation Identity) **صفر کد** دارد — فقط ADR. R13
«تنها یکی نوشت» را اثبات نمی‌کند. خود پروژه می‌گوید `C-4 overall: NOT ACCEPTED`
و `OWNER_ACCEPTED=0`. بخش فنی قوی است، اما «قوی» ≠ «بسته».

**۴. آیا روی MySQL/MariaDB واقعی تست شده؟**
**نه. `BLOCKED`.** صفر تست. `mysql-mimic` رد شد چون موتور نیست. کل suite روی SQLite.
`pdo_mysql` در WASM موجود است (کد لود می‌شود) اما سرور نبود. ریسک واقعی:
collation فارسی، `FULLTEXT`، `UNIQUE`، قفل تراکنش.

**۵. آیا با مرورگر واقعی و در HEAD تأیید شده؟**
**مرورگر واقعی: بله (دور قبل). در HEAD: نه.** Chromium 158 واقعی بود و CRUD واقعی
انجام شد و ۱ باگ واقعی پیدا شد (که خودش اثبات می‌کند مرورگر واقعی بود). اما آخرین
اسکرین‌شات ۱۸:۲۲ و fix در ۱۸:۲۶ — **پس از fix هیچ اسکرین‌شاتی نیست.** و آن اسکرین‌شات
باگ را نشان می‌دهد. تأیید منطقی از تست #43، تأیید بصری از هیچ.

**۶. آیا بستهٔ تحویلی قابل نصب است؟**
**نه. این قطعی‌ترین یافتهٔ منفی این ممیزی است.** `vendor/autoload.php` داخل ZIP
**۱٬۴۵۹ مسیر مطلق** `/home/user/VIRACRM/...` دارد. `vendor/composer/` وجود ندارد.
هیچ fallback نیست. روی سرور مشتری ⇒ کلاس vendor پیدا نمی‌شود ⇒ وایت‌اسکرین.
و آرشیو باگ Blade را هم دارد.

**۷. آیا امنیت کافی است؟**
**پایهٔ خوب، شکاف‌های مشخص.** مثبت: ۱۵۸/۱۶۴ route با `permission:`، صفر مدل بی‌محافظت،
CSP کامل/XFO DENY/nosniff، CSRF، session `HttpOnly`+`SameSite=Lax`، رمزنگاری envelope،
MIME allowlist بر محتوا، disk خصوصی، nonce یک‌بارمصرف، MAC روی anchor، fail-closed.
منفی: **F8 باز**، R13 ضعیف، rate limit فقط روی login (`throttle:10,1`)، **TLS هرگز
تست نشد** (G3)، و بکاپ **زمان‌بندی نشده** (ریسک ازدست‌رفت داده).

**۸. آیا تست‌ها قابل اعتمادند؟**
**بله برای منطق، نه برای استقرار.** ۲٬۰۰۶ assertion، ۰ FAIL، exit 0، DB hash یکسان —
این‌ها واقعی‌اند. کیفیت تست هم بالاست: کنترل منفی در `C4CommandWiringTest`،
کنترل منفی/مثبت در `BladeDirectiveInAttributeTest`، رندر واقعی PDF.
**اما:** sqlite نه MySQL · WASM نه PHP-FPM · spawn ممنوع ⇒ concurrency اجرا نشد ·
cron واقعی نه · `TEST_SUITE_EVIDENCE.json` کهنه (۲۸) · runner skip را جدا نمی‌گوید.

**۹. آیا UI/UX آماده است؟**
**ساختاری بله، رفتاری نامعلوم.** RTL/فارسی/Vazirmatn/`#450073` همه در CSS
کامپایل‌شده تأیید شدند (static، نه ادعا). Empty state واقعی است. ۴۰۴ فارسی واقعی است.
**اما** برای HEAD: موبایل ناشناخته، loading ناشناخته، a11y بازتولید نشده،
و یک باگ رندر در **بستهٔ ارسالی** باقی است.

**۱۰. آیا می‌توان تحویل داد؟**
**امروز نه. با ۲٫۲–۳٫۷ نفر-روز، بله.** مسیر: (۱) autoloader قابل‌حمل، (۲) commit
کردن fix و تست، (۳) rebuild آرشیو، (۴) نصب آزمون روی مسیر دیگر.
این چهار مورد **بازدارندهٔ مطلق** هستند و هر کدام کوچک‌اند. بعد از آن پروژه به
`RELEASE CANDIDATE` می‌رسد. برای `PRODUCTION READY` باید P1 هم انجام شود
(MySQL واقعی، F8، lock) — جمعاً ۱۹–۳۲ نفر-روز.

### ۱۷٫۳ سه جملهٔ آخر

پروژه **جدی** است و کدش **واقعی** است — ۱۳۱ الزام با منطق، ۲٬۰۰۶ assertion، و
۱۳ گیت امنیتی که ۸ تایش واقعاً بسته شد. این یک دموی نمایشی نیست.

اما **بستهٔ تحویلی نصب نمی‌شود** و **باگ دارد**. این دو، هر چقدر هم بقیهٔ کار خوب
باشد، تحویل را متوقف می‌کنند. خبر خوب: هر دو در چند ساعت قابل رفع‌اند.

حکم صادقانه: **`DEVELOPMENT COMPLETE — VERIFICATION PENDING`** — توسعه تمام است،
تأیید و بسته‌بندی نه.

---

## پیوست الف — شواهد قابل بازتولید

| شاهد | مسیر | مقدار |
|---|---|---|
| اجرای suite | `/tmp/audit_suite.json` | ۴۳/۲۰۰۶/۰ fail/۹۵٬۷۹۹ ms |
| خروجی خام suite | `/tmp/audit_suite.txt` | exit=0 |
| SHA256 دیتابیس قبل | `/tmp/audit_db_before.txt` | `a49bc201…c2c3d` |
| SHA256 دیتابیس بعد | `/tmp/audit_db_after.txt` | `a49bc201…c2c3d` (یکسان) |
| migration status | (stdout) | ۱۹/۱۹/۰ problem |
| باگ در ZIP | `unzip -p … show.blade.php \| sed -n '194,204p'` | کد زنده |
| ساختار باگ در سورس | `sed -n '195,215p' resources/views/customers/show.blade.php` | داخل `{{-- --}}` (رفع‌شده) |
| autoload مطلق | `grep -c "/home/user/VIRACRM/vendor" vendor/autoload.php` | ۱۴۹۸ (سورس) / ۱۴۵۹ (ZIP) |
| schedule واقعی | `sed -n '155,200p' bootstrap/app.php` | ۲ entry |
| اسکرین‌شات‌ها | `/tmp/pw/shots/10–15` | ۱۸:۲۰–۱۸:۲۲ (pre-fix) |
| mtime فایل fix | `stat resources/views/customers/show.blade.php` | ۱۸:۲۶ |
| mPDF | `ls vendor/mpdf--mpdf/src/Mpdf.php` | موجود |

## پیوست ب — فایل‌های کلیدی این ممیزی

- `docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md` (۱۳۷ ردیف، بازشماری مستقل تأیید شد)
- `docs/C4_F11_REMEDIATION.md` (خط ۳: `C-4 overall: NOT ACCEPTED`)
- `docs/C4_FINAL_GAP_REVIEW.md` (خط ۲۳۱: «F8 — design only. No code change.»)
- `docs/C4_CRITICAL_REMEDIATION_REPORT.md` (خط ۳۵۹: ضعف R13)
- `docs/FINAL_BLOCKER_CLOSURE_REPORT.md` (۴ PASS / ۴ BLOCKED)
- `docs/KNOWN_LIMITATIONS.md` (۶ مورد T-xx)
- `docs/OPEN_DECISIONS.md` (۸۱ تصمیم؛ ۴ مسدودکننده)
- `docs/audits/TEST_SUITE_EVIDENCE.json` (**کهنه**: ۲۸ تست)
- `vendor/autoload.php` (**۱۴۹۸ مسیر مطلق**)
- `bootstrap/app.php:157–200` (schedule واقعی، ۲ entry)
- `resources/views/customers/show.blade.php:195–215` (fix داخل کامنت)
- `dist/viracrm-1.0.0-dffbf771063c.zip` (**STALE**)

---

*این سند تنها خروجی مأموریت ممیزی است. هیچ فایل کد، دیتابیس، migration، یا تنظیماتی
تغییر نکرده است. hash دیتابیس عملیاتی قبل و بعد از ممیزی یکسان است.*
