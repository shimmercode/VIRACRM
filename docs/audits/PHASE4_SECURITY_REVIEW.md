# PHASE 4 — Security review

Every claim below was produced by reading the code and running the check that
covers it. Where a category produced no finding, the method is stated so the
next reader can repeat it rather than trust the conclusion.

Environment: PHP 8.3.36 (php-wasm 3.1.65), Laravel 12.40.0, SQLite. The four
security suites below drive `tools/http-render.php` through the real kernel —
they are not mock tests.

| suite | result |
|---|---|
| `tools/checks/security-headers.mjs` | **16/16** |
| `tools/checks/security-throttle-idor.mjs` | **12/12** |
| `tools/checks/security-deployment.mjs` | **16/16** |
| `tools/checks/authz-flow.mjs` | **11/11** |

---

## 1. SQL injection — no finding

Searched for every raw-SQL escape hatch:

```
DB::(select|statement|unprepared|raw)   containing a $-interpolation
whereRaw / orderByRaw / havingRaw / selectRaw
```

No occurrence passed user input into a SQL string. All queries go through the
query builder or Eloquent bindings.

## 2. Cross-site scripting — three `{!! !!}` sites, all verified safe

| file | expression | why it is safe |
|---|---|---|
| `resources/views/components/icon.blade.php` | `{!! $svg !!}` | `$svg` is looked up in a fixed table of 41 inline icons; nothing from a request reaches it |
| `resources/views/settings/index.blade.php` | `{!! $tokenHelp !!}` | comes from `PdfTemplates::tokens()`, a constant map; the `docType` index is restricted by a `DOC_TYPES` allowlist and an `^pdf\.([a-z]+)\.(title\|notice\|footer)$` regex |
| `resources/views/customers/…` | `{!! $errState !!}` | a literal, selected from a fixed set |

A defect **was** found in the icon component, in the fallback chain rather than
the escaping: `$paths[$name] ?? $paths['circle'] ?? '<svg…>'`. The table holds 41
icons and `circle` is not one of them, so the middle term never resolved and the
dead code implied a default that did not exist. Removed; the literal fallback is
the only default now.

## 3. Security headers — present on every response

Observed on `/login` through the real kernel:

```
x-content-type-options: nosniff
x-frame-options: DENY
referrer-policy: same-origin
x-permitted-cross-domain-policies: none
permissions-policy: …
content-security-policy: default-src 'self'; img-src 'self' data:;
  style-src 'self' 'unsafe-inline'; script-src 'self'; font-src 'self';
  form-action 'self'; frame-ancestors 'none'; base-uri 'self'; object-src 'none'
cache-control: must-revalidate, no-cache, no-store, private
```

Cookie scope, the `Secure` flag and the caching policy are each asserted
separately in `security-headers.mjs` and `security-deployment.mjs`.

## 4. Mass assignment — no finding

- Every model under `app/Models` declares `$fillable` or `$guarded`. The single
  file without a guard is `app/Models/Concerns/HasDomainConstraints.php`, which
  is a trait, not a model.
- No `$guarded = []` anywhere.
- `$request->all()` does not appear in `app/` at all, so no controller can pour
  a raw payload into a model. `->create()/->fill()/->update()` are never called
  with `$request->all()`/`input()`/`except()`/`only()`.
- The privileged columns that *are* fillable — `created_by`, `granted_by`,
  `uploaded_by` — are only ever assigned from `$request->user()->id`, a service
  method that takes a `User`, or `Auth::id()`. A request cannot forge audit
  attribution.

## 5. Path traversal — no finding

Uploads are the only place a client controls a string that could look like a
path, so the treatment was read line by line.

`AttachmentService` builds the stored path as:

```
{category}/{YYYY}/{MM}/{uuid}.{extension}
```

- `$uuid` is `Str::uuid()`, not derived from the upload.
- `$extension` is `self::ALLOWED[$mime]` — a fixed map from an allowlisted MIME
  type. The client's filename contributes nothing, so `../../x.php` cannot
  change the extension.
- `$category` passes through `preg_replace('/[^a-z0-9_-]/i', '', …)` before use,
  so separators and dots cannot survive.

The client filename is kept only as a display label and passes
`safeOriginalName()`, which removes `\r`, `\n` and `\0` (header injection),
applies `basename()` (traversal), strips leading dots (hidden files on Unix) and
truncates to 180 characters. On download the name is sanitised again and both
`Content-Disposition` parameters escape `"` and `\`.

The path read on download comes from the database row, never from the request.

## 6. Authorization — enforced at the route, verified from outside

`authz-flow.mjs` signs in as a `viewer` and attempts direct URL access. Every
attempt is refused with a Persian 403, and the refusal is an authorization
decision rather than a redirect to `/login` — which proves the session was valid
and the policy refused, not that the user was simply anonymous.

```
T-AZ-05  GET  /customers/create   -> 403
T-AZ-06  GET  /contracts/create   -> 403
T-AZ-08  POST /customers          -> 403
T-AZ-09  POST /customers/1 (DELETE)-> 403
```

Route definitions carry `->middleware('permission:…')` per verb, so the
permission is checked before the controller runs.

## 7. IDOR — no finding

`security-throttle-idor.mjs` confirms a second user cannot read or write another
user's records: reads and writes both return 404/403, and the refusal is again a
policy decision rather than a login redirect.

## 8. CSRF — enforced

A POST without a token returns **419**, and the same POST with a valid token is
processed (302). Both directions are asserted, so the check cannot pass by
refusing every POST.

> This is only observable outside `APP_ENV=testing`: `VerifyCsrfToken::handle()`
> short-circuits on `runningInConsole() && runningUnitTests()`. See §9.

## 9. Two harness defects found while verifying the above

Both looked like product failures and were not. They are recorded here because a
security check that cannot fail is worse than no check.

### 9.1 `flow-login` could never pass

`run-all.mjs` spread `SUITE_ENV` — `APP_ENV=testing` — into every suite, which
made CSRF inert, so `T-AUTH-05` saw 302 where it requires 419. Same command, one
variable: `APP_ENV=testing` → 302, `APP_ENV=local` → 419. The suite now pins
`APP_ENV=local` and keeps `SUITE_ENV` for the database and `APP_KEY`.

### 9.2 `resolve-vendor.py --verify` rejected a valid tree

`needed` held mangled keys (`psr--log`) and checked only the flat layout. The
nested layout (`vendor/psr/log`) is what Composer uses and what
`reconstruct-vendor.py` writes, so a good tree was reported as missing all six
packages. It now holds real Composer names and accepts either layout.

### 9.3 A missing `.env` made every security suite audit an error page

Without `APP_KEY`, every request answered **500** with
`Cache-Control: no-cache, private` and none of the security headers — so
`security-headers.mjs` reported "no CSRF token on /login" against an error page.
The prerequisites are now in `docs/REPRODUCIBLE_TEST_RUNBOOK.md`.

---

## What this review does not cover

These are outside PHASE 4's scope and are unchanged in the release verdict:

- MySQL, Apache, cron and TLS are absent from this sandbox, so behaviour under
  the production stack is **unverified**, not verified-good.
- No load or concurrency testing was performed.
- `docs/ci/guards.yml.proposed` is not active; CI is not wired.
