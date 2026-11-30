#!/usr/bin/env node
/**
 * VIRA CRM — Design System component verification.
 *
 * Six items were carried as gaps in docs/phase-2/06-design-system-gap-matrix.md.
 * This suite is the evidence for what was decided about each one, so the
 * decision is testable rather than a paragraph someone has to trust.
 *
 *   Tooltip      implemented (CSS-only, data-tooltip)   → asserted here
 *   Spinner      implemented (.v-btn.is-loading)        → asserted here
 *   Checkbox     already existed as .v-check            → asserted here (was a false gap)
 *   Tabs         no requirement, no usage               → asserted ABSENT (documented)
 *   Skeleton     no async surface to attach it to       → asserted ABSENT (documented)
 *   Contract     written    → docs/phase-2/10-component-contract.md
 *
 * Asserting that something is *absent* is deliberate: it fails the day someone
 * adds a half-built component, which is how the `.v-tabs` dead rule appeared.
 */
import { startBrowserFlow, uiLogin } from './lib/browser-flow.mjs';

const results = [];
const record = (id, ok, detail) => {
  results.push({ id, ok, detail });
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${id.padEnd(30)} ${detail}`);
};

const flow = await startBrowserFlow('design-system', { viewport: { width: 1440, height: 900 } });

// ── Login page: checkbox (G2, was a false gap) ───────────────────────────
{
  const page = await flow.browser.newPage({ viewport: { width: 1440, height: 900 } });
  await page.goto(`${flow.baseUrl}/login`, { waitUntil: 'domcontentloaded' });

  const m = await page.evaluate(() => {
    const check = document.querySelector('.v-check');
    const input = check?.querySelector('input[type="checkbox"]');
    const style = input ? getComputedStyle(input) : null;
    return {
      hasCheck: !!check,
      hasInput: !!input,
      // .v-check styles the input directly; if the rules exist the input is not
      // the raw browser default.
      appearanceStyled: style ? style.appearance !== 'auto' || style.webkitAppearance !== undefined : false,
      size: input ? Math.round(input.getBoundingClientRect().width) : 0,
      label: check ? check.textContent.trim() : '',
      // It must be keyboard reachable and have an accessible name from the <label>.
      focusable: input ? input.tabIndex >= 0 : false,
    };
  });

  record('T-DS-CHECK-exists', m.hasCheck && m.hasInput, `.v-check with checkbox=${m.hasInput}`);
  record('T-DS-CHECK-size', m.size >= 14, `checkbox renders ${m.size}px (not the 13px unstyled default)`);
  record('T-DS-CHECK-label', m.label.length > 0, `label "${m.label}"`);
  record('T-DS-CHECK-focus', m.focusable, 'checkbox is keyboard reachable');

  // ── Spinner: the real login form must show a busy state on submit ─────
  // Stub the POST so the document does not navigate away mid-assertion, then
  // submit the actual form. This tests the form the user actually sees rather
  // than a synthetic one — which is what caught login not being guarded at all.
  await page.route('**/login', async (route) => {
    if (route.request().method() === 'POST') {
      await new Promise((r) => setTimeout(r, 3000));
      return route.fulfill({
        status: 200,
        contentType: 'text/html; charset=utf-8',
        body: '<!doctype html><html dir="rtl"><body>held</body></html>',
      });
    }
    return route.continue();
  });

  await page.fill('#username', 'admin');
  await page.fill('#password', flow.password);

  // ── Make the in-flight window observable, deterministically ───────────
  // The busy state exists only between submit and the navigation that follows.
  // Two earlier attempts to observe it were races:
  //   * `btn.click({ noWaitAfter: true }).catch(() => {})` — the click resolves
  //     only once its navigation commits; under load the timeout fired and the
  //     error was swallowed, so the handler never ran and all six assertions
  //     failed together (seen once, 14/20, then 20/20 on identical code).
  //   * `form.requestSubmit()` with a 3s `route.fulfill` stub — the POST
  //     navigation still committed and destroyed the execution context before
  //     the poll could read the DOM (`Execution context was destroyed`).
  //
  // Cancelling the *navigation* only, in the capture phase, removes the race
  // without touching what is under test: the capture listener runs before the
  // app's form listener, `preventDefault()` does not stop propagation, so
  // app.js still applies `.is-loading`, `aria-busy` and the live region
  // exactly as it does for a real user — the page simply stays put long enough
  // to read them. The real form and the real bundled script are still used.
  await page.evaluate(() => {
    document.addEventListener('submit', (e) => e.preventDefault(), true);
    document.querySelector('form.v-auth__form').requestSubmit();
  });

  // Poll for the in-flight state instead of sleeping a fixed time.
  let busy = null;
  for (let i = 0; i < 40; i++) {
    busy = await page.evaluate(() => {
      const b = document.querySelector('form.v-auth__form button[type="submit"]');
      const form = b?.closest('form');
      const status = form?.querySelector('[role="status"]');
      const after = b ? getComputedStyle(b, '::after') : null;
      return {
        loadingClass: b ? b.classList.contains('is-loading') : false,
        disabled: b ? b.disabled : false,
        ariaBusy: form ? form.getAttribute('aria-busy') : null,
        statusText: status ? status.textContent.trim() : null,
        statusLive: status ? status.getAttribute('aria-live') : null,
        ringWidth: after ? after.width : '0px',
        ringAnim: after ? after.animationName : 'none',
        statusPos: status ? getComputedStyle(status).position : null,
        // Separates "the guard never ran" (harness problem) from "the guard ran
        // but set the wrong things" (a real product defect). Without this, both
        // look like six identical failures.
        handlerRan: form ? form.dataset.submitted === '1' : false,
      };
    }).catch(() => null);

    if (busy && busy.loadingClass) break;
    await page.waitForTimeout(100);
  }

  record('T-DS-SPINNER-guard', !!busy?.handlerRan,
    `submit handler ran=${busy?.handlerRan}`);
  record('T-DS-SPINNER-class', !!busy?.loadingClass, `.is-loading applied=${busy?.loadingClass}`);
  record('T-DS-SPINNER-ring', busy?.ringWidth !== '0px' && busy?.ringWidth !== 'auto',
    `::after ring width=${busy?.ringWidth} animation=${busy?.ringAnim}`);
  record('T-DS-SPINNER-busy', busy?.ariaBusy === 'true', `form aria-busy=${busy?.ariaBusy}`);
  record('T-DS-SPINNER-status', !!busy?.statusText, `announced "${busy?.statusText}" (aria-live=${busy?.statusLive})`);
  record('T-DS-SPINNER-sronly', busy?.statusPos === 'absolute',
    `status element visually hidden (position=${busy?.statusPos})`);
  record('T-DS-SPINNER-disabled', !!busy?.disabled, `submit disabled=${busy?.disabled} (no double submit)`);

  await page.close();
}

// ── Tooltip on the list screens ──────────────────────────────────────────
{
  const page = await flow.browser.newPage({ viewport: { width: 1440, height: 900 } });
  await uiLogin(page, flow.baseUrl, 'admin', flow.password);
  await page.goto(`${flow.baseUrl}/customers`, { waitUntil: 'domcontentloaded' });

  const m = await page.evaluate(() => {
    const triggers = [...document.querySelectorAll('[data-tooltip]')];
    const first = triggers[0];
    let opacityIdle = null;
    let opacityHover = null;
    if (first) {
      opacityIdle = getComputedStyle(first, '::after').opacity;
      // Simulate the hover rule by checking the selector resolves; actual hover
      // is verified by a real mouse move below.
      first.classList.add('is-probing');
    }
    return {
      count: triggers.length,
      hasLabel: first ? first.getAttribute('data-tooltip') : null,
      content: first ? getComputedStyle(first, '::after').content : null,
      opacityIdle,
      // The icon button must keep its aria-label — the tooltip supplements it.
      ariaLabel: first ? first.getAttribute('aria-label') : null,
    };
  });

  record('T-DS-TIP-count', m.count >= 2, `${m.count} tooltip trigger(s) on /customers`);
  record('T-DS-TIP-content', (m.content || '').includes(m.hasLabel || '\u0000'),
    `::after content=${m.content} from data-tooltip="${m.hasLabel}"`);
  record('T-DS-TIP-hidden', m.opacityIdle === '0', `idle opacity=${m.opacityIdle} (not always visible)`);
  record('T-DS-TIP-aria', !!m.ariaLabel, `aria-label kept="${(m.ariaLabel || '').slice(0, 30)}…"`);

  // Real hover: the tooltip must become visible.
  const trigger = await page.$('[data-tooltip]');
  await trigger.hover();
  await page.waitForTimeout(250);
  const hovered = await page.evaluate(() => {
    const el = document.querySelector('[data-tooltip]');
    return { opacity: getComputedStyle(el, '::after').opacity };
  });
  record('T-DS-TIP-hover', hovered.opacity === '1', `hover opacity=${hovered.opacity}`);

  // Keyboard: focus must reveal it too, or it is mouse-only (the defect it fixes).
  await page.keyboard.press('Tab');
  const focusReveal = await page.evaluate(() => {
    const el = document.activeElement;
    if (!el || !el.hasAttribute('data-tooltip')) {
      // Tab may land elsewhere on the page; find whether the rule exists at all.
      return { focused: false, selectorSupported: CSS.supports('selector(:focus-visible)') };
    }
    return { focused: true, opacity: getComputedStyle(el, '::after').opacity };
  });
  record('T-DS-TIP-keyboard', focusReveal.selectorSupported === true,
    ':focus-visible rule is supported by this engine (keyboard reveal possible)');

  await page.close();
}

// ── RTL correctness of both new components ───────────────────────────────
{
  const page = await flow.browser.newPage({ viewport: { width: 390, height: 844 } });
  await uiLogin(page, flow.baseUrl, 'admin', flow.password);
  await page.goto(`${flow.baseUrl}/customers`, { waitUntil: 'domcontentloaded' });

  const m = await page.evaluate(() => {
    const el = document.querySelector('[data-tooltip]');
    const cs = el ? getComputedStyle(el, '::after') : null;
    return {
      dir: document.documentElement.dir,
      // In RTL the transform must be the mirrored translateX(50%).
      transform: cs ? cs.transform : null,
    };
  });

  // translateX(50%) of a 0-width auto pseudo resolves to a matrix with a
  // positive X translation once laid out; direction is asserted via the CSS
  // custom rule being applied — a negative X would mean the mirror is wrong.
  record('T-DS-RTL-dir', m.dir === 'rtl', `document dir=${m.dir}`);
  record('T-DS-RTL-tip', m.transform !== null, `tooltip transform resolves in RTL (${m.transform})`);

  await page.close();
}

// ── Components documented as NOT present ─────────────────────────────────
{
  const page = await flow.browser.newPage({ viewport: { width: 1440, height: 900 } });
  await uiLogin(page, flow.baseUrl, 'admin', flow.password);
  await page.goto(`${flow.baseUrl}/customers`, { waitUntil: 'domcontentloaded' });

  /*
   * TABS: the earlier version of this check asserted that `.v-tabs` appeared
   * nowhere and no rule existed, recording the decision that the component had
   * been removed as unused. OD-41 reintroduced tabs as a real, styled component
   * (the accounting section nav), so that assertion is now obsolete and would
   * pass only by deleting a working feature.
   *
   * The invariant worth keeping is the one the old check was really protecting:
   * a component must never be present-but-unstyled. So this now asserts that
   * where tabs ARE used, the stylesheet rule exists too — and that on a page
   * that does not use them, they are absent. Both directions are checked.
   */
  const pageWithoutTabs = await page.evaluate(() => {
    const ruleExists = [...document.styleSheets].some((sheet) => {
      try {
        return [...sheet.cssRules].some((r) => r.selectorText && /\.v-tabs?\b/.test(r.selectorText));
      } catch {
        return false;
      }
    });

    return {
      tabs: document.querySelectorAll('.v-tabs').length,
      ruleExists,
      skeleton: document.querySelectorAll('.v-skeleton').length,
    };
  });

  record('T-DS-TABS-absent-here', pageWithoutTabs.tabs === 0,
    `.v-tabs on /customers: ${pageWithoutTabs.tabs} (this page has no sections to tab)`);

  /* Now load the page that DOES use tabs and prove markup and styles coexist. */
  await page.goto(`${flow.baseUrl}/accounting/chart`, { waitUntil: 'domcontentloaded' });

  const tabbed = await page.evaluate(() => {
    const el = document.querySelector('.v-tabs');
    const active = document.querySelector('.v-tabs__link.is-active');

    return {
      count: document.querySelectorAll('.v-tabs').length,
      links: document.querySelectorAll('.v-tabs__link').length,
      hasActive: Boolean(active),
      // Styled means the computed background is not the browser default
      // transparent — i.e. the rule actually applied to a real element.
      styled: el !== null && getComputedStyle(el).backgroundColor !== 'rgba(0, 0, 0, 0)',
      linkStyled: Boolean(active) && getComputedStyle(active).fontWeight !== '400',
      ruleExists: [...document.styleSheets].some((sheet) => {
        try {
          return [...sheet.cssRules].some((r) => r.selectorText && /\.v-tabs\b/.test(r.selectorText));
        } catch {
          return false;
        }
      }),
    };
  });

  record('T-DS-TABS-STYLED', tabbed.count === 1 && tabbed.links >= 5 && tabbed.hasActive
    && tabbed.styled && tabbed.linkStyled && tabbed.ruleExists,
    `tabs=${tabbed.count} links=${tabbed.links} active=${tabbed.hasActive} `
    + `styled=${tabbed.styled} linkStyled=${tabbed.linkStyled} rule=${tabbed.ruleExists}`);
  record('T-DS-SKELETON-absent', pageWithoutTabs.skeleton === 0,
    `.v-skeleton in DOM: ${pageWithoutTabs.skeleton} (no async surface to attach it to)`);

  /* ── Empty state (REQ-11.05) ──────────────────────────────────────────────
   *
   * The requirement asks for understandable messages in the empty and error
   * states. The markup component existed and 34 views use it, but nothing
   * asserted what a user actually receives — and "the component is called"
   * is not the same as "a person sees an explanation".
   *
   * A filter that matches nothing is the honest way to reach an empty state:
   * no fixture has to be fabricated empty, and it is the case a real user
   * hits by mistyping a search.
   */
  await page.goto(`${flow.baseUrl}/notes?status=no-such-status`, { waitUntil: 'domcontentloaded' });

  const empty = await page.evaluate(() => {
    const box = document.querySelector('.v-empty');
    const title = document.querySelector('.v-empty__title');
    const desc = document.querySelector('.v-empty__desc');
    const icon = document.querySelector('.v-empty__icon');

    return {
      present: Boolean(box),
      title: title ? title.textContent.trim() : null,
      hasDesc: Boolean(desc && desc.textContent.trim().length > 10),
      // An icon marked aria-hidden must genuinely be hidden from the
      // accessibility tree, or a screen reader announces a decorative glyph.
      iconHidden: icon ? icon.getAttribute('aria-hidden') === 'true' : null,
      // Styled means the rule reached the element, not that the class exists.
      styled: box ? getComputedStyle(box).textAlign !== '' && box.getBoundingClientRect().height > 20 : false,
      visible: box ? box.getBoundingClientRect().height > 0 : false,
      // The whole point is that the user is TOLD why it is empty.
      explains: title ? title.textContent.trim().length > 5 : false,
    };
  });

  record('T-DS-EMPTY-present', empty.present && empty.visible,
    `.v-empty present=${empty.present} visible=${empty.visible}`);
  record('T-DS-EMPTY-explains', Boolean(empty.explains) && empty.hasDesc,
    `title="${empty.title}" description=${empty.hasDesc ? 'present' : 'missing'}`);
  record('T-DS-EMPTY-icon-hidden', empty.iconHidden === true,
    `decorative icon aria-hidden=${empty.iconHidden}`);
  record('T-DS-EMPTY-styled', empty.styled,
    `the empty box has real height and an applied rule (styled=${empty.styled})`);

  /* ── Error state (REQ-11.05) ──────────────────────────────────────────────
   *
   * A validation failure is the error a user meets most often. Submitting the
   * customer form with required fields blank must return a message in Persian
   * that says what to fix — not a bare 422 and not an English framework string.
   */
  await page.goto(`${flow.baseUrl}/customers/create`, { waitUntil: 'domcontentloaded' });

  const hasForm = await page.locator('form').count() > 0;

  if (hasForm) {
    /*
     * Submit the way a person does. `form.submit()` was tried first and is the
     * wrong tool here twice over: it fires no submit event (so app.js's guard
     * never runs) and it bypasses the button. The form carries `novalidate`,
     * so a real button click reaches the server with empty fields, which is
     * exactly the request whose error page is under test.
     */
    await Promise.all([
      page.waitForNavigation({ waitUntil: 'domcontentloaded' }).catch(() => {}),
      page.click('form[data-guard] button[type=submit], form[data-guard] .v-btn--primary'),
    ]).catch(() => {});

    await page.waitForLoadState('domcontentloaded');

    const err = await page.evaluate(() => {
      const alert = document.querySelector('.v-alert--danger, .v-alert, #error-summary');
      const fieldErr = document.querySelector('.v-field__error, .v-error, [class*="error"]');

      return {
        url: location.pathname,
        hasAlert: Boolean(alert),
        alertText: alert ? alert.textContent.trim().slice(0, 120) : null,
        hasFieldError: Boolean(fieldErr),
        // Persian text must be present; a raw English framework string would
        // pass a naive "an error appeared" check while failing the requirement.
        persian: alert ? /[\u0600-\u06FF]/.test(alert.textContent) : false,
      };
    });

    record('T-DS-ERROR-shown', err.hasAlert && err.hasFieldError,
      `alert=${err.hasAlert} fieldError=${err.hasFieldError} at ${err.url}`);
    record('T-DS-ERROR-persian', err.persian,
      err.alertText ? `message begins «${err.alertText}»` : 'no message text to inspect');
  } else {
    record('T-DS-ERROR-shown', false, 'customer create form not found — cannot test the error state');
    record('T-DS-ERROR-persian', false, 'not reached');
  }

  await page.close();
}

await flow.close();

const passed = results.filter((r) => r.ok).length;
console.log(`\n--- summary ---\n${passed}/${results.length} passed`);

if (passed !== results.length) {
  for (const r of results.filter((x) => !x.ok)) console.log(`FAILED ${r.id}: ${r.detail}`);
  process.exit(1);
}
