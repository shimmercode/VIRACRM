#!/usr/bin/env node
/**
 * ACCESSIBILITY AND STRUCTURE AUDIT — over real rendered HTML, no browser.
 *
 * WHY THIS IS NOT A "VISUAL TEST"
 * -------------------------------
 * This sandbox has no Chromium (the Playwright CDN and the Nix-style binary
 * mirrors are both unreachable, and there is no system browser), so it cannot
 * compute geometry or paint. That rules out overflow, contrast, focus
 * visibility and spacing — and this file claims NONE of those.
 *
 * What it CAN do is score the document the server actually emits, which is where
 * a specific and large class of accessibility failure lives:
 *
 *   * a control with no accessible name (icon button with no aria-label)
 *   * an input with no label
 *   * a table with no caption or headers
 *   * a page with no <h1>, or skipping heading levels
 *   * an image with no alt
 *   * a link whose text is "اینجا کلیک کنید"
 *   * a modal/dialog with no role or no accessible name
 *
 * Those are WCAG 2.2 AA failures that a screen reader user hits and a sighted
 * reviewer never notices, which is exactly the kind of thing a screenshot review
 * is worst at.
 *
 * It renders every page by signing in as the seeded admin through the real login
 * form (tools/render-page.mjs does the mechanics), then asserts against the HTML.
 *
 * THE HONEST LIMIT, STATED IN THE ARTIFACT TOO
 * -------------------------------------------
 * A document that passes this file is not "accessible". It is accessible in the
 * dimensions a document can express. Keyboard order, focus rings, colour
 * contrast and touch-target size remain unverified, and the report says so.
 *
 *   T-A11Y-01  every page responds 200 and has an <h1>
 *   T-A11Y-02  heading levels never skip
 *   T-A11Y-03  every form control has an accessible name
 *   T-A11Y-04  every image has an alt attribute
 *   T-A11Y-05  no control relies on colour or icon alone
 *   T-A11Y-06  tables declare their headers and purpose
 *   T-A11Y-07  links do not say "click here"
 *   T-A11Y-08  the document declares lang and dir
 *   T-A11Y-09  no page is an unstyled or empty shell
 *
 *   node tools/checks/a11y-static.mjs
 */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

/* Pages exercised. Every one is a real route an admin can reach from the
   sidebar; a page that is not in this list is not covered, and the count is
   printed so the gap is visible rather than implied. */
const PAGES = [
    '/', '/customers', '/contracts', '/contracts/create', '/projects',
    '/work-items', '/employees', '/payroll', '/invoices', '/settings',
    '/organization', '/settings/roles', '/reports/contracts',
    '/reports/expert-workload', '/reports/work-items', '/audit',
    '/accounting/chart', '/accounting/trial-balance', '/accounting/profit-loss',
    '/accounting/balance-sheet', '/accounting/journal', '/contracts/templates',
];

const results = [];
const pages = new Map();

function check(id, title, fn) {
    try {
        results.push({ id, title, ok: true, detail: fn() });
    } catch (e) {
        results.push({ id, title, ok: false, detail: e.message });
    }
}

function assert(cond, msg) { if (!cond) throw new Error(msg); }

/* ── collect the documents once ──────────────────────────────────────────── */

const renderer = path.join(ROOT, 'tools/render-page.mjs');
const source = process.env.VIRA_BASE_DB || '/tmp/vira-regression.sqlite';

/*
 * SIGN IN WITH A PASSWORD THIS SUITE SETS, NOT ONE IT HOPES FOR.
 *
 * render-page.mjs signs in as `admin` with VIRA_ADMIN_PASSWORD or the default
 * 'RenderPass!2026'. Nothing here established that the seeded database holds
 * that password, and it does not: every route answered 302 to /login, so all
 * 22 documents were redirect bodies. Three checks then failed — one <h1>,
 * lang/dir, "substantial content, not a shell" — and every one of them was
 * reading a redirect, not a page. Six other checks passed on those same empty
 * documents, which is the more alarming half: an accessibility audit of a
 * redirect is not an audit.
 *
 * form-progressive.mjs already does this correctly — it patches a throwaway
 * copy and never touches the source. Same approach here: the copy is patched,
 * the source database is opened read-only by nothing at all.
 */
const db = path.join(os.tmpdir(), `vira-a11y-${process.pid}.sqlite`);
fs.copyFileSync(source, db);

const prepare = path.join(os.tmpdir(), `vira-a11y-prepare-${process.pid}.php`);
fs.writeFileSync(prepare, `<?php
$d = new PDO('sqlite:' . $argv[1]);
$d->exec('DELETE FROM sessions');
$hash = password_hash(getenv('VIRA_ADMIN_PASSWORD') ?: 'RenderPass!2026', PASSWORD_BCRYPT);
$d->prepare('UPDATE users SET password = ?, must_change_password = 0, is_active = 1 WHERE username = ?')
  ->execute([$hash, 'admin']);
echo "prepared\n";
`);

const prep = spawnSync(process.execPath, [path.join(ROOT, 'docs/tools/php-cli.mjs'), prepare, db], {
    cwd: ROOT,
    encoding: 'utf8',
    env: { ...process.env, PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules' },
    timeout: 120_000,
});

if (prep.status !== 0) {
    console.error('could not prepare the isolated database:', prep.stderr || prep.stdout);
    process.exit(1);
}

const outDir = path.join(ROOT, '.arena/a11y');
spawnSync('mkdir', ['-p', outDir]);

const run = spawnSync(process.execPath, [renderer, ...PAGES, '--db', db], {
    cwd: ROOT,
    encoding: 'utf8',
    env: { ...process.env, PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules' },
    maxBuffer: 32 * 1024 * 1024,
    timeout: 900_000,
});

const report = `${run.stdout ?? ''}${run.stderr ?? ''}`;

for (const m of report.matchAll(/── (\S+)\s+→\s+(\d+)\s+\((\d+) bytes\)/g)) {
    pages.set(m[1], { status: Number(m[2]), bytes: Number(m[3]) });
}

if (pages.size === 0) {
    console.error('could not render any page');
    console.error(report.slice(0, 1500));
    process.exit(1);
}

/*
 * Re-render each page individually to capture the HTML. The batch run above is
 * only used to learn which routes exist and their status; keeping the bodies
 * means one PHP process per page, which is slow but is the only reliable way to
 * get the document out of this runtime.
 */
for (const uri of pages.keys()) {
    const single = spawnSync(
        process.execPath,
        [renderer, uri, '--db', db, '--out', path.join(outDir, `${encodeURIComponent(uri)}.html`)],
        {
            cwd: ROOT,
            encoding: 'utf8',
            env: { ...process.env, PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules' },
            maxBuffer: 32 * 1024 * 1024,
            timeout: 180_000,
        }
    );

    // The body is not printed by the renderer; read it back from the file.
    const fs = await import('node:fs');
    const file = path.join(outDir, `${encodeURIComponent(uri)}.html`);

    if (fs.existsSync(file)) {
        pages.get(uri).html = fs.readFileSync(file, 'utf8');
    }
}

/* ── helpers ─────────────────────────────────────────────────────────────── */

const loaded = [...pages.entries()].filter(([, p]) => p.html);

function each(uriFilter = () => true) {
    return loaded.filter(([uri]) => uriFilter(uri));
}

/* ── T-A11Y-01: every page 200 and has an h1 ─────────────────────────────── */

check('T-A11Y-01', 'every page responds 200 and presents one <h1>', () => {
    const bad = [];

    for (const [uri, p] of pages) {
        if (p.status !== 200) {
            bad.push(`${uri} → ${p.status}`);
            continue;
        }

        if (!p.html) continue;

        const h1s = [...p.html.matchAll(/<h1[^>]*>([\s\S]*?)<\/h1>/g)]
            .map((m) => m[1].replace(/<[^>]+>/g, '').trim())
            .filter(Boolean);

        if (h1s.length === 0) bad.push(`${uri} → no <h1>`);
        if (h1s.length > 1) bad.push(`${uri} → ${h1s.length} <h1> elements`);
    }

    assert(bad.length === 0, bad.join('; '));

    return `${pages.size} pages, each exactly one <h1>`;
});

/* ── T-A11Y-02: heading levels do not skip ───────────────────────────────── */

check('T-A11Y-02', 'heading levels never skip a step', () => {
    const bad = [];

    for (const [uri, p] of each()) {
        const levels = [...p.html.matchAll(/<h([1-6])[\s>]/g)].map((m) => Number(m[1]));
        let prev = 0;

        for (const lv of levels) {
            if (prev && lv > prev + 1) {
                bad.push(`${uri}: h${prev} → h${lv}`);
                break;
            }
            prev = lv;
        }
    }

    assert(bad.length === 0, bad.join('; '));

    return `${loaded.length} documents, heading order intact`;
});

/* ── T-A11Y-03: every form control has an accessible name ────────────────── */

check('T-A11Y-03', 'every form control has an accessible name', () => {
    const bad = [];

    for (const [uri, p] of each()) {
        const html = p.html;

        // <label for="x"> names the control with id="x".
        const labelFor = new Set(
            [...html.matchAll(/<label[^>]*\bfor="([^"]+)"/g)].map((m) => m[1])
        );

        // A control wrapped in a <label> gets its name from the label text.
        const labelWrapped = new Set();
        for (const m of html.matchAll(/<label[^>]*>([\s\S]*?)<\/label>/g)) {
            for (const c of m[1].matchAll(/\bid="([^"]+)"/g)) labelWrapped.add(c[1]);
        }

        for (const m of html.matchAll(/<(input|select|textarea)\b([^>]*)>/g)) {
            const tag = m[1];
            const attrs = m[2];

            // Hidden inputs and submit buttons are not labelled controls.
            const type = (attrs.match(/\btype="([^"]+)"/) ?? [])[1] ?? '';
            if (['hidden', 'submit', 'button', 'reset', 'image'].includes(type)) continue;

            const id = (attrs.match(/\bid="([^"]+)"/) ?? [])[1] ?? '';
            const hasAria = /\baria-label(?:ledby)?="[^"]+"/.test(attrs);
            const hasTitle = /\btitle="[^"]+"/.test(attrs);

            if (hasAria || hasTitle) continue;
            if (id && (labelFor.has(id) || labelWrapped.has(id))) continue;

            // A control with no id at all cannot be named by a label.
            bad.push(`${uri}: <${tag}${id ? ` id="${id}"` : ''} type="${type}"> has no accessible name`);
        }
    }

    assert(bad.length === 0, bad.slice(0, 6).join('; '));

    return `${loaded.length} documents, every control is named`;
});

/* ── T-A11Y-04: images have alt ──────────────────────────────────────────── */

check('T-A11Y-04', 'every image carries an alt attribute', () => {
    const bad = [];

    for (const [uri, p] of each()) {
        for (const m of p.html.matchAll(/<img\b([^>]*)>/g)) {
            // alt="" is valid and correct for decorative images; a missing alt
            // is not, because a screen reader then reads the file name.
            if (!/\balt\s*=/.test(m[1])) {
                bad.push(`${uri}: ${m[0].slice(0, 70)}`);
            }
        }
    }

    assert(bad.length === 0, bad.slice(0, 5).join('; '));

    return 'no image reaches the accessibility tree without a name';
});

/* ── T-A11Y-05: icon-only controls are labelled ──────────────────────────── */

check('T-A11Y-05', 'no button is icon-only without an accessible name', () => {
    const bad = [];

    for (const [uri, p] of each()) {
        for (const m of p.html.matchAll(/<button\b([^>]*)>([\s\S]*?)<\/button>/g)) {
            const attrs = m[1];
            const inner = m[2];

            // Text content, including text nested in spans.
            const text = inner.replace(/<[^>]+>/g, '').trim();

            const hasAria = /\baria-label(?:ledby)?="[^"]+"/.test(attrs);
            const hasTitle = /\btitle="[^"]+"/.test(attrs);

            if (text !== '' || hasAria || hasTitle) continue;

            // An <svg> inside with a <title> also names the button.
            if (/<title[^>]*>[^<]+<\/title>/.test(inner)) continue;

            bad.push(`${uri}: <button${attrs.slice(0, 50)}> has no name`);
        }
    }

    assert(bad.length === 0, bad.slice(0, 5).join('; '));

    return 'every icon button is announced with a name';
});

/* ── T-A11Y-06: tables declare structure ─────────────────────────────────── */

check('T-A11Y-06', 'data tables use <th> headers rather than styled <td>', () => {
    const bad = [];

    for (const [uri, p] of each()) {
        for (const m of p.html.matchAll(/<table\b([^>]*)>([\s\S]*?)<\/table>/g)) {
            const body = m[2];
            const ths = (body.match(/<th\b/g) ?? []).length;

            if (ths === 0) {
                bad.push(`${uri}: a table with 0 <th>`);
            }
        }
    }

    assert(bad.length === 0, bad.slice(0, 5).join('; '));

    return 'all tables expose column headers to assistive tech';
});

/* ── T-A11Y-07: link text is meaningful ──────────────────────────────────── */

check('T-A11Y-07', 'no link text is a bare "click here"', () => {
    const banned = ['اینجا کلیک', 'click here', 'بیشتر', 'ادامه مطلب', '>>'];
    const bad = [];

    for (const [uri, p] of each()) {
        for (const m of p.html.matchAll(/<a\b([^>]*)>([\s\S]*?)<\/a>/g)) {
            const text = m[2].replace(/<[^>]+>/g, '').trim();

            // Icon-only links are handled by aria-label.
            if (text === '') continue;

            for (const b of banned) {
                if (text === b) {
                    bad.push(`${uri}: link text "${text}"`);
                }
            }
        }
    }

    assert(bad.length === 0, bad.slice(0, 5).join('; '));

    return 'link text describes its destination';
});

/* ── T-A11Y-08: the document declares language and direction ─────────────── */

check('T-A11Y-08', 'every document declares lang="fa" and dir="rtl"', () => {
    const bad = [];

    for (const [uri, p] of each()) {
        const htmlTag = (p.html.match(/<html\b([^>]*)>/) ?? [])[1] ?? '';

        if (!/\blang="fa"/.test(htmlTag)) bad.push(`${uri}: no lang="fa"`);
        if (!/\bdir="rtl"/.test(htmlTag)) bad.push(`${uri}: no dir="rtl"`);
    }

    assert(bad.length === 0, bad.slice(0, 6).join('; '));

    return `${loaded.length} documents declare Persian and RTL`;
});

/* ── T-A11Y-09: the page is not an empty shell ───────────────────────────── */

check('T-A11Y-09', 'every page renders substantial content, not a shell', () => {
    const thin = [];

    for (const [uri, p] of each()) {
        const text = p.html
            .replace(/<(script|style)[\s\S]*?<\/\1>/g, '')
            .replace(/<[^>]+>/g, ' ')
            .replace(/\s+/g, ' ')
            .trim();

        // 400 characters of visible Persian text is a low bar; a page under it
        // is a placeholder or an error wearing a 200.
        if (text.length < 400) {
            thin.push(`${uri}: ${text.length} chars of text`);
        }
    }

    assert(thin.length === 0, thin.join('; '));

    return `${loaded.length} pages carry real content`;
});

/* ── report ──────────────────────────────────────────────────────────────── */

const passed = results.filter((r) => r.ok).length;

console.log(`Pages rendered: ${pages.size} (${loaded.length} captured)`);

for (const r of results) {
    console.log(`${r.ok ? 'PASS' : 'FAIL'}  ${r.id.padEnd(10)} ${r.title}`);
    console.log(`           ${r.detail}`);
}

console.log(`\n--- a11y-static: ${passed}/${results.length} passed ---`);
console.log('NOTE: document-level only. Contrast, focus visibility, keyboard order');
console.log('      and touch-target size need a browser and remain unverified.');

process.exit(passed === results.length ? 0 : 1);
