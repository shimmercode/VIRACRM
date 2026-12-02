#!/usr/bin/env node
/**
 * FORMS MUST WORK WITHOUT JAVASCRIPT — asserted against rendered HTML.
 *
 * WHY THIS EXISTS
 * ---------------
 * The customer form was written for Alpine.js: `x-data`, `x-show`, `x-for` over
 * a `<template>`, `x-bind:name`. Alpine is not loaded anywhere in this product —
 * no <script src> in the layout, no import in the bundle. The consequence was
 * not a missing nicety:
 *
 *   · the website row lived inside `<template x-for>`, so its inputs NEVER
 *     ENTERED THE DOM. The rendered page had 0 inputs named `websites[..]`. A
 *     user could not record a customer's website at all, and the server never
 *     received one — silently, with no error, because an absent field is a valid
 *     empty submission.
 *
 *   · the legal/natural sections were `x-show`-gated, so BOTH were always
 *     visible, and `:required` never applied to either.
 *
 * No test noticed, because every existing suite drives the server directly and
 * the server accepted what it was given. The bug only exists in the document.
 *
 * THE RULE THIS ENFORCES
 * ----------------------
 * A form field the user must be able to fill has a real `name` attribute and
 * exists outside any `<template>`. Enhancement may add behaviour; it may never
 * be the only thing that makes a field exist.
 *
 * WHAT IT DOES NOT SAY
 * --------------------
 * It does not test the JavaScript. It cannot run it. It asserts the document is
 * complete without it, which is the property that actually failed.
 *
 *   T-PE-01  no <template> holds a form control
 *   T-PE-02  no x-* directive appears in any form view (no dead framework)
 *   T-PE-03  the customer form exposes real, named website inputs
 *   T-PE-04  the customer create page renders the type-switch sections
 *
 *   node tools/checks/form-progressive.mjs
 */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const VIEWS = path.join(ROOT, 'resources/views');

const results = [];
function check(id, title, fn) {
    try { results.push({ id, title, ok: true, detail: fn() }); }
    catch (e) { results.push({ id, title, ok: false, detail: e.message }); }
}
function assert(c, m) { if (!c) throw new Error(m); }

function bladeFiles(dir) {
    const out = [];
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
        const full = path.join(dir, entry.name);
        if (entry.isDirectory()) out.push(...bladeFiles(full));
        else if (entry.name.endsWith('.blade.php')) out.push(full);
    }
    return out;
}

const FILES = bladeFiles(VIEWS);

/* ── T-PE-01 ─────────────────────────────────────────────────────────────── */

check('T-PE-01', 'no <template> element contains a form control', () => {
    const bad = [];

    for (const file of FILES) {
        const src = fs.readFileSync(file, 'utf8');

        for (const m of src.matchAll(/<template\b[^>]*>([\s\S]*?)<\/template>/g)) {
            if (/<(input|select|textarea)\b/.test(m[1])) {
                bad.push(path.relative(ROOT, file));
            }
        }
    }

    assert(bad.length === 0, `form controls hidden inside <template>: ${[...new Set(bad)].join(', ')}`);

    return `${FILES.length} Blade files, no control is invisible`;
});

/* ── T-PE-02 ─────────────────────────────────────────────────────────────── */

check('T-PE-02', 'no dead framework directives in any view', () => {
    /*
     * Alpine is not loaded. Any x-* directive is therefore inert markup that
     * looks like behaviour. If Alpine is ever actually added, this assertion
     * becomes the register of what is allowed to use it — and the comment in
     * resources/js/app.js says the shipped build is the CSP one, so x-data must
     * never hold an expression string.
     */
    const directives = /\b(x-data|x-show|x-for|x-bind|x-model|x-cloak|x-text|x-html|@click\.|:key=)/g;
    const bad = [];

    for (const file of FILES) {
        const src = fs.readFileSync(file, 'utf8');

        // Comment lines describing the history are fine; the check looks at
        // markup, so strip Blade and HTML comments first.
        const markup = src
            .replace(/\{\{--[\s\S]*?--\}\}/g, '')
            .replace(/<!--[\s\S]*?-->/g, '')
            .replace(/\{\{[\s\S]*?\}\}/g, '');

        for (const m of markup.matchAll(directives)) {
            bad.push(`${path.relative(ROOT, file)} → ${m[0]}`);
        }
    }

    assert(bad.length === 0, `inert directives: ${bad.slice(0, 6).join(', ')}`);

    return 'no view depends on a runtime that is not shipped';
});

/* ── T-PE-03 / T-PE-04: render the real page ─────────────────────────────── */

/*
 * ISOLATION. This check renders a page, which requires a working login, which
 * requires knowing the admin password of whatever database it is pointed at.
 *
 * That is a bad dependency, and it bit: against VIRA_BASE_DB the seeded admin
 * ships with must_change_password=1, and the renderer's password rotation had
 * left a hash matching no password this file knows. The renderer was redirected
 * to /login, the page came back 302, and the two assertions reading the rendered
 * HTML reported a form defect that did not exist.
 *
 * So it sets the password itself, on its own copy. The copy is thrown away, the
 * technique is the one the seed already uses, and the markup assertions become
 * independent of every other suite's data.
 */
const source = process.env.VIRA_BASE_DB || '/tmp/vira-regression.sqlite';
const db = path.join(os.tmpdir(), `vira-form-progressive-${process.pid}.sqlite`);
fs.copyFileSync(source, db);

const prepare = path.join(os.tmpdir(), `vira-fp-prepare-${process.pid}.php`);
fs.writeFileSync(prepare, `<?php
$d = new PDO('sqlite:' . $argv[1]);
$d->exec('DELETE FROM sessions');
$hash = password_hash('RenderPass!2026', PASSWORD_BCRYPT);
$d->prepare('UPDATE users SET password = ?, must_change_password = 0, is_active = 1 WHERE id = 1')
  ->execute([$hash]);
echo "prepared\n";
`);
const prep = spawnSync(process.execPath, [path.join(ROOT, 'docs/tools/php-cli.mjs'), prepare, db], {
    cwd: ROOT, encoding: 'utf8',
    env: { ...process.env, PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules' },
    timeout: 120_000,
});
if (prep.status !== 0) {
    console.error('could not prepare the isolated database:', prep.stderr || prep.stdout);
    process.exit(1);
}

/*
 * The output directory is created here rather than assumed. `.arena` is a
 * scratch directory and is not always present - after an environment reset the
 * renderer reached writeFileSync, threw ENOENT, and still printed its 200 line,
 * so the status parsed cleanly while the HTML was never written and two
 * assertions failed on an empty file.
 */
const outDir = path.join(ROOT, '.arena');
fs.mkdirSync(outDir, { recursive: true });
const out = path.join(outDir, 'form-progressive.html');

/*
 * DELETE THE PREVIOUS ARTEFACT BEFORE RENDERING.
 *
 * This suite failed twice under the full run while passing 4/4 in isolation, and
 * both times the file left on disk afterwards was correct. The renderer prints
 * its status line before it writes --out, so a fast render can hand this process
 * a 200 while the file still holds the previous run's page. Reading that file
 * and asserting on it reports a missing form control - a lie about the product.
 *
 * Removing the target first removes the possibility: if the render did not
 * produce this run's page, the file is absent and the failure is reported as an
 * unusable render rather than as a markup defect.
 */
fs.rmSync(out, { force: true });

const run = spawnSync(
    process.execPath,
    [path.join(ROOT, 'tools/render-page.mjs'), '/customers/create', '--db', db, '--out', out],
    {
        cwd: ROOT,
        encoding: 'utf8',
        env: { ...process.env, PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules' },
        maxBuffer: 32 * 1024 * 1024,
        timeout: 400_000,
    }
);

const report = `${run.stdout ?? ''}${run.stderr ?? ''}`;
const status = Number((report.match(/→\s+(\d+)/) ?? [])[1] ?? 0);

/*
 * A status of 0 means the renderer never produced a page at all - it is not the
 * application refusing, it is the bridge failing. Printing the renderer's own
 * output here is the difference between "returned 0" and an actionable message.
 */
if (status === 0) {
    console.error('renderer produced no status. exit=' + run.status + ' signal=' + (run.signal ?? '-'));
    console.error('--- renderer output ---');
    console.error((report || '(empty)').slice(0, 2000));
    console.error('-----------------------');
}

/*
 * Read the artefact this run produced.
 *
 * The target was deleted before the render, so "absent" now means the render
 * genuinely failed to write - not that a stale file was read. That distinction
 * matters: the two assertions below are about markup, and reporting a missing
 * form control when the file is simply missing sends the reader looking for a
 * Blade bug that does not exist. A render that produced no page is a suite
 * failure, and it says so in those words.
 */
const html = fs.existsSync(out) ? fs.readFileSync(out, 'utf8') : '';
const bytes = Buffer.byteLength(html);

if (status !== 200 || bytes < 5000) {
    console.error(`[form-progressive] unusable render: status ${status}, ${bytes} bytes, db ${db}`);
    console.error(`  artefact expected at ${out}`);
    console.error((report || '(no renderer output)').slice(0, 1200));
}

check('T-PE-RENDER', 'the create page rendered and its markup was captured', () => {
    assert(status === 200, `customer create page returned ${status}`);
    assert(fs.existsSync(out), `the renderer wrote no artefact to ${out}`);
    assert(bytes >= 5000, `the artefact is only ${bytes} bytes — not a rendered page`);

    return `status ${status}, ${bytes} bytes from ${path.basename(db)}`;
});

check('T-PE-03', 'the customer form exposes a real, named website input', () => {
    assert(status === 200, `customer create page returned ${status}`);

    const websites = [...html.matchAll(/name="websites\[(\d+)\]\[url\]"/g)];

    assert(websites.length > 0,
        'no input named websites[N][url] exists in the document — the row is inside a template or missing');

    // The label must point at it, or a screen reader user has an unlabelled box.
    for (const m of websites) {
        const i = m[1];
        assert(html.includes(`id="website-${i}"`), `websites[${i}][url] has no matching id`);
        assert(html.includes(`for="website-${i}"`), `id website-${i} has no label`);
    }

    return `${websites.length} website row(s), each named and labelled`;
});

check('T-PE-04', 'the legal/natural switch is declared in markup, not in JavaScript', () => {
    assert(status === 200, `customer create page returned ${status}`);
    assert(!html.includes('x-show'), 'x-show is still present in the rendered page');

    const sections = [...html.matchAll(/data-customer-type-section="(\w+)"/g)].map((m) => m[1]);

    assert(sections.includes('legal') && sections.includes('natural'),
        `expected both type sections, found: ${sections.join(', ') || 'none'}`);

    assert(html.includes('data-customer-type'), 'the type selector has no data hook for the JS');

    return `sections: ${sections.join(', ')}, switch wired`;
});

/* ── report ──────────────────────────────────────────────────────────────── */

const passed = results.filter((r) => r.ok).length;
for (const r of results) {
    console.log(`${r.ok ? 'PASS' : 'FAIL'}  ${r.id.padEnd(8)} ${r.title}`);
    console.log(`        ${r.detail}`);
}
console.log(`\n--- form-progressive: ${passed}/${results.length} passed ---`);

process.exit(passed === results.length ? 0 : 1);
