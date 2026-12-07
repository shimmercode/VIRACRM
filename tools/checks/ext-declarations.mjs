#!/usr/bin/env node
/**
 * composer.json must declare every PHP extension the application treats as required.
 *
 * WHY THIS EXISTS
 * ---------------
 * `InstallCheckCommand::checkExtensions()` has always carried a `$required` map —
 * pdo, mbstring, openssl, json, ctype, fileinfo, tokenizer — and marks a missing one
 * a hard FAIL with the reason "the application will fatal at some request, not at
 * install time, which makes it much harder to diagnose later".
 *
 * `composer.json` declared NONE of them. So on a host without mbstring:
 *
 *     composer install   -> success
 *     first Persian string -> fatal
 *
 * The installer was telling the truth and composer was being silent, and the
 * disagreement only surfaced on the host, at runtime, in front of the client. The
 * two lists had no reason to stay in step because nothing compared them.
 *
 * This check compares them. The application's own `$required` array is the source of
 * truth: whatever the code says it needs, the manifest must declare.
 *
 * It also re-derives the lock's content-hash, because editing composer.json without
 * updating the lock makes `composer install` re-resolve — the exact failure PG-1
 * exists to prevent, reintroduced by a one-line manifest change.
 *
 *   node tools/checks/ext-declarations.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

const results = [];
const check = (id, ok, detail) => results.push({ id, ok, detail });

/* ── what the application says it requires ──────────────────────────────── */

const command = read('app/Console/Commands/InstallCheckCommand.php');
const block = command.match(/\$required = \[(.*?)\];/s);

if (!block) {
    check('T-EXT-00', false, 'could not find the $required map in InstallCheckCommand — this check cannot see the truth it compares against');
} else {
    const codeRequired = [...block[1].matchAll(/'([a-z_]+)'\s*=>/g)].map((m) => m[1]).sort();

    /* ── what the manifest declares ─────────────────────────────────────── */

    const composer = JSON.parse(read('composer.json'));
    const declared = Object.keys(composer.require || {})
        .filter((k) => k.startsWith('ext-'))
        .map((k) => k.slice(4))
        .sort();

    const missing = codeRequired.filter((e) => !declared.includes(e));
    const extra = declared.filter((e) => !codeRequired.includes(e));

    check(
        'T-EXT-01',
        missing.length === 0,
        missing.length === 0
            ? `all ${declared.length} code-required extensions are declared in composer.json`
            : `composer.json does not declare: ${missing.join(', ')} — composer install would succeed on a host that cannot run the app`,
    );

    /*
     * EXTRA is reported but not failed. Declaring something the code does not use is
     * untidy, not broken: it makes install stricter, which fails safe. The dangerous
     * direction is the missing one.
     */
    check(
        'T-EXT-02',
        true,
        extra.length === 0
            ? 'no extensions declared beyond what the code requires'
            : `declared but not in the code's required list (fails safe, worth reviewing): ${extra.join(', ')}`,
    );

    /* pdo is not a driver. A host can have ext-pdo and no pdo_mysql. */
    const drivers = Object.keys(composer.suggest || {}).filter((k) => k.startsWith('ext-pdo_'));
    check(
        'T-EXT-03',
        drivers.length > 0,
        drivers.length > 0
            ? `database drivers are declared as suggestions, not requirements (${drivers.join(', ')}) — correct, because the engine is chosen at deploy time`
            : 'no ext-pdo_* driver is mentioned at all; an operator would not learn that the MySQL driver is separate from ext-pdo',
    );
}

/* ── the lock must agree with composer.json ─────────────────────────────── */

{
    const composer = JSON.parse(read('composer.json'));
    const lock = JSON.parse(read('composer.lock'));

    const relevantKeys = ['name', 'version', 'require', 'require-dev', 'conflict', 'replace',
        'provide', 'minimum-stability', 'prefer-stable', 'repositories', 'extra'];

    const relevant = {};
    for (const k of relevantKeys) if (k in composer) relevant[k] = composer[k];
    if (composer.config?.platform) relevant.config = { platform: composer.config.platform };

    /* PHP ksort is not recursive, and JsonFile::encode($x, 0) is compact with
       slashes escaped — both matter or the hash never matches. */
    const sorted = Object.fromEntries(Object.keys(relevant).sort().map((k) => [k, relevant[k]]));
    const payload = JSON.stringify(sorted).replace(/\//g, '\\/');
    const computed = crypto.createHash('md5').update(payload).digest('hex');

    check(
        'T-EXT-04',
        computed === lock['content-hash'],
        computed === lock['content-hash']
            ? 'composer.lock content-hash matches composer.json — composer install will use the lock, not re-resolve'
            : `content-hash STALE: lock=${lock['content-hash']} composer.json=${computed} — composer install would re-resolve`,
    );
}

/* ── report ─────────────────────────────────────────────────────────────── */

for (const r of results) {
    console.log(`${r.ok ? 'PASS' : 'FAIL'}  ${r.id.padEnd(12)} ${r.detail}`);
}

const failed = results.filter((r) => !r.ok).length;
console.log(`\n--- ext-declarations: ${results.length - failed}/${results.length} passed ---`);
process.exit(failed === 0 ? 0 : 1);
