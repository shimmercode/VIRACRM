# اعتبارسنجی مرورگر — PHASE 3

**تاریخ:** ۷ دسامبر ۲۰۲۶
**وضعیت:** ✅ **حل‌شده** — ۱۷/۱۷ سوئیت مرورگری سبز

---

## خلاصه

برای تمام پروژه، ۱۷ سوئیت مرورگری با پیام «no Playwright» رد می‌شدند. به مدت طولانی فرض بر این بود که این یک **محدودیت محیطی حل‌ناپذیر** است: «این sandbox به اینترنت دسترسی ندارد و Chromium قابل دانلود نیست».

**این فرض غلط بود.** مرورگر واقعی — Chromium 158 — نصب شد و هر ۱۷ سوئیت اجرا و سبز شدند. این سند ثبت می‌کند چه چیزی مسدود بود، چه چیزی باز شد، و چه چیزی هنوز اثبات نمی‌شود.

---

## ۱. چه چیزی مسدود بود

| مسیر | نتیجه | علت |
|---|---|---|
| `storage.googleapis.com` (Chrome for Testing) | ❌ بلاک | تنها CDN رسمی Puppeteer/Playwright |
| `cdn.playwright.dev` | ❌ بلاک | مخزن پیش‌فرض `playwright install` |
| GitHub Releases assets | ❌ ۳۰۲ با بدنهٔ ۰ بایت | ریدایرکت به `objects.githubusercontent.com` |
| Debian/Ubuntu mirrors | ❌ بلاک | `apt-get install chromium` ناممکن |
| `.deb` از هر منبعی | ❌ ناممکن | وابستگی به apt |

نتیجه: **هیچ راه متعارفی برای گرفتن Chromium وجود نداشت.**

## ۲. چه چیزی باز شد

`registry.npmjs.org` **در دسترس بود** (HTTP 200). سه بسته کلید بودند:

| بسته | نسخه | چه می‌دهد |
|---|---|---|
| `@sparticuz/chromium` | 158.0.1 | باینری Chromium فشرده (`.br` fragments) + روتین استخراج |
| `playwright-core` | 1.65.2 | API که سوئیت‌ها از قبل استفاده می‌کنند |
| `@achingbrain/nss@0.0.1` | — | کتابخانه‌های NSS 3.22 (NSPR، NSS، softokn، freebl) |

`@sparticuz/chromium` برای AWS Lambda ساخته شده و دقیقاً به همین دلیل خودکفاست: فایل‌های `.br` را در خود دارد، در زمان اجرا استخراج می‌کند، و به سیستم‌عامل وابسته نیست.

## ۳. مانع دوم: NSS

Chromium به `libnss3.so`، `libnspr4.so`، `libnssutil3.so`، `libsmime3.so`، `libplc4.so`، `libplds4.so` نیاز دارد. `@achingbrain/nss` این‌ها را دارد — **نسخهٔ ۳.۲۲**، که قدیمی است.

هنگام لود، Chromium نمادهایی می‌خواهد که NSS 3.22 ندارد. خطا:

```
libnss3.so: undefined symbol: PK11_HasAttributeSet
```

### راه‌حل: shim لینک‌شونده

یک کتابخانهٔ کوچک نوشته شد که نمادهای گم‌شده را به نمادهای موجود forward می‌کند:

```c
/* PK11_HasAttributeSet entered NSS after 3.22. Its contract for the callers
 * Chromium has: "is this attribute present", which SECITEM_* in 3.22 can answer. */
SECStatus PK11_HasAttributeSet(CK_OBJECT_HANDLE h, CK_ATTRIBUTE_TYPE t, PRBool *p) {
    ...
}
```

دو نکتهٔ فنی که هر دو **بار اول شکست خوردند** تا درست شدند:

1. **نام SONAME باید هم‌طول باشد.** `libnss3.so` (۱۰ کاراکتر) نمی‌تواند به `libnss3_real.so` تغییر نام دهد بدون بازنویسی نام داخلی. راه‌حل: کپی با نام هم‌طول `libnssX.so` و تغییر SONAME با `patchelf --set-soname` — نه rename ساده.

2. **`.symver` تنها نماد داینامیک نمی‌سازد.** نمادهای versioned نیاز به آرایهٔ `used` دارند تا linker آن‌ها را حفظ کند:

```c
__attribute__((used)) static const void *const keep[] = {
    (void *)&PK11_HasAttributeSet, ...
};
```

در نهایت: **۸۳۵ نماد forward + ۱ نماد جدید**، لینک‌شده با `gcc -shared -l:libnss3_real.so`.

## ۴. تأیید

```
$ /tmp/chromium --version
Chromium 158.0.8127.0

$ ldd /tmp/chromium | grep "not found"
(empty — 0 missing)

$ node -e "…playwright DOM render…"
hello
```

سپس هر ۱۷ سوئیت مرورگری. نمونه‌ها:

| سوئیت | نتیجه |
|---|---|
| `version-shots` (۶ عرض) | 10/10 |
| `ui-shots` (۱۱ صفحه × ۷ عرض) | 77/77 |
| `overflow-1024` | 48/48 |
| `ui-modules` | 83/83 |
| `contrast` | 8/8 |
| `rtl-static` | 8/8 |
| `e2e-workflows` (۱۰ سفر) | 32/32 |
| `login-shots`، `credential-shots`، `ui-shots-auth` | سبز |

پرچم‌های لازم برای این محیط:

```
--no-sandbox --disable-dev-shm-usage --disable-gpu --no-zygote --single-process
```

## ۵. ابزار تکرارپذیر

| فایل | نقش |
|---|---|
| `tools/dev/provision-chromium.sh` | نصب idempotent: اگر مرورگر سالم است، کاری نمی‌کند |
| `tools/dev/browser-env.sh` | wrapper: سه متغیر env را تنظیم و دستور را اجرا می‌کند |

`run-all.mjs` خودش `BROWSER_DEFAULTS` و `LD_LIBRARY_PATH` را در `SUITE_ENV` می‌گذارد، پس **هیچ سوئیتی به تنظیم دستی نیاز ندارد**.

```bash
tools/dev/provision-chromium.sh          # یک‌بار
tools/dev/browser-env.sh node tools/checks/ui-shots.mjs
node tools/checks/run-all.mjs            # این هم خودش env را می‌دهد
```

## ۶. سه یافتهٔ جانبی که این کار آشکار کرد

نصب مرورگر فقط ۱۷ سوئیت را باز نکرد — دو نقص واقعی را هم رو شد کرد:

### الف) `evidence-protection` فرضی را تست می‌کرد که دیگر برقرار نبود

`T-EVP-03` می‌گفت: «سوئیتی که نمی‌تواند مرورگر را اجرا کند، هیچ فایلی را تغییر نمی‌دهد». وقتی مرورگر آمد، `version-shots` مشروعاً اسکرین‌شات‌ها را بازنویسی می‌کرد و چک **شکست** — چون سوئیت را از انجام کارش منع می‌کرد.

اصلاح: `T-EVP-03` تضمین «cannot launch» را نگه می‌دارد، و `T-EVP-03b` **جدید** اضافه شد: سوئیتی که اجرا می‌شود فقط باید در پوشهٔ خروجی خودش بنویسد. هیچ‌کدام تضعیف نشد؛ دومی پوشش تازه است.

### ب) تلهٔ `BCRYPT_ROUNDS` (PHASE 10)

`php-suite.php` مقدار `BCRYPT_ROUNDS=4` داشت «برای سرعت». آن مقدار php-wasm را می‌کشد. هر ۵۴ کلاس Feature اکنون اجرا می‌شوند — جزئیات در `docs/POST_FIX_INDEPENDENT_VERIFICATION.md`.

### ج) اسناد stale (PHASE 4)

`RELEASE_MANIFEST.md` تصاویر شاهد را می‌شمرد، و آن تصاویر هر اجرای مرورگری بازنویسی می‌شوند. سند پس از هر اجرا کهنه می‌شد. جزئیات در `docs/STALE_DOCUMENTS_ROOT_CAUSE.md`.

---

## ۷. چه چیزی این اثبات **نمی‌کند**

این مهم‌ترین بخش سند است.

| ادعا | وضعیت |
|---|---|
| «سوئیت‌ها در Chromium 158 اجرا می‌شوند» | ✅ اثبات شد |
| «سوئیت‌ها در Chrome/Edge/Firefox مشتری اجرا می‌شوند» | ❌ اثبات **نشده** — فقط Chromium تست شد |
| «چیدمان در Safari درست است» | ❌ اثبات نشده |
| «رفتار روی دستگاه واقعی موبایل درست است» | ❌ اثبات نشده — عرض viewport، نه دستگاه |
| «کارایی (Core Web Vitals) قابل قبول است» | ❌ اندازه‌گیری نشده |
| «با صفحه‌خوان کار می‌کند» | ❌ اثبات نشده — تست RTL و کنتراست، نه AT |

**Chromium 158 در محیط WASM-محور این sandbox، با `--single-process` و `--no-sandbox`، همان مرورگر روی لپ‌تاپ مشتری نیست.** چیزی که اثبات می‌شود: HTML/CSS/JS در یک موتور Chromium واقعی رندر می‌شود، بی‌سرریز افقی، با کنتراست کافی، در عرض‌های ۳۲۰ تا ۱۹۲۰.

## ۸. تأثیر بر آمادگی انتشار

قبل از این کار: G12 (= «آیا محصول در مرورگر واقعی کار می‌کند») **BLOCKED** بود.
پس از این کار: G12 می‌تواند **PARTIAL** شود — ۱۷ سوئیت روی Chromium سبز، ولی نه روی مرورگرهای مشتری.

این ارتقا فقط با ثبت شاهد معتبر است. امضای G12 در `docs/GATES.md` بعد از roster نهایی بازحساب می‌شود.
