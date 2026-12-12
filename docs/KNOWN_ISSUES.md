# Known issues

Everything open, stated plainly. A system with no known issues is a system
nobody looked at.

Last reconciled: **2026-12-12**, against `tools/traceability-status.json` (97
requirements: 64 VERIFIED, 15 PARTIAL, 5 BLOCKED, 1 NOT_VERIFIED, 12
OUT_OF_SCOPE).

---

## A. Open and fixable (code)

| # | requirement | issue | what closes it |
|---|---|---|---|
| 1 | REQ-02.01 | Dashboard has 4 of the 6 KPI groups named in the brief. The missing two are defined in the source document but not rendered. | add the two cards, with a test that counts them |
| 2 | REQ-15.01 | 6 of 7 §15 configuration areas have a screen. The seventh has no UI. | screen + an effect proved somewhere other than the settings page |
| 3 | REQ-11.05 | Loading and success states are partial; empty and error states exist. | the missing states, and a test per state |
| 4 | REQ-03.05 | Duplicate detection is partial: national ID and phone, not every axis. | the remaining axes, or an explicit decision that they are out of scope |
| 5 | REQ-03.08 | The customer record is single, but credentials are not joined into it. | join the credential list into the dossier view |
| 6 | REQ-12.09 | Invoice issuance records number, amount and issue date, but not the invoice **file**. | attach the file, or decide the file is out of scope |
| 7 | REQ-01.03 | `public/uploads` is unused; uploads go to `storage/`. | either use it or document that the brief's path is superseded |
| 8 | REQ-06.07 | Confidential PDFs carry a warning on every page and are password-protected, but a human has not read the output end to end. | read one, initial it |
| 9 | REQ-09.06 | The XLSX format is proven by an independent reader; the application's own export path has not been driven through a browser. | the browser run (blocked on the browser itself — see C) |

## B. Blocked on the environment, not on the code

| # | requirement | blocked on |
|---|---|---|
| 10 | REQ-12.07 | nothing schedules the command: no cron daemon here |
| 11 | REQ-12.08 | the timezone question is genuinely open, and it is a product decision, not a bug |
| 12 | REQ-13.02 | 14 of 21 host checks need a real host |
| 13 | REQ-10.09 | the retention/scheduling/host-independence clause needs a host with cron and off-site storage |
| 14 | REQ-16.06 | WebDAV on a VPS needs a VPS |

## C. Not measured here: the visual layer

**20 suites need a browser and no browser exists in this environment.** Playwright
installs from npm; Chromium cannot be downloaded (`cdn.playwright.dev` answers
`SSL_ERROR_SYSCALL`) and the image lacks `libnspr4`/`libnss3` even if it could.
Full write-up: `docs/BROWSER_SUITE_BLOCKER.md`.

What that means in practice:

- overflow at 768/1024/1440 — **never measured by machine**
- active filter chips — **never measured**
- table-to-card reflow on phones — **never measured**
- contrast — **never measured**
- the Jalali calendar widget — **never measured**
- the review iframe and asset-origin checks — **never measured**

The visual layer *has* been reviewed by hand on 63 routes
(`docs/audits/VISUAL_ACCEPTANCE_RECORD.json`), and **zero pages are ACCEPTED** —
reviewed is not accepted. Anyone quoting a "pages accepted" number for this
project is quoting something that does not exist.

## D. Deferred by decision, not by omission

`OUT_OF_SCOPE` (12): §16 modules and the WordPress-fork clauses. These were
decided out, with the decision recorded in
`docs/FINAL_IMPLEMENTATION_DECISION_REGISTER.md`. They are not "coming soon" and
no screen advertises them.

## E. Things that look like issues and are not

| observation | why it is correct |
|---|---|
| `REQ-01.04` is NOT_VERIFIED | the requirement says "no dependency on the main site"; absence of a dependency cannot be proven by a test, only by inspection — and it was inspected |
| "دسترسی‌های پروژه" is greyed out | it is project-scoped and cannot be one page; the menu item says where it lives |
| the dashboard shows an amount on a کارتابل row | deliberate — the manager reads the list, not only the dashboard |
| deleted files still appear in history | deletion is archival, on purpose |
| a contract that ended yesterday is not in "نزدیک به انقضا" | that card means *approaching* expiry, not *past* it |

---

## How this list is kept honest

`tools/checks/requirements-reconcile.mjs` and
`tools/checks/docs-integrity.mjs` fail when this file's numbers disagree with
`tools/traceability-status.json`. If a row here is closed and this file is not
updated, the suite fails. That is the point.
