# Why 20 suites fail here, and what unblocks them

**Short version:** they need a browser. This sandbox can install Playwright but
cannot download Chromium, so they cannot execute. They are not skipped and they
are not reported as passes — `run-all.mjs` counts them as failures, which is the
honest accounting.

## The 20

```
ui-modules  ui-shots-auth  ui-shots  login-shots  table-cards  credential-shots
version-shots  overflow-1024  filter-chips  regression-matrix  console-perf
a11y  calendar  review-authz  review-embed  asset-origin  asset-basepath
unstyled  tls-proxy(browser half)  security-headers(browser half)
```

## What was actually tried

| step | result |
|---|---|
| `npm install playwright@1.66.0` | **works** — 2 packages, registry.npmjs.org is reachable |
| `npx playwright install chromium` | **fails** — `Download failure, code=1` |
| `curl https://cdn.playwright.dev/` | **`curl: (35) SSL_ERROR_SYSCALL`** |
| `ldconfig -p \| grep libnss3` | **0** — the shared libraries are absent too |

So there are two independent blockers, and the first one is fatal on its own:

1. **The download host is blocked.** `cdn.playwright.dev` and
   `playwright.download.prss.microsoft.com` refuse connections from this
   sandbox, with the same `SSL_ERROR_SYSCALL` signature that blocks
   `repo.packagist.org`. No binary can be fetched.
2. **The image lacks the runtime libraries.** Even with a binary, Chromium needs
   `libnspr4`, `libnss3` and `libnssutil3`. `ldconfig` finds none of them, and
   there is no package manager access to install them.

The check scripts say this themselves rather than failing mysteriously:

```
Error: playwright-core not found. Set VIRA_PLAYWRIGHT to a directory containing
it. (Separate blocker: even with the package present, chromium.launch() needs
the shared libraries libnspr4/libnss3/libnssutil3, which this image lacks.)
```

## What closes it

Two commands on a host with network access and a normal Linux userland:

```sh
npm install playwright
npx playwright install --with-deps chromium
```

Then re-run:

```sh
node tools/checks/run-all.mjs
```

`--with-deps` is the part that matters: it installs the `libnspr4`/`libnss3`
set along with the browser. Without a working browser, the 20 suites above
cannot be evidence, and no report should cite them as if they were.

## What this does NOT excuse

The remaining assertions in those suites — overflow at 1024 px, active filter
chips, table-to-card reflow, contrast, the Jalali calendar widget, the review
iframe — have **never been measured in this environment by any run**. A
previous round recorded some of them as passing; whatever produced those
numbers was not a browser executing those scripts here. Treat the visual layer
as reviewed-by-hand (63 routes, see `docs/audits/VISUAL_ACCEPTANCE_RECORD.json`)
and unverified-by-machine.
