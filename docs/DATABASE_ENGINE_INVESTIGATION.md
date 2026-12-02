# بررسی موتور دیتابیس دوم

**تاریخ:** ۲۰۲۶-۱۱-۳۰ · **SHA:** `5a3ee05`

---

## پرسش

گیت PG-2 و بخش «یکپارچگی دیتابیس» می‌پرسند: آیا می‌توان یک محیط
**MySQL/MariaDB مجزا** ساخت تا مهاجرت‌ها و پرس‌وجوها روی موتور دوم هم آزموده شوند؟

قید مالک صریح است:

> «هیچ تستی نباید دیتابیس مشترک را تغییر دهد.»

و:

> «تحقیق کن آیا محیط MySQL مجزا ممکن است.»

این سند نتیجهٔ آن تحقیق است — نه یک فرض.

---

## آنچه در دسترس نیست

| ابزار | وضعیت | شاهد |
|---|---|---|
| `mysqld` | نیست | `which mysqld` خروجی ندارد |
| `mariadbd` | نیست | `which mariadbd` خروجی ندارد |
| `docker` | نیست | `which docker` خروجی ندارد |
| `podman` | نیست | `which podman` خروجی ندارد |
| آینهٔ `apt` | مسدود | `apt-get update` → `Connection failed [IP: 151.101.194.132]` |
| `cdn.mysql.com` | مسدود | `ECONNRESET` هنگام تلاش برای دانلود |

---

## تلاش‌هایی که انجام شد

### ۱. `mysql-memory-server` (npm)

این پکیج دقیقاً برای همین ساخته شده: یک MySQL موقت از JavaScript.

```js
const { createDB } = require('mysql-memory-server');
const db = await createDB({ port: 3399 });
```

**نتیجه:**

```
[mysql-memory-server - ERROR]: Error: Client network socket disconnected
  before secure TLS connection was established
  code: 'ECONNRESET', host: 'cdn.mysql.com'
```

پکیج خودش توزیع باینری MySQL را از `cdn.mysql.com` **دانلود می‌کند** — و آن
میزبان از این شبکه در دسترس نیست. پکیج نصب شد (۱۹ وابستگی، ۲ ثانیه) و در
همان لحظهٔ راه‌اندازی شکست خورد.

**این تصمیمی دربارهٔ کد نیست؛ یک محدودیت شبکه است و شاهدش ثبت شده.**

### ۲. `@electric-sql/pglite` — و این یکی کار کرد

PostgreSQL کامپایل‌شده به WASM، **درون** پکیج npm، بدون هیچ دانلود جداگانه.

```js
import { PGlite } from '@electric-sql/pglite';
const db = await PGlite.create();
await db.exec('create table t (id serial primary key, name text)');
await db.exec("insert into t (name) values ('سلام'), ('world')");
```

**نتیجه:**

```
rows: [{"id":1,"name":"سلام"},{"id":2,"name":"world"}]
```

یک موتور SQL واقعی، با حفظ صحیح فارسی. این **یک موتور دوم قابل اجراست**،
اما دو دلیل آن را برای این گیت کافی نمی‌داند و هر دو صادقانه ثبت می‌شوند:

1. **PGlite سرور نیست.** API آن درون‌فرآیندی است (`db.query`)، نه یک پورت
   TCP. Laravel درایور `pgsql` را از راه PDO صدا می‌زند، و `pdo_pgsql` در
   runtime فعلی (php-wasm 8.3) وجود ندارد. برای استفاده از آن باید یک لایهٔ
   پروکسی نوشت که SQL را از PDO به PGlite منتقل کند — کاری که **یک موتور
   واقعی را شبیه‌سازی می‌کند** و درست همان چیزی است که این پروژه در جاهای دیگر
   رد کرده است.

2. **درایور پرس‌وجو عوض نمی‌شود.** تست روی PGlite ثابت می‌کند SQL نوشته‌شده
   استاندارد است، ولی ثابت نمی‌کند Laravel با MySQL کار می‌کند. آن دو ادعای
   متفاوت‌اند و دومی همان چیزی است که گیت می‌پرسد.

---

## نتیجه

**محیط MySQL مجزا در این شبکه ساخته نمی‌شود.** دلیلش نبود کد یا طراحی نیست؛
نه سرور MySQL در دسترس است، نه راهی برای گرفتنش.

بنابراین:

- **PG-2 BLOCKED می‌ماند.** با شاهد، نه با فرض.
- تست‌های SQLite (۵۸ جدول، ۲۷۳ ردیف، کل roster) معتبرند و چیزی از آن‌ها کم
  نمی‌شود — اما آن‌ها **موتور دوم را نمی‌آزمایند** و چنین ادعایی هم نمی‌کنند.
- `backup-driver-matrix` یک بررسی `BLOCKED` صادقانه دارد (`BDM-22`) که می‌گوید
  «needs a real mysqldump to examine» — و همان‌طور می‌ماند.

## آنچه این را رفع می‌کند

روی میزبانی که یکی از این‌ها را دارد:

```bash
# الف) MySQL نصب‌شده
apt-get install -y mariadb-server
mysqld --initialize-insecure --datadir=/tmp/mysql-data
mysqld --datadir=/tmp/mysql-data --socket=/tmp/mysql.sock --skip-networking=0 &

# ب) یا Docker
docker run -d --name vira-mysql -e MYSQL_ROOT_PASSWORD=... -p 3306:3306 mysql:8

# سپس
DB_CONNECTION=mysql DB_DATABASE=vira_test php tools/checks/make-test-db.php
```

هیچ‌کدام در این محیط ممکن نیست. این تنها موردی است که رفعش **بیرون از
کد** است.
