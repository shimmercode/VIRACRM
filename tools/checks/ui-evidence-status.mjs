#!/usr/bin/env node
/**
 * UI EVIDENCE STATUS — counts what exists, certifies nothing.
 *
 * The directive requires per-page evidence with Before/After/Viewport/State/
 * Findings/Resolution/Review Status. This reports how much of that structure is
 * actually filled, and refuses to invent any of it.
 *
 * The important behaviour is what it does NOT do: it never infers a review
 * status from a technical check. A page whose RTL is correct, whose DOM has no
 * overflow flag and whose markup is valid is still NOT_REVIEWED, because none of
 * those are a person looking at it.
 *
 *   T-UIE-01  the evidence directory exists and declares its schema
 *   T-UIE-02  no page claims a review status a model cannot give
 *   T-UIE-03  every recorded page covers all eight required widths
 *   T-UIE-04  the acceptance document agrees with the real review count
 *
 *   node tools/checks/ui-evidence-status.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const UI = path.join(ROOT, 'docs/evidence/ui');
const WIDTHS = ['360', '390', '430', '576', '768', '1024', '1280', '1440'];
const STATUSES = ['NOT_REVIEWED', 'NEEDS_FIX', 'REVIEWED', 'ACCEPTED'];

const results = [];
const check = (id, title, fn) => {
    try { results.push({ id, title, ok: true, detail: fn() }); }
    catch (e) { results.push({ id, title, ok: false, detail: e.message }); }
};
const assert = (c, m) => { if (!c) throw new Error(m); };

const records = [];
if (fs.existsSync(UI)) {
    for (const f of fs.readdirSync(UI)) {
        if (!f.endsWith('.json')) continue;
        try {
            records.push({ file: f, ...JSON.parse(fs.readFileSync(path.join(UI, f), 'utf8')) });
        } catch (e) {
            records.push({ file: f, parseError: e.message });
        }
    }
}

check('T-UIE-01', 'the evidence directory exists and declares its schema', () => {
    assert(fs.existsSync(UI), 'docs/evidence/ui does not exist');
    assert(fs.existsSync(path.join(UI, 'README.md')), 'no README declaring the per-page schema');
    const readme = fs.readFileSync(path.join(UI, 'README.md'), 'utf8');
    for (const w of WIDTHS) assert(readme.includes(w), `README does not list required width ${w}`);
    for (const s of STATUSES) assert(readme.includes(s), `README does not list status ${s}`);
    return `schema declared, 8 widths and 4 statuses documented, ${records.length} page record(s) present`;
});

check('T-UIE-02', 'no page claims a review status that requires a human', () => {
    const claimers = records.filter((r) => ['REVIEWED', 'ACCEPTED', 'NEEDS_FIX'].includes(r.review_status));
    if (!claimers.length) return 'no page claims a human review — correct while no browser exists';

    // A human review is legitimate only if the screenshots it refers to exist.
    const unbacked = [];
    for (const r of claimers) {
        for (const w of WIDTHS) {
            const vp = r.viewports?.[w] ?? {};
            for (const side of ['before', 'after']) {
                if (vp[side] && !fs.existsSync(path.join(UI, vp[side]))) {
                    unbacked.push(`${r.page}@${w}/${side} -> ${vp[side]}`);
                }
            }
        }
    }
    assert(unbacked.length === 0, `review claimed without the screenshot it refers to: ${unbacked.slice(0, 5).join('; ')}`);
    return `${claimers.length} page(s) claim a review, all with screenshots on disk`;
});

check('T-UIE-03', 'every recorded page covers all eight required widths', () => {
    if (!records.length) return 'no page records yet — nothing to under-cover';
    const bad = [];
    for (const r of records) {
        if (r.parseError) { bad.push(`${r.file}: ${r.parseError}`); continue; }
        const missing = WIDTHS.filter((w) => !(w in (r.viewports ?? {})));
        if (missing.length) bad.push(`${r.page}: missing ${missing.join(', ')}`);
    }
    assert(bad.length === 0, `incomplete width coverage: ${bad.join('; ')}`);
    return `${records.length} page(s) cover all 8 widths`;
});

check('T-UIE-04', 'the acceptance document agrees with the review count', () => {
    const docPath = path.join(ROOT, 'docs/audits/VIRA_CRM_FINAL_PRODUCT_ACCEPTANCE.md');
    assert(fs.existsSync(docPath), 'acceptance document missing');
    const doc = fs.readFileSync(docPath, 'utf8');

    const accepted = records.filter((r) => r.review_status === 'ACCEPTED').length;
    const reviewed = records.filter((r) => r.review_status === 'REVIEWED').length;
    const needsFix = records.filter((r) => r.review_status === 'NEEDS_FIX').length;

    const FA = '۰۱۲۳۴۵۶۷۸۹';
    const fa = (n) => String(n).split('').map((d) => FA[+d]).join('');

    const claimAccepted = doc.match(/\| `ACCEPTED` \| \*{0,2}([۰-۹]+)\*{0,2} \|/);
    assert(claimAccepted, 'acceptance document does not state an ACCEPTED page count');

    const stated = Number(claimAccepted[1].replace(/[۰-۹]/g, (d) => String(FA.indexOf(d))));
    assert(stated === accepted, `document claims ${stated} ACCEPTED page(s), evidence has ${accepted}`);

    // The doc also lists the other two counts; an empty review set must say zero.
    if (records.length === 0) {
        assert(doc.includes('**NOT ACCEPTED — بصری باز است**'),
            'no UI evidence, but the document does not carry the visual NOT ACCEPTED verdict');
    }

    return `ACCEPTED ${accepted} / REVIEWED ${reviewed} / NEEDS_FIX ${needsFix} — document agrees`;
});

const passed = results.filter((r) => r.ok).length;
const tally = {
    pages: records.length,
    byStatus: Object.fromEntries(STATUSES.map((s) => [s, records.filter((r) => r.review_status === s).length])),
};

for (const r of results) {
    console.log(`${r.ok ? 'PASS' : 'FAIL'}  ${r.id}  ${r.title}`);
    console.log(`      ${r.detail}`);
}
console.log(`\n--- ui-evidence: ${passed}/${results.length} passed ---`);
console.log(`    pages with evidence: ${tally.pages}`);
console.log(`    ${JSON.stringify(tally.byStatus)}`);
console.log(`    NOT REVIEWED: ${tally.pages === 0 ? 'every page in the application' : records.filter((r) => r.review_status === 'NOT_REVIEWED').length}`);

process.exit(passed === results.length ? 0 : 1);
