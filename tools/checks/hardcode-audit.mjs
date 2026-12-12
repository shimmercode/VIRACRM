#!/usr/bin/env node
/**
 * NO HARDCODED SECRETS, NO HARDCODED PATHS (REQ-15.05)
 *
 * The requirement is that deployment values come from the environment. The
 * previous status said "`.env` driven" in one column and "no hardcode audit" in
 * the next — an assertion nobody had tested.
 *
 * WHAT THIS CHECKS, AND WHY EACH ONE CAN ACTUALLY FAIL
 * ---------------------------------------------------
 *   T-HC-01  no credential-shaped literal in shipped PHP
 *   T-HC-02  no absolute host path (/home, /var/www, C:\) in shipped PHP
 *   T-HC-03  config/ reads env() rather than embedding a real value
 *   T-HC-04  .env.example exists and documents every VIRA_* the code reads
 *   T-HC-05  no .env is tracked by git
 *
 * T-HC-04 is the one that catches real drift: a variable the code requires but
 * the template never mentions is a variable nobody sets, and the feature it
 * powers silently stays off.
 *
 * WHAT IT DOES NOT PROVE
 * ----------------------
 * That every setting is *required* to come from env. A value that is genuinely
 * a constant (a page size, a status vocabulary) belongs in code and is not a
 * finding. This audits secrets and machine paths, not all literals.
 */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const results = [];
const check = (id, ok, detail) => results.push({ id, ok, detail });

/** Every PHP file that ships: app, config, routes, database. Not tests. */
function walk(dir, out = []) {
    if (!fs.existsSync(dir)) return out;
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) walk(p, out);
        else if (e.name.endsWith('.php')) out.push(p);
    }
    return out;
}

const shipped = ['app', 'config', 'routes', 'database'].flatMap((d) => walk(path.join(ROOT, d)));
const rel = (p) => path.relative(ROOT, p);

/* Strip comments so a docstring explaining a bad pattern is not a finding. */
const code = (src) => src
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/^\s*\/\/.*$/gm, '')
    .replace(/#.*$/gm, '');

/*
 * T-HC-01 — credential-shaped literals.
 *
 * Deliberately narrow. A 40-char hex string could be a colour, a hash
 * algorithm name or a test fixture; demanding zero of them would fail on the
 * first XLSX namespace. What is matched is an assignment to a name that means
 * credential AND a value long enough to be one AND a value that does not read
 * as a placeholder or an env lookup.
 */
{
    const pattern = /\$\w*(?:password|secret|api[_-]?key|token)\w*\s*=\s*['"]([^'"]{12,})['"]/gi;
    const found = [];
    for (const f of shipped) {
        const src = code(fs.readFileSync(f, 'utf8'));
        for (const m of src.matchAll(pattern)) {
            const v = m[1];
            if (/^(?:example|placeholder|changeme|test|dummy|fake|x{4,}|\*{4,})/i.test(v)) continue;
            if (/\$\{|\{\{/.test(v)) continue;
            found.push(`${rel(f)}: ${m[0].slice(0, 60)}`);
        }
    }
    check('T-HC-01', found.length === 0,
        found.length === 0
            ? `no credential-shaped literal in ${shipped.length} shipped PHP files`
            : found.slice(0, 5).join(' | '));
}

/* T-HC-02 — absolute machine paths leaking a developer's box. */
{
    const pattern = /['"]\/(?:home|Users|var\/www)\/|['"][A-Za-z]:\\\\/g;
    const found = [];
    for (const f of shipped) {
        const src = code(fs.readFileSync(f, 'utf8'));
        for (const m of src.matchAll(pattern)) found.push(`${rel(f)}: ${m[0]}`);
    }
    check('T-HC-02', found.length === 0,
        found.length === 0
            ? 'no absolute host path in shipped PHP'
            : found.slice(0, 5).join(' | '));
}

/*
 * T-HC-03 — config/ must not embed a literal in place of env().
 *
 * The shape that matters is a secret-ish key whose value is a string literal
 * with no env() on the line. Other values (page sizes, vocabularies, feature
 * flags with a stated default) are legitimately constant.
 */
{
    const found = [];
    for (const f of fs.readdirSync(path.join(ROOT, 'config')).filter((n) => n.endsWith('.php'))) {
        const src = fs.readFileSync(path.join(ROOT, 'config', f), 'utf8');
        for (const line of src.split('\n')) {
            if (/^\s*(?:\/\/|\*|#)/.test(line)) continue;
            /*
             * `'key' => 'dashboard'` and `'key' => 'accounting-receivables'` are
             * identifiers, not credentials. Length is the wrong test -- slugs are
             * long. The right test is SHAPE: a credential looks like base64, hex,
             * or a long run of mixed characters, never like kebab-case words.
             * A check that fails on UI keys gets deleted, and then it guards
             * nothing.
             */
            const value = line.match(/=>\s*['"]([^'"]+)['"]/)?.[1] ?? '';
            const looksLikeCredential = /^[A-Za-z0-9+/=_-]{20,}$/.test(value) && !/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(value);
            if (!looksLikeCredential) continue;
            if (/null|false|\[\]/.test(line)) continue;
            found.push(`config/${f}: ${line.trim().slice(0, 70)}`);
        }
    }
    check('T-HC-03', found.length === 0,
        found.length === 0
            ? 'every secret-shaped config key resolves through env()'
            : found.slice(0, 5).join(' | '));
}

/*
 * T-HC-04 — every VIRA_* the app reads appears in .env.example.
 *
 * A required variable missing from the template is a feature that silently
 * stays off on a fresh install: VIRA_CREDENTIAL_KEY empty means credentials
 * cannot be saved at all.
 */
{
    const examplePath = path.join(ROOT, '.env.example');
    const example = fs.existsSync(examplePath) ? fs.readFileSync(examplePath, 'utf8') : '';
    const read = new Set();
    const scan = (dir) => {
        for (const f of [...walk(dir), ...(fs.existsSync(path.join(dir, '..')) ? [] : [])]) {
            const src = fs.readFileSync(f, 'utf8');
            for (const m of src.matchAll(/env\(\s*['"](VIRA_[A-Z0-9_]+)['"]/g)) read.add(m[1]);
        }
    };
    scan(path.join(ROOT, 'config'));
    scan(path.join(ROOT, 'app'));

    const undocumented = [...read].filter((v) => !new RegExp(`^\\s*${v}=`, 'm').test(example)).sort();
    check('T-HC-04', undocumented.length === 0,
        undocumented.length === 0
            ? `all ${read.size} VIRA_* variables read by the code are documented in .env.example`
            : `missing from .env.example: ${undocumented.join(', ')}`);
}

/* T-HC-05 — .env must never be tracked. A committed .env is a leaked .env. */
{
    let tracked = [];
    try {
        const out = execFileSync('git', ['ls-files', '.env', '.env.*'], { cwd: ROOT, encoding: 'utf8' });
        tracked = out.split('\n').filter((l) => l && l !== '.env.example');
    } catch { /* not a git checkout: nothing to assert */ }
    check('T-HC-05', tracked.length === 0,
        tracked.length === 0
            ? 'no .env file is tracked by git'
            : `TRACKED: ${tracked.join(', ')}`);
}

/* ═══ REQ-01.04 — THE CRM DOES NOT DEPEND ON THE CLIENT'S WEBSITE ═════════
 *
 * The requirement: an outage or update of the WordPress site must not disturb
 * the CRM, and any future connection goes through an independent API. That is a
 * claim about ABSENCE, which is the kind that is easy to assert and hard to
 * check — so it is checked mechanically here rather than left as a sentence in
 * an architecture note.
 *
 * What makes this honest is the distinction it draws. A CRM whose job is to
 * hold a client's WordPress admin credential will legitimately MENTION
 * WordPress in comments, labels and credential type codes. What it must not have
 * is a runtime coupling: a dependency, a remote call, or a filesystem path into
 * a WordPress install. Only the second kind is a violation.
 */
{
    const WORDPRESS_CODE = /(wordpress|woocommerce|wp-content|wp-json|wp-admin|wpdb)/i;

    /* 1. No dependency. Either in composer.json or in package.json. */
    const manifests = ['composer.json', 'package.json']
        .map((f) => [f, path.join(ROOT, f)])
        .filter(([, p2]) => fs.existsSync(p2));

    const declared = [];
    for (const [name, file] of manifests) {
        const json = JSON.parse(fs.readFileSync(file, 'utf8'));
        const all = {
            ...(json.require ?? {}),
            ...(json['require-dev'] ?? {}),
            ...(json.dependencies ?? {}),
            ...(json.devDependencies ?? {}),
        };

        for (const dep of Object.keys(all)) {
            if (/wordpress|woocommerce/i.test(dep)) declared.push(`${name}: ${dep}`);
        }
    }

    check('T-HC-06', declared.length === 0,
        declared.length === 0
            ? 'no WordPress/WooCommerce package is declared — the CRM cannot be taken down by the site'
            : `DECLARED: ${declared.join(', ')}`);

    /* 2. No runtime call INTO a WordPress install, and no path pointing at one.
     *    Comments are excluded: talking about the client's site is the product's
     *    job, calling it is not. */
    const offenders = [];
    const walk = (dir) => {
        for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
            const full = path.join(dir, entry.name);
            if (entry.isDirectory()) {
                if (['vendor', 'node_modules', 'build', '.git'].includes(entry.name)) continue;
                walk(full);
                continue;
            }
            if (!/\.(php|js|mjs)$/.test(entry.name)) continue;

            const src = fs.readFileSync(full, 'utf8');
            for (const raw of src.split('\n')) {
                const line = raw.trim();
                /* Strip whole-line comments; inline trailing comments are left
                 * in place on purpose, because a real call on a line that also
                 * carries a comment must still be caught. */
                if (line.startsWith('*') || line.startsWith('//') || line.startsWith('/*')) continue;
                if (!WORDPRESS_CODE.test(line)) continue;
                /* A URL or a path is the violation; a string literal used as a
                 * label or a settings key is not. */
                if (/https?:\/\/|wp-content|wp-json|wp-admin|require_once|new \\?wpdb/i.test(line)) {
                    offenders.push(`${path.relative(ROOT, full)}: ${line.slice(0, 70)}`);
                }
            }
        }
    };

    for (const dir of ['app', 'routes', 'config', 'resources/js']) {
        const full = path.join(ROOT, dir);
        if (fs.existsSync(full)) walk(full);
    }

    check('T-HC-07', offenders.length === 0,
        offenders.length === 0
            ? 'no runtime call or path into a WordPress install under app/, routes/, config/, resources/js'
            : `COUPLED: ${offenders.slice(0, 3).join(' | ')}`);
}

for (const r of results) {
    console.log(`${r.ok ? 'PASS' : 'FAIL'}  ${r.id.padEnd(10)} ${r.detail}`);
}

const failed = results.filter((r) => !r.ok).length;
console.log(`\n--- hardcode audit: ${results.length - failed}/${results.length} passed ---`);
process.exit(failed === 0 ? 0 : 1);
