# G-5 — Composer: چه چیزی اجرا شد و کجا مسدود ماند

**تاریخ:** ۲ آذر ۱۴۰۵ · **وضعیت:** **BLOCKED_ENVIRONMENT** (نه PASS)

---

## آنچه واقعاً به دست آمد

`composer.phar` **واقعی** (۳٬۸۲۰٬۱۶۹ بایت، نسخهٔ ۲.x) از بستهٔ npm
`php-composer` استخراج شد و اجرا شد. `composer.json` و `composer.lock` هر دو
موجود و کامل‌اند:

| مورد | مقدار |
|---|---|
| بسته‌های `composer.lock` | **۸۱** |
| بستهٔ require در `composer.json` | ۱۱ |
| content-hash | `a61e9bcd5723bbd8…` |
| اسکریپت‌ها | `post-autoload-dump`، `post-update-cmd`، `post-root-package-install`، `post-create-project-cmd`، `dev` |
| `post-autoload-dump` | `ComposerScripts::postAutoloadDump` + `@php artisan package:discover --ansi` |

## چرا Gate بسته نشد

```
SPAWN_UNSUPPORTED at php.wasm.wasm_popen
      at php.wasm.wasm_php_exec
```

Composer برای **هر** دستور (حتی `--version`) یک زیرفرآیند لازم دارد یا فرض
می‌کند `proc_open` هست. PHP-WASM این تابع را ندارد — همان محدودیتی که سند
`bootstrap/app.php` دربارهٔ `Schedule::command` هم ثبت کرده.

نتیجه: نه `composer validate`، نه `composer install`، نه اجرای اسکریپت‌ها،
نه `artisan package:discover` از طریق Composer. **هیچ‌کدام با این runtime
قابل اجرا نیست** و هیچ‌کدام PASS اعلام نمی‌شود.

## چه چیزی به‌جایش انجام شد (و چه چیزی جایگزین نیست)

`tools/dev/restore-vendor.py` بسته‌ها را از dist URLهای `composer.lock`
(روی codeload.github.com) دانلود و یک autoloader ساخت: **۸۱ از ۸۱ بسته،
۰ خطا، ۸۲ psr-4**. این محیط تست را بازسازی می‌کند.

**این Composer نیست** و صریحاً در همان فایل هم نوشته شده: constraint حل
نمی‌کند، اسکریپت اجرا نمی‌کند، content-hash را بررسی نمی‌کند. برای تست کد
کافی است؛ برای اثبات G-5 کافی **نیست**.

## پیش‌نیاز بستن

**PHP نیتیو 8.3 + Composer 2.x روی Staging cPanel.** سپس:

```bash
composer validate --strict
composer install --no-dev --optimize-autoloader
composer run-script post-autoload-dump   # ⇐ package:discover اینجاست
php artisan optimize:clear
```

معیار پذیرش: `composer validate` بدون خطای schema، `install` بدون تعارض
dependency، و `package:discover` که همهٔ providerها را کشف کند بدون خطا.

همین یک دسترسی (PHP نیتیو) هر سه Gate یعنی G-2، G-3 و G-5 را می‌بندد —
و G-6 هم به همان محیط نیاز دارد.
