# اجرای پذیرش Staging روی cPanel — بدون SSH و بدون Terminal

**برای:** مالک پروژه · **اجراکننده:** شما، فقط با مرورگر
**نسخهٔ ابزار:** ۱٫۰٫۰ · **تاریخ نگارش:** ۲۰۲۶-۱۱-۲۲

---

## این سند چه چیزی را عوض می‌کند

نسخهٔ قبلی ابزار پذیرش یک اسکریپت `bash` و یک اسکریپت `Node.js` بود. روی هاست
شما هیچ‌کدام اجرا نمی‌شود: نه SSH هست، نه Terminal، و نه Node.js. اسکریپتی که
آپلود شود و هرگز نتواند اجرا شود، هیچ Gate‌ای را نمی‌بندد.

این نسخه همان پرسش‌ها را در **PHP** می‌پرسد، چون PHP CLI تنها مفسری است که هر
حساب cPanel قطعاً دارد. همهٔ کار از سه جای پنل انجام می‌شود:

| کار | جای آن در cPanel |
|---|---|
| آپلود فایل | **File Manager** |
| اجرای Collector و Verifier | **Advanced → Cron Jobs** |
| خواندن خروجی | **File Manager** |

هیچ مرحله‌ای وارد کردن دستور در ترمینال لازم ندارد. جایی که «دستور» می‌بینید،
متنی است که در کادر **Command** فرم Cron جای می‌گیرد، نه چیزی که تایپ و اجرا کنید.

---

## پیش از شروع: سه چیزی که باید بدانید

1. **مسیر PHP.** در cPanel مسیر PHP خط فرمان با `php` ساده فرق دارد.
   مسیر استاندارد PHP 8.3 روی cPanel این است:

   ```
   /opt/cpanel/ea-php83/root/usr/bin/php
   ```

   اگر روی هاست شما نسخهٔ دیگری نصب است، `83` را با شمارهٔ نسخه عوض کنید
   (`ea-php82`، `ea-php84`). برای دیدن فهرست نسخه‌های نصب‌شده:
   cPanel → **MultiPHP Manager**. نسخه‌ای را بردارید که **۸٫۲ یا بالاتر** است.

2. **Cron بیرون از Document Root اجرا می‌شود.** Collector باید از پوشهٔ
   اپلیکیشن صدا زده شود، نه از `public_html`. اگر فایل را زیر
   `public_html` گذاشته‌اید، مسیر فایل در دستور همان مسیر واقعی روی دیسک است
   (معمولاً `/home/USERNAME/public_html/...`)، و این درست است؛ چیزی که نباید
   در Document Root باشد، **خروجی** است که Collector خودش جای امن می‌نویسد.

3. **یک اجرا، یک گزارش.** Collector یک بار اجرا می‌شود و سپس خودش را قفل
   می‌کند. اجرای دوباره (مثلاً چون cron دقیقهٔ بعد هم شلیک کرد) گزارش را
   بازنویسی نمی‌کند؛ فقط می‌گوید «already collected». برای اجرای دوباره بعد از
   رفع یک ایراد، فایل `.collector.done` را از File Manager پاک کنید (گام ۷).

---

## گام ۰ — بررسی اینکه Cron روی این حساب هست

cPanel → **Advanced** → اگر **Cron Jobs** را می‌بینید، ادامه دهید.

اگر نیست:

* بعضی هاست‌ها Cron را در منوی **Tools** یا زیر **Advanced → Task Scheduler**
  گذاشته‌اند؛ همان است.
* اگر هیچ‌کدام نبود، این حساب امکان Cron ندارد. **در این حالت Gate‌های PG-1،
  PG-3 و PG-5 با هیچ روش دیگری از داخل همین حساب بسته نمی‌شوند** و باید
  BLOCKED ثبت شوند — نه PASS و نه UNKNOWN. به پشتیبانی هاست بگویید Cron Jobs
  را برای این حساب فعال کند؛ این تنها راهی است که کاربرِ بدون SSH دارد.

> **این را دور نزنید.** «اجرای دستی از یک صفحهٔ وبی» جای Cron را نمی‌گیرد:
> PG-3 دقیقاً می‌پرسد که آیا cron واقعاً PHP را صدا می‌زند. اگر Cron نبود،
> جواب آن پرسش «نه» است، و باید همان‌طور ثبت شود.

---

## گام ۱ — آپلود بستهٔ ابزار

۱. cPanel → **File Manager** → وارد پوشهٔ خانهٔ حساب شوید
   (`/home/USERNAME`).
۲. **+ File** یا **Upload** → فایل زیپ بستهٔ ابزار را آپلود کنید
   (`VIRA-CRM-STAGING-TOOLS-*.zip`).
۳. روی فایل زیپ راست‌کلیک → **Extract**.
۴. مطمئن شوید این پنج فایل کنار هم و **بیرون از `public_html`** قرار گرفته‌اند:

   ```
   /home/USERNAME/vira-crm/tools/staging/cpanel/
       collect-evidence.php
       verify-evidence.php
       selftest.php
       simulate-cpanel-host.php
       CPANEL-NO-SSH-GUIDE-FA.md
   ```

   و فایل ششم، `VIRA-CRM-FINAL-SHA256.txt`، در **ریشهٔ اپلیکیشن**:

   ```
   /home/USERNAME/vira-crm/VIRA-CRM-FINAL-SHA256.txt
   ```

   چرا آنجا و نه داخل پوشهٔ ابزار: Collector این فایل را در دو جا می‌گردد
   (ریشهٔ اپلیکیشن و `dist/`). نسخهٔ داخل زیپ ابزار برای گام ۴ است — باید
   با File Manager **Copy** شود، چون بعد از Extract فقط در پوشهٔ ابزار است و
   Collector آنجا را نمی‌گردد. اگر جا افتاد، در گزارش می‌بینید که
   `ARCHIVE-expected-sha256` مقدار SKIPPED دارد و Verifier حکم `[REFUSED]`
   می‌دهد — یعنی یک گام جا افتاده، نه اینکه هاست خراب است.

   اگر پوشهٔ `vira-crm` نام دیگری دارد، در تمام دستورهای این سند همان نام را
   بگذارید. مسیرها در دستورها **مطلق** نوشته می‌شوند؛ Cron مسیر نسبی ندارد.

۵. **فایل `VIRA-CRM-FINAL-SHA256.txt` را پاک نکنید.** Collector با آن می‌فهمد
   گزارشش مربوط به کدام آرشیو است. Verifier اگر این شناسه در گزارش نباشد،
   **کل گزارش را رد می‌کند** (REFUSED) — چون مشاهدهٔ یک بیلد ناشناس دربارهٔ
   بیلد پذیرفته‌شده چیزی نمی‌گوید.

   > **داخل زیپ اصلی نیست و نباید باشد.** یک فایل هش اگر داخل همان آرشیوی
   > باشد که هش می‌کند، یا خودارجاع می‌شود یا کهنه؛ به همین دلیل فقط به‌صورت
   > sidecar جدا تحویل می‌شود. همین فایل در زیپ ابزار هست و باید Copy شود.

   اگر نسخهٔ اصلی آرشیو را از قبل در ریشهٔ اپلیکیشن دارید، همان کافی است.

### از کجا بدانم فایل‌ها سالم آپلود شده‌اند؟

File Manager حجم فایل را نشان می‌دهد. حجم‌های درست:

| فایل | حجم تقریبی |
|---|---|
| `collect-evidence.php` | ۶۴–۶۸ کیلوبایت |
| `verify-evidence.php` | ۲۱–۲۳ کیلوبایت |
| `selftest.php` | ۱۲–۱۴ کیلوبایت |
| `simulate-cpanel-host.php` | ۳–۵ کیلوبایت |

اگر حجم صفر یا نصف این‌ها بود، آپلود ناقص است؛ دوباره آپلود کنید. (این را
می‌نویسیم چون آپلود ناقص شایع‌ترین علت «اسکریپت کار نمی‌کند» است و پیام خطای
PHP در آن حالت گمراه‌کننده است.)

---

## گام ۲ — اجرای Self-test (اختیاری ولی توصیه‌شده)

این گام ثابت می‌کند که Verifier روی همان هاست، یک بستهٔ ناقص را **قبول
نمی‌کند**. دو دقیقه وقت می‌گیرد و به دیتابیس کاری ندارد.

cPanel → **Cron Jobs** → **Add New Cron Job**:

* **Common Settings:** `Once Per Minute (* * * * *)` — فرقی ندارد، ما فقط
  یک بار صبر می‌کنیم و بعد پاکش می‌کنیم.
* **Command:**

  ```
  /opt/cpanel/ea-php83/root/usr/bin/php /home/USERNAME/vira-crm/tools/staging/cpanel/selftest.php > /home/USERNAME/vira-crm/storage/logs/selftest.log 2>&1
  ```

* **Add New Cron Job**

یک دقیقه صبر کنید، بعد در File Manager فایل
`storage/logs/selftest.log` را باز کنید (راست‌کلیک → **View**). باید ببینید:

```
decision stage: 14/14 passed
```

اگر عدد کمتر بود یا پیام `FATAL` دیدید، **ادامه ندهید**؛ خروجی را برای من
بفرستید. (خط `CLI stage: SKIPPED` طبیعی است: یعنی این هاست اجازهٔ اجرای
زیرفرایند را به PHP نمی‌دهد. Collector همین را تشخیص می‌دهد و Probeهای
وابسته را SKIP می‌کند، نه FAIL.)

**حالا این Cron Job را پاک کنید** — روی سطل آشغال کنارش. اجرای دوبارهٔ
self-test بی‌خطر است ولی فایده‌ای ندارد.

---

## گام ۳ — آماده‌سازی `.env` (چهار مقدار)

Collector چیزی را عوض نمی‌کند، ولی بعضی بررسی‌ها به این چهار مقدار نیاز دارند.
اگر نصب شما از نصب‌کنندهٔ خودِ برنامه گذشته، این‌ها از قبل درست‌اند. اگر `.env`
را دستی ساخته‌اید، در File Manager بازش کنید و بررسی کنید:

| کلید | مقدار لازم | اگر نباشد چه می‌شود |
|---|---|---|
| `APP_URL` | آدرس واقعی با `https://` | بررسی‌های HTTP (PG-4، صفحات، نشت فایل‌ها) **SKIPPED** می‌شوند |
| `APP_ENV` | `production` | `ENV-app-env` **FAIL** |
| `APP_DEBUG` | `false` | `ENV-app-debug` **FAIL** |
| `APP_TIMEZONE` | یکی از شش گزینهٔ نصب‌کننده | `REQ-12.08` **UNKNOWN** |

`APP_TIMEZONE` را نصب‌کننده می‌نویسد و در `.env.example` نیست؛ اگر خالی است،
یعنی نصب از نصب‌کننده نگذشته و برنامه روی پیش‌فرض `UTC` کار می‌کند. این
«FAIL» نیست ولی «PASS» هم نیست — Collector آن را UNKNOWN ثبت می‌کند تا خودتان
تصمیم بگیرید.

> **`.env` را هرگز در `public_html` نگذارید.** Collector یکی از Probeهایش را
> به همین اختصاص می‌دهد و اگر `.env` از طریق HTTP خوانده شود، آن را FAIL
> می‌کند. این جدی‌ترین یافتهٔ ممکن در کل گزارش است.

---

## گام ۴ — ساخت شناسهٔ آرشیو

Collector باید بداند کدام بیلد را بررسی می‌کند. فایل
`VIRA-CRM-FINAL-SHA256.txt` این را می‌گوید. اگر از قبل در ریشهٔ اپلیکیشن
(`/home/USERNAME/vira-crm/`) نیست، نسخه‌ای که در بستهٔ ابزار آمده را با
File Manager به آنجا **Copy** کنید.

محتوای فایل یک خط است و یک هش ۶۴ کاراکتری دارد:

```
91a4e0d2...  VIRA-CRM-FINAL-CPANEL.zip
```

اگر این فایل نباشد، Collector ادامه می‌دهد ولی گزارش را «بی‌شناسه» می‌نویسد و
Verifier با `[REFUSED]` آن را رد می‌کند. این طراحی است، نه باگ: بدون شناسه،
گزارش دربارهٔ هیچ بیلد مشخصی نیست.

---

## گام ۵ — اجرای Collector (یک بار)

cPanel → **Cron Jobs** → **Add New Cron Job**:

* **Common Settings:** `Once Per Minute (* * * * *)`
* **Command:**

  ```
  /opt/cpanel/ea-php83/root/usr/bin/php /home/USERNAME/vira-crm/tools/staging/cpanel/collect-evidence.php > /home/USERNAME/vira-crm/storage/logs/collector.log 2>&1
  ```

* **Add New Cron Job**

**بلافاصله پس از ساخت، این Cron Job را پاک کنید.** چرا: Collector خودش
تک‌اجرا است (قفل + نشانگر)، پس حتی اگر دو بار شلیک شود گزارش دومی نمی‌سازد؛
ولی پاک‌کردن، اجرای ناخواسته در آینده را از اساس حذف می‌کند.

سپس یک تا دو دقیقه صبر کنید و `storage/logs/collector.log` را ببینید. باید
چیزی شبیه این باشد:

```
Vira CRM staging evidence — 2026-11-22T09:14:03+00:00
host    : vira.example.com
php     : 8.3.14 (cli)
report  : evidence-20261122T091403Z-1a2b3c4d.json
probes  : 78 (PASS 44 / FAIL 6 / SKIPPED 28)
```

اگر این را دیدید، Collector تمام شده است. اگر فایل خالی است یا `already
collected` می‌گوید، به بخش «وقتی چیزی درست پیش نمی‌رود» بروید.

### خروجی کجاست

```
/home/USERNAME/vira-crm/storage/staging-evidence/
    evidence-<UTC>-<8hex>.json      ← گزارش؛ این را برمی‌دارید
    evidence-<UTC>-<8hex>.verdict.json  ← بعد از گام ۶ ساخته می‌شود
    SUMMARY.txt
    .collector.done
    .collector.lock                 ← معمولاً هست؛ بی‌ضرر است
```

دلیل اینکه اینجا و نه جای دیگر: `storage/` بیرون از Document Root است، و
`.htaccess` همراه برنامه دسترسی HTTP به `storage/` را هم می‌بندد. نام فایل هم
پسوند تصادفی دارد تا حدس‌زدنی نباشد.

---

## گام ۶ — اجرای Verifier

cPanel → **Cron Jobs** → **Add New Cron Job**:

* **Common Settings:** `Once Per Minute`
* **Command** (نام فایل گزارش را از گام ۵ بگذارید):

  ```
  /opt/cpanel/ea-php83/root/usr/bin/php /home/USERNAME/vira-crm/tools/staging/cpanel/verify-evidence.php /home/USERNAME/vira-crm/storage/staging-evidence/evidence-20261122T091403Z-1a2b3c4d.json > /home/USERNAME/vira-crm/storage/logs/verifier.log 2>&1
  ```

* **Add New Cron Job** → یک دقیقه صبر → **پاکش کنید**.

`storage/logs/verifier.log` را باز کنید. ساختار گزارش:

```
── Gates ─────────────────────────────────────────────
 PG-1   [PASS]    Composer reproducibility
 PG-2   [FAIL]    MySQL backup/restore
        DB-server-version: ...
 PG-3   [UNKNOWN] Scheduled backup + cron
...
 VERDICT: NOT ACCEPTED — see the gate lines above.
```

Verifier کنار گزارش، فایل `.verdict.json` هم می‌نویسد. **همان فایل را
بردارید**: هم JSON خام و هم verdict را یک‌جا دارد و برای من قابل‌خواندن است.

---

## گام ۷ — برداشتن خروجی و تحویل

۱. File Manager → `storage/staging-evidence/`
۲. راست‌کلیک روی `evidence-....json` → **Download**
۳. راست‌کلیک روی `evidence-....verdict.json` → **Download**
۴. هر دو را بفرستید. اگر `collector.log` و `verifier.log` را هم بفرستید،
   کمک بیشتری می‌کند.

بعد از تحویل، می‌توانید پوشهٔ `tools/staging/cpanel` را پاک کنید. Collector
هیچ چیزی در دیتابیس یا تنظیمات برنامه ننوشته است، پس حذفش بی‌خطر است.

---

## اثبات اینکه حکم واقعاً از روی مدرک است

این را در سند می‌نویسم چون بدون آن، «NOT ACCEPTED» می‌تواند به نظر برسد که
Verifier همیشه همین را می‌گوید. سه آزمایش، هر سه قابل تکرار روی خود هاست:

| آزمایش | چه کاری | نتیجهٔ لازم |
|---|---|---|
| ۱ | Self-test (گام ۲) | `14/14` — یعنی هر چهار راهِ «ناقص را PASS کن» بسته است |
| ۲ | `simulate-cpanel-host.php` روی گزارش خودتان | `...allpass.json` ⇒ **ACCEPTED** و `...oneprobe-missing.json` ⇒ **NOT ACCEPTED** |
| ۳ | پاک‌کردن `VIRA-CRM-FINAL-SHA256.txt` و اجرای دوباره | `[REFUSED]` و exit code = ۲ |

آزمایش ۲ مهم‌ترین است: نشان می‌دهد ابزار **می‌تواند** بگوید ACCEPTED — یعنی
وقتی نمی‌گوید، دلیل دارد. اگر ابزاری هرگز PASS ندهد، «PASS ندادن»اش خبری
نیست.

```bash
php tools/staging/cpanel/simulate-cpanel-host.php storage/staging-evidence/evidence-….json
php tools/staging/cpanel/verify-evidence.php        storage/staging-evidence/evidence-….allpass.json
php tools/staging/cpanel/verify-evidence.php        storage/staging-evidence/evidence-….oneprobe-missing.json
```

روی هاست بدون SSH، همین دو خط را در دو Cron یک‌باره بگذارید و لاگ را نگاه کنید.
`simulate` هیچ فایلی جز دو JSON کنار گزارش نمی‌نویسد و به دیتابیس کاری ندارد.

نتیجهٔ همین سه آزمایش در محیط توسعه (PHP 8.3، بدون MySQL و بدون TLS):

```
decision stage : 14/14 passed
allpass        : ACCEPTED,      exit 0
oneprobe-missing: NOT ACCEPTED, exit 1   (PG-4 و SECURITY-headers ⇒ UNKNOWN)
no sidecar     : REFUSED,       exit 2
host واقعی این محیط: 0 PASS · 2 FAIL · 3 UNKNOWN ⇒ NOT ACCEPTED
```

ردیف آخر عمداً مانده است: همان ابزار روی محیطی که هیچ‌چیز ندارد، هیچ‌چیز
تأیید نمی‌کند.

---

## تفسیر حکم

| حکم | معنا | کار بعدی |
|---|---|---|
| `ACCEPTED` | هر پنج Gate و هر الزام در محدودهٔ cPanel **PASS** | تحویل به مشتری |
| `NOT ACCEPTED` با Gateهای FAIL | چیزی روی هاست واقعاً خراب است؛ خط نامش را می‌گوید | همان خط را رفع کنید و از گام ۵ دوباره |
| `NOT ACCEPTED` با Gateهای UNKNOWN | پرسش بی‌جواب ماند؛ **نه** یعنی خراب است، **نه** یعنی سالم | ببینید Probe چه گفته؛ معمولاً Composer یا cron |
| `[REFUSED]` | گزارش نمی‌گوید مربوط به کدام آرشیو است | گام ۴ را انجام دهید |
| خروجی خالی | PHP اجرا نشده، یا مسیر غلط است | بخش زیر |

**`UNKNOWN` هرگز PASS نیست.** اگر لیست Gateها `0 PASS · 0 FAIL · 5 UNKNOWN`
بود، یعنی **هیچ چیز** تأیید نشده — نه اینکه همه چیز خوب است.

---

## وقتی چیزی درست پیش نمی‌رود

### `collector.log` خالی است

Cron اجرا نشده یا PHP پیدا نشده. به ترتیب بررسی کنید:

1. **مسیر PHP.** در Cron Jobs → بخش **Edit**، دستور را با مسیر دیگری امتحان
   کنید. برای دیدن مسیرهای موجود: MultiPHP Manager. اگر عدد نسخه را نمی‌دانید،
   این دستور را در Command بگذارید تا مسیر را خودتان ببینید:

   ```
   /opt/cpanel/ea-php83/root/usr/bin/php -v > /home/USERNAME/php-version.txt 2>&1
   ```

2. **مالکیت فایل.** فایل لاگ باید با کاربر حساب ساخته شود، نه `nobody`.
   اگر `storage/logs` قابل نوشتن نبود، cron خروجی را جایی نمی‌نویسد. از
   File Manager روی پوشه: **Permissions** → `755` برای پوشه‌ها و `644` برای
   فایل‌ها. (اگر خروجی لاگ به‌خاطر مجوز ساخته نمی‌شود، دستور را طوری بنویسید
   که فقط در `SUMMARY.txt` پشت پوشهٔ evidence بنویسد: راه ساده‌تر این است که
   `storage/staging-evidence` را دستی بسازید و `755` بدهید.)

3. **کرون روی حساب فعال نیست.** گام ۰.

### لاگ می‌گوید `already collected`

یعنی یک اجرای قبلی موفق بوده. گزارشش را در
`storage/staging-evidence/` ببینید. برای اجرای تازه، `.collector.done` را
حذف کنید (فقط همین یک فایل؛ نه پوشه را).

### لاگ می‌گوید `incomplete: ...`

اجرای قبلی نیمه‌کاره مانده (مثلاً timeout یا خطای PHP). خود نشانگر می‌گوید
ناقص است تا گزارش نصفه‌کاره به‌جای کامل خوانده نشود. `.collector.done` را حذف
کنید و دوباره اجرا کنید.

### Verifier می‌گوید `[REFUSED]`

فایل `VIRA-CRM-FINAL-SHA256.txt` پیدا نشده یا هش معتبر ندارد. گام ۴.

### `PG-1` همیشه `UNKNOWN` است

Composer روی هاست پیدا نشده. سه راه:

1. cPanel → **Terminal** — ندارید؛ رد شوید.
2. **راه عملی:** فایل `composer.phar` را از
   [getcomposer.org/download](https://getcomposer.org/download/) روی رایانهٔ
   خودتان بگیرید و با File Manager در **ریشهٔ اپلیکیشن** آپلود کنید:

   ```
   /home/USERNAME/vira-crm/composer.phar
   ```

   Collector آن را خودش پیدا می‌کند و همهٔ Probeهای PG-1 را اجرا می‌کند.

   > `composer.phar` یک فایل اجرایی PHP است، نه چیزی که روی سیستم شما نصب
   > شود. همان یک فایل کافی است.
3. اگر هاست `composer` را در `/usr/local/bin` دارد، Collector خودش پیدایش
   می‌کند.

### `PG-2` می‌گوید `DB_DATABASE is empty`

`.env` می‌گوید `DB_CONNECTION=sqlite` ولی مسیر فایل دیتابیس خالی است. یعنی
دیتابیس هرگز ساخته نشده. برای نصب واقعی از MySQL استفاده کنید (راهنمای نصب،
§۴) و دوباره Collector را اجرا کنید.

### `PG-3` می‌گوید `storage/logs/laravel.log has never been written`

برنامه هیچ‌وقت اجرا نشده — نه از وب، نه از cron. اول سایت را یک بار باز کنید،
بعد Collector را دوباره اجرا کنید. برای PG-3 کامل، دو Cron Job راهنمای نصب
(§۹) هم باید فعال باشند.

### `PG-4` می‌گوید `APP_URL is http://`

`.env` آدرس `https` ندارد، پس بررسی TLS و HSTS **SKIPPED** می‌شود. آدرس واقعی
دامنه را با `https://` بگذارید.

### Cron کار می‌کند ولی خروجی به ایمیل می‌آید و فایل خالی است

بعضی هاست‌ها `MAILTO` را روی cron می‌گذارند. اشکالی ندارد؛ همان متن در ایمیل
هم هست. برای خاموش‌کردنش در بالای فرم Cron Jobs مقدار `MAILTO=""` را بگذارید.

---

## چیزهایی که این ابزار **نمی‌تواند** بگوید

صادقانه، تا انتظار درست باشد:

* **آیا دامنه از بیرون قابل دسترسی است.** Collector از داخل همان سرور به
  آدرس خودش وصل می‌شود. اگر DNS یا فایروال مشکل داشته باشد، ممکن است داخل
  جواب بدهد و بیرون نه. PG-4 را باید از مرورگر خودتان هم ببینید (گام ۸).
* **آیا ایمیل می‌رسد.** ارسال SMTP بدون یک صندوق ورودی برای بررسی، تأیید
  نمی‌شود؛ Probe آن را SKIPPED ثبت می‌کند.
* **آیا بکاپ واقعاً بازگردانی می‌شود.** بازگردانی روی دیتابیس زنده مخرب است؛
  فرمان همراه برنامه عمداً روی MySQL آن را رد می‌کند.
* **WebDAV** (REQ-16.06) به یک VPS جدا به‌عنوان مقصد نیاز دارد و در محدودهٔ
  یک هاست cPanel نیست؛ در گزارش `[SCOPE]` می‌خورد، نه PASS.

---

## گام ۸ — بررسی مستقل با مرورگر (بدون هیچ ابزاری)

Collector از داخل سرور می‌پرسد. این گام از **بیرون** تأیید می‌کند و هیچ
فایلی لازم ندارد. در مرورگر خودتان (حالت ناشناس/Incognito):

| # | کاری که می‌کنید | چه چیزی باید ببینید |
|---|---|---|
| ۱ | `https://YOUR-DOMAIN/` را باز کنید | صفحهٔ اصلی؛ آیکون قفل؛ **بدون** هشدار گواهی |
| ۲ | روی قفل کلیک → Certificate | صادرکننده معتبر؛ تاریخ انقضا در آینده؛ نام دامنه درست |
| ۳ | `http://YOUR-DOMAIN/` را باز کنید | خودکار به `https://` منتقل شود |
| ۴ | `https://YOUR-DOMAIN/login` | فرم ورود؛ بدون خطای ۵۰۰؛ فونت فارسی درست |
| ۵ | `https://YOUR-DOMAIN/.env` | **۴۰۳ یا ۴۰۴** — نه محتوای فایل |
| ۶ | `https://YOUR-DOMAIN/composer.json` | **۴۰۳ یا ۴۰۴** |
| ۷ | `https://YOUR-DOMAIN/storage/logs/laravel.log` | **۴۰۳ یا ۴۰۴** |
| ۸ | `https://YOUR-DOMAIN/install` | **قفل** — نه فرم نصب |
| ۹ | یک ورود واقعی با کاربر تست | داشبورد؛ خروج درست کار کند |
| ۱۰ | Developer Tools (F12) → Console | خطای قرمز JS نباشد |
| ۱۱ | Developer Tools → Network، بعد Ctrl+F5 | هیچ درخواستی `404` برای `.css` یا `.js` نباشد |

اگر هر یک از ردیف‌های ۵ تا ۸ محتوا نشان داد، **همان لحظه** متوقف شوید و به
من بگویید: این نشت اطلاعات است و همهٔ چیزهای دیگر بی‌اهمیت می‌شوند.

نتیجهٔ این یازده مورد را در یک پیام کوتاه بنویسید («۱ تا ۱۱ درست، به‌جز ۷»).
این همان مدرک مرورگری است که هیچ Collectorی نمی‌تواند جای آن را بگیرد.

---

## خلاصهٔ مسیر

```
File Manager: آپلود زیپ → Extract بیرون از public_html
Cron (یک‌باره): selftest.php      → 14/14
.env: APP_URL=https://... , APP_ENV=production , APP_DEBUG=false
File Manager: VIRA-CRM-FINAL-SHA256.txt در ریشهٔ اپلیکیشن
Cron (یک‌باره): collect-evidence.php → evidence-<...>.json
Cron (یک‌باره): verify-evidence.php  → verdict + گزارش
File Manager: Download هر دو فایل → ارسال
مرورگر (خودتان): یازده بررسی گام ۸
```

هیچ کدام از این‌ها SSH، Terminal، Node.js یا نصب چیزی روی رایانهٔ شما لازم
ندارد. اگر جایی گیر کردید، **دستور را عوض نکنید تا حدس بزنید**؛ لاگ را
بفرستید.
