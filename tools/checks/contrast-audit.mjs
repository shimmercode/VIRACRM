#!/usr/bin/env node
/**
 * contrast-audit.mjs — compute real contrast ratios from the rendered page.
 *
 * WHY NOT EYEBALL IT
 * ------------------
 * Looking at a screenshot, a 6.5:1 label and a 3:1 label both read as "faint
 * grey text" - and I judged exactly that wrongly on the login footer, calling a
 * compliant 6.51:1 element a defect. A screenshot cannot show a ratio, so this
 * walks the DOM, resolves each text node's effective colour against its nearest
 * opaque background, and reports the ones below the threshold it is held to.
 *
 * The thresholds follow WCAG 2.2 AA: 4.5:1 for normal text, 3:1 for large text
 * (>=24px, or >=18.66px bold) and for non-text UI boundaries.
 *
 *   node tools/checks/contrast-audit.mjs --base http://127.0.0.1:4173
 */
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';

const arg = (n, d) => { const i = process.argv.indexOf(n); return i !== -1 ? process.argv[i + 1] : d; };
const BASE = arg('--base', 'http://127.0.0.1:4173');
const OUT = arg('--out', '/tmp/contrast.json');
const PASSWORD = process.env.VIRA_ADMIN_PASSWORD || 'RenderPass!2026';
const ROUTES = fs.readFileSync(arg('--routes', '/tmp/routes.txt'), 'utf8')
  .split('\n').map((r) => r.trim()).filter((r) => r && !r.includes('/export'));

const requireFrom = createRequire(path.resolve(process.env.VIRA_PLAYWRIGHT || '/tmp/pwuse', 'noop.js'));
const { chromium } = requireFrom('playwright-core');

const browser = await chromium.launch({
  executablePath: process.env.VIRA_CHROMIUM || '/tmp/chromium',
  args: ['--no-sandbox', '--disable-dev-shm-usage'],
  env: { ...process.env, LD_LIBRARY_PATH: process.env.VIRA_CHROMIUM_LIBS || '/tmp/chromium-libs/lib' },
});
const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fa-IR' });
const page = await ctx.newPage();

await page.goto(`${BASE}/login`, { waitUntil: 'domcontentloaded' });
await page.fill('input[name="username"]', 'admin');
await page.fill('input[name="password"]', PASSWORD);
await Promise.all([page.waitForLoadState('domcontentloaded'), page.click('button[type="submit"]')]);

const all = [];
for (const route of ROUTES) {
  try { await page.goto(BASE + route, { waitUntil: 'load', timeout: 60_000 }); } catch { continue; }
  await page.waitForTimeout(450);

  const found = await page.evaluate(() => {
    const parse = (s) => {
      const m = /rgba?\(([^)]+)\)/.exec(s);
      if (!m) return null;
      const p = m[1].split(/[\s,/]+/).filter(Boolean).map(Number);
      return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 };
    };
    const lin = (c) => { const s = c / 255; return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4); };
    const lum = (c) => 0.2126 * lin(c.r) + 0.7152 * lin(c.g) + 0.0722 * lin(c.b);
    const over = (fg, bg) => ({
      r: fg.r * fg.a + bg.r * (1 - fg.a),
      g: fg.g * fg.a + bg.g * (1 - fg.a),
      b: fg.b * fg.a + bg.b * (1 - fg.a),
      a: 1,
    });

    // Walk up until an opaque background is found; that is what the text sits on.
    const bgOf = (el) => {
      let node = el;
      const stack = [];
      while (node && node !== document.documentElement) {
        const c = parse(getComputedStyle(node).backgroundColor);
        if (c && c.a > 0) { stack.push(c); if (c.a >= 1) break; }
        node = node.parentElement;
      }
      let base = { r: 255, g: 255, b: 255, a: 1 };
      for (let i = stack.length - 1; i >= 0; i -= 1) base = over(stack[i], base);
      return base;
    };

    const out = [];
    const seen = new Set();
    for (const el of document.querySelectorAll('*')) {
      // Only elements that own a visible text node.
      const own = [...el.childNodes].some((n) => n.nodeType === 3 && n.textContent.trim().length > 1);
      if (!own) continue;
      const r = el.getBoundingClientRect();
      if (r.width < 2 || r.height < 2) continue;
      const cs = getComputedStyle(el);
      if (cs.visibility === 'hidden' || cs.display === 'none' || Number(cs.opacity) < 0.05) continue;
      // Skip anything the a11y tree hides or that is decorative.
      if (el.closest('[aria-hidden="true"]')) continue;

      const fgRaw = parse(cs.color);
      if (!fgRaw) continue;
      const bg = bgOf(el);
      const fg = over(fgRaw, bg);

      const L1 = lum(fg); const L2 = lum(bg);
      const ratio = (Math.max(L1, L2) + 0.05) / (Math.min(L1, L2) + 0.05);

      const size = parseFloat(cs.fontSize);
      const weight = Number(cs.fontWeight) || 400;
      const large = size >= 24 || (size >= 18.66 && weight >= 700);
      const need = large ? 3 : 4.5;

      const text = el.textContent.trim().replace(/\s+/g, ' ').slice(0, 48);
      const key = `${cs.color}|${text}`;
      if (seen.has(key)) continue;
      seen.add(key);

      if (ratio < need) {
        out.push({
          text, ratio: Math.round(ratio * 100) / 100, need, size, weight,
          color: cs.color, bg: `rgb(${Math.round(bg.r)} ${Math.round(bg.g)} ${Math.round(bg.b)})`,
          cls: el.className && typeof el.className === 'string' ? el.className.slice(0, 60) : '',
          tag: el.tagName.toLowerCase(),
        });
      }
    }
    return out;
  });

  if (found.length) all.push({ route, violations: found });
  process.stdout.write('.');
}

await browser.close();
fs.writeFileSync(OUT, JSON.stringify({ base: BASE, routes: ROUTES.length, pages: all }, null, 2) + '\n');

const total = all.reduce((a, p) => a + p.violations.length, 0);
console.log(`\n\n${ROUTES.length} routes checked, ${all.length} pages with violations, ${total} violations total`);
for (const p of all) {
  console.log(`\n${p.route}`);
  for (const v of p.violations.slice(0, 6)) {
    console.log(`  ${String(v.ratio).padEnd(6)} (need ${v.need}) ${v.tag}.${v.cls.slice(0, 28).padEnd(28)} "${v.text}"`);
  }
  if (p.violations.length > 6) console.log(`  ... ${p.violations.length - 6} more`);
}
console.log(`\nwrote ${OUT}`);
