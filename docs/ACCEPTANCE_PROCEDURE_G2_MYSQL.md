# رویهٔ پذیرش G-2 — MySQL 8 واقعی

**وضعیت فعلی:** ⛔ **BLOCKED** — هیچ سرور MySQL/MariaDB در این محیط وجود ندارد
**تاریخ:** ۲۰۲۶-۱۲-۱۰ · **commit:** `2063f89`

> **این سند یک رویهٔ آماده است، نه یک نتیجه.** تا وقتی روی یک MySQL 8 واقعی
> اجرا نشود، G-2 **BLOCKED** می‌ماند. هیچ بخشی از این سند PASS نیست.

---

## ۰. پیش‌نیازها — دقیقاً چه چیزی لازم است

| مورد | مقدار لازم | چرا |
|---|---|---|
| سرور | **MySQL 8.0.x** یا **8.4.x** | محصول `MySQL 5.7+` را پشتیبانی می‌کند؛ پذیرش روی ۸ انجام می‌شود |
| نسخهٔ دقیق | `SELECT VERSION();` ثبت شود | «MySQL 8» بدون شمارهٔ دقیق، شاهد نیست |
| دیتابیس | نامی با پیشوند `_vira_mysql_probe_` | harness فقط روی چنین نامی اجرا می‌شود |
| کاربر | با `CREATE`/`DROP`/`ALTER` | migration باید بتواند schema بسازد |
| charset سرور | `utf8mb4` | |
| دسترسی | از میزبان اجرای تست | |

**آنچه استفاده نشود:**
- ❌ MariaDB پایین‌تر از `10.2.7`
- ❌ MariaDB 5.5.x (نسخه‌ای که در این محیط پیدا شد و رد شد)
- ❌ هر نوع mock، SQLite، یا شبیه‌سازی
- ❌ دیتابیس Production

---

## ۱. اجرای harness موجود — ۲۳ بررسی

```bash
DB_CONNECTION=mysql \
DB_HOST=<staging-host> \
DB_PORT=3306 \
DB_DATABASE=_vira_mysql_probe_$(date +%s) \
DB_USERNAME=<user> \
DB_PASSWORD=<pass> \
php tools/checks/mysql-compatibility.php
```

### چه چیزی پوشش داده می‌شود

| # | بررسی | چه چیزی را اثبات می‌کند |
|---|---|---|
| ۱ | `connect` | اتصال واقعی برقرار می‌شود |
| ۲ | `empty-database` | دیتابیس واقعاً خالی است (نتیجه آلوده نیست) |
| ۳ | `charset-utf8mb4` | charset و collation درست |
| ۴ | `migrations-from-empty` | **۲۲ migration از صفر اجرا می‌شود** |
| ۵ | `table-count` | جداول ساخته شدند |
| ۶ | `engine-innodb` | همهٔ جداول InnoDB (FK و transaction کار می‌کند) |
| ۷ | `foreign-keys` | کلیدهای خارجی تعریف شده‌اند |
| ۸ | `unique-index-key-length` | ایندکس‌های یکتا از حد طول عبور نمی‌کنند |
| ۹ | `fk-enforced` | نقض FK واقعاً **رد می‌شود** (نه فقط تعریف شده) |
| ۱۰–۱۱ | `persian-roundtrip` | ذخیره و بازخوانی فارسی بایت‌به‌بایت |
| ۱۲–۱۳ | `persian-search` | جست‌وجوی فارسی نتیجه می‌دهد |
| ۱۴–۱۵ | `date-fidelity` | تاریخ‌ها بدون جابه‌جایی برمی‌گردند |
| ۱۶–۱۷ | `transaction-rollback` | rollback واقعاً داده را برمی‌گرداند |
| ۱۸ | `backup-on-mysql` | استراتژی بکاپ MySQL resolve می‌شود |
| ۱۹ | `seeds` | `db:seed` اجرا می‌شود |
| ۲۰ | **`upgrade-migration`** ← **جدید** | `migrate` دوباره روی schema پر، no-op است و داده را نمی‌کوبد |
| ۲۱ | **`app-crud`** ← **جدید** | CRUD از طریق **مدل‌های واقعی**، با فارسی |

**دو بررسی جدید در همین مأموریت اضافه شد** (بخش ۱-الف).

### ۱-الف. چرا دو بررسی اضافه شد

پیش از این، harness فقط **ساخت از صفر** را اثبات می‌کرد. دو شکاف داشت:

| شکاف | چرا مهم است | بررسی جدید |
|---|---|---|
| **Upgrade Migration** | مشتری روی دیتابیسی با داده، patch اعمال می‌کند. اگر `migrate` دوباره `CREATE TABLE` بزند، نسخه **غیرقابل ارتقا** است — و کسی تا اولین patch نمی‌فهمد | `upgrade-migration` |
| **CRUD از طریق برنامه** | بررسی‌های PDO فقط می‌گویند driver و schema می‌خوانند. اگر مدل Laravel با ستون‌ها نخواند، همهٔ تست‌های خام PASS می‌شوند و اولین درخواست واقعی می‌شکند | `app-crud` |

`app-crud` مسیر create → read → update → delete را روی **مدل واقعی** اجرا
می‌کند، فارسی را در هر سه گام بررسی می‌کند، و تأیید می‌کند `delete` واقعاً
ردیف را برداشته است.

---

## ۲. آنچه harness پوشش **نمی‌دهد** — باید دستی بررسی شود

| مورد | روش | معیار پذیرش |
|---|---|---|
| ثبت نسخهٔ دقیق | `SELECT VERSION(); SELECT @@version_comment;` | متن نسخه در گزارش |
| Backup واقعی MySQL | `php artisan vira:backup` با `DB_CONNECTION=mysql` | فایل `.vbk1` ساخته شود، `--verify` هفت gate را پاس کند |
| Restore واقعی MySQL | `vira:restore --force` به دیتابیس **دیگر** | تعداد جداول و ردیف‌ها مطابق باشد |
| سازگاری query در حجم | اجرای صفحات فهرست با > ۱۰٬۰۰۰ ردیف | pagination درست، بدون N+1 انفجاری |
| ایندکس‌ها زیر بار | `EXPLAIN` روی کوئری‌های فهرست | بدون full scan روی جداول بزرگ |
| همزمانی | دو نویسندهٔ موازی | بدون deadlock قفل‌شکن |
| Collation فارسی در ORDER BY | مرتب‌سازی نام‌های فارسی | ترتیب منطقی |

---

## ۳. معیار PASS برای G-2

G-2 فقط وقتی **PASS** است که **همهٔ** موارد زیر صادق باشند:

- [ ] نسخهٔ دقیق MySQL 8 در گزارش ثبت شده
- [ ] هر ۲۳ بررسی harness `PASS` (نه `not-tested`)
- [ ] `SELECT VERSION()` و خروجی `migrate` پیوست شده
- [ ] Backup واقعی MySQL ساخته و `--verify` پاس شده
- [ ] Restore به دیتابیس مستقل انجام و تعداد ردیف‌ها مطابق شده
- [ ] هیچ بررسی‌ای `skip` یا mock نشده
- [ ] دیتابیس Production لمس نشده

**اگر یکی از این‌ها نباشد، G-2 BLOCKED یا PARTIAL است، نه PASS.**

---

## ۴. شاهد وضعیت فعلی (BLOCKED)

اجرای واقعی harness در این محیط:

```
FAIL  connect   could not connect: SQLSTATE[HY000] [2006] MySQL server has gone away

No verdict can be given for any area. Item stays BLOCKED.
```

**۸ مسیر تهیهٔ سرور آزمایش و رد شد** (جزئیات در `STAGING_ACCEPTANCE_REPORT.md` §B-2):
apt · docker/podman · `mysql-memory-server` (CDN مسدود) · `mysql-server` npm
(XAMPP ویندوزی) · `pts/portable-mariadb` (**i386** و **MariaDB 5.5.46**) ·
MariaDB/server releases (۰ asset لینوکسی) · mysql/mysql-server (۰ asset) · pypi (۴۰۴).

> **هشدار ثبت‌شده:** اگر باینری portable x86_64 پیدا می‌شد هم کافی نبود —
> آن ۵٫۵٫۴۶ بود و محصول `MariaDB 10.2.7+` می‌خواهد. استفاده از آن، G-2 را با
> نسخه‌ای می‌بست که محصول پشتیبانی نمی‌کند.
