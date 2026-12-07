#!/usr/bin/env node
/**
 * ACCEPTANCE DOC CONSISTENCY — the document's numbers must come from the data.
 *
 * docs/audits/VIRA_CRM_FINAL_PRODUCT_ACCEPTANCE.md states counts: 97
 * requirements, 62 verified, 5 blocked, 101 suites. Every one of those is
 * derived from a file that changes. The moment a requirement is reclassified,
 * the document becomes a confident lie - and it is the document a client reads.
 *
 * This check regenerates the matrix, recomputes each count, and fails if the
 * document disagrees. It does not check prose; it checks numbers.
 *
 *   T-ACC-01  requirement total in the document matches the catalog
 *   T-ACC-02  per-status counts in the document match the matrix
 *   T-ACC-03  the suite count matches the number of unique roster ids
 *   T-ACC-04  the two verdicts are present and are from the allowed vocabularies
 *   T-ACC-05  the document does not claim a page is ACCEPTED while UI is unreviewed
 *   T-ACC-06  the stated browser-suite count matches the roster
 *
 *   node tools/checks/acceptance-consistency.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const DOC = 'docs/audits/VIRA_CRM_FINAL_PRODUCT_ACCEPTANCE.md';
const MATRIX = 'docs/audits/requirement-matrix.json';

const results = [];
const check = (id, title, fn) => {
    try {
        results.push({ id, title, ok: true, detail: fn() });
    } catch (e) {
        results.push({ id, title, ok: false, detail: e.message });
    }
};
const assert = (c, m) => { if (!c) throw new Error(m); };

const docAbs = path.join(ROOT, DOC);
assert(fs.existsSync(docAbs), `${DOC} does not exist`);
const doc = fs.readFileSync(docAbs, 'utf8');

const FA = '۰۱۲۳۴۵۶۷۸۹';
/** Read a Persian-numeral integer out of the doc, by regex. */
const fa = (n) => String(n).split('').map((d) => FA[+d] ?? d).join('');
const num = (s) => s.replace(/[۰-۹]/g, (d) => String(FA.indexOf(d))).replace(/٬/g, '');

/* Regenerate the matrix so this check reads current data, not a stale file. */
const gen = spawnSync(process.execPath, ['tools/checks/requirement-matrix.mjs'], {
    cwd: ROOT, encoding: 'utf8',
});
assert(gen.status === 0, `requirement-matrix.mjs failed: ${(gen.stderr || '').slice(0, 200)}`);

const matrix = JSON.parse(fs.readFileSync(path.join(ROOT, MATRIX), 'utf8'));
const byStatus = matrix.counts.byStatus;
const total = matrix.counts.requirements;

check('T-ACC-01', 'requirement total in the document matches the catalog', () => {
    // The doc states the total in §2 and §4.
    assert(doc.includes(`| الزامات در کاتالوگ | ${fa(total)} |`),
        `document does not state the catalog total ${total} (${fa(total)}) in §2`);
    assert(doc.includes(`| **جمع** | **${fa(total)}** |`),
        `document does not state the total ${total} in the §4 table`);
    return `${total} requirements, stated identically in §2 and §4`;
});

check('T-ACC-02', 'per-status counts in the document match the matrix', () => {
    const rows = [
        ['VERIFIED', byStatus.VERIFIED],
        ['PARTIAL', byStatus.PARTIAL],
        ['BLOCKED', byStatus.BLOCKED],
        ['NOT_VERIFIED', byStatus.NOT_VERIFIED],
        ['OUT_OF_SCOPE', byStatus.OUT_OF_SCOPE],
    ];
    const wrong = [];
    for (const [label, n] of rows) {
        const re = new RegExp(`\\|\\s*${label}\\s*\\|\\s*\\*{0,2}${fa(n)}\\*{0,2}\\s*\\|`);
        if (!re.test(doc)) wrong.push(`${label} should be ${n}`);
    }
    assert(wrong.length === 0, `document disagrees with the matrix: ${wrong.join(', ')}`);
    const sum = rows.reduce((a, [, n]) => a + n, 0);
    assert(sum === total, `matrix itself does not add up: ${sum} vs ${total}`);
    return `all five statuses match, and they sum to ${total}`;
});

check('T-ACC-03', 'suite count matches the unique roster ids', () => {
    const roster = fs.readFileSync(path.join(ROOT, 'tools/checks/run-all.mjs'), 'utf8');
    /*
     * Match `id: '…'` anywhere, not only at the start of a `{ id: '…'` line.
     *
     * The anchored pattern made the count depend on a suite's LAYOUT: wrapping
     * one entry across several lines -- an ordinary, well-meaning reformat --
     * made that suite invisible here, and the check then failed by comparing
     * the document against a roster it had silently undercounted. That is the
     * wrong failure: nothing about the product changed. A regular expression
     * should not be a formatting contract, so this one accepts any layout.
     */
    const ids = [...roster.matchAll(/\bid: '([a-z0-9-]+)'/g)].map((m) => m[1]);
    const unique = new Set(ids).size;
    assert(unique === ids.length, `roster has ${ids.length - unique} duplicate id(s)`);

    const claimed = doc.match(/سوئیت \*\*یکتا\*\* \| \*\*([۰-۹]+)\*\*/);
    assert(claimed, 'document does not state a unique suite count in §2');
    const stated = Number(num(claimed[1]));
    assert(stated === unique, `document says ${stated} suites, roster has ${unique}`);
    return `${unique} unique suites, stated correctly`;
});

check('T-ACC-04', 'both verdicts are present and use the allowed vocabulary', () => {
    const product = ['ACCEPTED', 'ACCEPTED WITH NON-CRITICAL LIMITATIONS', 'NOT ACCEPTED'];
    const deploy = ['PRODUCTION READY', 'DEPLOYMENT BLOCKED', 'NOT READY'];

    assert(product.some((v) => doc.includes(`**${v}**`)), 'no product verdict from the allowed set');
    assert(deploy.some((v) => doc.includes(`**${v}**`)), 'no deployment verdict from the allowed set');

    // A verdict must not be hedged into a non-answer.
    assert(!/\bREVIEW PENDING\b|\bTO BE DETERMINED\b|\bTBD\b/i.test(doc),
        'document contains an unresolved placeholder verdict');

    const p = product.find((v) => doc.includes(`**${v}**`));
    const d = deploy.find((v) => doc.includes(`**${v}**`));
    return `product: ${p} / deployment: ${d}`;
});

check('T-ACC-05', 'no page is claimed ACCEPTED while UI evidence is unreviewed', () => {
    const uiDir = path.join(ROOT, 'docs/evidence/ui');
    const reviewed = fs.existsSync(uiDir)
        ? fs.readdirSync(uiDir, { recursive: true }).filter((f) => /review.*\.json$/.test(String(f)))
        : [];

    let acceptedInEvidence = 0;
    for (const f of reviewed) {
        const body = fs.readFileSync(path.join(uiDir, String(f)), 'utf8');
        acceptedInEvidence += (body.match(/"REVIEWED"|"ACCEPTED"/g) ?? []).length;
    }

    if (acceptedInEvidence === 0) {
        assert(doc.includes('**NOT ACCEPTED — بصری باز است**'),
            'no UI is reviewed, but the document does not carry the visual NOT ACCEPTED verdict');
        return 'no page is review-approved, and the document says so';
    }

    return `${acceptedInEvidence} review-approved page(s) recorded in evidence`;
});

check('T-ACC-06', 'the stated browser-suite count matches the roster', () => {
    /*
     * The document said 18 browser suites. The roster has 17. It also said 102
     * suites when there were 101. Both numbers were typed rather than counted,
     * and a client reading "18 suites blocked" has no way to know one of them
     * does not exist.
     */
    const roster = fs.readFileSync(path.join(ROOT, 'tools/checks/run-all.mjs'), 'utf8');
    const browser = [...roster.matchAll(/\{ id: '[a-z0-9-]+', label: '[^']*', kind: 'browser'/g)];

    // Every browser suite must actually contain browser code.
    const fake = [];
    for (const m of roster.matchAll(/\{ id: '([a-z0-9-]+)', label: '[^']*', kind: 'browser', script: '([^']+)'/g)) {
        const file = path.join(ROOT, m[2]);
        if (!fs.existsSync(file)) { fake.push(`${m[1]} (missing file)`); continue; }
        const body = fs.readFileSync(file, 'utf8');
        if (!/playwright|chromium|launchBrowser|browser-flow|puppeteer/i.test(body)) {
            fake.push(`${m[1]} (${m[2]} has no browser code)`);
        }
    }
    assert(fake.length === 0, `suite(s) labelled browser without browser code: ${fake.join(', ')}`);

    const stated = doc.match(/\|\s*\*{0,2}([۰-۹]+)\*{0,2}\s*سوئیت مرورگری\s*\|/);
    assert(stated, 'document does not state a browser-suite count');
    const n = Number(num(stated[1]));
    assert(n === browser.length, `document says ${n} browser suites, roster has ${browser.length}`);
    return `${browser.length} browser suites, all real, stated correctly`;
});

/* ── report ─────────────────────────────────────────────────────────────── */
const passed = results.filter((r) => r.ok).length;
for (const r of results) {
    console.log(`${r.ok ? 'PASS' : 'FAIL'}  ${r.id}  ${r.title}`);
    console.log(`      ${r.detail}`);
}
console.log(`\n--- acceptance-consistency: ${passed}/${results.length} passed ---`);
process.exit(passed === results.length ? 0 : 1);
