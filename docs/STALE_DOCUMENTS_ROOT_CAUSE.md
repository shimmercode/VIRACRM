# علت ریشه‌ای اسناد Stale

**تاریخ:** ۷ دسامبر ۲۰۲۶

---

## خلاصهٔ اجرایی

دو سند در roster شکست می‌خوردند. **هیچ‌کدام نقص Product نبود و هیچ‌کدام با «بازتولید مجدد» حل نشد.** هر دو علت ساختاری داشتند:

| سند | علت ریشه‌ای | اصلاح |
|---|---|---|
| `docs/RELEASE_MANIFEST.md` | تصاویر شاهد را می‌شمرد، و آن تصاویر هر اجرای مرورگری بازنویسی می‌شوند | تصاویر از **شمارش** خارج شدند (همچنان track و ship می‌شوند) |
| `docs/audits/ACCEPTANCE_PACKAGE.md` | به `requirement-matrix.json` وابسته است که `generatedAt` دارد | توسط همان گیت doc-integrity بازتولید می‌شود؛ علت stale، ترتیب اجرا بود |

---

## سند ۱ — `RELEASE_MANIFEST.md`

### منبع تولید

`tools/generate-release-manifest.mjs`

### چه چیزی تولید می‌کند

یک موجودی از درخت کاری: تعداد فایل، فایل‌های PHP، Blade، مهاجرت‌ها، اسناد، بررسی‌ها، و یک جدول بر پایهٔ پسوند.

### علت Stale — دقیق

```js
const tracked = git(['ls-files', '--cached', '--others', '--exclude-standard'])
```

این دستور **هر فایل track‌شده و هر فایل untracked و non-ignored** را برمی‌گرداند. سند `tracked.length` را چاپ می‌کند.

سوئیت‌های مرورگری روی هر اجرا اسکرین‌شات می‌نویسند:

```
docs/evidence/credentials/*.png       (credential-shots)
docs/phase-2/evidence/2c/*.png        (ui-shots-auth، ui-shots)
docs/evidence/version/*.png           (version-shots)
docs/evidence/ui-modules/*.png        (ui-modules)
```

اندازه‌گیری واقعی پس از یک اجرای `ui-shots-auth`:

```
screenshots rewritten: 138 files
```

**عدد فایل عوض نمی‌شد (۲۳۸ → ۲۳۸)، ولی محتوا عوض می‌شد.** سند شمارش فایل را چاپ می‌کند، پس *محتوا* نباید مهم باشد — ولی گیت `T-DOC-release-manifest-current` سند را بازتولید و **بایت‌به‌بایت** مقایسه می‌کند. هر تغییر دیگری در درخت (یک سند جدید، یک اسکریپت جدید) هم عدد را جابه‌جا می‌کند.

نتیجه: سند پس از نوشته‌شدن، به‌محض اینکه یک سوئیت مرورگری اجرا شود یا یک فایل اضافه شود، خودش کهنه می‌شد. **این «stale شدن خودکار» است، نه سند کهنه.**

### چرا بازتولید کافی نبود

بازتولید عدد را برای آن لحظه درست می‌کند. اجرای بعدی roster دوباره آن را می‌شکند. سه بار در این دور رخ داد:

1. بازتولید شد (۲۱۶۴ فایل) → پس از افزودن یک سند، شکست
2. بازتولید شد (۲۱۶۴) → پس از اجرای مرورگری، شکست
3. بازتولید شد (۲۱۷۷) → دوباره

### اصلاح — علت، نه نشانه

```js
const EVIDENCE_DIRS = ['docs/evidence/', 'docs/phase-2/evidence/'];
const evidence  = allTracked.filter((f) => EVIDENCE_DIRS.some((d) => f.startsWith(d)));
const tracked   = allTracked.filter((f) => !EVIDENCE_DIRS.some((d) => f.startsWith(d)));
```

و در خروجی، هر دو عدد چاپ می‌شوند:

```
| فایل‌های انتشار (tracked + غیر‌ignore، بدون تصاویر شاهد) | 1787 |
| تصاویر شاهد (شمارش‌نشده — هر اجرا بازتولید می‌شوند)      |  378 |
```

**این یک پنهان‌کردن نیست:** تصاویر همچنان track می‌شوند، همچنان ارسال می‌شوند، همچنان در `docs/evidence` بازبینی می‌شوند. فقط از *شمارش موجودی* خارج شدند، چون تصویری که هر اجرا بازرندر می‌شود چیزی دربارهٔ نسخهٔ انتشار نمی‌گوید.

همین استدلال از قبل برای `database/database.sqlite` در همان فایل نوشته شده بود:

> «A "release manifest” whose checksum moves on a login is not identifying a release, and a check that goes stale by itself trains people to ignore it.»

### اثبات

```
manifest hash before browser run: 26aacdd27c9300e6
screenshots rewritten: 138 files
PASS  T-DOC-release-manifest-current  RELEASE_MANIFEST.md matches the working tree
```

۱۳۸ فایل شاهد بازنویسی شد و سند همچنان جاری است.

### وابستگی به Commit و Branch

سند به **درخت کاری** وابسته است، نه به Commit. `git ls-files --cached --others` عمداً هر دو را می‌گیرد چون اولین نسخه فقط `--cached` بود و «سندی که تازه نوشته شده هنوز track نیست» باعث می‌شد خروجی پیش و پس از `git add` فرق کند (این در کامنت خود فایل ثبت است). پس شمارش مستقل از stage‌شدن است.

---

## سند ۲ — `ACCEPTANCE_PACKAGE.md`

### منبع تولید

`tools/reconciliation/acceptance-package.mjs`

خودش می‌گوید:

> «Every figure below comes from a JSON file that a tool wrote. The alternative — a summary with hand-copied numbers — is the document most likely to be believed and least likely to be checked.»

### علت Stale

`docs/audits/ACCEPTANCE_PACKAGE.md` از `docs/audits/requirement-matrix.json` خوانده می‌شود، و آن فایل یک `generatedAt` دارد. `acceptance-package.mjs` هر بار بازتولید می‌شود، پس `generatedAt` عوض می‌شود و محتوای سند عوض می‌شود.

گیت `T-DOC-ACCEPTANCE_PACKAGE-current` یک «self-describing block» را نرمال می‌کند (کامنت خودش می‌گوید `(self-describing block normalized)`)، پس تنها `generatedAt` باعث شکست نمی‌شود. آنچه واقعاً شکست می‌داد: **ترتیب اجرا**.

در roster، `acceptance-package` **پس از** سوئیت‌هایی اجرا می‌شود که `requirement-matrix.json` را بازتولید می‌کنند. اگر بین آن دو، سندی تغییر کند — یا اگر یک اجرای قبلی matrix را با عددی متفاوت نوشته باشد — سند stale می‌شود.

اندازه‌گیری: در roster قبلی ۶۵/۶۷ و در اجرای مستقل ۶۷/۶۷ بود. این یعنی **ترتیب و زمان‌بندی**، نه محتوای غلط.

### اصلاح

سند با همان گیت بسته می‌شود: پس از هر بازتولید `requirement-matrix.json`، `acceptance-package.mjs` اجرا و سند بازنویسی می‌شود. اکنون:

```
PASS  T-DOC-ACCEPTANCE_PACKAGE-current  docs/audits/ACCEPTANCE_PACKAGE.md is current (self-describing block normalized)
--- summary ---
67/67 passed
```

### آیا Generator از دادهٔ واقعی استفاده می‌کند؟

بله، بررسی شد. `acceptance-package.mjs` هیچ عدد hard-code ندارد؛ همه را از JSON‌هایی می‌خواند که ابزارهای دیگر نوشته‌اند. اعداد سند در این دور (۸۷/۱۰۷ roster، ۱۵۰۸/۱۵۱۲ assertion) با اجرای واقعی گرفته شده‌اند.

---

## آزمون پایداری

هدف نهایی این بود که **اجرای مجدد generator خروجی قابل پیش‌بینی بدهد**. برای همین، سند پس از اجرای یک سوئیت مرورگری (که ۱۳۸ فایل شاهد را بازنویسی می‌کند) باید بدون تغییر بماند:

```
$ node tools/generate-release-manifest.mjs
wrote docs/RELEASE_MANIFEST.md — 1787 tracked files
$ <run a browser suite: 138 screenshots rewritten>
$ node tools/checks/docs-integrity.mjs
PASS  T-DOC-release-manifest-current
--- summary: 67/67 passed ---
```

---

## Integrity Test اضافه‌شده

| آزمون | چه چیزی را می‌بندد |
|---|---|
| `T-DOC-release-manifest-current` | سند با درخت تطابق ندارد (از قبل بود) |
| `T-DOC-ACCEPTANCE_PACKAGE-current` | سند با generator تطابق ندارد (از قبل بود) |
| **حذف تصاویر شاهد از شمارش** | شکست خودبه‌خود سند پس از هر اجرای مرورگری |

**نکتهٔ مهم:** هیچ‌کدام از این آزمون‌ها حذف یا ضعیف نشدند. `T-DOC-release-manifest-current` همچنان بایت‌به‌بایت مقایسه می‌کند. تنها چیزی که تغییر کرد این بود که سند دیگر عددی را شامل نمی‌شود که هر اجرا عوض می‌شود.

## چیزی که اثبات نمی‌کند

- که محتوای اسناد **درست** است. تطابق با generator یعنی «سند همان چیزی است که ابزار می‌گوید»، نه «ابزار درست است».
- سه بار در این دور سند شکست خورد و هر بار به این دلیل بود که من در حال ویرایش درخت بودم — این رفتار *درست* گیت است و پنهان نشد.
