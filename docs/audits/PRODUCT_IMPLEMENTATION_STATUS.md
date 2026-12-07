# وضعیت پیاده‌سازی محصول

> تولیدشده از `docs/audits/REQUIREMENT_STATUS_SPLIT.json`.
> این گزارش فقط دربارهٔ **وجود کد** است. دربارهٔ درستی رفتار چیزی نمی‌گوید؛
> آن در `REQUIREMENT_TEST_COVERAGE.md` و `DEPLOYMENT_READINESS.md` است.

| وضعیت پیاده‌سازی | تعداد | معنی |
|---|---:|---|
| `CODE_PRESENT` | 114 | کدی که الزام را پوشش می‌دهد وجود دارد |
| `CODE_PARTIAL` | 5 | بخشی از الزام پیاده شده، بخشی نه |
| `CODE_BLOCKED` | 2 | پیاده‌سازی به تصمیم یا محیط بیرونی وابسته است |
| **جمع** | **121** | |

## الزامات ناقص — و دقیقاً چه چیزی کم است

| REQ | الزام | چه چیزی کم است |
|---|---|---|
| `REQ-۲-03` | — | The warning window is configurable — contracts.expiry_warning_days, default 30, read by Contract::displayStatus() and the dashboard. But the requireme |
| `REQ-۱۱-03` | — | Forms are sectioned (fieldset + v-fsection) and the customer is recorded once and reused — the contract form reads the customer from the dossier rathe |
| `REQ-۱۴-08` | — | Permission denial is enforced in the controllers before data is fetched, and the audit attribution suite proves denial for the routes it covers. What  |
| `REQ-۱۵-01` | — | The expiry warning window is adjustable (contracts.expiry_warning_days, default 30). The requirement asks for both the duration AND the number of warn |
| `REQ-۱۵-05` | — | Templates exist for the contract, the project, the credential sheet and the payslip — but only the contract template is editable in the product. The o |

## الزامات مسدود

| REQ | الزام | مسدود به چه |
|---|---|---|
| `REQ-۶-10` | — | The implementation exists — EnvelopeEncrypter and CredentialVault, reveal permission-gated and audited. It cannot be exercised in this review environm |
| `REQ-۱۰-06` | — | A password policy exists (Laravel Password rule on self-service change, is_active refusal on login), but "use a secure connection" and "deactivate acc |

## آنچه این عددها نمی‌گویند

`CODE_PRESENT` یعنی کدی هست که به این الزام پاسخ می‌دهد. یعنی **رفتار درست
است** — نه. ۸۷ الزام `CODE_PRESENT` هستند و تست اجراشده ندارند. شمردن
«۱۱۴ پیاده‌شده» به‌عنوان پیشرفت، همان خطایی است که این پاس برای حذفش انجام
می‌شود.

