# رویهٔ پذیرش G-6 — cPanel

**وضعیت فعلی:** ⛔ **BLOCKED** — هیچ دسترسی cPanel وجود ندارد
**تاریخ:** ۲۰۲۶-۱۲-۱۰ · **commit:** `2063f89`

> **قاعدهٔ حاکم:** **هیچ تستی روی Production انجام نمی‌شود.**
> این رویه روی یک حساب **Staging** اجرا می‌شود، با یک **دامنهٔ Staging**،
> از **آرشیو نهایی** — و نه یک ساختهٔ محلی.
>
> **این چک‌لیست تأیید است، نه راهنمای نصب.** راهنمای نصب
> `docs/CPANEL_INSTALLATION_GUIDE.md` است (۶۵۸ خط). اینجا فقط **چه چیزی و
> چگونه تأیید شود**.

---

## ۰. یک تصحیح مهم در نام‌گذاری

بریف شما `install.lock` را ذکر کرد. نام واقعی فایل در کد این است: <!-- installer-lock-note -->

```
storage/installer.lock          ←  Installer::LOCK
```

`app/Services/Install/Installer.php:58` — `public const LOCK = 'installer.lock';`

و فایل token جداگانه است و در پایان نصب **حذف می‌شود**:

| فایل | مسیر | نقش |
|---|---|---|
| قفل | `storage/installer.lock` | اگر باشد، installer بسته است |
| توکن | در `storage/` | فقط برای اجرای اول؛ پس از نصب پاک می‌شود |

> دلیل طراحی (از کامنت خود کد): قفل **فایل** است، نه یک فلگ در دیتابیسی که
> هنوز ساخته نشده. یعنی installer قبل از وجود دیتابیس هم می‌تواند بسته باشد.

---

## ۱. پیش‌نیازها

| مورد | لازم |
|---|---|
| حساب | cPanel روی یک **میزبان Staging** |
| دامنه | زیردامنهٔ Staging با SSL |
| آرشیو | **`ViraCRM-v1.0.0-Release.zip`** — همان فایل تحویلی با sha `40e13552…` |
| دسترسی | SSH یا Terminal (برای `artisan`) — **بدون آن نصب کامل نمی‌شود** |
| دیتابیس | MySQL 8 روی همان هاست |

---

## ۲. چک‌لیست ۱۴ بندی

### G-6-1 · نسخهٔ PHP و افزونه‌ها

```bash
php -v
php -m | grep -iE "pdo_mysql|mbstring|openssl|tokenizer|xml|ctype|json|bcmath|fileinfo|gd|zip|intl|curl"
```

| معیار PASS | شاهد |
|---|---|
| PHP **۸٫۲** یا **۸٫۳** | `php -v` |
| هر ۱۳ افزونهٔ بالا موجود | `php -m` |
| `intl` موجود (برای تاریخ شمسی) | |
| `zip` موجود (برای بکاپ) | |

- [ ] PASS

---

### G-6-2 · Document Root

| تنظیم | مقدار درست | چرا |
|---|---|---|
| Document Root | `.../vira-crm/public` | **نه** ریشهٔ پروژه |

```bash
curl -sS -o /dev/null -w '%{http_code}\n' https://<staging>/.env
curl -sS -o /dev/null -w '%{http_code}\n' https://<staging>/composer.json
curl -sS -o /dev/null -w '%{http_code}\n' https://<staging>/storage/logs/laravel.log
```

| معیار PASS | شاهد |
|---|---|
| هر سه مسیر **۴۰۴ یا ۴۰۳** برگردانند | **نه ۲۰۰** |
| `/.env` هرگز دانلود نشود | مثل `CPANEL_INSTALLATION_GUIDE.md:303` |

> **این مهم‌ترین بند امنیتی کل چک‌لیست است.** اگر `/.env` با ۲۰۰ برگردد،
> رمز دیتابیس و کلیدهای برنامه **عمومی** هستند.

- [ ] PASS

---

### G-6-3 · SSL

همان شش بند G-3، روی دامنهٔ Staging. حداقل:

```bash
curl -sSI https://<staging>/ | head -3
echo | openssl s_client -connect <staging>:443 -servername <staging> 2>/dev/null \
    | openssl x509 -noout -dates
```

- [ ] PASS (ارجاع به `ACCEPTANCE_PROCEDURE_G3_TLS.md`)

---

### G-6-4 · دیتابیس و کاربر

```bash
# در cPanel: MySQL Databases → ساخت DB و کاربر
# سپس در .env:
DB_CONNECTION=mysql
DB_HOST=localhost
DB_DATABASE=<cpanel_db>
DB_USERNAME=<cpanel_user>
DB_PASSWORD=<pass>
```

| معیار PASS | شاهد |
|---|---|
| DB با charset `utf8mb4` ساخته شده | `SHOW VARIABLES LIKE 'character_set_database';` |
| کاربر به همان DB محدود باشد (least privilege) | `SHOW GRANTS FOR ...;` |
| اتصال از app برقرار شود | `php artisan migrate:status` |

- [ ] PASS

---

### G-6-5 · Cron

```bash
# cPanel → Cron Jobs — هر دقیقه:
* * * * * cd /home/<user>/vira-crm && php artisan schedule:run >> /dev/null 2>&1
```

| معیار PASS | شاهد |
|---|---|
| cron ثبت شده | اسکرین‌شات پنل |
| `schedule:run` واقعاً اجرا می‌شود | ردیف در `storage/logs` یا اجرای دستی یک task |
| هیچ تسکی دوبار اجرا نمی‌شود | |

- [ ] PASS

---

### G-6-6 · Permissions

```bash
stat -c '%a %n' storage storage/* bootstrap/cache
```

| معیار PASS | شاهد |
|---|---|
| `storage/` نوشتنی توسط PHP | `755` یا `775` — **نه 777** |
| `bootstrap/cache/` نوشتنی | |
| `.env` فقط-خواندنی برای PHP | `600` یا `640` |
| هیچ فایلی `777` نباشد | `find . -perm 777` خالی |

- [ ] PASS

---

### G-6-7 · Storage و symlink

```bash
php artisan storage:link
ls -l public/storage
```

| معیار PASS | شاهد |
|---|---|
| symlink ساخته شود | `public/storage → ../storage/app/public` |
| فایل عمومی از URL قابل دریافت باشد | |
| **فایل خصوصی از URL قابل دریافت نباشد** | `storage/app/private/...` باید ۴۰۴ بدهد |

> **مهم:** قراردادهای PDF در `storage/app/private/` هستند. اگر symlink
> اشتباه تنظیم شود، اسناد قراردادها **بدون احراز هویت** قابل دانلود می‌شوند.

- [ ] PASS

---

### G-6-8 · Session

| تنظیم | مقدار |
|---|---|
| `SESSION_DRIVER` | `database` یا `file` — **نه `array`** |
| `SESSION_SECURE_COOKIE` | `true` (پشت HTTPS) |
| `SESSION_SAME_SITE` | `lax` |

```bash
grep -E "SESSION_(DRIVER|SECURE_COOKIE|SAME_SITE)" .env
```

- [ ] PASS

---

### G-6-9 · مسیر خصوصی خارج از public

```bash
# هیچ‌کدام از این‌ها نباید از وب قابل دسترسی باشند:
for p in .env composer.json storage/app/private database/migrations; do
  echo -n "$p: "; curl -sS -o /dev/null -w '%{http_code}\n' https://<staging>/$p
done
```

| معیار PASS |
|---|
| همه **۴۰۳/۴۰۴** — هیچ‌کدام ۲۰۰ |
| `storage/app/private` هرگز از وب خوانده نشود |

- [ ] PASS

---

### G-6-10 · Installer — از آرشیو نهایی

```bash
# از فایل تحویلی، نه یک clone:
sha256sum ViraCRM-v1.0.0-Release.zip
#  باید: 40e1355257e54326795431d4d53b9fb1d35f091189fec9d06b643e93b5326b01
unzip ViraCRM-v1.0.0-Release.zip
```

| معیار PASS | شاهد |
|---|---|
| sha256 آرشیو **دقیقاً** `40e13552…` | خروجی `sha256sum` |
| نصب از **همین** آرشیو انجام شده | تاریخ/مسیر |
| installer در مرورگر باز شود | اسکرین‌شات |
| پیش‌نیازهای installer همه سبز | |

- [ ] PASS

---

### G-6-11 · قفل نصب (نام واقعی: `storage/installer.lock`) <!-- installer-lock-note -->

```bash
ls -l storage/installer.lock
# پس از نصب موفق، صفحهٔ نصب باید بسته باشد:
curl -sSI https://<staging>/install | head -3
```

| معیار PASS | شاهد |
|---|---|
| `storage/installer.lock` وجود دارد | `ls` |
| مسیر `/install` دیگر نصب را اجرا نمی‌کند | redirect یا صفحهٔ «قفل‌شده» |
| فایل توکن پاک شده است | `ls storage/ \| grep -i token` خالی |
| **قفل با دستکاری حذف‌شدنی نیست** (تست: اگر حذف شود، باز می‌شود) | **این تست را روی Staging انجام دهید** |

> **سؤال مهم برای پذیرش:** اگر کسی `installer.lock` را حذف کند، آیا
> installer دوباره باز می‌شود و می‌تواند دیتابیس را دوباره‌نویسی کند؟
> این را روی Staging **آزمایش** کنید و نتیجه را ثبت کنید — حتی اگر رفتار
> مورد انتظار باشد، باید **دانسته** باشد.

- [ ] PASS

---

### G-6-12 · Backup واقعی روی cPanel

```bash
php artisan vira:backup
php artisan vira:restore <file>.vbk1 --verify
```

| معیار PASS | شاهد |
|---|---|
| بکاپ ساخته شود | فایل `.vbk1` |
| `--verify` هفت gate را پاس کند | خروجی |
| **روی MySQL، نه SQLite** | `66 tables` باید از دیتابیس MySQL بیاید |
| کلید از محیط خوانده شود | بدون آن رد می‌کند |

- [ ] PASS

---

### G-6-13 · Restore واقعی روی cPanel

```bash
# به یک دیتابیس MySQL **دیگر** روی همان هاست
php artisan vira:restore <file>.vbk1 --force
```

| معیار PASS | شاهد |
|---|---|
| تعداد جداول مطابق | |
| تعداد ردیف‌ها مطابق | |
| فایل‌های خصوصی بازیابی شوند | ۲۷ فایل |
| **دیتابیس مقصد اولیه دست‌نخورده** | |

- [ ] PASS

---

### G-6-14 · Migration روی cPanel

```bash
php artisan migrate --force
php artisan migrate --force     # بار دوم باید no-op باشد
```

| معیار PASS | شاهد |
|---|---|
| بار اول موفق | خروجی |
| **بار دوم no-op** | «Nothing to migrate» |
| داده از دست نرود | شمارش قبل/بعد |

- [ ] PASS

---

## ۳. معیار PASS برای G-6

G-6 فقط با **همهٔ** موارد PASS می‌شود:

- [ ] هر ۱۴ بند بالا با شاهد (خروجی دستور یا اسکرین‌شات)
- [ ] `/.env` و `composer.json` و `storage/` از وب **غیرقابل دسترس**
- [ ] نصب از **آرشیو نهایی** با sha تأییدشده
- [ ] `storage/installer.lock` وجود دارد و رفتار بازگشایی تست شده
- [ ] Backup/Restore روی **MySQL** واقعی
- [ ] Migration دوم no-op
- [ ] **هیچ تستی روی Production انجام نشده**

---

## ۴. شاهد وضعیت فعلی (BLOCKED)

| مورد | وضعیت |
|---|---|
| دسترسی cPanel | ❌ ندارد |
| دامنهٔ Staging | ❌ ندارد |
| MySQL روی هاست | ❌ ندارد |
| **نتیجه** | ⛔ **BLOCKED** |

هیچ بندی از این چک‌لیست اجرا نشده. `docs/CPANEL_INSTALLATION_GUIDE.md` یک
**راهنما** است که از audit کد نوشته شده، نه سند اجرای واقعی. **این دو را
نباید یکی گرفت.**
