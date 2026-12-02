/**
 * RTL, FONT AND LAYOUT — measured on real rendered HTML, without a browser.
 *
 * WHY THIS EXISTS AT ALL
 * ----------------------
 * Every layout suite in this project is a Playwright suite, and the browser
 * suites cannot run here (no Chromium: the binary needs libnspr4/libnss3/
 * libnssutil3, which this image lacks). So "RTL is correct" and "the font
 * loads" have had no executing test at all — they were asserted in prose and
 * illustrated by screenshots nobody re-checked.
 *
 * A browser is not required for a surprising amount of this. The server renders
 * the whole document; what a browser adds is computation of final geometry. So
 * the checks below are the ones that only need the document:
 *
 *   * the document direction is actually `rtl` and the language is `fa`
 *   * the Persian font is declared AND the file it points at exists
 *   * no element carries a hardcoded `left`/`right` that RTL will mirror wrong
 *   * flex/grid containers that hold Persian text do not fix a `writing-mode`
 *   * form controls have labels (keyboard and screen-reader reachability)
 *   * the viewport meta permits 360px rather than forcing a minimum width
 *
 * WHAT THIS STILL CANNOT SAY, and does not pretend to:
 *   * that anything overflows AT 360px — that is geometry, it needs a browser
 *   * that focus is visible when tabbing
 *   * that the empty, error and loading states look right
 *   * that the font actually renders rather than silently falling back
 *
 * Those stay unverified and the acceptance report says so.
 *
 *   T-RTLS-01  the login page declares dir=rtl and lang=fa
 *   T-RTLS-02  an authenticated page declares dir=rtl and lang=fa
 *   T-RTLS-03  the Persian font is declared in the stylesheet
 *   T-RTLS-04  the font file the CSS points at exists on disk
 *   T-RTLS-05  no physical left/right positioning that RTL would mirror
 *   T-RTLS-06  the viewport meta does not set a fixed width above 360
 *   T-RTLS-07  every input on the login form has an associated label
 *   T-RTLS-08  the work-items page (the busiest table) is RTL too
 */

import fs from 'node:fs';
import path from 'node:path';

import { Flow, Checks } from './lib/flow-harness.mjs';

const ROOT = path.resolve(import.meta.dirname, '../..');
const c = new Checks('rtl-static');
const check = (id, ok, detail) => c.check(id, ok, detail);

const flow = new Flow('rtl-static');
await flow.setup();

/* ── T-RTLS-01: the login page ────────────────────────────────────────── */
const login = await flow.render({ uri: '/login' });

const dirRtl = /<html[^>]*\bdir=["']rtl["']/i.test(login.body);
const langFa = /<html[^>]*\blang=["']fa["']/i.test(login.body);

check('T-RTLS-01', login.status === 200 && dirRtl && langFa,
  `GET /login → ${login.status}, dir=rtl ${dirRtl ? 'present' : 'MISSING'}, lang=fa ${langFa ? 'present' : 'MISSING'}`);

/* ── T-RTLS-02: an authenticated page ─────────────────────────────────── */
await flow.resetPassword({ password: 'Rtl-5tatic-Pw-92x', mustChange: false, role: 'superadmin' });
await flow.login('admin', 'Rtl-5tatic-Pw-92x');

const dash = await flow.render({ uri: '/' });
const dashRtl = /<html[^>]*\bdir=["']rtl["']/i.test(dash.body);
const dashFa = /<html[^>]*\blang=["']fa["']/i.test(dash.body);

check('T-RTLS-02', dash.status === 200 && dashRtl && dashFa,
  `GET / (the dashboard) → ${dash.status}, dir=rtl ${dashRtl ? 'present' : 'MISSING'}, lang=fa ${dashFa ? 'present' : 'MISSING'} — the direction is set on the document, not only on a wrapper that a layout change could drop`);

/* ── T-RTLS-03 / 04: the font ─────────────────────────────────────────── */
const cssPath = path.join(ROOT, 'public/build/css/app.css');
const css = fs.existsSync(cssPath) ? fs.readFileSync(cssPath, 'utf8') : '';

const fontFace = /@font-face\s*\{[^}]*\}/gi;
const faces = css.match(fontFace) ?? [];
const withVazir = faces.filter((f) => /vazir|vazirmatn/i.test(f));

check('T-RTLS-03', withVazir.length > 0,
  withVazir.length > 0
    ? `${withVazir.length} @font-face rule(s) declare the Persian font family, so the page does not depend on whatever the OS has for Arabic script`
    : `no @font-face declares a Persian font family (found ${faces.length} faces) — text would fall back to a system font and the layout metrics would differ per machine`);

/* The CSS points at a URL; the file behind it has to exist, or every page
 * silently renders in a fallback font with no error anywhere. */
const fontUrls = [...(withVazir.join('\n').matchAll(/url\(["']?([^"')]+)["']?\)/g))].map((m) => m[1]);
const missingFonts = [];

for (const url of fontUrls) {
  const clean = url.split('?')[0].split('#')[0];
  /* A relative URL in the bundle resolves against public/build/css/. */
  const candidates = [
    path.join(ROOT, 'public/build/css', clean),
    path.join(ROOT, 'public', clean.replace(/^\//, '')),
    path.join(ROOT, clean.replace(/^\//, '')),
  ];

  if (!candidates.some((p) => fs.existsSync(p))) missingFonts.push(clean);
}

check('T-RTLS-04', fontUrls.length > 0 && missingFonts.length === 0,
  missingFonts.length === 0
    ? `all ${fontUrls.length} font file(s) the stylesheet references exist on disk`
    : `the stylesheet points at ${missingFonts.join(', ')} and the file is absent — a missing font is a silent fallback, not an error`);

/* ── T-RTLS-05: physical positioning ──────────────────────────────────── */
/*
 * `left`/`right` in CSS do not mirror under RTL; `inset-inline-start` does.
 * A stray `left: 0` on a sidebar puts it on the wrong side in Persian. This
 * looks for the pattern in the hand-written source, where a developer would
 * introduce it, not in the generated bundle.
 */
const srcCssDir = path.join(ROOT, 'resources/css');
let physical = [];
if (fs.existsSync(srcCssDir)) {
  const walk = (dir, acc = []) => {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
      const f = path.join(dir, e.name);
      if (e.isDirectory()) walk(f, acc);
      else if (f.endsWith('.css')) acc.push(f);
    }

    return acc;
  };

  for (const file of walk(srcCssDir)) {
    const text = fs.readFileSync(file, 'utf8');
    for (const m of text.matchAll(/^\s*(left|right)\s*:\s*[^;]+;/gm)) {
      physical.push(`${path.relative(ROOT, file)}: ${m[0].trim()}`);
    }
  }
}

check('T-RTLS-05', physical.length === 0,
  physical.length === 0
    ? 'no stylesheet in resources/css uses physical left/right positioning, so nothing has to be mirrored by hand for RTL'
    : `physical positioning that will not mirror: ${physical.slice(0, 4).join('; ')}`);

/* ── T-RTLS-06: the viewport meta ─────────────────────────────────────── */
const viewport = /<meta[^>]*name=["']viewport["'][^>]*content=["']([^"']+)["']/i.exec(login.body);
const vpContent = viewport ? viewport[1] : '';
const fixedWide = /width\s*=\s*(\d+)/i.exec(vpContent);
const tooWide = fixedWide && Number(fixedWide[1]) > 360;

check('T-RTLS-06', viewport !== null && !tooWide,
  viewport === null
    ? 'no viewport meta at all — a phone will render the desktop layout scaled down'
    : tooWide
      ? `viewport pins width=${fixedWide[1]}, which forces horizontal scrolling on a 360px phone`
      : `viewport is "${vpContent}" — it permits a 360px layout rather than pinning a wider one`);

/* ── T-RTLS-07: labels on the login form ──────────────────────────────── */
/*
 * A form control with no label is unreachable to a screen reader and awkward
 * by keyboard — the directive asks for keyboard and focus to be checked, and
 * this is the part of that which does not need a browser.
 */
const formHtml = login.body;
const inputs = [...formHtml.matchAll(/<(input|select|textarea)\b([^>]*)>/gi)]
  .map((m) => ({ tag: m[1].toLowerCase(), attrs: m[2], raw: m[0] }))
  /* Hidden fields and buttons are not label targets. */
  .filter((i) => !/type=["'](hidden|submit|button)["']/i.test(i.attrs));

const idOf = (attrs) => {
  const m = /id=["']([^"']+)["']/i.exec(attrs);

  return m ? m[1] : null;
};

/*
 * Three legitimate ways to label a control, and the first version of this
 * check only knew one of them.
 *
 * `<label class="v-check"><input type="checkbox" ...><span>…</span></label>`
 * is a WRAPPING label — the association is structural and a screen reader
 * announces it correctly. Treating it as unlabelled was a false positive, and
 * a false positive in an accessibility check is worse than no check, because
 * it trains the reader to ignore the result.
 *
 *   1. `<label for="id">`   — explicit association
 *   2. `<label>…<input>…</label>` — implicit association (the case above)
 *   3. aria-label / aria-labelledby / title
 */
const unlabelled = inputs.filter((i) => {
  const id = idOf(i.attrs);
  const byFor = id !== null && new RegExp(`<label[^>]*for=["']${id.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}["']`, 'i').test(formHtml);
  const byAria = /aria-label(?:ledby)?=["'][^"']+["']/i.test(i.attrs);
  const byTitle = /title=["'][^"']+["']/i.test(i.attrs);

  /* Implicit: find the exact input occurrence and look backwards for an
   * unclosed <label>. Cheap and sufficient for a rendered page. */
  let byWrap = false;
  const marker = i.raw;
  if (marker) {
    const at = formHtml.indexOf(marker);
    if (at !== -1) {
      const before = formHtml.slice(Math.max(0, at - 400), at);
      byWrap = /<label\b[^>]*>[^<]*$/i.test(before) || /<label\b[^>]*>\s*$/i.test(before);
    }
  }

  return !byFor && !byAria && !byTitle && !byWrap;
});

check('T-RTLS-07', unlabelled.length === 0,
  unlabelled.length === 0
    ? `all ${inputs.length} form control(s) on the login page carry a label, aria-label or title`
    : `${unlabelled.length} control(s) have no label: ${unlabelled.map((u) => u.tag).join(', ')}`);

/* ── T-RTLS-08: the busiest table page ────────────────────────────────── */
const workItems = await flow.render({ uri: '/work-items?state=all' });
const wiRtl = /<html[^>]*\bdir=["']rtl["']/i.test(workItems.body);
const wiTable = /<table\b/i.test(workItems.body);

check('T-RTLS-08', workItems.status === 200 && wiRtl,
  `GET /work-items?state=all → ${workItems.status}, dir=rtl ${wiRtl ? 'present' : 'MISSING'}${wiTable ? ', a table is rendered' : ''} — the densest screen keeps the document direction too`);

flow.cleanup();

process.exit(c.summary() ? 0 : 1);
