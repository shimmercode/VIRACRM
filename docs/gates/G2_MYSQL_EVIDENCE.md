# G-2 — MySQL: چه چیزی واقعاً اجرا شد و چه چیزی مسدود ماند

**تاریخ:** ۲ آذر ۱۴۰۵ · **وضعیت:** **BLOCKED_ENVIRONMENT** (نه PASS، نه FAIL)

---

## آنچه واقعاً به دست آمد — سرور MySQL نیتیو، نه mock

یک `mysqld` واقعی روی این ماشین اجرا شد:

| مؤلفه | منبع | نتیجه |
|---|---|---|
| MySQL 5.7.29 (Community, GPL) | بستهٔ npm `mysql-server-5.7-lin-x64` | `./mysqld Ver 5.7.29 for Linux on x86_64` |
| MySQL 5.6.24 | بستهٔ npm `mysql-server-5.6-linux-x64` | اجرا شد؛ `--initialize-insecure` موفق |
| `libaio.so.1` (تنها کتابخانهٔ غایب) | همان بستهٔ 5.6 همراه دارد | ۰ کتابخانهٔ غایب |
| initialize | `--initialize-insecure --datadir=/tmp/m57` | `root@localhost is created with an empty password` |
| سرور | `--port=33062 --skip-networking=0` | سوکت باز، `ready for connections` |
| اتصال از PHP | `PDO('mysql:host=127.0.0.1;port=33062')` | ✅ `VERSION() = 5.7.29` |
| `CREATE DATABASE` | با اتصال تازه برای هر DDL | ✅ `DB_EXISTS=1` |

**این یک MySQL واقعی است**، نه MariaDB، نه mock، نه WASM. سورس MySQL 8 از
`codeload.github.com` در دسترس بود (`200`) ولی کامپایل MySQL 8 ساعت‌ها طول می‌کشد
و در سقف ۳۰ دقیقه‌ای این محیط تمام نمی‌شود — پس ۵.۷ تنها نسخهٔ نیتیو قابل اجرا بود.

---

## چرا Gate بسته نشد

Laravel برای هر migration این کوئری را می‌زند:

```sql
select exists (select 1 from information_schema.tables
  where table_schema = schema() and table_name = 'migrations' ...)
```

روی این محیط:

```
SCHEMA()   = NULL
DATABASE() = NULL
```

با اتصال درست، `USE vira_g2` موفق، و `SELECT VERSION()` → `5.7.29`. یعنی
**اتصال سالم است ولی این دو تابع `NULL` برمی‌گردانند.** نتیجه:

```
MIGRATE_FAILED: PDO::exec(): RSET_HEADER packet additional data length is past
4294967294 bytes the packet size (SQL: select exists (... schema() ...))
```

### علت ریشه‌ای

`mysqlnd` در build فعلی `@php-wasm/node` (PHP 8.3.37) پاسخ `SELECT SCHEMA()`
و `SELECT DATABASE()` را به‌صورت `NULL` تجزیه می‌کند. این **محدودیت runtime**
است، نه محدودیت MySQL و نه نقص کد محصول:

- همان کوئری روی `mysql` CLI یا PHP نیتیو مقدار درست را برمی‌گرداند.
- `SELECT VERSION()` و `SELECT 1` درست برمی‌گردند — پس پروتکل handshake سالم است.
- `PDO::MYSQL_ATTR_USE_BUFFERED_QUERY` و fetch کردن نتیجه set تفاوتی نداد.

---

## آنچه برای بستن G-2 لازم است

**یکی از این دو:**

1. **PHP نیتیو 8.3 + ext-pdo_mysql** روی همان Staging cPanel (ترجیحی). با آن،
   همین migrations و همین سرور MySQL اجرا می‌شوند و G-2 کامل بسته می‌شود.
   این همان پیش‌نیازی است که G-3 و G-6 هم می‌خواهند — یک دسترسی، سه Gate.
2. **MySQL 8 روی هاست** و اجرای `php artisan migrate --force` از CLI هاست.

**آنچه با این محیط هرگز PASS اعلام نمی‌شود:** Migration، CRUD، Constraint،
Transaction و Backup/Restore روی MySQL. اجرای آن‌ها روی SQLite (که انجام شده و
پاس است) جای MySQL را نمی‌گیرد — نوع‌ها، collation، InnoDB و
`information_schema` رفتار دیگری دارند.

---

## نکتهٔ قابل انتقال

`lite4mariadb` (MariaDB 13.1 به WebAssembly با InnoDB) واقعاً کار می‌کند و فارسی
را درست ذخیره/بازیابی می‌کند. **اما MariaDB نیست MySQL 8**، و استفاده از آن
برای «بستن G-2» همان چیزی است که مالک صریحاً رد کرد: PASS با جایگزین.
اگر در آینده محیطی با PHP نیتیو فراهم شود، MySQL 8 مرجع است.
