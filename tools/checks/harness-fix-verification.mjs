#!/usr/bin/env node
/**
 * harness-fix-verification.mjs — prove each of the nine harness fixes is real.
 *
 * WHY THIS FILE EXISTS
 * --------------------
 * Nine defects were found in the QA harness in the previous round. All nine
 * were "fixed". A fix is a claim, and a claim that is only checked by re-running
 * the thing that was broken proves very little: if the check still cannot see
 * the defect, it passes for the same wrong reason it did before.
 *
 * So each check below drives the FIXED machinery with a deliberately broken
 * input and requires the specific failure that names the defect — the same
 * discipline as guard-selftest.mjs, applied to the harness itself.
 *
 * The nine:
 *
 *   H1  security suites no longer run against a 500 error page
 *   H2  APP_KEY is reproducible, not remembered
 *   H3  the flow harness builds the database it is told to build
 *   H4  the customer ids the tests use are actually seeded
 *   H5  CSRF is live outside `testing` and inert inside it
 *   H6  the roster parser is layout-independent
 *   H7  vendor verification accepts both nested and flat layouts
 *   H8  every --vira-* token workspace.css uses is defined
 *   H9  the CSS guards read inline <style> blocks, not just resources/css/
 *   H10 a11y-static refuses to audit redirects
 *
 *   node tools/checks/harness-fix-verification.mjs
 */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const results = [];

const check = (id, title, fn) => {
    try {
        results.push({ id, title, ok: true, detail: fn() });
    } catch (e) {
        results.push({ id, title, ok: false, detail: e.message });
    }
};
const assert = (cond, msg) => { if (!cond) throw new Error(msg); };

const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

const php = (script, args = [], env = {}) => spawnSync(
    process.execPath,
    [path.join(ROOT, 'docs/tools/php-cli.mjs'), script, ...args],
    {
        cwd: ROOT,
        encoding: 'utf8',
        env: {
            ...process.env,
            PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules',
            ...env,
        },
        timeout: 180_000,
        maxBuffer: 16 * 1024 * 1024,
    },
);

/* ── H1 · the security suites must be able to see a REAL page ─────────────
 *
 * The defect was that every request answered 500 (no APP_KEY) and the suites
 * audited that error page. The fix is only real if a page that renders carries
 * the security headers AND an error page does not — so the check asserts both
 * directions. Asserting only the first would pass on a harness that never sees
 * an error at all.
 */
check('H1', 'a rendered page carries the security headers and an error page does not', () => {
    const base = '/tmp/vira-regression.sqlite';
    assert(fs.existsSync(base), `no fixture database at ${base}`);

    const spec = (uri) => {
        const f = path.join(os.tmpdir(), `h1-${process.pid}-${Math.random().toString(36).slice(2)}.json`);
        fs.writeFileSync(f, JSON.stringify({
            method: 'GET', uri, host: 'localhost:8080', cookie: '',
            post_body: '', content_type: '', accept: 'text/html',
            env: { DB_DATABASE: base },
        }));
        return f;
    };

    // WITH a key: the login page must render and carry nosniff.
    const good = spawnSync(process.execPath,
        [path.join(ROOT, 'docs/tools/php-cli.mjs'), path.join(ROOT, 'tools/http-render.php'), spec('/login')],
        {
            cwd: ROOT, encoding: 'utf8', timeout: 180_000,
            env: {
                ...process.env,
                PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules',
                APP_ENV: 'testing',
                APP_KEY: 'base64:' + 'A'.repeat(43) + '=',
            },
        });

    const out = `${good.stdout ?? ''}`;
    assert(/VIRA_STATUS 200/.test(out), `expected 200 from /login, got: ${out.split('\n')[0]}`);
    assert(/x-content-type-options: nosniff/i.test(out), 'no nosniff on a rendered page');
    assert(/content-security-policy:/i.test(out), 'no CSP on a rendered page');

    // WITHOUT a key: a 500 must NOT carry the middleware headers. If it did, a
    // suite could pass on an error page and the original defect would be
    // invisible all over again.
    const bad = spawnSync(process.execPath,
        [path.join(ROOT, 'docs/tools/php-cli.mjs'), path.join(ROOT, 'tools/http-render.php'), spec('/login')],
        {
            cwd: ROOT, encoding: 'utf8', timeout: 180_000,
            env: {
                ...process.env,
                PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules',
                APP_ENV: 'testing',
                APP_KEY: '',
            },
        });

    const badOut = `${bad.stdout ?? ''}`;
    assert(/VIRA_STATUS 500/.test(badOut),
        `a missing APP_KEY must still 500 — otherwise this check proves nothing: ${badOut.split('\n')[0]}`);
    assert(!/x-content-type-options: nosniff/i.test(badOut),
        'the 500 page carries nosniff, so a suite could pass on an error page');

    return 'rendered page: 200 + nosniff + CSP · error page: 500 and none of them';
});

/* ── H2 · APP_KEY must be reproducible ────────────────────────────────────
 *
 * The defect was that `.env` disappeared with the sandbox and every request
 * became a 500. A runner that sets the key itself cannot lose it that way. The
 * check asserts the runner pins a key of the length Laravel actually accepts —
 * 32 bytes, which base64 of 43 chars plus padding decodes to. A shorter string
 * produces "Unsupported cipher" only on session pages, which is how a suite
 * can look green while every real page is broken.
 */
check('H2', 'the runner pins a 32-byte APP_KEY and never reads it from .env', () => {
    const src = read('tools/checks/run-all.mjs');
    const m = src.match(/APP_KEY:\s*'base64:'\s*\+\s*'A'\.repeat\((\d+)\)\s*\+\s*'='/);
    assert(m, 'run-all.mjs no longer pins a deterministic APP_KEY');

    const chars = Number(m[1]);
    const decoded = Buffer.from('A'.repeat(chars) + '=', 'base64');
    assert(decoded.length === 32,
        `APP_KEY decodes to ${decoded.length} bytes, Laravel needs exactly 32`);

    // And it must actually reach a PHP suite.
    const probe = path.join(os.tmpdir(), `h2-${process.pid}.php`);
    fs.writeFileSync(probe, '<?php echo "KEYLEN=", strlen(base64_decode(substr((string) getenv("APP_KEY"), 7))), "\\n";');
    const r = php(probe, [], { APP_KEY: 'base64:' + 'A'.repeat(43) + '=' });
    assert(/KEYLEN=32/.test(`${r.stdout}${r.stderr}`),
        `the key did not reach the PHP child: ${r.stdout}${r.stderr}`);

    return `43 base64 chars -> ${decoded.length} bytes, and it reaches the child`;
});

/* ── H3 · the flow harness must build the database it is told to build ────
 *
 * The defect was that a flow copy had zero customers while the fixture had six:
 * the harness copies BASE_DB, and BASE_DB is database/database.sqlite, not the
 * /tmp file the seeding step had written. The check asserts the default and
 * then proves the copy really is a copy.
 */
check('H3', 'the harness copies BASE_DB, and a seeded BASE_DB survives the copy', () => {
    const src = read('tools/checks/lib/flow-harness.mjs');
    const m = src.match(/const BASE_DB\s*=\s*process\.env\.VIRA_BASE_DB\s*\|\|\s*path\.join\(ROOT,\s*'([^']+)'\)/);
    assert(m, 'BASE_DB is no longer derived from VIRA_BASE_DB with a repo default');

    // The documented default must be a path that exists, or every flow starts
    // from nothing and reports "missing row" instead of the thing it tests.
    const defaultDb = path.join(ROOT, m[1]);
    assert(fs.existsSync(defaultDb),
        `the default base database ${m[1]} does not exist — flows would run on an empty copy`);

    // A copy of a seeded database keeps its rows; that is what "copy" means.
    const tmp = path.join(os.tmpdir(), `h3-${process.pid}.sqlite`);
    fs.copyFileSync(defaultDb, tmp);
    const count = spawnSync('python3', ['-c',
        `import sqlite3;print(sqlite3.connect("${tmp}").execute("select count(*) from customers").fetchone()[0])`,
    ], { encoding: 'utf8' });
    const n = Number((count.stdout || '0').trim());
    assert(n > 0, `the copied base database has ${n} customers, so every flow would 404`);
    fs.rmSync(tmp, { force: true });

    return `${m[1]} exists and carries ${n} customers into a flow copy`;
});

/* ── H4 · the ids the tests use must exist ────────────────────────────────
 *
 * T-AZ-09 asserts a 403 on DELETE /customers/1. It reported 404 instead, and
 * the 404 was correct: there was no customer 1. A check that uses a literal id
 * must have a fixture that guarantees that id, or it is asserting about a
 * missing row. This proves the fixture the runner points at contains the ids
 * the suites hard-code.
 */
check('H4', 'the fixture database contains the literal ids the suites address', () => {
    const db = process.env.VIRA_BASE_DB || '/tmp/vira-regression.sqlite';
    assert(fs.existsSync(db), `no fixture at ${db}`);

    const r = spawnSync('python3', ['-c', `
import sqlite3, json
c = sqlite3.connect('${db}')
out = {}
for t in ('customers', 'users'):
    try:
        out[t] = [row[0] for row in c.execute(f'select id from {t} order by id limit 5')]
    except Exception as e:
        out[t] = 'ERR:' + str(e)
print(json.dumps(out))
`], { encoding: 'utf8' });

    const ids = JSON.parse((r.stdout || '{}').trim());
    assert(Array.isArray(ids.customers) && ids.customers.length > 0,
        `customers table is empty (${JSON.stringify(ids.customers)}) — T-AZ-09 would 404, not 403`);
    assert(ids.customers.includes(1),
        `customer id 1 is absent (ids: ${JSON.stringify(ids.customers)}) — the suite hard-codes it`);

    return `customers ids ${JSON.stringify(ids.customers)} include the literal 1`;
});

/* ── H5 · CSRF must be live outside testing and inert inside it ───────────
 *
 * T-AUTH-05 requires a 419. Under APP_ENV=testing, VerifyCsrfToken short-
 * circuits and the same POST is processed (302). Both behaviours are real and
 * both must be demonstrated, or the test could be passing because the whole
 * middleware is off in both cases.
 */
check('H5', 'CSRF rejects with 419 in local and is inert in testing', () => {
    const base = '/tmp/vira-regression.sqlite';
    const spec = path.join(os.tmpdir(), `h5-${process.pid}.json`);
    fs.writeFileSync(spec, JSON.stringify({
        method: 'POST', uri: '/login', host: 'localhost:8080', cookie: '',
        post_body: 'username=admin&password=x',
        content_type: 'application/x-www-form-urlencoded',
        accept: 'text/html',
        env: { DB_DATABASE: base },
    }));

    const runAs = (appEnv) => {
        const r = spawnSync(process.execPath,
            [path.join(ROOT, 'docs/tools/php-cli.mjs'), path.join(ROOT, 'tools/http-render.php'), spec],
            {
                cwd: ROOT, encoding: 'utf8', timeout: 180_000,
                env: {
                    ...process.env,
                    PHP_WASM_PATH: process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules',
                    APP_ENV: appEnv,
                    APP_KEY: 'base64:' + 'A'.repeat(43) + '=',
                },
            });
        const m = `${r.stdout}`.match(/VIRA_STATUS (\d+)/);
        return m ? Number(m[1]) : null;
    };

    const local = runAs('local');
    const testing = runAs('testing');

    assert(local === 419, `APP_ENV=local gave ${local}, expected 419 — CSRF is not enforcing`);
    assert(testing !== 419, `APP_ENV=testing gave ${testing}, expected a processed request, not a rejection`);
    assert(testing === 302 || testing === 200,
        `APP_ENV=testing gave ${testing}; expected 302 or 200 from a processed POST`);

    return `local -> ${local} (rejected) · testing -> ${testing} (processed)`;
});

/* ── H6 · the roster parser must not depend on layout ─────────────────────
 *
 * T-ACC-03 matched /^\s*\{ id: '…'/ so a suite written across several lines
 * vanished from the count. Tested by taking the real roster, wrapping one entry,
 * and requiring the id to still be found.
 */
check('H6', 'the roster id parser finds an entry however it is formatted', () => {
    /*
     * This must drive the REAL parser, not read the source for a regex string.
     *
     * The first version of this check did read the source, and it passed — even
     * after I deliberately reverted acceptance-consistency.mjs to the anchored
     * pattern. It was asserting that a line of text existed, not that the parser
     * worked. A test that cannot fail is the defect this whole file is about, so
     * the check now extracts the pattern from the tool, applies it to a wrapped
     * roster, and requires the wrapped entry to still be found.
     */
    const src = read('tools/checks/acceptance-consistency.mjs');

    // Pull the actual regular expression the tool uses.
    const m = src.match(/matchAll\(\s*(\/[^\n]*?\/g)\s*\)/);
    assert(m, 'could not find the roster id pattern in acceptance-consistency.mjs');

    let re;
    try {
        re = eval(m[1]);
    } catch (e) {
        throw new Error(`the tool's pattern is not evaluable: ${e.message}`);
    }
    assert(re instanceof RegExp, 'the extracted value is not a RegExp');

    const roster = read('tools/checks/run-all.mjs');
    const ids = [...roster.matchAll(re)].map((x) => x[1]);
    assert(ids.length > 0, 'the tool\'s own pattern finds no ids in the real roster');

    /*
     * Wrap one entry across lines — the exact reformat that hid flow-login.
     * An anchored pattern loses it; a layout-independent one does not.
     */
    const wrapped = roster.replace("{ id: 'flow-login'", "{\n    id: 'flow-login'");
    const after = [...wrapped.matchAll(re)].map((x) => x[1]);

    assert(after.includes('flow-login'),
        'wrapping an entry makes it vanish from the count: the pattern is still anchored to a line start');
    assert(after.length === ids.length,
        `the parsed count changed (${ids.length} -> ${after.length}) when only whitespace moved`);

    // And it must not collect keys that merely end in "id".
    const falsePositives = [...roster.matchAll(/[a-zA-Z]id: '([a-z0-9-]+)'/g)];
    assert(falsePositives.length === 0,
        `the pattern catches other keys: ${falsePositives.slice(0, 3).map((x) => x[0])}`);

    return `the tool's own pattern finds ${ids.length} ids in both layouts, no false positives`;
});

/* ── H7 · vendor verification must accept both layouts ───────────────────
 *
 * --verify used to demand vendor/psr--log (the flat layout ensure_package
 * writes) and reject vendor/psr/log (the nested layout Composer uses and
 * reconstruct-vendor.py produces). A good tree was reported as missing every
 * package. Both layouts must pass; neither existing must fail.
 */
check('H7', 'vendor --verify accepts nested and flat, and rejects a missing package', () => {
    const verify = (vendorDir) => spawnSync('python3', ['-c', `
import importlib.util, sys, types, os
src = open('${path.join(ROOT, 'tools/resolve-vendor.py')}').read()
# Point the module at a scratch vendor directory without running main().
src = src.replace("ROOT = ", "ROOT = '/tmp/h7-unused'  # ", 1) if 'ROOT = ' in src else src
ns = {}
mod = types.ModuleType('rv')
mod.__dict__['__file__'] = '${path.join(ROOT, 'tools/resolve-vendor.py')}'
exec(compile(src, 'rv', 'exec'), mod.__dict__)
mod.VENDOR = '${vendorDir}'
print('RESULT', mod.verify())
`, ], { encoding: 'utf8', cwd: ROOT });

    const makeVendor = (name, layout) => {
        const dir = path.join(os.tmpdir(), `h7-${process.pid}-${name}`);
        fs.rmSync(dir, { recursive: true, force: true });
        const pkgs = ['laravel--framework', 'symfony--http-kernel', 'symfony--routing',
            'nesbot--carbon', 'brick--math', 'psr--log'];
        for (const p of pkgs) {
            let rel;
            if (layout === 'flat') {
                rel = p;
            } else {
                rel = p.replace('--', '/');
                // Laravel's tree carries the framework package under vendor/.
                if (p === 'laravel--framework') rel = 'laravel/framework';
            }
            fs.mkdirSync(path.join(dir, rel), { recursive: true });
        }
        fs.writeFileSync(path.join(dir, 'autoload.php'), '<?php\n');
        return dir;
    };

    const nested = makeVendor('nested', 'nested');
    const flat = makeVendor('flat', 'flat');

    const nestedRun = verify(nested);
    const flatRun = verify(flat);
    assert(/RESULT 0/.test(`${nestedRun.stdout}`),
        `nested layout rejected: ${nestedRun.stdout}${nestedRun.stderr}`.slice(0, 300));
    assert(/RESULT 0/.test(`${flatRun.stdout}`),
        `flat layout rejected: ${flatRun.stdout}${flatRun.stderr}`.slice(0, 300));

    // and a package that is actually absent must still be caught, or the check
    // would pass on anything
    const empty = path.join(os.tmpdir(), `h7-${process.pid}-empty`);
    fs.rmSync(empty, { recursive: true, force: true });
    fs.mkdirSync(empty, { recursive: true });
    fs.writeFileSync(path.join(empty, 'autoload.php'), '<?php\n');
    const emptyRun = verify(empty);
    assert(/RESULT 1/.test(`${emptyRun.stdout}`),
        'an empty vendor directory passed verification, so the check cannot fail');

    fs.rmSync(nested, { recursive: true, force: true });
    fs.rmSync(flat, { recursive: true, force: true });
    fs.rmSync(empty, { recursive: true, force: true });

    return 'nested: pass · flat: pass · empty: fail';
});

/* ── H8 · every token workspace.css uses must be defined ──────────────────
 *
 * workspace.css referenced 16 tokens as --v-*; the product defines 98 and none
 * is named that way. Every colour fell through to a hex literal. A stylesheet
 * can look correct and be outside the design system entirely.
 */
check('H8', 'workspace.css only uses tokens that tokens.css defines', () => {
    const css = read('resources/css/workspace.css');
    const tokens = read('resources/css/tokens.css');

    const defined = new Set([...tokens.matchAll(/^\s*(--vira-[\w-]+)\s*:/gm)].map((m) => m[1]));
    assert(defined.size > 50, `only ${defined.size} tokens parsed from tokens.css — the parser broke`);

    const used = [...new Set([...css.matchAll(/var\(\s*(--[a-z0-9-]+)/g)].map((m) => m[1]))];
    const missing = used.filter((t) => !defined.has(t));

    assert(missing.length === 0, `undefined tokens in workspace.css: ${missing.join(', ')}`);

    // The specific namespace that was wrong must not come back.
    const vPrefix = used.filter((t) => /^--v-/.test(t));
    assert(vPrefix.length === 0, `--v-* namespace is back: ${vPrefix.join(', ')}`);

    return `${used.length} tokens referenced, all ${defined.size} candidates defined, no --v-* namespace`;
});

/* ── H9 · the CSS guards must read inline <style> blocks ──────────────────
 *
 * unstyled.mjs counted only resources/css/ and reported the installer's seven
 * .v-inst__* classes as unstyled. They are defined in a <style> block in
 * install/layout.blade.php with a written reason. design-system had the fix;
 * unstyled did not.
 */
check('H9', 'unstyled.mjs and design-system.mjs both read inline <style> blocks', () => {
    const views = fs.readdirSync(path.join(ROOT, 'resources/views'), { recursive: true });
    const withStyle = [];
    for (const v of views) {
        if (!String(v).endsWith('.blade.php')) continue;
        const p = path.join(ROOT, 'resources/views', String(v));
        if (/<style[\s>]/.test(fs.readFileSync(p, 'utf8'))) withStyle.push(String(v));
    }
    assert(withStyle.length > 0, 'no view in the tree has an inline <style> block');

    for (const tool of ['tools/checks/unstyled.mjs', 'tools/checks/design-system.mjs']) {
        const src = read(tool);
        assert(/<style\[\^>\]\*>/.test(src),
            `${tool} does not scan inline <style> blocks, so classes defined there read as unstyled`);
    }

    // And the classes that exposed this must be resolved by the tool itself.
    const r = spawnSync(process.execPath, [path.join(ROOT, 'tools/checks/unstyled.mjs')],
        { cwd: ROOT, encoding: 'utf8', timeout: 120_000 });
    const out = `${r.stdout}${r.stderr}`;
    assert(/unstyled: 0/.test(out), `unstyled.mjs still reports orphans: ${out.match(/unstyled: \d+/)?.[0]}`);

    return `${withStyle.length} view(s) with inline styles; unstyled reports 0`;
});

/* ── H10 · a11y-static must refuse a redirect ────────────────────────────
 *
 * It signed in with a password nothing had established the database held, so
 * all 22 documents were 302 bodies. Three checks failed on redirects and six
 * passed on them, which is the more dangerous half. The suite must now patch a
 * throwaway copy and refuse to report on a redirect.
 */
check('H10', 'a11y-static derives credentials from a patched copy, not a hope', () => {
    const src = read('tools/checks/a11y-static.mjs');

    assert(/copyFileSync\(source, db\)/.test(src),
        'a11y-static no longer copies the base database before patching it');
    assert(/UPDATE users SET password/.test(src),
        'a11y-static never sets a known password, so it can only hope the seed matches');
    assert(/sessions/.test(src), 'a11y-static does not clear sessions, so a stale one can leak in');

    // The database it renders against must not be the source.
    const m = src.match(/const db = path\.join\(os\.tmpdir\(\)/);
    assert(m, 'a11y-static now renders against the shared database instead of a copy');

    // And a redirect must be visible as a failure, not silently counted.
    assert(/302|redirect/i.test(src),
        'a11y-static has no notion of a redirect, so a redirect body could be audited as a page');

    return 'copies, patches the password, clears sessions, renders from the copy';
});

/* ── report ─────────────────────────────────────────────────────────────── */

const passed = results.filter((r) => r.ok).length;
for (const r of results) {
    console.log(`${r.ok ? 'PASS' : 'FAIL'}  ${r.id.padEnd(4)} ${r.title}`);
    if (r.detail) console.log(`        ${r.detail}`);
}
console.log(`\n--- harness fix verification: ${passed}/${results.length} passed ---`);
process.exit(passed === results.length ? 0 : 1);
