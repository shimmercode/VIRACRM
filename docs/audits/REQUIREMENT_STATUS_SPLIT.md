# تفکیک وضعیت الزامات — سه ستون به‌جای یک کلمه

> تولیدشده توسط `tools/reconciliation/status-split.mjs`. هر ستون قاعدهٔ صریح دارد
> که در کد نوشته شده است؛ هیچ ردیفی با حدس طبقه‌بندی نمی‌شود.

## چرا این سند وجود دارد

ماتریس فاز ۱ برای هر الزام یک ستون `status` دارد و ۱۱۴ ردیف از ۱۲۱ `IMPLEMENTED`
است. آن یک کلمه سه کار را با هم انجام می‌داد:

| پرسش | ستون این سند |
|---|---|
| کسی کدش را نوشته؟ | Implementation |
| تستی روی آن اجرا شده؟ | Test |
| شاهدی هست که بازبین ببیند؟ | Evidence |

فقط یکی از این سه همان چیزی است که «تأییدشده» برای کارفرما معنا می‌دهد.

## منبع ستون Test — اجرای واقعی، نه کلیدواژه

- ردیف‌ها: **121**
- شاهد اجراشده (تست یا اندازه‌گیری): **28**
- شاهد از جنس منبع کد: **93**
- **تأییدشده به معنای دقیق** (تست اجراشده و شاهد اجراشده): **28**

یعنی از ۱۲۱ الزام، 28 ردیف هم تست اجراشده دارد و هم شاهد اجراشده.
بقیه — حتی وقتی کد هست و درست کار می‌کند — با اجرا تأیید نشده‌اند.

### تصحیح یک ادعای قبلی

نسخهٔ اول این سند نوشت «۶ از ۱۲۱» و ستون Test را از **کلیدواژه‌های متن شاهد**
می‌ساخت: هر جا کلمهٔ test یا عددی مثل ۱۲/۱۲ بود، `TEST_EXECUTED`. آن یک اندازه‌گیری
نبود، یک جستجوی متنی بود — و عددی تولید کرد که شبیه واقعیت خوانده می‌شد.

همان زمان استدلال کرده بودم «PHPUnit نیست، پس تست‌ها اجرا نمی‌شوند». نیمهٔ اول
درست بود، نتیجه‌گیری غلط: مخزن `tests/run.php` دارد، با یک shim که امضای
assertionهای PHPUnit را تقلید می‌کند. وقتی اجرا شد، 52 کلاس تست با 2287 assertion و 0 شکست اجرا شد.

ستون Test اکنون از `docs/audits/TEST_SUITE_EVIDENCE.json` خوانده می‌شود که
`tools/checks/suite-evidence.mjs` از خروجی JSON همان اجرا می‌نویسد. ردیفی
`TEST_EXECUTED` می‌گیرد که یک کلاس تست نام‌برده برایش اجرا و PASS شده باشد — نه
اینکه در متنش کلمهٔ test آمده باشد.

## شمارش‌ها

| Implementation | تعداد |
|---|---:|
| `CODE_PRESENT` | 114 |
| `CODE_PARTIAL` | 5 |
| `CODE_BLOCKED` | 2 |

| Test | تعداد |
|---|---:|
| `NO_TEST_DECIDED` | 55 |
| `TEST_EXECUTED` | 28 |
| `NO_TEST` | 38 |

| Evidence | تعداد |
|---|---:|
| `EVIDENCE_SOURCE` | 93 |
| `EVIDENCE_EXECUTED` | 28 |

## ردیف‌هایی که شاهد اجراشده دارند

| الزام | Implementation | Test | Evidence |
|---|---|---|---|
| `REQ-۳-01` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۳-02` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-01` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-02` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-05` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-07` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-08` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-09` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-10` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-11` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-12` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-13` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-14` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-15` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-16` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-17` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-18` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-19` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۵-20` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۶-01` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۶-02` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۶-05` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۶-09` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۷-01` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۷-04` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۷-08` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۱۰-04` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |
| `REQ-۱۰-05` | CODE_PRESENT | TEST_EXECUTED | EVIDENCE_EXECUTED |

## ردیف‌هایی که تست دارند ولی اینجا اجرا نشده‌اند

`tests/` بیست‌وهشت فایل دارد و PHPUnit در این سندباکس نیست. این تست‌ها کد
واقعی‌اند که ادعا می‌کنند، و هیچ ادعایی از آن‌ها سنجیده نشده.

هیچ — با این قاعدهٔ تطبیق، ردیفی به تست موجود وصل نشد.

## قید این سند

طبقه‌بندی `TEST` بر پایهٔ **متن شاهد** است، نه بر پایهٔ اجرا. اگر شاهد کلمهٔ
«test» یا یک عدد داشته باشد، `TEST_EXECUTED` می‌گیرد. این یک جانشین است، نه
اندازه‌گیری — و آن را باید همین‌جا گفت، چون خودِ همین سند دربارهٔ فاصلهٔ بین
«گفته شد» و «انجام شد» است.

گام بعدی که این قید را برمی‌دارد: اجرای `tests/` روی هاستی با PHPUnit و ثبت
نتیجهٔ هر تست در همین فایل. تا آن روز، `TEST_EXECUTED` یعنی «شاهد ادعای اجرا
می‌کند»، نه «کسی دید که اجرا شد».

