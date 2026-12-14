# رویهٔ Staging — بستن پنج Gate باز

**برای:** مالک پروژه · **اجراکننده:** روی هاست Staging، توسط شما
**نسخهٔ پذیرفته‌شده:** `VIRA-CRM-FINAL-CPANEL.zip` — commit `1f9da38e93cd`

---

## چرا این سند وجود دارد

پنج Gate و پنج الزام هنوز BLOCKED هستند و **همه یک شکل دارند**: چیزی لازم
دارند که این مخزن به آن دسترسی ندارد.

| Gate | چه می‌خواهد |
|---|---|
| PG-1 | ماشینی با Composer و شبکه |
| PG-2 | سرور MySQL 8.0/8.4 قابل‌دسترس |
| PG-3 | cron روی هاست + یک اجرای مشاهده‌شده |
| PG-4 | گواهی TLS دامنهٔ واقعی |
| PG-5 | یک کانتینر پشتیبان روی هاست با digest تأییدشده |

**هیچ کد بیشتری این‌ها را نمی‌بندد.** یک هاست واقعی می‌بندد.

من (عامل) نمی‌توانم به هاست شما وصل شوم — دسترسی شبکهٔ این محیط فقط به شش
میزبان باز است. پس سؤال‌ها را یک بار نوشته‌ام، به‌صورت قابل‌اجرا. شما اجرا
می‌کنید؛ خروجی جواب می‌دهد.

---

## گام ۰ — پیش‌نیازهای هاست

| مورد | حداقل |
|---|---|
| PHP | ۸٫۳ (native + CLI) |
| افزونه‌ها | `intl` `pdo_mysql` `mbstring` `gd` `zip` `openssl` `fileinfo` |
| دیتابیس | MySQL 8.0/8.4 یا MariaDB 10.4+ |
| دامنه | یک subdomain با DNS معتبر |
| TLS | گواهی واقعی (AutoSSL کافی است) |
| Cron | دسترسی Cron Jobs |
| Document Root | قابل تنظیم روی `public/` |

> **`intl` اجباری است.** بدون آن `artisan` با `Class "Normalizer" not found`
> می‌میرد. نصب‌کننده حالا قبل از شروع این را FAIL می‌کند.

---

## گام ۱ — نصب از آرشیو

راهنمای کامل: `CPANEL-INSTALLATION-GUIDE-FA.md` (§۲ تا §۸).

خلاصه:

1. ZIP را آپلود و **SHA-256 را تطبیق دهید** با `VIRA-CRM-FINAL-SHA256.txt`
2. استخراج به `~/vira-crm`
3. Document Root را روی `~/vira-crm/public` بگذارید — **نه ریشهٔ پروژه**
4. `.env` سه کلید مستقل بگیرد (`php artisan vira:backup-key` الگو را نشان می‌دهد)
5. `/install` را باز کنید — همهٔ FAILها باید صفر شوند
6. رمز مدیر را **خودتان** تعیین کنید (هیچ رمز پیش‌فرضی وجود ندارد)
7. منطقهٔ زمانی و سه عدد retention را انتخاب کنید

---

## گام ۲ — اجرای جمع‌آورنده

> **این رویه برای هاست‌های با SSH نوشته شده و دیگر بستهٔ اصلی نیست.**
> هاست تحویل بدون SSH و بدون Terminal است، و اسکریپت `bash`/`Node.js` روی
> آن اجرا نمی‌شود. اگر هاست شما SSH دارد و `bash` و Node ۱۸+ هم دارد، همان
> `tools/staging/collect-evidence.sh` کار می‌کند. در غیر این صورت — و این
> حالتِ هاست واقعی است — **راهنمای جایگزین را دنبال کنید:**
> `tools/staging/cpanel/CPANEL-NO-SSH-GUIDE-FA.md`.
>
> تفاوت‌ها فقط در ابزار اجرا نیست: نسخهٔ PHP سه Probe را درست‌تر می‌پرسد
> (retention از `artisan tinker` پرسیده نمی‌شود — tinker اصلاً نصب نیست — و
> `APP_TIMEZONE` غایب UNKNOWN می‌شود نه FAIL). حکمِ نسخهٔ PHP معیار است.

نسخهٔ PHP، بدون هیچ دستور خط فرمانی، از **cPanel → Advanced → Cron Jobs**
اجرا می‌شود و ۷۸ probe می‌خواند. خروجی در
`storage/staging-evidence/` نوشته می‌شود و CLI هرگز مقدار رازی چاپ نمی‌کند
(فقط SET/UNSET و طول).

### چه چیزی اندازه می‌گیرد

| گروه | probe |
|---|---|
| پلتفرم | نسخهٔ PHP، SAPI، ICU، مسیر باینری |
| افزونه‌ها | intl + Collator فا، pdo_mysql، mbstring، gd، zip، openssl، fileinfo، json |
| PG-1 | Composer حاضر، `validate --strict`، `install --dry-run`، اجرای واقعی `post-autoload-dump` |
| برنامه | `artisan --version`، `vira:install-check` |
| PG-2 | **نسخهٔ خود سرور** MySQL (نه نظر کلاینت)، درایور فعال، جدول‌ها |
| رازها | فقط SET/UNSET و طول — **هرگز مقدار** |
| پیکربندی | APP_ENV، APP_DEBUG، APP_URL، APP_TIMEZONE |
| PG-4 | گواهی TLS، redirect از http، HSTS، دسترسی‌پذیری https |
| PG-3 | اجرا از cron، تازگی آخرین کانتینر پشتیبان، اجرای scheduler |
| PG-5 | تطبیق SHA-256 کانتینر با sidecar |
| الزامات | retention، installer.lock، حذف token، مسیرهای نوشتنی، نشت HTTP |

---

## گام ۳ — حکم

```bash
php tools/staging/cpanel/verify-evidence.php storage/staging-evidence/evidence-*.json
```

(روی هاست با SSH؛ بدون SSH، همان فرمان در یک Cron یک‌بارهٔ دیگر — راهنمای
cPanel، گام ۶.)

هر دو Gate و الزامات در حکم شریک‌اند: گاهی هر پنج Gate سبزند ولی یک الزام
باز است (مثلاً `.env` از HTTP خوانده می‌شود) و حکم در آن حالت `NOT ACCEPTED`
است، نه PASS.

### قواعد حکم

| وضعیت | یعنی |
|---|---|
| `PASS` | همهٔ probeهای آن Gate سبزند |
| `FAIL` | دست‌کم یکی قرمز است — دلیلش نوشته می‌شود |
| `UNKNOWN` | **پرسیده نشد** — و گذر محسوب نمی‌شود |
| `REFUSED` | بسته آرشیو را معرفی نمی‌کند؛ حکم ممکن نیست |

**`UNKNOWN` هرگز `PASS` نیست.** این تنها قاعده‌ای است که پنج Gate را بعد از
یازده دور تست محلی باز نگه داشته — و همان چیزی است که یک پذیرش را معتبر
می‌کند.

---

## مثال: خروجی روی همین sandbox

برای اینکه مکانیزم اثبات شود، جمع‌آورنده را همین‌جا اجرا کردم. نتیجه:

```
gates  : 0 PASS · 0 FAIL · 5 UNKNOWN
probes : 41 recorded · 6 FAIL · 17 SKIPPED
```

هجده probe سبز: PHP 8.3، sapi=cli، هفت افزونه، مسیرهای نوشتنی،
`artisan --version` = Laravel 12.40.0، token حذف‌شده.

شش probe قرمز — **همه دقیقاً همان چیزهایی که این sandbox ندارد**:

| probe | چرا |
|---|---|
| `EXT-intl` | در php-wasm نیست |
| `APP-install-check` | به intl نیاز دارد |
| `ENV-present` | برنامه اینجا نصب نشده |
| `INSTALLER-locked` | نصبی نبوده که قفل شود |
| `REQ-10.09-retention` | بدون نصب، setting نیست |
| `EXT-intl-icu` | قابل خواندن نیست |

هفده probe SKIPPED: cron، TLS، HTTP، MySQL — هیچ‌کدام اینجا وجود ندارد.
`PG-2` نسخهٔ MySQL را از **خود سرور** می‌پرسد، و سروری نیست.

این خروجی ارزشش را دارد که نشان می‌دهد **ابزار دروغ نمی‌گوید**: پنج Gate را
UNKNOWN می‌گذارد، نه PASS.

---

## گام ۴ — اگر Gate ای FAIL شد

هر FAIL یک probe با دلیل است. جدول رایج:

| probe | علت | اصلاح |
|---|---|---|
| `EXT-intl` | افزونه نصب نیست | cPanel → PHP → Extensions → intl |
| `PG2-mysql-version-supported` | MySQL < 8.0 | نسخهٔ سرور را ارتقا دهید |
| `PG3-crontab-*` | ورودی cron نیست | §۱۰ راهنما را دنبال کنید |
| `PG3-backup-fresh` | پشتیبان تازه نیست | `crontab -l` و لاگ cron را ببینید |
| `PG4-hsts` | هدر نیست | `.htaccess` یا Web Server Configuration |
| `REQ-13.02-.env` | **فایل خصوصی عمومی است** | Document Root را فوراً روی `public/` ببرید |
| `INSTALLER-locked` | نصب تمام نشده | `/install` را کامل کنید |

> `REQ-13.02-.env` با HTTP 200 جدی‌ترین FAIL این فهرست است: یعنی `.env` با
> کلیدهای رمزنگاری از اینترنت خواندنی است. تا رفع نشده، سایت را در دسترس
> عموم نگذارید.

---

## گام ۵ — بستن

وقتی همهٔ پنج Gate `PASS` شدند:

1. فایل JSON را نگه دارید (شاهد پذیرش است)
2. `PRODUCTION-ACCEPTANCE-REPORT.md` را به‌روز کنم — من حکم را از PASS به
   `FINAL APPROVED` می‌برم، **فقط** با این شاهد ماشینی، نه با اطمینان شفاهی
3. آن‌گاه بند «نصب واقعی» از شرط پذیرش شما برآورده می‌شود

---

## چه چیزی این رویه **نمی‌کند**

| نمی‌کند | چرا مهم است |
|---|---|
| چیزی نصب یا تغییر نمی‌دهد | فقط می‌خواند؛ بی‌خطر است روی هر هاستی |
| مقدار رازها را نمی‌نویسد | رازی که در لاگ سفر کند، راز نیست |
| حکم از یک هاست شبیه‌سازی‌شده نمی‌پذیرد | از لحاظ فنی نمی‌تواند تشخیص دهد؛ به شما تکیه می‌کند |
| Gate را با «نتیجهٔ جزئی» سبز نمی‌کند | `UNKNOWN` می‌دهد، نه PASS |

---

## پیوست — فایل‌های مرتبط

| فایل | نقش |
|---|---|
| `tools/staging/cpanel/CPANEL-NO-SSH-GUIDE-FA.md` | **راهنمای اصلی** — اجرا از Cron، بدون SSH |
| `tools/staging/cpanel/collect-evidence.php` | جمع‌آورندهٔ ۷۸ probe (PHP CLI) |
| `tools/staging/cpanel/verify-evidence.php` | حکم Gate + الزامات + `--self-test` |
| `tools/staging/cpanel/selftest.php` | ۱۴ آزمون منفی — اثبات اینکه UNKNOWN به PASS تبدیل نمی‌شود |
| `tools/staging/collect-evidence.sh` | نسخهٔ قدیمی، فقط برای هاست با SSH (در بستهٔ تحویل نیست) |
| `tools/staging/verify-evidence.mjs` | نسخهٔ قدیمی (Node)، در بستهٔ تحویل نیست |
| `CPANEL-INSTALLATION-GUIDE-FA.md` | راهنمای نصب |
| `PRODUCTION-ACCEPTANCE-REPORT.md` | وضعیت فعلی و دلیل BLOCKED |
| `docs/ACCEPTANCE_PROCEDURE_G6_CPANEL.md` | چک‌لیست ۱۴ بندی cPanel (قبلی) |
