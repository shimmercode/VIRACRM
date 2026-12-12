# رویهٔ پذیرش G-3 — DNS، HTTPS، گواهی

**وضعیت فعلی:** ⛔ **BLOCKED** — دامنه و گواهی واقعی وجود ندارد
**تاریخ:** ۲۰۲۶-۱۲-۱۰ · **commit:** `2063f89`

> **تفکیک صادقانه:** آنچه در این محیط اثبات شد، رفتار **برنامه** زیر TLS است
> (TLS-C واقعاً اجرا شد). آنچه اثبات نشد، **زیرساخت** است: DNS، گواهی واقعی،
> SNI، و تمدید. این سند دومی را پوشش می‌دهد و **PASS نمی‌دهد**.

---

## ۰. تفکیک: چه چیزی اثبات شده و چه چیزی نه

| لایه | موضوع | وضعیت |
|---|---|---|
| **برنامه** | Trusted proxy، کوکی Secure، HSTS از app، هدرهای TLS | ✅ **PASS** (`TLS-C` واقعی، `TLS-F` منطق) |
| **زیرساخت** | DNS، گواهی، chain، SNI، redirect، تمدید | ⛔ **BLOCKED** — نیازمند دامنهٔ واقعی |

**این تفکیک مهم است:** برنامه درست رفتار می‌کند، ولی «برنامه درست است» با
«سایت با HTTPS بالا می‌آید» یکی نیست.

---

## ۱. پیش‌نیازهای اجرا

| مورد | لازم |
|---|---|
| دامنه | یک دامنه/زیردامنهٔ Staging که DNS آن قابل تغییر باشد |
| گواهی | واقعی — Let's Encrypt یا CA تجاری — **self-signed کافی نیست** |
| دسترسی | امکان تنظیم رکورد DNS + دسترسی به پنل گواهی |
| میزبان | Staging، **نه Production** |

**بدون این‌ها هیچ بندی از این سند اجرا نمی‌شود.**

---

## ۲. شش بند پذیرش

### G-3-1 · DNS

```bash
dig +short <staging-domain> A
dig +short <staging-domain> AAAA
dig +short www.<staging-domain> CNAME
```

| معیار PASS | شاهد لازم |
|---|---|
| رکورد A به IP صحیح اشاره کند | خروجی `dig` |
| propagation کامل باشد | `dig @8.8.8.8` و `@1.1.1.1` یکسان |
| AAAA اگر وجود ندارد، عمدی باشد | ثبت صریح |
| `www` رفتار درستی داشته باشد (redirect یا CNAME) | خروجی `dig` + `curl -I` |

- [ ] PASS

---

### G-3-2 · HTTPS و TLS Handshake

```bash
curl -sS -o /dev/null -w '%{http_code} %{ssl_verify_result}\n' \
     --tlsv1.2 https://<staging-domain>/
curl -sS -o /dev/null -w '%{http_code} %{ssl_verify_result}\n' \
     --tlsv1.3 https://<staging-domain>/
openssl s_client -connect <staging-domain>:443 -servername <staging-domain> \
        -tls1_2 </dev/null 2>/dev/null | grep -E "Protocol|Cipher|Verify return code"
```

| معیار PASS | شاهد لازم |
|---|---|
| TLS 1.2 و 1.3 کار کنند | `Protocol` در خروجی |
| `ssl_verify_result` = **۰** | صفر یعنی گواهی تأیید شد |
| `Verify return code: 0 (ok)` | زنجیره کامل است |
| TLS 1.0/1.1 **رد** شوند | `openssl` با `-tls1` باید شکست بخورد |

- [ ] PASS

---

### G-3-3 · Certificate Chain

```bash
openssl s_client -connect <staging-domain>:443 -servername <staging-domain> \
        -showcerts </dev/null 2>/dev/null | grep -E "^ *[0-9]+ s:|^ *i:"
```

| معیار PASS | شاهد لازم |
|---|---|
| زنجیره: leaf → intermediate → root | سه سطح در خروجی `s:`/`i:` |
| **intermediate نصب شده باشد** | بدون آن، برخی کلاینت‌ها (اندروید قدیمی) شکست می‌خورند |
| root متعلق به CA معتبر باشد | نام CA در خروجی |
| `verify error` = ۰ | `Verify return code: 0` |

> **چرا مهم است:** «مرورگر من کار می‌کند» اثبات زنجیره نیست. مرورگرها
> intermediate را cache می‌کنند؛ کلاینت تازه (اپ موبایل، curl) این کار را
> نمی‌کند.

- [ ] PASS

---

### G-3-4 · SNI

```bash
# همان IP، دو نام متفاوت — باید دو گواهی متفاوت برگرداند
openssl s_client -connect <ip>:443 -servername <staging-domain> </dev/null 2>/dev/null \
    | openssl x509 -noout -subject
openssl s_client -connect <ip>:443 -servername other.<staging-domain> </dev/null 2>/dev/null \
    | openssl x509 -noout -subject
```

| معیار PASS | شاهد لازم |
|---|---|
| SNI درست شناخته شود | گواهی متناسب با نام برگردد |
| بدون SNI رفتار امن باشد | یا رد شود یا گواهی پیش‌فرض درست |
| دامنه‌های دیگر روی همان IP خراب نشوند | |

- [ ] PASS

---

### G-3-5 · Redirect از HTTP به HTTPS

```bash
curl -sSI http://<staging-domain>/ | head -5
curl -sSI http://<staging-domain>/login | head -5
```

| معیار PASS | شاهد لازم |
|---|---|
| کد **۳۰۱** یا **۳۰۸** برگردد | `HTTP/1.1 301` |
| `Location: https://…` باشد | هدر در خروجی |
| مسیر حفظ شود | `/login` → `https://…/login` |
| بدون loop | دنبال‌کردن redirect پایان یابد |
| گزینهٔ HSTS | فقط **بعد از** تأیید همه‌چیز روشن شود — §۳ |

> **هشدار HSTS:** اگر `Strict-Transport-Security` با `max-age` بزرگ و
> `includeSubDomains` قبل از تأیید کامل روشن شود، **بازگشت سخت است** —
> مرورگر تا پایان max-age فقط HTTPS را می‌پذیرد. در Staging `max-age` کوچک
> (۶۰ ثانیه) بگذارید، و در Production فقط بعد از عبور از همهٔ بندهای این سند.

- [ ] PASS

---

### G-3-6 · اعتبار و تمدید گواهی

```bash
echo | openssl s_client -connect <staging-domain>:443 -servername <staging-domain> \
        2>/dev/null | openssl x509 -noout -dates -issuer -subject
```

| معیار PASS | شاهد لازم |
|---|---|
| `notAfter` بیش از ۳۰ روز آینده | خروجی `-dates` |
| روش تمدید **مستند** باشد (ACME / پنل / دستی) | نام روش در گزارش |
| **یک تمدید واقعی آزمایش شود** یا زمان‌بند تأیید شود | cron/پنل |
| هشدار پیش از انقضا وجود داشته باشد | |

> **چرا «تمدید واقعی»:** گواهی‌ای که ۹۰ روز اعتبار دارد و تمدیدش تست نشده،
> در روز ۹۱ سایت را می‌خواباند. **تمدید آزمایش‌شده، شاهد است؛ تمدید
> امیدوارانه، نه.**

- [ ] PASS

---

## ۳. معیار PASS برای G-3

G-3 فقط با **همهٔ** موارد PASS می‌شود:

- [ ] شش بند بالا با شاهد مستند (خروجی دستورات پیوست)
- [ ] دامنه و گواهی **واقعی** — نه self-signed، نه دامنهٔ آزمایشی
- [ ] زنجیره کامل با intermediate نصب‌شده
- [ ] تمدید آزمایش یا زمان‌بند تأییدشده
- [ ] در Staging، نه Production

---

## ۴. شاهد وضعیت فعلی (BLOCKED)

در این محیط:
- هیچ دامنه‌ای تخصیص نیافته
- هیچ گواهی واقعی وجود ندارد
- `curl https://example.com` از سندباکس **بلاک** است (egress allowlist)

آنچه **اثبات شد** (TLS-C در `TLS_PROXY_ACCEPTANCE.md`): برنامه پشت یک
TLS terminator واقعی، کوکی `Secure` می‌گذارد، هدرهای proxy را باور می‌کند،
و — از زمان بستن `REQ-10.05` — **HSTS را هم خودش می‌فرستد، اما فقط وقتی
درخواست مطمئن باشد**. **این رفتار برنامه است، نه اعتبار زیرساخت.**

> **تفکیک لایه‌ها (مهم):** برنامه `Strict-Transport-Security: max-age=31536000`
> را روی پاسخ‌های TLS می‌گذارد. این هدر **جایگزین** تنظیم nginx نیست:
> `max-age` از اولین پاسخ معتبر شروع می‌شود و اگر مسیرهای http پیش از آن
> باز باشند، همان مسیرها بی‌محافظت می‌مانند. ریدایرکت ۳۰۱ از http به https
> کار nginx است و باید پیش از هر چیز فعال شود. بدون `includeSubDomains` و
> بدون `preload` (این محصول روی هاست اشتراکی نصب می‌شود).
> اثبات: `security-headers` — `SH-hsts-tls`، `SH-hsts-plain`، `SH-hsts-no-subdomains`.
