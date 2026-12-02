#!/usr/bin/env node
/**
 * SOURCE EXTRACTION — every requirement must point at text that exists.
 *
 * The catalog claims each requirement was extracted from a specific line range
 * of the client's document. That claim is checkable, and until it is checked, a
 * requirement can cite line 400 of a 304-line file and nobody notices.
 *
 * This walks all 97 requirements and, for each one carrying a `source_lines`
 * citation, verifies that the cited range is in bounds and non-empty. It does
 * NOT judge whether the requirement faithfully represents the text - that is a
 * reading task, and this check does not pretend to do it.
 *
 * Requirements whose `source_section` is "—" are treated as deliberately
 * outside the fifteen sections and must carry a `scope_decision`; that is how
 * REQ-09.06 (XLSX export) is recorded, because §9 of the source document
 * mentions PDF and never Excel.
 *
 *   T-SRC-01  the source document exists and has all fifteen sections
 *   T-SRC-02  every line range is within bounds and contains text
 *   T-SRC-03  every requirement maps to a section 1..15, or states why not
 *   T-SRC-04  every requirement cited to a section cites real lines in it
 *
 *   node tools/checks/source-extraction.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const results = [];
const check = (id, title, fn) => {
    try { results.push({ id, title, ok: true, detail: fn() }); }
    catch (e) { results.push({ id, title, ok: false, detail: e.message }); }
};
const assert = (c, m) => { if (!c) throw new Error(m); };

const SRC = 'docs/requirements/source/Vira_CRM_Requirements_FA.txt';
const CAT = 'docs/requirements/requirements.catalog.yaml';

const srcLines = fs.readFileSync(path.join(ROOT, SRC), 'utf8').split('\n');
const cat = fs.readFileSync(path.join(ROOT, CAT), 'utf8');
const blocks = cat.split(/(?=- \{id: )/).filter((b) => b.startsWith('- {id:'));

const field = (b, name) => {
    const m = b.match(new RegExp(`\\b${name}:\\s*"((?:[^"\\\\]|\\\\.)*)"`));
    if (m) return m[1];
    const m2 = b.match(new RegExp(`\\b${name}:\\s*([^,}\\n]+)`));
    return m2 ? m2[1].trim() : null;
};

const reqs = blocks.map((b) => ({
    id: field(b, 'id'),
    section: field(b, 'source_section'),
    lines: field(b, 'source_lines'),
    type: field(b, 'type'),
    scope: field(b, 'scope_decision'),
}));

const FA = '۰۱۲۳۴۵۶۷۸۹';
const toAscii = (s) => String(s).replace(/[۰-۹]/g, (d) => String(FA.indexOf(d)));

/* Section headings in the source are «۱.» … «۱۵.» at line start. */
const headingLines = {};
srcLines.forEach((line, i) => {
    const m = line.match(/^([۰-۹]{1,2})\.\s+\S/);
    if (m) headingLines[toAscii(m[1])] = i + 1;
});

check('T-SRC-01', 'the source document exists and has all fifteen sections', () => {
    assert(srcLines.length > 100, `source is only ${srcLines.length} lines`);
    const found = Object.keys(headingLines).map(Number).sort((a, b) => a - b);
    const expected = Array.from({ length: 15 }, (_, i) => i + 1);
    const missing = expected.filter((n) => !found.includes(n));
    assert(missing.length === 0, `sections ${missing.join(', ')} not found as headings`);

    // The headings must be in ascending order, or two sections were read from
    // the same region of the file and the '15 sections' claim is hollow.
    let prev = 0;
    const outOfOrder = [];
    for (const n of found) {
        if (headingLines[String(n)] <= prev) outOfOrder.push(n);
        prev = headingLines[String(n)];
    }
    assert(outOfOrder.length === 0, `section heading(s) ${outOfOrder.join(', ')} are not in file order`);

    // Every heading must be followed by body text before the next heading.
    // A heading immediately followed by another heading is a section with no
    // requirements in it, which is exactly what this whole audit exists to rule out.
    const empty = [];
    for (let i = 0; i < found.length; i++) {
        const start = headingLines[String(found[i])];
        const end = i + 1 < found.length ? headingLines[String(found[i + 1])] : srcLines.length + 1;
        const body = srcLines.slice(start, end - 1).join('').trim();
        if (body.length === 0) empty.push(found[i]);
    }
    assert(empty.length === 0, `section(s) ${empty.join(', ')} have a heading and no body`);

    const map = found.map((n) => `§${n}:${headingLines[String(n)]}`).join(' ');
    return `${srcLines.length} lines; 15 headings in order, each with body text — ${map}`;
});

check('T-SRC-02', 'every line range is within bounds and contains text', () => {
    const outOfBounds = [];
    const empty = [];
    let cited = 0;

    for (const r of reqs) {
        if (!r.lines || !/^\d+-\d+$/.test(toAscii(r.lines))) continue;
        cited++;
        const [a, z] = toAscii(r.lines).split('-').map(Number);
        if (a < 1 || z > srcLines.length || a > z) {
            outOfBounds.push(`${r.id} cites ${r.lines} (file has ${srcLines.length} lines)`);
            continue;
        }
        if (srcLines.slice(a - 1, z).join('').trim().length === 0) empty.push(r.id);
    }

    assert(outOfBounds.length === 0, `out of bounds: ${outOfBounds.slice(0, 5).join('; ')}`);
    assert(empty.length === 0, `cited range is blank: ${empty.slice(0, 5).join(', ')}`);
    return `${cited} requirement(s) cite a real, non-empty line range`;
});

check('T-SRC-03', 'every requirement maps to a section 1..15, or states why not', () => {
    const offSection = [];
    for (const r of reqs) {
        const sec = toAscii(r.section ?? '').trim();
        const first = sec.split(/[-/,،]/)[0].trim();

        const inRange = /^\d{1,2}$/.test(first) && +first >= 1 && +first <= 15;
        if (inRange) continue;

        // Not in the fifteen sections: must be OUT_OF_SCOPE with a decision, or
        // come from a named addendum.
        const declaredElsewhere =
            (r.scope && r.scope !== '—') ||
            /MASTER ADDENDUM/i.test(r.section ?? '') ||
            r.type === 'proposed';

        if (!declaredElsewhere) offSection.push(`${r.id} (section "${r.section}", type ${r.type})`);
    }

    assert(offSection.length === 0, `no section and no scope decision: ${offSection.join(', ')}`);

    const inFifteen = reqs.filter((r) => {
        const first = toAscii(r.section ?? '').split(/[-/,،]/)[0].trim();
        return /^\d{1,2}$/.test(first) && +first >= 1 && +first <= 15;
    }).length;

    return `${inFifteen}/${reqs.length} map into sections 1..15; the rest carry a scope decision or come from the addendum`;
});

check('T-SRC-04', 'every requirement cited to a section cites real lines in it', () => {
    const wrong = [];
    for (const r of reqs) {
        if (!r.lines || !/^\d+-\d+$/.test(toAscii(r.lines))) continue;
        const first = toAscii(r.section ?? '').split(/[-/,،]/)[0].trim();
        if (!/^\d{1,2}$/.test(first)) continue;
        const start = headingLines[first];
        if (!start) continue;

        const [a] = toAscii(r.lines).split('-').map(Number);
        // A citation may start at the heading itself or later, never earlier.
        if (a < start) wrong.push(`${r.id} cites line ${a}, but §${first} begins at ${start}`);
    }
    assert(wrong.length === 0, wrong.slice(0, 5).join('; '));
    return 'no requirement cites a line before the section it claims to come from';
});

const passed = results.filter((r) => r.ok).length;
for (const r of results) {
    console.log(`${r.ok ? 'PASS' : 'FAIL'}  ${r.id}  ${r.title}`);
    console.log(`      ${r.detail}`);
}
console.log(`\n--- source-extraction: ${passed}/${results.length} passed ---`);
process.exit(passed === results.length ? 0 : 1);
