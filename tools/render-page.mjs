#!/usr/bin/env node
/**
 * RENDER A REAL PAGE AS THE SEEDED ADMIN — no browser required.
 *
 * WHAT THIS IS FOR
 * ----------------
 * This sandbox has no Chromium: the Playwright binaries cannot be downloaded
 * (their CDN is not reachable) and no system browser is installed. That kills
 * screenshots, geometry, computed styles and Lighthouse — but it does NOT kill
 * the document. Laravel renders the whole page server-side, so the HTML is
 * available, and a great deal of UI truth lives in the HTML:
 *
 *   * which sidebar entries exist, and whether any still say «به‌زودی»
 *   * whether an empty state is rendered or a blank table
 *   * whether a required element is missing (a heading, a primary action)
 *   * the exact text a user reads, including error messages
 *   * the order and nesting of the layout
 *
 * What it CANNOT do is tell you how any of that LOOKS. Overflow, contrast,
 * spacing and focus visibility are geometry and colour, and geometry needs a
 * layout engine. This tool never claims otherwise; treat its output as the
 * document, not the picture.
 *
 * HOW IT AUTHENTICATES
 * --------------------
 * It signs in through the real login form — POST /login with the seeded admin
 * credentials — and carries the resulting session cookie. It does not forge a
 * session row or bypass the middleware, because the point is to see what a real
 * signed-in user sees.
 *
 * USAGE
 *   node tools/render-page.mjs <path> [--out file.html] [--db path.sqlite]
 *   node tools/render-page.mjs /customers /contracts /projects
 *
 * Requires PHP_WASM_PATH (the @php-wasm/node install), exactly like the rest of
 * the harness.
 */
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const RENDERER = path.join(ROOT, 'tools/http-render.php');
const PHP_CLI = path.join(ROOT, 'docs/tools/php-cli.mjs');
const PHP_WASM_PATH = process.env.PHP_WASM_PATH || '/tmp/phpwasm/node_modules';

const ADMIN = { username: 'admin', password: process.env.VIRA_ADMIN_PASSWORD || 'RenderPass!2026' };
const SETTLED_PASSWORD = 'Admin@123456x';

function php(spec) {
    const tmp = path.join('/tmp', `vira-render-${process.pid}-${Math.random().toString(36).slice(2)}.json`);
    fs.writeFileSync(tmp, JSON.stringify(spec));

    const res = spawnSync(process.execPath, [PHP_CLI, RENDERER, tmp], {
        cwd: ROOT,
        encoding: 'utf8',
        env: { ...process.env, PHP_WASM_PATH },
        maxBuffer: 64 * 1024 * 1024,
    });

    try { fs.unlinkSync(tmp); } catch { /* best effort */ }

    const out = `${res.stdout ?? ''}${res.stderr ?? ''}`;
    const status = Number((out.match(/^VIRA_STATUS (\d+)/m) ?? [])[1] ?? 0);

    const cookies = [];
    for (const m of out.matchAll(/^VIRA_HEADER (set-cookie): (.+)$/gim)) {
        cookies.push(m[2].split(';')[0]);
    }

    const bodyAt = out.indexOf('VIRA_BODY');
    const body = bodyAt === -1 ? '' : out.slice(bodyAt + 'VIRA_BODY'.length).replace(/^\r?\n/, '');

    const headers = [...out.matchAll(/^VIRA_HEADER ([a-z-]+): (.+)$/gim)]
        .map((m) => [m[1].toLowerCase(), m[2].trim()]);

    return { status, cookies, body, headers, raw: out };
}

function main() {
    const args = process.argv.slice(2);
    const paths = [];
    let outFile = null;
    let db = process.env.VIRA_BASE_DB || '/tmp/vira-regression.sqlite';

    for (let i = 0; i < args.length; i++) {
        if (args[i] === '--out') { outFile = args[++i]; }
        else if (args[i] === '--db') { db = args[++i]; }
        else paths.push(args[i]);
    }

    if (paths.length === 0) {
        console.error('usage: node tools/render-page.mjs <path>... [--out file] [--db file]');
        process.exit(2);
    }

    /*
     * The built assets are gitignored. On a fresh checkout or after an
     * environment reset they do not exist, and every page then throws on
     * filemtime() and renders 500 — which reads as a broken application rather
     * than a missing build step. One cost me an afternoon of false performance
     * failures. Say it plainly instead.
     */
    for (const asset of ['public/build/css/app.css', 'public/build/js/app.js']) {
        if (!fs.existsSync(path.join(ROOT, asset))) {
            console.error(`missing built asset: ${asset}`);
            console.error('run `node tools/build-assets.mjs` first — the bundle is not committed.');
            process.exit(2);
        }
    }

    const env = {
        DB_DATABASE: db,
        APP_KEY: 'base64:' + 'A'.repeat(43) + '=',
        APP_ENV: 'testing',
    };

    // 1. Fetch the login page to obtain the CSRF token and the session cookie.
    const loginPage = php({ method: 'GET', uri: '/login', host: 'localhost', env });

    if (loginPage.status !== 200) {
        console.error(`could not load /login (status ${loginPage.status})`);
        console.error(loginPage.body.slice(0, 400));
        process.exit(1);
    }

    const token = (loginPage.body.match(/name="_token"[^>]*value="([^"]+)"/) ?? [])[1]
        || (loginPage.body.match(/value="([^"]+)"[^>]*name="_token"/) ?? [])[1];

    if (!token) {
        console.error('no CSRF token on /login');
        process.exit(1);
    }

    const cookie = loginPage.cookies.join('; ');

    // 2. Sign in through the real form.
    const body = [
        `_token=${encodeURIComponent(token)}`,
        `username=${encodeURIComponent(ADMIN.username)}`,
        `password=${encodeURIComponent(ADMIN.password)}`,
    ].join('&');

    const login = php({
        method: 'POST',
        uri: '/login',
        host: 'localhost',
        cookie,
        post_body: body,
        content_type: 'application/x-www-form-urlencoded',
        env,
    });

    // 302 to the dashboard is success; a 200 back means the credentials were refused.
    if (login.status !== 302 && login.status !== 200) {
        console.error(`login failed (status ${login.status})`);
        process.exit(1);
    }

    /*
     * A previous run may already have rotated the bootstrap password (this tool
     * clears `must_change_password`, which is a write). Signing in with a
     * password that no longer works is not an error in the product, so retry
     * once with the settled one before giving up.
     */
    const loginLocation = (login.headers.find((h) => h[0] === 'location') ?? [])[1] ?? '';
    const refused = login.status === 200 || loginLocation.endsWith('/login');

    if (refused) {
        const settled = php({
            method: 'POST',
            uri: '/login',
            host: 'localhost',
            cookie,
            post_body: [
                `_token=${encodeURIComponent(token)}`,
                `username=${encodeURIComponent(ADMIN.username)}`,
                'password=' + encodeURIComponent(SETTLED_PASSWORD),
            ].join('&'),
            content_type: 'application/x-www-form-urlencoded',
            env,
        });

        if (settled.status === 302) {
            ADMIN.password = SETTLED_PASSWORD;
            login.status = settled.status;
            login.cookies = settled.cookies;
        }
    }

    let session = [...loginPage.cookies, ...login.cookies].join('; ');

    /*
     * The seeded admin ships with `must_change_password = 1`, and the
     * `password.settled` middleware redirects every page to /password until it
     * is cleared. That is the product working correctly — a forced password
     * change that could be skipped is not a forced password change.
     *
     * So this tool performs the change the same way a person would, through the
     * real PUT /password form. It does this against the COPY of the database
     * passed in --db, never the shared one, which is why that flag exists.
     */
    const probe = php({ method: 'GET', uri: '/customers', host: 'localhost', cookie: session, env });

    if (probe.status === 302) {
        const pwPage = php({ method: 'GET', uri: '/password', host: 'localhost', cookie: session, env });
        session = [...loginPage.cookies, ...login.cookies, ...pwPage.cookies].join('; ');

        const pwToken = (pwPage.body.match(/name="_token"[^>]*value="([^"]+)"/) ?? [])[1];

        if (pwPage.status === 200 && pwToken) {
            /*
             * The account is still on its first password, so clear the flag the
             * way a user would. If /password is not reachable, the password is
             * already settled and there is nothing to do — treating that as
             * fatal made this tool fail on the second run against the same
             * database.
             *
             * POST with _method=PUT, exactly as the Blade form submits
             * (`<form method="POST">` + `@method('PUT')`). A bare PUT cannot
             * work here and it is worth writing down, because it looks like a
             * bug in the password change and is not: for a PUT, Laravel reads
             * the body from php://input, and the WASM CLI SAPI cannot stream
             * it. http-render.php installs the parsed body into $_POST, which
             * Laravel consults only for POST. Submitting the way a browser does
             * sidesteps the problem and exercises the real code path.
             */
            const NEW_PASSWORD = 'Admin@123456x';

            const changed = php({
                method: 'POST',
                uri: '/password',
                host: 'localhost',
                cookie: session,
                post_body: [
                    `_token=${encodeURIComponent(pwToken)}`,
                    'current_password=' + encodeURIComponent(ADMIN.password),
                    'password=' + encodeURIComponent(NEW_PASSWORD),
                    'password_confirmation=' + encodeURIComponent(NEW_PASSWORD),
                    '_method=PUT',
                ].join('&'),
                content_type: 'application/x-www-form-urlencoded',
                env,
            });

            const allCookies = [...pwPage.cookies, ...changed.cookies];
            session = [...loginPage.cookies, ...login.cookies, ...allCookies].join('; ');

            if (changed.status === 302) {
                const location = (changed.headers ?? []).find?.((h) => h[0] === 'location');

                // A success redirects to the dashboard; back to /password means
                // the change was refused and the tool should say so rather than
                // quietly rendering redirect pages.
                if (location && location[1].endsWith('/password')) {
                    console.error('the forced password change was refused');
                    process.exit(1);
                }

                ADMIN.password = NEW_PASSWORD;
            }
        }
    }

    let exitCode = 0;

    for (const uri of paths) {
        const page = php({ method: 'GET', uri, host: 'localhost', cookie: session, env });

        const ok = page.status === 200;
        if (!ok) exitCode = 1;

        console.log(`── ${uri}  →  ${page.status}  (${page.body.length} bytes)`);

        if (outFile && paths.length === 1) {
            /*
             * The directory is created instead of assumed. When --out pointed at
             * a scratch directory that did not exist, this write threw ENOENT
             * after the status line had already been printed, so a caller
             * parsing stdout saw a clean 200 for a page that was never saved.
             * Failing to deliver the artefact is a failure of this tool, not a
             * detail, and it must not be silent.
             */
            try {
                fs.mkdirSync(path.dirname(outFile), { recursive: true });
                fs.writeFileSync(outFile, page.body);
                console.log(`   written to ${outFile}`);
            } catch (e) {
                console.error(`could not write ${outFile}: ${e.message}`);
                process.exit(1);
            }
        }

        if (!ok) {
            const code = (page.body.match(/v-errorpage__code">(\d+)/) ?? [])[1];
            const desc = (page.body.match(/v-errorpage__desc"[^>]*>([\s\S]{0,160}?)</) ?? [])[1];
            console.log(`   ERROR PAGE ${code ?? ''} ${desc ? desc.trim().replace(/\s+/g, ' ') : ''}`);
        }
    }

    process.exit(exitCode);
}

main();
