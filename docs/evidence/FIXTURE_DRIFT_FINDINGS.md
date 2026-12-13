# پایگاه تست — چرا یک fixture بدساخته ۹ تست را قرمز کرد

**تاریخ:** ۲ آذر ۱۴۰۵ · **وضعیت: حل شد** · commit `31d88ad`

---

## ۱. نشانه

اجرای کامل ۱۱۱ سوئیتی:

```
suites     111 total · 111 executed · 110 passed · 1 failed · 0 skipped
assertions 2564 reported · 2555 passed · 9 failed
failed     settings-page   (15/24)
```

در لاگ، ریشه به‌صورت یک خط ناخوانا ظاهر می‌شد:

```
FAIL  T-SET-PDF-seed  template rows seeded into this flow's database: wasm://wasm/php.wasm-059a1f86:1
```

هشت FAIL بعدی هم پشت همین خط افتاده بودند:

```
FAIL  T-SET-04 / 05 / 05b / 06 / 07 / 07b / 08 / PDF-fields
```

---

## ۲. ریشهٔ اول — مقدار `group` با پیشوند کلید نمی‌خواند

`seed-pdf-templates.php` این‌طور حذف می‌کرد:

```php
delete from settings where "group" = 'pdf'
```

و بعد همان ۹ کلید را دوباره insert می‌کرد.

اما `group` یک ستون **متن آزاد** با پیش‌فرض `'general'` است و هیچ‌جا اجبار نشده
که با پیشوند کلید بخواند. در پایگاه من یک ردیف بود:

```
pdf.credential.notice    group="general"
```

(باقی‌ماندهٔ probeه‌های `T-PDF-31` که در دورهای قبل روی همان فایل اجرا کرده بودم)

این ردیف از `delete ... where group='pdf'` **جان سالم به در برد**، چون گروهش
`general` بود. بعد insert دوباره‌اش با `settings_key_unique` برخورد کرد.

## ۳. ریشهٔ دوم — برخورد، خوانا نیست

انتظار می‌رود این برخورد به‌صورت `UniqueConstraintViolationException` بالا بیاید.
در واقع **کل VM را می‌کشد**:

```
RuntimeError: unreachable
    at php.wasm.zend_execute_scripts
```

`RuntimeError: unreachable` یعنی wasm trap. پیام PHP از بین می‌رود، خروجی
بافر‌شده هم دور ریخته می‌شود، و آنچه می‌ماند یک مسیر `wasm://` است که به هیچ
چیزی اشاره نمی‌کند.

**این خودش یک یافتهٔ مستقل است:** یک استثنای مدیریت‌نشده در این runtime
(php-wasm) خوانا نیست. هر تستی که به استثنا تکیه کند، در این محیط پیام گم
می‌کند. به همین دلیل هم شش خط دیگر پشت این یکی پنهان شدند.

## ۴. ریشهٔ سوم — پایگاه تست بدون دادهٔ نمایشی ساخته شده بود

پس از رفع بالا، دو FAIL باقی ماند:

```
FAIL  T-SET-07   dashboard "نزدیک به انقضا" over 0 live contract(s) ...  0 -> 0
FAIL  T-SET-PDF-in-document   the document did not pick the template up: (empty)
```

هر دو یک علت داشتند: پایگاه تست **صفر قرارداد** داشت.

```js
// tools/checks/settings-page.mjs:139
insert into contracts (...) select ... from contracts limit 1
```

`INSERT ... SELECT ... FROM contracts LIMIT 1` روی جدول خالی **هیچ ردیفی
نمی‌سازد** — بدون خطا. بعد تست `0` را با `0` مقایسه می‌کرد.

علت: `make-test-db.php` دادهٔ نمایشی را فقط با `VIRA_TEST_DEMO=1` می‌سازد:

```php
if (getenv('VIRA_TEST_DEMO') === '1') {
    $console->call('db:seed', ['--force' => true, '--class' => 'Database\Seeders\DemoDataSeeder']);
}
```

و من در بازسازی اخیر این پرچم را جا انداخته بودم.

`run-all.mjs` خودش محافظ دارد (تعداد `customers` را چک می‌کند)، ولی guard فقط
**کل مشتریان** را می‌شمرد، نه قراردادها. با ۶ مشتری و ۰ قرارداد، guard سبز شد.

---

## ۵. اصلاح

```php
// tools/checks/seed-pdf-templates.php
$definitions = App\Services\Pdf\PdfTemplates::definitions();
$keys = array_column($definitions, 'key');

// Remove exactly the rows this script is about to write, whatever their group.
$app->make('db')->table('settings')->whereIn('key', $keys)->delete();
```

حذف دیگر به `group` تکیه نمی‌کند، بلکه **همان کلیدهایی** را می‌نامد که در
ادامه بازنویسی می‌شوند. یک ردیف drift‌شده دیگر نمی‌تواند جان سالم به در ببرد.

**تأیید:**

| پایگاه | قبل | بعد |
|---|---|---|
| تمیز | `OK 9 templates` | `OK 9 templates` |
| آلوده (`group="general"`) | `RuntimeError: unreachable` | `OK 9 templates` |

و پایگاه بازسازی‌شده با `VIRA_TEST_DEMO=1`: **۲۴/۲۴**.

---

## ۶. درس‌ها

1. **حذف را با همان چیزی که می‌نویسی تطبیق بده.** `delete where group='pdf'` +
   `insert key in pdf.*` دو مجموعهٔ متفاوت‌اند. تا وقتی شرط حذف و کلیدهای
   نوشتن از یک منبع نمی‌آیند، همیشه یک ردیف می‌تواند وسط بماند.
2. **fixtureیی که حالت شکستش یک wasm trap است، بیشتر وقت می‌گیرد تا وقتش را
   صرفه‌جویی کند.** یک خط `wasm://` شش تست دیگر را هم پنهان کرد.
3. **guard باید همان چیزی را بشمارد که تست‌ها مصرف می‌کنند.** شمردن `customers`
   وجود `contracts` را تضمین نمی‌کند. `INSERT ... SELECT` از جدول خالی هم
   بی‌صدا موفق می‌شود — بدترین نوع شکست.
4. **پایگاه را دستی آلوده نکن.** probeهای `T-PDF-31` (`value=''`، `group` دستکاری
   شده) روی پایگاه **مشترک** `/tmp/vira-regression.sqlite` انجام شد. یک
   `make-test-db.php` تمیز مشکل را پاک کرد. هر probe باید روی کپی باشد.
