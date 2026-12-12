#!/usr/bin/env node
/**
 * REQUIREMENT MATRIX — one row per requirement, seven columns, machine-readable.
 *
 * The directive asks for requirement -> design -> implementation -> test ->
 * evidence -> status. This produces exactly that, by joining four sources that
 * already exist rather than by introducing a fifth that could disagree with them:
 *
 *   requirement    docs/requirements/requirements.catalog.yaml   (id, text, section, type)
 *   design         the design-system page doc named in `modules`, when one exists
 *   implementation controllers/services/routes that reference the module
 *   test           tests.catalog.yaml rows whose req field names this requirement
 *   evidence       traceability-status.json's citation, verbatim
 *   status         traceability-status.json's verdict, verbatim
 *
 * Nothing is inferred. Where a column has no source it is null and stays null.
 * A null in `test` means no test claims this requirement — which is a finding,
 * not a gap to be filled by association.
 *
 *   node tools/checks/requirement-matrix.mjs [--out path]
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

/* ── 1. requirements ─────────────────────────────────────────────────────── */
const catalogRaw = read('docs/requirements/requirements.catalog.yaml');
const reqBlocks = catalogRaw.split(/(?=- \{id: )/).filter((b) => b.startsWith('- {id:'));

const pick = (b, field) => {
    const m = b.match(new RegExp(`\\b${field}:\\s*"((?:[^"\\\\]|\\\\.)*)"`));
    if (m) return m[1];
    const m2 = b.match(new RegExp(`\\b${field}:\\s*([^,}\\n]+)`));
    return m2 ? m2[1].trim().replace(/^"|"$/g, '') : null;
};

const requirements = reqBlocks.map((b) => ({
    id: pick(b, 'id'),
    group: pick(b, 'group'),
    type: pick(b, 'type'),
    priority: pick(b, 'priority'),
    title: pick(b, 'title'),
    section: pick(b, 'source_section'),
    modules: (pick(b, 'modules') || '').replace(/[[\]]/g, '').split(',').map((s) => s.trim()).filter(Boolean),
    declared_tests: (pick(b, 'tests') || '').replace(/[[\]]/g, '').split(',').map((s) => s.trim()).filter(Boolean),
}));

/* ── 2. status + evidence, verbatim ──────────────────────────────────────── */
const statusFile = JSON.parse(read('tools/traceability-status.json'));
const verdictOf = (id) => {
    const v = statusFile[id];
    if (!v) return { status: null, evidence: null };
    if (Array.isArray(v)) return { status: v[0] ?? null, evidence: v[1] ?? null };
    return { status: v.status ?? null, evidence: v.evidence ?? null };
};

/* ── 3. design-system page docs, by module name ──────────────────────────── */
const dsPages = {};
const dsDir = path.join(ROOT, 'design-system/vira-crm/pages');
if (fs.existsSync(dsDir)) {
    for (const f of fs.readdirSync(dsDir)) dsPages[f.replace(/\.md$/, '').toLowerCase()] = `design-system/vira-crm/pages/${f}`;
}

/* ── 4. implementation: which source files mention the module ────────────── */
const srcFiles = [];
const walk = (dir) => {
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) walk(p);
        else if (/\.(php)$/.test(e.name)) srcFiles.push(p);
    }
};
for (const d of ['app/Http/Controllers', 'app/Services', 'app/Models']) {
    const abs = path.join(ROOT, d);
    if (fs.existsSync(abs)) walk(abs);
}
const srcIndex = srcFiles.map((f) => ({
    rel: path.relative(ROOT, f),
    text: fs.readFileSync(f, 'utf8').toLowerCase(),
}));

/**
 * A module name counts as implemented somewhere only when at least one source
 * file is actually ABOUT it. A loose `includes()` match hits almost every file
 * (Pro- jects appears in a shared trait, an index view, a route file...) and
 * gives a column of fours that says nothing. So the test is the identifier, not
 * the word: the file must contain `class X`, or be the controller whose name
 * stems from the module, or reference the model statically.
 */
const implFor = (modules) => {
    if (!modules.length) return [];
    const hits = [];
    for (const m of modules) {
        const mod = m.toLowerCase().replace(/[^a-z]/g, '');
        if (!mod) continue;
        const stems = [mod.replace(/s$/, ''), mod];
        for (const { rel, text } of srcIndex) {
            const base = path.basename(rel).toLowerCase().replace(/[^a-z]/g, '');
            const declares = stems.some((st) => new RegExp(`class\\s+${st}\\w*`, 'i').test(text));
            const named = stems.some((st) => base.startsWith(st));
            const uses = stems.some((st) => new RegExp(`(::|new\\s+|use\\s+app\\\\models\\\\)[\\w\\\\]*${st}`, 'i').test(text));
            if (declares) hits.push({ rel, rank: 0 });
            else if (named) hits.push({ rel, rank: 1 });
            else if (uses) hits.push({ rel, rank: 2 });
        }
    }
    // Centrality, not alphabetical order: the file that declares the model or is
    // the module's own controller is the implementation. A controller that merely
    // references the model is context. Without this the column listed Dashboard
    // and Invoices under Customers and read as noise.
    const best = new Map();
    for (const h of hits) {
        const prev = best.get(h.rel);
        if (prev === undefined || h.rank < prev) best.set(h.rel, h.rank);
    }
    return [...best.entries()]
        .sort((a, b) => a[1] - b[1] || a[0].localeCompare(b[0]))
        .slice(0, 4)
        .map(([rel]) => rel);
};

/* ── 5. assemble ─────────────────────────────────────────────────────────── */
const rows = requirements.map((r) => {
    const { status, evidence } = verdictOf(r.id);
    const designPage =
        r.modules.map((m) => dsPages[m.toLowerCase()]).find(Boolean) ?? null;

    return {
        requirement: r.id,
        section: r.section,
        type: r.type,
        priority: r.priority,
        title: r.title,
        design: designPage,
        implementation: implFor(r.modules),
        tests: r.declared_tests,
        evidence,
        status,
        verdict_source: status ? 'tools/traceability-status.json' : null,
    };
});

/*
 * EVERY STATUS GETS A ROW, INCLUDING THE ONES AT ZERO.
 *
 * This used to be a plain tally over the rows, so a status that no requirement
 * currently holds was simply ABSENT from `byStatus` rather than present as 0.
 * The consumer that checks the acceptance document then read `undefined`, built
 * a regex with an empty numeral, and that regex matched anything — a check that
 * passes by matching nothing in particular. It went unnoticed while PARTIAL was
 * non-zero and surfaced the moment the last PARTIAL closed.
 *
 * A count of zero is information. Omitting it turns "the document must say 0"
 * into "the document may say anything", which is the opposite of a check.
 */
const STATUS_VOCAB = ['VERIFIED', 'PARTIAL', 'BLOCKED', 'NOT_VERIFIED', 'OUT_OF_SCOPE'];

const tally = Object.fromEntries(STATUS_VOCAB.map((k) => [k, 0]));
for (const r of rows) {
    const k = r.status ?? 'UNKNOWN';
    tally[k] = (tally[k] ?? 0) + 1;
}

const counts = {
    requirements: rows.length,
    withDesign: rows.filter((r) => r.design).length,
    withImplementation: rows.filter((r) => r.implementation.length).length,
    withTests: rows.filter((r) => r.tests.length).length,
    withEvidence: rows.filter((r) => r.evidence).length,
    byStatus: tally,
};

const out = {
    generatedAt: new Date().toISOString(),
    note:
        'One row per requirement. null means no source exists for that column; it is not an omission to be filled by guessing.',
    counts,
    rows,
};

const argOut = process.argv.indexOf('--out');
const dest = argOut > -1 ? process.argv[argOut + 1] : 'docs/audits/requirement-matrix.json';
fs.writeFileSync(path.join(ROOT, dest), JSON.stringify(out, null, 2) + '\n');

console.log(`wrote ${dest} — ${rows.length} requirements`);
console.log(`  design:         ${counts.withDesign}/${rows.length}`);
console.log(`  implementation: ${counts.withImplementation}/${rows.length}`);
console.log(`  tests declared: ${counts.withTests}/${rows.length}`);
console.log(`  evidence:       ${counts.withEvidence}/${rows.length}`);
console.log(`  status:         ${JSON.stringify(tally)}`);

const unbacked = rows.filter((r) => r.status === null);
if (unbacked.length) {
    console.log(`\n  ${unbacked.length} requirement(s) have no status at all:`);
    for (const r of unbacked.slice(0, 10)) console.log(`    ${r.requirement}`);
}
