# یادداشت انتشار — Vira CRM 1.0.0

**تاریخ انتشار:** ۲ آذر ۱۴۰۵ · **نسخه:** ۱٫۰٫۰
**Commit:** `492c791` · **شاخه:** `arena/3b43de84-viracrm`

---

## این نسخه چیست

بستهٔ نصب کامل روی cPanel. شامل `vendor/` (۸۱ بسته)، دارایی‌های ساخته‌شده
(CSS/JS/فونت)، و Installer وب.

**حکم:** `FINAL APPROVED` صادر **نشده است**. دلیل در
[`PRODUCTION-ACCEPTANCE-REPORT.md`](PRODUCTION-ACCEPTANCE-REPORT.md) §۱ آمده:
نصب روی Staging cPanel واقعی انجام نشده، چون به هاست دسترسی نداریم.
بسته از نظر ساختار و خودآزمایی سالم است، ولی «نصب‌شده روی cPanel» ادعایی است
که بدون cPanel قابل اثبات نیست.

---

## تغییرات این نسخه

### ابزار پذیرش — بازنویسی برای هاست بدون SSH

| مورد | قبل | حالا |
|---|---|---|
| Collector | `tools/staging/collect-evidence.sh` (bash) | `tools/staging/cpanel/collect-evidence.php` |
| Verifier | `tools/staging/verify-evidence.mjs` (Node) | `tools/staging/cpanel/verify-evidence.php` |
| اجرا | ترمینال | **Advanced → Cron Jobs**، یک بار |
| پیش‌نیاز روی هاست | `bash` + Node ۱۸ | فقط PHP CLI ۸٫۳ |
| تعداد probe | ۴۱ | ۷۸ |
| حکم | فقط Gateها | Gateها **و** الزامات — هر دو در exit code |
| اثبات ضد PASS کاذب | ۵ آزمون در فایل جدا | ۱۴ آزمون + `simulate-cpanel-host.php` |

**سه یافتهٔ واقعی که خودِ آزمون‌ها پیدا کردند** (همه در محیط توسعه، با اجرای
واقعی — نه با بازبینی کد):

1. **Verifier الزامات را چاپ می‌کرد و نادیده می‌گرفت.** بسته‌ای که `.env` را
   روی HTTP سرو می‌کرد، `ext-intl` نداشت و Installer باز بود، `exit 0` و
   «هر Gate گذشت» می‌داد. پنج آزمون منفی (T8..T12) درست همین را می‌کوبیدند.
2. **`REQ-10.09-retention` روی هاست سالم FAIL می‌داد.** مقدار را از
   `artisan tinker` می‌پرسید و `laravel/tinker` در `composer.json` نیست —
   دستور روی بستهٔ پذیرفته‌شده وجود ندارد.
3. **`REQ-12.08-timezone` روی نصب دستی FAIL می‌داد.** نصب‌کننده این کلید را
   می‌نویسد ولی `.env.example` ندارد؛ حالا غیبت آن SKIPPED با دلیل است، نه
   FAIL — و مقدار نامعتبر همچنان FAIL.

به‌علاوه هنگام آزمون آرشیو ساخته‌شده سه اشکال بسته‌بندی پیدا شد: پوشهٔ ابزار
توسط `walk()` هرس می‌شد، `vendor/` برای `Normalizer` به
`tools/dev/intl-stub.php` وابسته بود (و `tools/` در بسته نیست ⇒ fatal روی
هاست بدون `ext-intl`)، و `storage/staging-evidence/` با
`.collector.done` با خود بسته می‌شد (اجرای اول اپراتور «already collected»
می‌گرفت). هر سه اصلاح و با استخراج دوبارهٔ بسته آزموده شدند.


### نصب

| مورد | قبل | حالا |
|---|---|---|
| منطقهٔ زمانی | `'UTC'` هاردکد در `config/app.php` | `env('APP_TIMEZONE','UTC')` + پرسش در Installer |
| مدت نگهداری پشتیبان | `config/vira.php` = ۷/۴/۶، غیرقابل تغییر | سه تنظیم `backup.retain_*` + پرسش در Installer |
| بررسی `ext-intl` | **غایب** از preflight | `FAIL` با مسیر دقیق اصلاح در cPanel |
| گروه تنظیمات «پشتیبان‌گیری» | بدون عنوان ⇒ نمایش `backup` خام | «پشتیبان‌گیری» |

### اصلاحاتی که در مسیر ساخت پیدا شد

**۱. بسته ۱۰۳٫۵ MB بود و قابل تحویل نبود.** سقف آپلود Google Drive ۱۰۰ MB و
cPanel File Manager ۵۰–۱۰۰ MB است. اندازه‌گیری نشان داد ۸۸ MB آن فونت‌های
غیرلاتین mPDF است (Sun-ExtA/B خط چینی، UnBatang کره‌ای، Aegyptus هیروگلیف)
که Vira CRM هرگز رندر نمی‌کند — محصول فقط Vazirmatn را از
`docs/assets/fonts` جاسازی می‌کند. به‌علاوه ۶۳ MB مستندات داخلی
(اسکرین‌شات‌های audit، evidence، گزارش‌های فاز) همراه بسته می‌رفت.

**نتیجه: ۱۰۳٫۵ MB ← ۲۳٫۶۸ MB**، و بسته برابر ۱۲/۱۲ probe نصب سالم ماند.
PDF فارسی پس از کاهش هم تأیید شد (Vazirmatn با `FontFile2` + `ToUnicode`).

**۲. `runPhp()` فاقد `DB_DATABASE` بود.** دو probe در `pdf-flow` بدون دیتابیس
اجرا می‌شدند و از هر چه shell صدور داده بود ارث می‌بردند. `T-PDF-31` یک ردیف
`settings` را خالی می‌کند و حذف می‌کند تا ثابت کند هشدار محرمانگی از بین
نمی‌رود — و این کار را روی **دیتابیس مشترک** انجام می‌داد، نه کپی flow.
بدون متغیر هم به wasm trap می‌خورد. حالا `DB_DATABASE` پیش‌فرض صریح است و هر
دو probe با `flow.db` اجرا می‌شوند. **هش دیتابیس مشترک قبل و بعد یکسان ماند.**

**۳. `settings-page` فهرست کلیدها را حدس می‌زد.** وقتی `flow.queryAll` نبود،
از چهار کلید هاردکد استفاده می‌کرد. افزودن سه تنظیم جدید payload را ناقص کرد،
سرور درست refuse کرد، و هشت check **محصول** را متهم کرد. حالا `queryAll()`
وجود دارد و fallback حذف شده — نبودنش خطا می‌دهد، نه «کمتر تست کردن».

**۴. آرشیو metadata کامپوزر نداشت — و تست آن را نمی‌دید.** `vendor/` از
`tools/dev/restore-vendor.py` می‌آمد که `installed.json` نمی‌نویسد. نتیجه:
`package:discover` (بند پذیرش §۵) فایل را نمی‌یافت، فهرست خالی برمی‌گرداند،
`exit 0` می‌داد و **صفر بسته** کشف می‌کرد. `T-ZIP-03` هم پاس می‌شد چون فقط
پوشه‌ها را می‌شمرد. Builder حالا `installed.json` را از `composer.lock`
بازمی‌سازد و تست حالا نبودنش را FAIL می‌کند — با هر دو دستکاری اثبات شد.

**۵. فرمانی در راهنما وجود نداشت.** `vira:backup --force` در ۵ جا نوشته شده
بود، از جمله یک خط crontab. آن دستور گزینهٔ `--force` ندارد. اصلاح شد و بعد
همهٔ ۱۰ دستور `artisan` و همهٔ گزینه‌های نام‌برده در راهنما خودکار بررسی شدند.

**۶. `storage/app/pdf-tmp` وارد بسته شده بود.** ۳۳۳ فایل + ۱۱۲ ورودی. رندر
PDF راهنما وسط کار قطع شده بود و mPDF پوشهٔ موقتش را پاک نکرده بود. به
denylist اضافه شد: **۸٬۱۴۶ ← ۷٬۷۰۱ entry**.

**۷. بسته، نسخهٔ قبلیِ خودش را داخل خودش حمل کرد.** پوشهٔ `google_drive/` که
مرحلهٔ آپلود آن را می‌سازد در denylist نبود، و یک کپی ۲۴٫۸ مگابایتی از build
قبلی وارد build جدید شد: **۲۳٫۷ ← ۴۷٫۴ مگابایت**، در حالی که تعداد entry فقط
دو تا تغییر کرد. همان حسابِ سرانگشتی سرنخ بود: دو برابر شدن بایت با entry تقریباً
ثابت یعنی یک فایل بزرگ، نه هزاران فایل.

دو محافظ اضافه شد، چون یکی کافی نبود: denylist برای `google_drive/`، و در
Builder یک **گارد ساختاری** که اصلاً اجازهٔ ساخت نمی‌دهد اگر آرشیو یک ZIP تودرتو
داشته باشد یا فایلی بزرگ‌تر از ۸ مگابایت (بزرگ‌ترین ورودی مشروع: ۳٫۳ مگابایت).
هر دو با بازسازی همان شرایط آزموده شدند و هر دو **امتناع** کردند.

**۸. `seed-pdf-templates.php` با `group` حذف می‌کرد و با `key` می‌نوشت.**
یک ردیف drift‌شده جان سالم به در می‌برد و insert روی unique key trap می‌کرد
(پیام گم می‌شد، هشت check پشتش می‌افتاد). حذف حالا همان کلیدها را می‌نامد.

### مستندات

- `CPANEL-INSTALLATION-GUIDE-FA.md` — راهنمای گام‌به‌گام فارسی (۱۵ بخش)
- `CPANEL-INSTALLATION-GUIDE-FA.pdf` — همان سند، ۲۶ صفحه، فارسی راست‌به‌چپ
- `RELEASE-NOTES-FA.md` — این فایل
- `PRODUCTION-ACCEPTANCE-REPORT.md` — گزارش پذیرش

---

## آزمون

| مورد | نتیجه |
|---|---|
| سوئیت کامل (۱۱۱) | **۱۱۱/۱۱۱** |
| Assertion | **۲٬۵۶۴/۲٬۵۶۴** |
| Skip | **۰** |
| ZIP install probe | **۱۲/۱۲** |
| Requirements | ۸۰ VERIFIED · ۵ BLOCKED · ۱۲ OUT_OF_SCOPE · ۰ PARTIAL |
| PDF محرمانه | ۴ صفحه، ۷ ویژگی، band غیرقابل‌حذف |
| PDF راهنما | ۲۶ صفحه، ساختار معتبر |

---

## محدودیت‌های شناخته‌شده

1. **بازیابی MySQL دستی است.** `vira:restore` روی MySQL فایل را با ۷ gate
   تأیید می‌کند و بعد می‌گوید با `mysql` کلاینت اجرا کنید. بازنویسی دیتابیس
   زنده بدون سرور برای تأیید، ریسکی است که فرمان نمی‌پذیرد. راهنما §۱۴.
2. **`RetentionPolicy` سطح سالانه ندارد.** OD-35 مقدار «۳۰/۱۵/۷/۳» ثبت کرده
   بود؛ کد فقط سه سطح روزانه/هفتگی/ماهانه دارد. Installer سه عدد می‌پرسد و
   سطح چهارم ساخته **نشده** — چون افزودنش یک قابلیت جدید است، نه رفع ایراد.
3. **WebDAV مقصد پیکربندی ندارد** مگر روی VPS جدا. راهنما §۹٫۴.

---

## ارتقا از نسخهٔ قبلی

راهنمای کامل: `CPANEL-INSTALLATION-GUIDE-FA.md` §۱۳.

```bash
cd ~/vira-crm && php artisan vira:backup   # FIRST
cd ~ && mv vira-crm vira-crm.old
# extract the new ZIP as vira-crm
cp vira-crm.old/.env vira-crm/.env
cp -r vira-crm.old/storage/app/* vira-crm/storage/app/
cd vira-crm && php artisan migrate --force
php artisan config:cache && php artisan route:cache && php artisan view:cache
php artisan vira:install-check
```

**`.env` را هرگز از ZIP جدید برندارید** — `APP_KEY` و کلیدهای رمزنگاری شما
در آن نیست.
