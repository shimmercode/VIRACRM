# راهنمای استقرار — Vira CRM

**نسخهٔ سند:** ۱٫۰ · **محصول:** Vira CRM 1.0.0 · **سند مرتبط:** `INSTALLATION_GUIDE_FA.md`

> این سند **تفاوت نصب اولیه و استقرار نسخهٔ بعدی** را پوشش می‌دهد. نصب اولیه جای دیگری است. مهم‌ترین تفاوت: روی نصب موجود، هر دستوری که داده بسازد یا پاک کند یک تصمیم است، نه یک گام روتین.

---

## ۰. قاعدهٔ حاکم

> **روی نصب موجود، `db:seed` هرگز اجرا نمی‌شود.**

این تنها قانون این سند است. اجرای `db:seed` روی نصب موجود یک مالک دوم می‌سازد. اگر شک دارید نصب‌شده است یا نه:

```bash
php artisan vira:install-check
```

اگر گفت `ALREADY INSTALLED`، مسیر شما **فقط** `migrate` است.

---

## ۱. سه محیط

| محیط | `APP_ENV` | `APP_DEBUG` | دیتابیس | هدف |
|---|---|---|---|---|
| توسعه | `local` | `true` | SQLite یا MySQL محلی | نوشتن کد |
| Staging | `staging` | `false` | **کپی** از دیتابیس عملیاتی (بی‌نام‌سازی‌شده) | آزمون پیش از انتشار |
| عملیاتی | `production` | **`false`** | دیتابیس واقعی | کاربران |

**قاعده:** هر تغییری که به دیتابیس دست می‌زند اول روی Staging کامل اجرا می‌شود. Staging که فقط یک شاخهٔ کد است، آزمون نیست.

> **`APP_DEBUG=true` روی محیط عملیاتی یک آسیب‌پذیری است**، نه یک تنظیم سلیقه‌ای. Stack trace پیش‌فرض Laravel شامل مقادیر محیطی در برخی خطاهاست — از جمله رمز دیتابیس.

---

## ۲. استقرار نسخهٔ جدید — گام به گام

### ۲.۱. پیش از استقرار

```bash
# وضعیت فعلی را ثبت کنید
php artisan vira:install-check --json > /tmp/pre-deploy.json

# پشتیبان اجباری
php artisan vira:backup
```

> اگر پشتیبان شکست خورد، **متوقف شوید**. استقرار بدون پشتیبان قابل بازگشت، یک قمار است.

### ۲.۲. کد را جایگزین کنید

```bash
cd /home/<user>
mv viracrm viracrm.bak-$(date +%Y%m%d-%H%M)
unzip ~/viracrm-<version>-<sha>.zip --strip-components=1 -d viracrm
cd viracrm
# .env را از نسخهٔ قبلی برگردانید — هرگز از نو نسازید
cp ../viracrm.bak-*/.env .env
```

> **`.env` را کپی کنید، بازنسازید.** `APP_KEY` داخل آن است. `key:generate` جدید یعنی تمام دادهٔ رمزدار از دست رفته.

### ۲.۳. مجوزها

```bash
find . -type d -exec chmod 755 {} \;
find . -type f -exec chmod 644 {} \;
chmod -R 775 storage bootstrap/cache
```

### ۲.۴. کش را پاک کنید (قبل از migrate)

```bash
php artisan config:clear
php artisan route:clear
php artisan view:clear
```

> **ترتیب مهم است.** اگر کش پیکربندی قدیمی باقی بماند، `migrate` با تنظیمات قدیمی دیتابیس اجرا می‌شود — یک راه کلاسیک برای مهاجرت روی دیتابیس اشتباه.

### ۲.۵. مهاجرات‌ها

```bash
php artisan migrate --force
```

آیا ایمن است؟ اول ببینید چه چیزی در انتظار است:

```bash
php artisan migrate --pretend
```

> **اگر خروجی `DROP`، `TRUNCATE` یا `ALTER … DROP COLUMN` داشت، متوقف شوید.** این‌ها عملیات مخرب‌اند و طبق قاعدهٔ پروژه تنها با پشتیبان + تأیید مالک + برنامهٔ بازگشت مجازند. `migrate --pretend` **اجرا نمی‌کند** ولی کوئری را نشان می‌دهد.

> **استثنای اندازه‌گیری‌شده:** اگر `migrate --pretend` به یک مهاجرت **BLOCKED** برسد (مثل `customer_phones`)، فرمان با `BlockedMigrationException` **رد می‌شود** — حتی برای pretend. دلیل در `GuardedMigrator::pretendToRun()` نوشته شده: pretend هیچ SQL اجرا نمی‌کند و پس نمی‌تواند خراب کند، ولی یک pretend موفق به اپراتور می‌گوید «این کار می‌کرد» در حالی که نمی‌کند. رد شدن، حقیقت را می‌گوید. اگر این خطا را دیدید، یعنی مجموعهٔ مهاجرت‌های شما یک مهاجرت مسدود دارد — **این نشانهٔ خرابی نیست، نشانهٔ محافظت است.**

### ۲.۶. کش را دوباره بسازید

```bash
php artisan config:cache
php artisan route:cache
php artisan view:cache
```

### ۲.۷. لینک ذخیره‌سازی (اگر پیوست دارید)

```bash
php artisan storage:link
```

### ۲.۸. تأیید

```bash
php artisan vira:install-check        # باید ALREADY INSTALLED، و همه PASS/WARN
curl -fsS https://crm.example.com/up || echo "HEALTH FAILED"
```

سپس وارد شوید و یک عملیات واقعی انجام دهید (یک مشتری بسازید و پاک کنید). «صفحه باز شد» تأیید استقرار نیست.

---

## ۳. بازگشت (Rollback)

سه لایه، از کم‌ریسک به پرریسک:

### لایه ۱ — بازگشت کد فقط

اگر مشکل در کد است و طرح‌واره تغییر نکرده:

```bash
cd /home/<user>
mv viracrm viracrm.failed-$(date +%Y%m%d-%H%M)
mv viracrm.bak-<timestamp> viracrm
cd viracrm
php artisan config:cache && php artisan route:cache && php artisan view:cache
```

**۵ ثانیه.** اگر مهاجرت جدید اعمال شده باشد، **این کار کافی نیست** و ممکن است کد قدیمی با طرح‌وارهٔ جدید ناسازگار بماند.

### لایه ۲ — بازگشت مهاجرت

```bash
php artisan migrate:rollback --step=1 --force
```

> **این عملیات داده را پاک می‌کند** اگر مهاجرت جدول یا ستون ساخته باشد. `rollback` یک `DROP TABLE` است که هزینه‌اش را در نسخهٔ بعدی می‌دهید. پیش از اجرا پشتیبان **تازه** بگیرید.

### لایه ۳ — بازیابی کامل از پشتیبان

```bash
php artisan vira:restore <container>.vbk1 --force --no-interaction
```

این تنها لایه‌ای است که تضمین می‌کند واقعاً به حالت قبل برگشتید. جزئیات: `BACKUP_RESTORE_GUIDE_FA.md`.

> **زمان بازگشت را از قبل بدانید.** اگر RTO شما ۳۰ دقیقه است، باید بدانید لایه ۳ روی حجم دادهٔ واقعی‌تان چند دقیقه طول می‌کشد. یک بازیابی که هرگز آزمایش نشده، برنامهٔ بازگشت نیست.

---

## ۴. زمان‌بندی و صف

### Cron اجباری

```
* * * * * cd /home/<user>/viracrm && /usr/local/bin/php artisan schedule:run >> /dev/null 2>&1
```

بدون این، یادآورها هرگز اجرا نمی‌شوند. **مسیر مطلق PHP** را بگذارید؛ cron `PATH` پوستهٔ شما را ندارد.

### صف

| `QUEUE_CONNECTION` | نیاز |
|---|---|
| `sync` | هیچ (اجرا در همان درخواست) |
| `database` | cron دوم برای `queue:work --stop-when-empty` |
| `redis` | Redis روی هاست — به‌ندرت روی cPanel موجود است |

---

## ۵. جریان کار مبتنی بر گیت (پیشنهادی)

```
main ────●───────●────────────●─────▶  (هر tag = یک release)
          \     /              /
           \   /              /
         feature ────────────┘
```

- هر release یک tag: `v1.0.0`
- هر tag یک بسته با SHA-256 در `dist/`
- ساخت بسته: `node tools/release/build-package.mjs --vendor`
- استقرار = استخراج بستهٔ همان tag، **نه** `git pull`

> **چرا `git pull` روی سرور ممنوع است:** روی یک هاست cPanel، `git pull` ممکن است نیمه‌کاره بماند، فایل‌های نادیده‌گرفته‌شده را دست نزند، و وضعیت سرور را به یک commit نیمه‌آماده برساند که هیچ‌کس در هیچ شاخه‌ای ندیده. بستهٔ zip اتمیک است: یا کامل است یا نیست.

---

## ۶. چک‌لیست استقرار

```
پیش از استقرار
[ ] پشتیبان تازه گرفته شد و یک‌بار بازیابی آزمایش شد
[ ] vira:install-check وضعیت فعلی را ثبت کرد
[ ] migrate --pretend بررسی شد (بدون DROP/TRUNCATE)
[ ] این تغییر روی Staging اجرا شد
[ ] برنامهٔ بازگشت نوشته شد و زمانش معلوم است

استقرار
[ ] کد جایگزین شد، .env از نسخهٔ قبل کپی شد
[ ] مجوزها 755/644، storage و bootstrap/cache = 775
[ ] config:clear / route:clear / view:clear
[ ] migrate --force
[ ] config:cache / route:cache / view:cache
[ ] storage:link
[ ] vira:install-check → PASS/WARN (نه FAIL)
[ ] /up → 200
[ ] ورود و یک عملیات واقعی انجام شد
[ ] cron schedule:run فعال است
[ ] صف: worker/cron درست کار می‌کند

پس از استقرار (۲۴ ساعت)
[ ] لاگ خطا بررسی شد
[ ] یادآورها اجرا شدند
[ ] پشتیبان روزانه ساخته شد
[ ] APP_DEBUG=false تأیید شد
```
