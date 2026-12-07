#!/usr/bin/env node
/**
 * page-inventory-scan.mjs — measure every reachable page in the running app.
 *
 * WHY THIS IS A BROWSER TOOL
 * --------------------------
 * The two inventory documents that already exist were both derived from
 * configuration: one from the review catalogue, one from a route dump. Neither
 * could answer the question the directive actually asks - what can a user
 * reach, and what is on it. A route being registered does not mean a page
 * renders; a controller existing does not mean it has an empty state.
 *
 * So this walks the real app and records, per route: the page title and h1, the
 * forms and what they post, the inputs and whether each has a label, the
 * tables and their row counts, whether an empty state is present, the modals /
 * drawers / tabs / dropdowns the markup declares, the primary actions, and a
 * screenshot path. It emits JSON; tools/generate-page-inventory-md.mjs renders
 * the document from it.
 *
 *   node tools/checks/page-inventory-scan.mjs --base http://127.0.0.1:4173 --out docs/design/page-inventory.json
 */
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';

const arg = (n, d) => { const i = process.argv.indexOf(n); return i !== -1 ? process.argv[i + 1] : d; };
const BASE = arg('--base', 'http://127.0.0.1:8099');
const OUT = arg('--out', 'docs/design/page-inventory.json');
const SHOTS = arg('--shots', '/tmp/inventory-shots');
const PASSWORD = process.env.VIRA_ADMIN_PASSWORD || 'RenderPass!2026';

fs.mkdirSync(path.dirname(OUT), { recursive: true });
fs.mkdirSync(SHOTS, { recursive: true });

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

// The route list is read from the framework, not from config: one entry per line.
const routesFile = arg('--routes', '/tmp/routes.txt');
const routes = fs.readFileSync(routesFile, 'utf8').split('\n').map((r) => r.trim()).filter(Boolean);

const pages = [];

for (const route of routes) {
  if (route.includes('/export')) continue; // file download, not a page

  const rec = { route, url: BASE + route };
  let status = 0;
  try {
    const res = await page.goto(BASE + route, { waitUntil: 'load', timeout: 90_000 });
    status = res?.status() ?? 0;
  } catch (e) {
    status = -1;
    rec.error = String(e).split('\n')[0].slice(0, 120);
  }
  rec.status = status;

  // Entrance animation runs 220ms + 35ms stagger; measuring sooner reads
  // opacity mid-flight and every card looks broken. Wait past it.
  await page.waitForTimeout(500);

  rec.dom = await page.evaluate(() => {
    const vis = (e) => {
      if (!e) return false;
      const r = e.getBoundingClientRect();
      const c = getComputedStyle(e);
      return r.width > 0 && r.height > 0 && c.visibility !== 'hidden' && c.display !== 'none';
    };
    const txt = (e) => (e?.textContent || '').replace(/\s+/g, ' ').trim();

    const unlabelled = [...document.querySelectorAll('input,select,textarea')]
      .filter((i) => !['hidden', 'submit', 'button', 'reset', 'file'].includes(i.type))
      .filter((i) => {
        if (i.getAttribute('aria-label') || i.getAttribute('aria-labelledby')) return false;
        if (i.id && document.querySelector(`label[for="${CSS.escape(i.id)}"]`)) return false;
        if (i.closest('label')) return false;
        return true;
      })
      .map((i) => i.name || i.id || i.type);

    const forms = [...document.querySelectorAll('form')].filter(vis).map((f) => ({
      method: (f.getAttribute('method') || 'get').toLowerCase(),
      action: f.getAttribute('action') || '',
      role: f.getAttribute('role') || null,
      in_header: !!f.closest('header, .v-topbar'),
      fields: [...f.querySelectorAll('input,select,textarea')].filter((i) => !['hidden', 'submit', 'button'].includes(i.type)).length,
      submit: txt(f.querySelector('button[type="submit"], input[type="submit"]')).slice(0, 40) || null,
    }));

    const tables = [...document.querySelectorAll('table')].filter(vis).map((t) => ({
      head: [...t.querySelectorAll('thead th')].map(txt).filter(Boolean).slice(0, 12),
      rows: t.querySelectorAll('tbody tr').length,
      columns: t.querySelectorAll('thead th').length,
      sortable: t.querySelectorAll('[data-sort], th[aria-sort]').length > 0,
      paginated: !!document.querySelector('.v-pagination, nav[aria-label*="صفحه"]'),
    }));

    const declares = (sel) => [...document.querySelectorAll(sel)].length;

    return {
      title: document.title,
      h1: txt(document.querySelector('h1')).slice(0, 80),
      breadcrumb: [...document.querySelectorAll('.v-breadcrumb, nav[aria-label="مسیر"] a')].map(txt).filter(Boolean).slice(0, 6),
      forms,
      tables,
      inputs: document.querySelectorAll('input:not([type=hidden]),select,textarea').length,
      unlabelled,
      empty_state: !!document.querySelector('.v-empty'),
      empty_text: txt(document.querySelector('.v-empty__title')).slice(0, 80) || null,
      modals: declares('[role="dialog"], dialog'),
      drawers: declares('[data-drawer], .v-drawer'),
      tabs: declares('[role="tab"], .v-tab'),
      dropdowns: declares('[data-menu], .v-menu'),
      filters: declares('[data-filter-chips] .v-chip, .v-filterchip'),
      // Scoped to the page header's action cluster. A bare `header .v-btn--primary`
      // matched the topbar's quick-create button on every page, which made all 42
      // pages report the same primary action "ایجاد" and told a reader nothing.
      primary_actions: [...document.querySelectorAll('.v-pagehead__actions .v-btn, .v-pagehead__actions a.v-btn, .v-pagehead .v-btn--primary')]
        .map(txt).filter(Boolean).slice(0, 6),
      badges: declares('.v-badge'),
      cards: declares('.v-card'),
      kpis: declares('.v-stat'),
      charts: declares('canvas, svg[data-chart], .v-chart'),
      pagination: declares('.v-pagination'),
      sidebar_present: !!document.querySelector('.v-sidebar'),
      main_present: !!document.querySelector('main'),
      skip_link: !!document.querySelector('a[href^="#main"], .skip-link'),
      dir: document.documentElement.dir,
      lang: document.documentElement.lang,
    };
  });

  /*
   * Separate the page's own forms from the shell's.
   *
   * Every page contains the global search form and the sign-out form. Counting
   * them made all 42 pages report "has forms", which is true and useless: it
   * told a reader nothing about which pages are actually data-entry screens.
   * The shell forms are identified by their target, not by DOM position, so a
   * page that legitimately posts to /logout elsewhere is not affected.
   */
  const pathOf = (a) => { try { return new URL(a, BASE).pathname; } catch { return a; } };
  // The shell contributes two forms to every page: sign-out and the topbar
  // search. Anything else is the page's own, including a page-local filter.
  // The shell forms declare themselves: the topbar search has role="search" and
  // sits in a header; sign-out posts to /logout. Relying on the action path was
  // wrong - the global search posts to /customers, which is also a real page, so
  // a path blacklist would have eaten a page's own form the day one targeted it.
  rec.dom.page_forms = (rec.dom.forms || [])
    .filter((f) => f.fields > 0 && f.role !== 'search' && !f.in_header && pathOf(f.action) !== '/logout')
    .map((f) => ({ ...f, path: pathOf(f.action) }));
  rec.dom.shell_forms = (rec.dom.forms || []).length - rec.dom.page_forms.length;

  const slug = route === '/' ? 'root' : route.replace(/^\//, '').replace(/[\/{}]/g, '-');
  rec.screenshot = path.join(SHOTS, `${slug}.png`);
  try { await page.screenshot({ path: rec.screenshot, fullPage: false }); } catch {}

  pages.push(rec);
  process.stdout.write(`.`);
}

await browser.close();

const doc = {
  generated_at: new Date().toISOString(),
  base: BASE,
  viewport: { width: 1440, height: 900 },
  route_source: routesFile,
  pages,
};
fs.writeFileSync(OUT, JSON.stringify(doc, null, 2) + '\n');

const ok = pages.filter((p) => p.status === 200).length;
const noLabel = pages.filter((p) => p.dom?.unlabelled?.length).length;
const withTables = pages.filter((p) => p.dom?.tables?.length).length;
const withForms = pages.filter((p) => (p.dom?.page_forms || []).length).length;
const emptyStates = pages.filter((p) => p.dom?.empty_state).length;

console.log(`\n\nscanned ${pages.length} pages, ${ok} returned 200`);
console.log(`  ${withForms} have a page form, ${withTables} have tables, ${emptyStates} show an empty state`);
console.log(`  ${noLabel} pages still have an unlabelled control`);
console.log(`wrote ${OUT}`);
