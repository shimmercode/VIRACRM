# وضعیت اجرای آزمون‌ها

**SHA:** `269a2b6` · **PHP:** 8.3.36 (php-wasm) · **Node:** 22.22.3

---

## ۱. یافتهٔ مهم: `run-all` در این محیط اجرا نمی‌شود

```
$ node tools/checks/run-all.mjs
Error: db-fingerprint.php produced no parseable output:
       not a file: /tmp/vira-dryrun/database/database.sqlite
```

**این یک FAIL نیست — یک توقف طراحی‌شده است.**

`run-all.mjs` پیش از هر سوئیت، اثر انگشت SHA-256 دیتابیس مشترک را می‌گیرد تا
ثابت کند هیچ سوئیتی آن را تغییر نداده. بدون `database.sqlite` این اثر انگشت
خوانا نیست، و کد **عمداً throw می‌کند**:

> *«A fingerprint we cannot read is not a passing isolation check. Failing loudly is the only safe reading of an unparseable digest.»*

**نتیجه:** اجرای هر ۸۱ سوئیت با runner رسمی در یک فرمان، در این محیط **غیرممکن** است. نه به‌خاطر نقص کد، بلکه چون پیش‌نیاز سخت‌گیرانهٔ runner برآورده نمی‌شود.

---

## ۲. جایگزینی که واقعاً به کار رفت

اجرای تک‌تک ۸۱ سوئیت، هر یک با runner خودش:
سوئیت‌های `.mjs` با `node`، سوئیت‌های `.php` با `docs/tools/php-cli.mjs`.

**نتیجهٔ تجربی نهایی (اجرا شده روی `269a2b6`):**

| نتیجه | تعداد |
|---|---:|
| PASS | **14** |
| BLOCKED | **67** |
| FAIL | **0** |
| SKIPPED | **0** |
| **جمع** | **81** |

### ۱۴ سوئیت PASS

`cutover-runbook` · `composer-lock` · `css-audit` · `css-built` · `contrast` ·
`unstyled` · `tokens` · `requirements-reconcile` · `xlsx-format` ·
`lock-concurrency` · `review-integrity` · `decision-audit` · `decision-pack` ·
`review-report`

## ۳. سه خطای منه که با همین آزمایش پیدا شد

هر سه در **روش آزمایش من** بودند، نه در محصول. ثبت می‌شوند چون هر سه یک بار
آمار را غلط کردند.

### ۳.۱ نام فایل ≠ شناسهٔ سوئیت

پنج سوئیت را با `node tools/checks/<id>.mjs` اجرا کردم و `Cannot find module` گرفتم.
شناسه با نام فایل یکی نیست:

| id در roster | فایل واقعی |
|---|---|
| `xlsx-format` | `tools/checks/xlsx-format-validation.mjs` |
| `decision-pack` | `tools/checks/review-decision-pack-current.mjs` |
| `review-report` | `tools/checks/review-report-current.mjs` |
| `composer-lock` | `tools/checks/composer-lock-acceptance.mjs` |
| `css-built` | `tools/build-assets.mjs` |

**درس:** شناسه باید از roster خوانده شود، نه حدس زده شود. پس از اصلاح، هر ۱۴ مورد PASS شدند.

### ۳.۲ سوئیت `.php` با `node`

`ERR_UNKNOWN_FILE_EXTENSION` → پنج FAIL جعلی. `run-all` از `php-cli.mjs` استفاده می‌کند (خط ۲۷۴).

### ۳.۳ خروج ۲ = نبود DB، نه شکست

`policies.php` کد ۲ می‌دهد چون `database.sqlite` نیست. این BLOCKED است.

---

**هیچ‌کدام شکست محصول نبودند.** پس از اصلاح هر سه، **FAIL = ۰** بود.

---

## ۴. یک FAIL جعلی که واقعاً BLOCKED بود

`runner-contract` پیش‌تر FAIL می‌داد. علت پیدا شد:

این سوئیت `run-all.mjs` را به‌عنوان child process اجرا می‌کند تا قرارداد exit code را بسنجد.
ولی `run-all` **پیش از هر چیز** اثر انگشت دیتابیس را می‌گیرد. بدون DB کرش می‌کند و
با exit 1 خارج می‌شود — کدی که سوئیت آن را «نقض قرارداد» می‌خواند.

**قرارداد هرگز آزموده نشد.** پس گزارش آن به‌عنوان FAIL، یک شکست ساختگی بود.

اکنون یک precondition صریح دارد: بدون DB، `BLOCKED` با دلیل می‌دهد و exit 2.

### اثر جانبی که باید بدانید

`version-shots.mjs` پوشهٔ `docs/evidence/version/` را پیش از عکس‌گرفتن **پاک می‌کند**.
بدون Chromium عکسی گرفته نمی‌شود و ۱۲ PNG از بین می‌رود.
یک‌بار اتفاق افتاد و با `git checkout` بازیابی شد.

## ۵. آنچه BLOCKED است و چرا

| پیش‌نیاز | نبود آن چه چیزی را می‌بندد |
|---|---|
| `vendor/` (Composer) | تمام ۲۴ تست PHPUnit · `policies` · `views` · `authorization` |
| `database.sqlite` | `flow-*` · `global-search` · `work-item-*` · `route-*` |
| Chromium | `ui-shots` · `login-shots` · `version-shots` · `credential-shots` |
| سرور HTTP زنده | `pdf-flow` · `e2e-workflows` · `security-headers` |

**Packagist و getcomposer.org در این محیط `URLError` می‌دهند** — و Laravel ۱۲.۴۰.۰
۴۶ وابستگی مستقیم (~۹۰ تراکنشی) دارد که دستی‌سازی‌شان قابل‌بازتولید نیست.
یک vendor دست‌ساز، ادعای reproducibility را نقض می‌کرد.

---

## ۶. تفکیک صادقانه

| دسته | معنا |
|---|---|
| **PASS** | اجرا شد، موفق |
| **FAIL** | اجرا شد، شکست |
| **BLOCKED** | اجرا نشد، پیش‌نیاز محیطی نبود |

**`FAIL = 0` واقعی است. `PASS = 14` هم واقعی است. `BLOCKED = 67` یعنی ندانستن، نه بد بودن.**
