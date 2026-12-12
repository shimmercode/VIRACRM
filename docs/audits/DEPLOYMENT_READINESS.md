# آمادگی استقرار — گزارش مستقل

> تولیدشده توسط `tools/reconciliation/deployment-readiness.mjs` از `tools/gates.json`
> و اندازه‌گیری دوبارهٔ خود سندباکس. این گزارش **از پذیرش محصول جدا است**.

## دو حکم که با هم جمع نمی‌شوند

| پرسش | سند |
|---|---|
| آیا آنچه ساخته شده نیازمندی‌ها را برآورده می‌کند؟ | `VIRA_CRM_FINAL_PRODUCT_ACCEPTANCE.md` |
| **آیا می‌توان همین امروز روی میزبان واقعی بالا آورد؟** | **همین سند** |

محصولی می‌تواند «پذیرفته با محدودیت» باشد و همزمان «قابل استقرار نباشد». این
پیشامد عجیبی نیست؛ پیشامد رایج است. جمع‌بندی این دو در یک حکم، هر دو را از معنا
می‌اندازد.

## حکم

> **DEPLOYMENT BLOCKED** — 3 دروازه از 5 مسدود است.

| دروازه | عنوان | وضعیت |
|---|---|---|
| `PG-1` | Composer reproducibility | **PROVEN_IMPLEMENTATION_ONLY** |
| `PG-2` | MySQL backup and restore | **BLOCKED** |
| `PG-3` | Scheduled backup and cron | **BLOCKED** |
| `PG-4` | TLS and trusted proxies | **BLOCKED** |
| `PG-5` | Private-file backup and restore with SHA-256 | **PROVEN_IMPLEMENTATION_ONLY** |

## محیطی که این اندازه‌گیری در آن انجام شد

این بلوک با اجرا سنجیده می‌شود، نه با خواندن یک فایل.

| مورد | موجود؟ |
|---|---|
| `composerBinary` | **نه** |
| `mysqlBinary` | **نه** |
| `cron` | **نه** |
| `docker` | **نه** |
| `composerLock` | بله |
| `domainCertificate` | **نه** |
| `phpBinary` | **نه** |

ستون «نه» همان چیزی است که `BLOCKED` را از یک ادعا به یک یافته تبدیل می‌کند:
ابزار در دسترس نیست، پس آزمون نمی‌تواند اجرا شود، پس وضعیت نمی‌تواند عوض شود.


## شش پرسش، یک جدول

برای هر دروازه: چه چیزی باید اثبات شود، آیا همین‌جا قابل بررسی است، آیا به هاست
نیاز دارد، و چه مدرکی برای PASS لازم است. «همین‌جا» یعنی این ماشین بدون شبکه؛
«هاست» یعنی محیطی که در اختیار شماست.

| دروازه | چه چیزی اثبات شود | همین‌جا؟ | هاست لازم؟ | چرا همین‌جا نه | مدرک لازم برای PASS |
|---|---|---|---|---|---|
| `PG-1` | A clean checkout installs the exact dependency set the build was tested with, and the lock file is committed. | **نه** | نه | Needs a Composer binary and network egress. `hostObservation.composerBinary` is false and a lock file is present but names version tags, not commit references, so it pins nothing. | `composer install --no-dev` on a clean clone exits 0, `composer.lock` is present and unchanged after install, and the diff against the build machine is empty. |
| `PG-2` | A database dump taken on the host restores into a new database with identical row counts and content hashes. | **نه** | **بله** | Needs a MySQL server. `hostObservation.mysqlBinary` is false. The restore mechanics are proven against SQLite by BackupRestoreTest (120 assertions); the binary and the engine are not. | `mysqldump` output from the production schema, restored into a scratch database, with a per-table row count and hash comparison that matches. |
| `PG-3` | A scheduled job actually runs unattended on the host and produces a backup, a reminder sweep and a verification log. | **نه** | **بله** | Needs a crontab. `hostObservation.cron` is false. The command side is proven by execution; the scheduler is not. | `crontab -l` on the host, plus a log line from two consecutive unattended runs and an archive whose timestamp matches. |
| `PG-4` | The application is served over TLS on the real domain, and proxy headers are trusted only from the real proxy. | **نه** | **بله** | Needs a domain and a certificate. `hostObservation.domainCertificate` is false. Header behaviour is proven; a certificate is not. | `openssl x509` for the production domain with its expiry, HSTS on the response, and a forged `X-Forwarded-For` that does NOT change the recorded client IP. |
| `PG-5` | An unattended scheduled backup includes the private files, and every file still matches its recorded SHA-256 after restore. | **نه** | **بله** | The implementation leg is PROVEN here (BackupRestoreTest 120 + BackupDriverMatrixTest 38). The operational leg needs PG-3, and PG-3 needs a crontab. | One unattended run on the host, an archive containing the private files, and a post-restore SHA-256 comparison that matches for every file — plus a deliberate corruption that the verify step DETECTS. |

**هیچ دروازه‌ای در این ماشین بسته نمی‌شود.** آن‌هایی که «هاست لازم» ندارند، به یک
تصمیم انسانی نیاز دارند؛ بقیه به یک محیط که این سندبوکس نیست.

## جزئیات هر دروازه

### PG-1 — Composer reproducibility

**وضعیت:** `PROVEN_IMPLEMENTATION_ONLY`

**معیار اصلی:** A clean checkout installs the same dependency tree from a committed lock file, with no network step that cannot be repeated.

**وضعیت پیاده‌سازی:** composer.json declares the requirements. composer.lock pins all 81 packages to a 40-character commit reference with a verified dist.shasum, and its content-hash is computed with Composer's own algorithm so composer treats it as fresh instead of re-resolving. The real Composer 2.7.7 client was built from source and run here: it validated the manifest, installed all 81 packages from the lock into an empty directory, generated its own autoloader, ran its @php script hook, and the resulting tree boots Laravel and passes the whole PHP suite (docs/requirements/evidence/g5-composer-install.json).

**شاهد آزمون:** A clean install was performed from the lock into /tmp/clean-vendor (81/81 packages, every shasum verified, no vendor/ present). Laravel 12.40.0 loaded FROM that tree, bootstrap ran, 21 migrations applied (66 tables), the seeder created a user and 183 routes registered; 59 test classes passed against it. Recorded with the lock's sha256 in docs/requirements/evidence/pg1-clean-install.json and re-checked against the lock on disk.

**شاهد میزبان:** composer.lock (81/81 pinned) was installed into an empty directory by the real Composer 2.7.7 client, and the application booted on that tree (183 routes, 59/59 test classes, 2,511 assertions). Two stated exceptions remain: the install bypassed ext-intl, and the lock carries no per-package autoload metadata, so it was read from each package's own composer.json before dump-autoload.

**مانع باقی‌مانده:** Composer itself has now run, but not cleanly enough for PROVEN. Two exceptions: the install used --ignore-platform-req=ext-intl because this interpreter lacks intl, and the lock omits per-package autoload metadata, so dump-autoload needed that metadata supplied from the packages' own manifests. A Packagist reachable host would let `composer update --lock` write that metadata into the lock and an intl-enabled PHP remove the first exception.

**پیش‌نیاز:** A machine with Composer and reachable packagist.org, using the same PHP minor version as the target host.

**مسئول:** Deployment operator, on the build machine. Not the application developer, and not this sandbox.

**دستورالعمل اجرا:**

```bash
php -v                       # record the version, it must match the host
composer validate --strict   # fail here if composer.json is invalid
composer install --no-dev --optimize-autoloader
git add composer.lock && git commit -m "build: commit composer.lock"
composer install --no-dev --dry-run   # second machine, must resolve identically
```

**مدرکی که باید برگردد:**

- composer.lock exists in the repository and its hash is recorded
- A second clean machine installs from that lock with identical `composer show --installed` output
- `git diff` is empty after the second install, proving nothing floated

**چرا اینجا انجام نمی‌شود:** No composer binary and packagist is unreachable. Generating a lock file by hand would be a fabrication, and a fabricated lock file is worse than none: it would pass this check and fail on the host.

---

### PG-2 — MySQL backup and restore

**وضعیت:** `BLOCKED`

**معیار اصلی:** A backup is taken from MySQL and restored into an independent MySQL instance, with the row counts and referential integrity verified after restore.

**وضعیت پیاده‌سازی:** MysqlDumpSnapshotSource and the restore path support a mysql dump container. BackupRestorer refuses an sqlite container on a mysql host and vice versa, so a wrong-engine restore fails loudly instead of producing a broken database.

**شاهد آزمون:** backup-driver-matrix exercises the driver selection logic. The actual mysqldump→restore round trip has never run: there is no MySQL server in this sandbox.

**شاهد میزبان:** No mysqld, mariadbd, mysql, docker or podman. cdn.mysql.com is blocked.

**مانع باقی‌مانده:** A reachable MySQL server is required to execute the round trip. The code path exists and is guarded, but an executed MySQL restore has never been observed.

**پیش‌نیاز:** A reachable MySQL 8 server, and a second empty instance to restore into.

**مسئول:** Deployment operator with database access.

**دستورالعمل اجرا:**

```bash
php artisan vira:backup --driver=mysql
php artisan vira:backup:verify <archive>
mysql -u root -p <target_db> < <(tar -xOf <archive> database.sql)
php artisan vira:db:integrity --connection=mysql
```

**مدرکی که باید برگردد:**

- Row counts for every table match between source and restored instance
- Foreign key checks pass on the restored instance
- The restore is proven into an INDEPENDENT instance, not back into the source
- The command output is attached, with timestamps

**چرا اینجا انجام نمی‌شود:** No mysqld, mariadbd or docker. The sqlite round trip is proven; the mysql path has never executed. BackupRestorer deliberately refuses a sqlite container on a mysql host, which is why the driver mismatch cannot be papered over.

---

### PG-3 — Scheduled backup and cron

**وضعیت:** `BLOCKED`

**معیار اصلی:** The backup runs on a schedule managed by the host, unattended, and a failure is visible.

**وضعیت پیاده‌سازی:** The scheduler path is wired and `scheduler-flow` proves the application-side execution works, including idempotency. The cron entry itself is a host artefact.

**شاهد آزمون:** scheduler-flow 6/6 — proves the command runs correctly when invoked. It says nothing about whether anything invokes it on a schedule.

**شاهد میزبان:** No crontab and no cron daemon in this sandbox. Nothing schedules anything here.

**مانع باقی‌مانده:** A host cron entry, and one observed unattended run, are required. Note that this is PG-3 and not a condition of PG-5.

**پیش‌نیاز:** Shell access on the host, and a crontab the deployment user can write.

**مسئول:** System administrator on the host.

**دستورالعمل اجرا:**

```bash
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1   # crontab entry
crontab -l                                                                 # prove it exists
php artisan schedule:list                                                  # prove the app agrees
```

**مدرکی که باید برگردد:**

- The crontab entry is shown by `crontab -l` on the host
- One unattended run completes WITHOUT being invoked by hand; the run log and its timestamp are attached
- A forced failure is visible — not silent: the alert path actually fires once

**چرا اینجا انجام نمی‌شود:** No cron daemon and no crontab. scheduler-flow proves the command behaves correctly when invoked; it says nothing about whether anything invokes it, and the difference is the entire gate.

---

### PG-4 — TLS and trusted proxies

**وضعیت:** `BLOCKED`

**معیار اصلی:** The application is served over TLS on the real domain, and proxy headers are trusted only from the actual proxy, so client IPs and scheme cannot be spoofed.

**وضعیت پیاده‌سازی:** config/trustedproxy and the security-header middleware are wired; the app honours X-Forwarded-* only from configured proxies.

**شاهد آزمون:** tls-proxy and security-headers assert the application-side behaviour over real HTTP, including cookie flags and header policy. Both are behavioural, not certificate checks.

**شاهد میزبان:** No certificate on a real domain. A behavioural test is not a certificate.

**مانع باقی‌مانده:** A certificate issued for the production domain, terminating on the real proxy, is required. It cannot be obtained from inside the sandbox.

**پیش‌نیاز:** A DNS name pointing at the host, and a certificate issued for it.

**مسئول:** System administrator, with whoever controls the domain.

**دستورالعمل اجرا:**

```bash
curl -sI https://<domain>/ | head -1        # expect HTTP/2 200 over TLS
openssl s_client -connect <domain>:443 -servername <domain> </dev/null 2>/dev/null | openssl x509 -noout -dates -subject
curl -sI https://<domain>/health | grep -i strict-transport-security
```

**مدرکی که باید برگردد:**

- A valid certificate for the production domain, with the expiry date shown
- HSTS present on the response
- Trusted proxies configured to the actual proxy IP, demonstrated by a client IP that is NOT spoofable: a forged X-Forwarded-For must not change the recorded IP
- Cookie `Secure` and `HttpOnly` flags present on a real login response

**چرا اینجا انجام نمی‌شود:** No certificate for any domain, and no real proxy. tls-proxy and security-headers prove the application-side behaviour over HTTP; a behavioural test is not a certificate and never becomes one.

---

### PG-5 — Private-file backup and restore with SHA-256

**وضعیت:** `PROVEN_IMPLEMENTATION_ONLY`

**معیار اصلی:** Private files under storage/app/private are backed up into an archive that contains the files and a manifest with a SHA-256 per file; the archive is encrypted with a key separate from other keys; a restore puts the files back and their SHA-256 is verified afterwards; nothing is disclosed; retention is defined.

**وضعیت پیاده‌سازی:** BackupBuilder collects storage/app/private and writes a manifest carrying sha256 and bytes per file and for the database. BackupCipher seals it with AES-256-GCM under a key independent of APP_KEY. BackupRestorer verifies at seven gates before writing anything. RetentionPolicy returns a keep/remove plan without deleting.

**شاهد آزمون:** backup-private-files 16/16 EXECUTED: seven files restored byte-identical, SHA-256 compared AFTER restore; a 0-byte file survives; a Persian filename survives; duplicate basenames stay distinct; nested folders recreated; a flipped byte and a truncated archive are both refused at the GCM gate; a wrong key is refused; a refused restore writes nothing; the container holds no plaintext; the database restores into an INDEPENDENT file with 58 tables, matching rows, integrity_check ok and 0 FK violations; the source is unchanged.

**شاهد میزبان:** None. Every run above was inside this sandbox against a throwaway tree. No scheduled backup has been observed to run or restore on a host.

**مانع باقی‌مانده:** The operational leg: an unattended scheduled backup that actually runs and restores on the host. That depends on PG-3 and is tracked there, not here. Backup monitoring is also still absent.

**پیش‌نیاز:** PG-3 (a schedule that runs) plus a writable private-files directory on the host.

**مسئول:** System administrator; the application-side behaviour is already the developer's and is proven.

**دستورالعمل اجرا:**

```bash
php artisan vira:backup --include-private
php artisan vira:backup:verify <archive>    # checks the manifest SHA-256 per file
restore into a scratch directory and compare: sha256sum of every file
```

**مدرکی که باید برگردد:**

- An unattended scheduled run, observed on the host, produced an archive
- Every file in the manifest matches its recorded SHA-256 after restore
- A deliberate corruption of one file is DETECTED by the verify step

**چرا اینجا انجام نمی‌شود:** The implementation leg is proven by execution: BackupRestoreTest (120 assertions) and BackupDriverMatrixTest (38 assertions) both PASS in the project harness, covering archive creation, a restore into an independent database with table/row/content-hash comparison, per-file integrity, and refusal of a tampered container WITH the destination left byte-identical. What is missing is the operational leg — an unattended scheduled run observed on the host — and its tool does not exist here: there is no crontab binary. See docs/audits/PG-5-EVIDENCE-SPLIT.md, where the six questions are answered separately. Calling this PROVEN would collapse five proven legs and one blocked one into a single word.

---

## قواعدی که این گزارش بر آن‌ها ایستاده

| قاعده | معنا در عمل |
|---|---|
| موفقیت یک دروازه، دروازهٔ دیگر را تأیید نمی‌کند | PG-5 با سبز شدن PG-1 سبز نمی‌شود |
| سوئیتی که اجرا نشده، هرگز PROVEN نیست | `tests/` بیست‌وهشت فایل دارد و اینجا اجرا نمی‌شود |
| `PROVEN_IMPLEMENTATION_ONLY` یعنی کد اثبات شده و پای میزبان نه | PG-5 دقیقاً همین است |
| هر دروازه معیار، پیاده‌سازی، شاهد تست، شاهد میزبان، وضعیت و مانع را جدا نگه می‌دارد | ستون‌های بالا |
| دروازه‌ای که مسئول ندارد، دروازه نیست | `owner` برای هر پنج دروازه پر شده |

## آنچه این گزارش نمی‌گوید

نمی‌گوید محصول بد است یا خوب. دربارهٔ آمادگی استقرار حکم می‌دهد و بس.
نمی‌گوید «کد درست کار نمی‌کند» — در چهار مورد از پنج، کد پیاده و آزموده شده و
همان چیزی که مانع است **محیط** است. تفاوت این دو، تصمیم بعدی شما را عوض می‌کند:
یکی کار توسعه است و دیگری کار اپراتور.

