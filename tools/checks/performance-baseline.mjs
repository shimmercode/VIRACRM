#!/usr/bin/env node
/**
 * VIRA CRM — performance baseline: real browser timings across the five viewports.
 *
 * WHY THIS EXISTS
 * ---------------
 * The audit brief asks for a measured performance baseline before any change is
 * made, on five viewports (390 / 430 / 768 / 1024 / 1440), with Lab and Field
 * reported separately and every measurement citable (tool, version, environment,
 * route, network, date). Nothing in the repository produced such a record. The
 * existing console-perf suite asserts that pages load within a generous budget;
 * it does not report the numbers.
 *
 * WHAT IS MEASURED
 *   · Navigation Timing + Paint Timing + Layout Shift, read from the page itself
 *     through the Performance APIs the browser actually implements.
 *   · LCP via PerformanceObserver, which is how the metric is defined; the
 *     observer is installed before navigation so no candidate is missed.
 *   · TTFB, DOMContentLoaded and load as the browser timed them.
 *   · Transfer bytes per page and per resource type, from the Resource Timing
 *     API — this is what separates "the CSS is 200 KB" from "the page costs
 *     600 KB over the wire".
 *
 * WHAT IS NOT CLAIMED
 *   These are LAB numbers: one machine, a PHP-WASM interpreter, loopback, no
 *   network latency, no CDN. They are comparative (before vs after, page vs
 *   page) and they are not Field data. Field numbers require real users; the
 *   report states that rather than inventing a p75.
 *
 * Usage:
 *   node tools/checks/performance-baseline.mjs --out /tmp/perf-before.json
 *   node tools/checks/performance-baseline.mjs --label after --out ...
 */
import fs from 'node:fs';
import path from 'node:path';
import { startBrowserFlow, uiLogin } from './lib/browser-flow.mjs';

const arg = (flag, dflt = null) => {
  const i = process.argv.indexOf(flag);
  return i > -1 && process.argv[i + 1] ? process.argv[i + 1] : dflt;
};

const LABEL = arg('--label', 'baseline');
const OUT = arg('--out', `/tmp/perf-${LABEL}.json`);
const ITERATIONS = Number(arg('--iterations', '3'));

/* The five viewports the brief names, in the brief's order. */
const VIEWPORTS = [
  { name: '390', width: 390, height: 844, mobile: true },
  { name: '430', width: 430, height: 932, mobile: true },
  { name: '768', width: 768, height: 1024, mobile: false },
  { name: '1024', width: 1024, height: 768, mobile: false },
  { name: '1440', width: 1440, height: 900, mobile: false },
];

/* The pages a user actually walks through. Detail pages use real seeded ids. */
const PAGES = [
  ['login', '/login'],
  ['dashboard', '/'],
  ['customers-list', '/customers'],
  ['customer-detail', '/customers/1'],
  ['contracts-list', '/contracts'],
  ['projects-list', '/projects'],
  ['project-detail', '/projects/1'],
  ['work-items', '/work-items'],
  ['organization', '/organization'],
  ['payroll', '/payroll'],
  ['audit', '/audit'],
];

/*
 * Installed before every navigation. Everything here is read from the browser's
 * own Performance APIs; nothing is estimated in Node.
 */
const COLLECTOR = () => {
  window.__vira = { lcp: 0, cls: 0, lcpElement: '' };
  try {
    new PerformanceObserver((list) => {
      for (const e of list.getEntries()) {
        window.__vira.lcp = e.startTime;
        window.__vira.lcpElement = (e.element && (e.element.tagName || '').toLowerCase()) || '';
        if (e.element && e.url) window.__vira.lcpElement += '@' + e.url.split('/').pop();
      }
    }).observe({ type: 'largest-contentful-paint', buffered: true });
  } catch { /* older engine: LCP stays 0 and is reported as unavailable */ }
  try {
    new PerformanceObserver((list) => {
      for (const e of list.getEntries()) {
        if (!e.hadRecentInput) window.__vira.cls += e.value;
      }
    }).observe({ type: 'layout-shift', buffered: true });
  } catch { /* ditto */ }
};

const collect = () => {
  const nav = performance.getEntriesByType('navigation')[0] || {};
  const paints = Object.fromEntries(
    performance.getEntriesByType('paint').map((p) => [p.name, p.startTime]),
  );
  const res = performance.getEntriesByType('resource');

  const byType = {};
  for (const r of res) {
    const t = r.initiatorType || 'other';
    byType[t] = byType[t] || { count: 0, transfer: 0, decoded: 0 };
    byType[t].count += 1;
    byType[t].transfer += r.transferSize || 0;
    byType[t].decoded += r.decodedBodySize || 0;
  }

  return {
    ttfb: nav.responseStart ?? 0,
    dcl: nav.domContentLoadedEventEnd ?? 0,
    load: nav.loadEventEnd ?? 0,
    fcp: paints['first-contentful-paint'] ?? 0,
    lcp: window.__vira.lcp,
    lcpElement: window.__vira.lcpElement,
    cls: window.__vira.cls,
    documentTransfer: nav.transferSize ?? 0,
    documentDecoded: nav.decodedBodySize ?? 0,
    resourceCount: res.length,
    resourceTransfer: res.reduce((a, r) => a + (r.transferSize || 0), 0),
    byType,
  };
};

const median = (xs) => {
  if (!xs.length) return 0;
  const s = [...xs].sort((a, b) => a - b);
  const m = Math.floor(s.length / 2);
  return s.length % 2 ? s[m] : (s[m - 1] + s[m]) / 2;
};

const flow = await startBrowserFlow('performance-baseline', {
  viewport: { width: 1440, height: 900 },
});

const { browser, baseUrl, password, chromium } = flow;
const rows = [];

try {
  for (const vp of VIEWPORTS) {
    const context = await browser.newContext({
      viewport: { width: vp.width, height: vp.height },
      deviceScaleFactor: vp.mobile ? 3 : 1,
      isMobile: vp.mobile,
      hasTouch: vp.mobile,
    });
    const page = await context.newPage();
    await page.addInitScript(COLLECTOR);

    /* Log in once per viewport; the login page itself is measured logged-out. */
    await uiLogin(page, baseUrl, 'admin', password);

    for (const [name, url] of PAGES) {
      const samples = [];

      for (let i = 0; i < ITERATIONS; i++) {
        if (name === 'login') {
          /* Measure the login page on a fresh context so the session cookie
             does not redirect us to the dashboard. */
          const anon = await browser.newContext({
            viewport: { width: vp.width, height: vp.height },
            isMobile: vp.mobile,
            hasTouch: vp.mobile,
          });
          const p2 = await anon.newPage();
          await p2.addInitScript(COLLECTOR);
          await p2.goto(baseUrl + url, { waitUntil: 'load' });
          await p2.waitForTimeout(150);
          samples.push(await p2.evaluate(collect));
          await anon.close();
        } else {
          await page.goto(baseUrl + url, { waitUntil: 'load' });
          await page.waitForTimeout(150);
          samples.push(await page.evaluate(collect));
        }
      }

      /* Report the median run: the middle of three, not the best of three. */
      const pick = (k) => median(samples.map((s) => s[k]));
      const last = samples[samples.length - 1];

      rows.push({
        label: LABEL,
        viewport: vp.name,
        page: name,
        url,
        iterations: ITERATIONS,
        ttfb: Math.round(pick('ttfb')),
        fcp: Math.round(pick('fcp')),
        lcp: Math.round(pick('lcp')),
        lcpElement: last.lcpElement,
        dcl: Math.round(pick('dcl')),
        load: Math.round(pick('load')),
        cls: Number(pick('cls').toFixed(4)),
        documentTransfer: Math.round(pick('documentTransfer')),
        documentDecoded: Math.round(pick('documentDecoded')),
        resourceCount: Math.round(pick('resourceCount')),
        resourceTransfer: Math.round(pick('resourceTransfer')),
        byType: last.byType,
      });

      const r = rows[rows.length - 1];
      console.log(
        `  ${vp.name.padStart(4)}  ${name.padEnd(16)} `
        + `TTFB ${String(r.ttfb).padStart(4)}  FCP ${String(r.fcp).padStart(4)}  `
        + `LCP ${String(r.lcp).padStart(4)}  load ${String(r.load).padStart(4)}  `
        + `CLS ${r.cls.toFixed(3)}  doc ${(r.documentTransfer / 1024).toFixed(0)}KB `
        + `res ${(r.resourceTransfer / 1024).toFixed(0)}KB/${r.resourceCount}`,
      );
    }

    await context.close();
  }
} finally {
  const meta = {
    label: LABEL,
    measuredAt: new Date().toISOString(),
    tool: 'tools/checks/performance-baseline.mjs',
    browser: `Chromium ${browser.version()}`,
    playwright: 'playwright-core',
    chromiumPath: process.env.VIRA_CHROMIUM || '/tmp/chromium/package/chromium-bin',
    node: process.version,
    runtime: 'PHP-WASM interpreter via tools/dev-server.mjs',
    network: 'loopback (127.0.0.1), no throttling, no CDN',
    iterationsPerPage: ITERATIONS,
    viewports: VIEWPORTS.map((v) => v.name),
    aggregation: 'median of iterations per page/viewport',
    caveat: 'LAB measurement. Not Field data; no real-user p75 is claimed.',
  };
  fs.writeFileSync(OUT, JSON.stringify({ meta, rows }, null, 2));
  console.log(`\n  written: ${OUT}  (${rows.length} measurements)`);
  await flow.close();
}
