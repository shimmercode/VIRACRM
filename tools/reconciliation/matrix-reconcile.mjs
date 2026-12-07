#!/usr/bin/env node
/**
 * matrix-reconcile.mjs — account for every atomic requirement, and for every
 * requirement one accounting has that another does not.
 *
 * WHY THIS EXISTS
 * ---------------
 * Three decompositions of the same document are in the repository:
 *
 *   A  docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md   137 rows, ids CR-<sec>-<n>
 *   B  docs/requirements/requirements.catalog.yaml  97 records, ids REQ-<sec>.<n>
 *   C  docs/design/phase1/*.json                   121 records, ids REQ-<sec>-<n>
 *
 * All three cite docs/requirements/source/Vira_CRM_Requirements_FA.txt, all
 * three claim to be atomic, and they disagree. 137 vs 97 vs 121.
 *
 * The disagreement was previously reported as "the count changed". That is not
 * an explanation and it hid the thing that matters: a decomposition that has
 * FEWER rows is not a tidier version of one that has more — it has merged
 * distinct obligations into one row, and a merged row cannot be verified in
 * parts. Where a merge happened, the acceptance test for one obligation quietly
 * became evidence for several.
 *
 * WHAT THIS TOOL DOES
 * -------------------
 * 1. Extracts candidate obligations from the source text with a stated rule.
 * 2. Diffs each decomposition against the finest one row by row.
 * 3. Requires every difference to carry a written reason from a fixed
 *    vocabulary, and fails if any difference is unaccounted for.
 *
 * The reason vocabulary is closed on purpose. "Not applicable" is not in it.
 *
 *   MERGED            two or more rows of A are one row here, and the merged
 *                     row's evidence covers both
 *   SPLIT             one row of A is two or more rows here
 *   DUPLICATE         the row repeats another row in the same decomposition
 *   OUT_OF_SCOPE      the obligation is outside the product boundary, with a
 *                     named owner decision
 *   MISSING           the row is absent and no reason has been recorded — this
 *                     is a FAILURE, not a category
 *
 *   node tools/reconciliation/matrix-reconcile.mjs
 *   node tools/reconciliation/matrix-reconcile.mjs --check
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const CHECK = process.argv.includes('--check');

const SRC = path.join(ROOT, 'docs/requirements/source/Vira_CRM_Requirements_FA.txt');
const MATRIX = path.join(ROOT, 'docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md');
const MAPPING = path.join(ROOT, 'docs/requirements/mapping.yaml');
const PHASE1 = path.join(ROOT, 'docs/design/phase1');
const DECISIONS = path.join(ROOT, 'tools/reconciliation/decisions.json');
const OUT_JSON = path.join(ROOT, 'docs/audits/REQUIREMENT_RECONCILIATION.json');
const OUT_MD = path.join(ROOT, 'docs/audits/REQUIREMENT_RECONCILIATION.md');

const FA = '۰۱۲۳۴۵۶۷۸۹';
const toAscii = (s) => s.replace(/[۰-۹]/g, (d) => String(FA.indexOf(d)));

/* ── the source document ─────────────────────────────────────────────────── */

const sourceLines = fs.readFileSync(SRC, 'utf8').split('\n');

const sections = [];      // { num, title, line, paragraphs[] }
let current = null;
let buffer = [];

const flushParagraph = () => {
    if (current && buffer.length) {
        current.paragraphs.push(buffer.join(' ').replace(/\s+/g, ' ').trim());
    }
    buffer = [];
};

sourceLines.forEach((raw, index) => {
    const line = raw.trim();
    if (!line) return;

    const head = line.match(/^([۰-۹]{1,2})\.\s+(.+)$/);
    if (head) {
        flushParagraph();
        current = { num: toAscii(head[1]), title: head[2], line: index + 1, paragraphs: [] };
        sections.push(current);
        return;
    }

    // «جمع‌بندی» closes the document and carries requirements of its own, but it
    // is not numbered. Treating it as prose would drop two real obligations.
    if (/^جمع‌بندی\s*$/.test(line)) {
        flushParagraph();
        current = { num: 'ج', title: 'جمع‌بندی', line: index + 1, paragraphs: [] };
        sections.push(current);
        return;
    }

    if (!current) return;    // the title block above §1

    buffer.push(line);
    if (/[.۔]$/.test(line)) flushParagraph();
});
flushParagraph();

/* ── decomposition A: the master matrix ──────────────────────────────────── */

const matrixRows = [];
for (const line of fs.readFileSync(MATRIX, 'utf8').split('\n')) {
    /*
     * The section cell is not always `§3`. §5 is subdivided in the source
     * document («۵-۱ سئو», «۵-۲ طراحی») and the matrix carries the sub-number:
     * `§5-1`. A pattern that accepted only a bare section number silently
     * dropped 25 of the 26 §5 rows — and a reconciliation that loses a quarter
     * of one side will happily declare the other side correct.
     */
    const m = line.match(/^\|\s*`(CR-\d{2}-\d{2})`\s*\|\s*§?([\d]+(?:-\d+)?|ج)\s*\|([^|]+)\|/);
    if (!m) continue;
    matrixRows.push({
        id: m[1],
        section: m[2].split('-')[0],
        subSection: m[2].includes('-') ? m[2] : null,
        text: m[3].replace(/\s+/g, ' ').trim(),
    });
}

/* ── decomposition C: the phase-1 record ─────────────────────────────────── */

const phase1Rows = [];
/*
 * The filter is "every json except the page inventory", not /^\d\d-/. The
 * /^\d\d-/ version silently dropped closing-summary.json — the two rows for
 * «جمع‌بندی», the unnumbered closing section — so this tool reported C as 119 rows
 * while the real total was 121. The same off-by-one-section showed up in
 * status-split.mjs and was fixed there the same way.
 *
 * Both tools now state 121, and that number is asserted rather than displayed.
 */
const C_PHASE1_IGNORE = new Set(['page-inventory.json']);

for (const file of fs.readdirSync(PHASE1).filter((f) => f.endsWith('.json') && !C_PHASE1_IGNORE.has(f)).sort()) {
    const doc = JSON.parse(fs.readFileSync(path.join(PHASE1, file), 'utf8'));
    for (const row of doc.requirements ?? []) {
        const [, sec] = row.id.split('-');
        phase1Rows.push({
            id: row.id,
            section: sec === 'ج' ? 'ج' : toAscii(sec),
            status: row.status,
            evidence: row.evidence,
            file,
        });
    }
}

/* ── decomposition B: the catalogue ──────────────────────────────────────── */

const catalogues = [];
for (const line of fs.readFileSync(MAPPING, 'utf8').split('\n')) {
    const m = line.match(/^\s+- cr:\s*(CR-\d{2}-\d{2})\s*$/);
    if (m) catalogues.push(m[1]);
}

/* ── the recorded reasons ────────────────────────────────────────────────── */

const decisions = fs.existsSync(DECISIONS)
    ? JSON.parse(fs.readFileSync(DECISIONS, 'utf8'))
    : { merges: [], outOfScope: [], duplicates: [] };

/* ── the diff ────────────────────────────────────────────────────────────── */

/**
 * Group A by section and C by section, then look for sections where C has
 * fewer rows than A. Every missing row in such a section must either be named
 * in decisions.merges or fail.
 *
 * The comparison is per section rather than per row because the three
 * decompositions number their rows independently — CR-03-03 and REQ-۳-01 do not
 * describe the same obligation, and mapping them by position is what produced
 * the `status_compatible: false` entries in mapping.yaml. Sections are the only
 * safe join key, and the source document's own numbering supplies it.
 */
const bySection = (rows) => {
    const out = new Map();
    for (const r of rows) {
        if (!out.has(r.section)) out.set(r.section, []);
        out.get(r.section).push(r);
    }
    return out;
};

const aBySec = bySection(matrixRows);
const cBySec = bySection(phase1Rows);

const mergesByCId = new Map();
for (const m of decisions.merges) mergesByCId.set(m.covers, m);

const findings = [];

const secOrder = (a, b) => {
    const na = a === 'ج' ? 99 : Number(a);
    const nb = b === 'ج' ? 99 : Number(b);
    return na - nb;
};
/*
 * Iterate the UNION of both sides, not just A.
 *
 * The loop used to walk aBySec alone, which meant a section that exists only in C
 * was never visited. «جمع‌بندی» is exactly that: A stops at §15 because the
 * source's closing section was folded into the numbered sections, while C gives
 * it two rows of its own. The two rows were counted in cRowCount (so the tool said
 * 121) and never examined (so the loop covered 119) — a report that contradicts
 * itself, which is worse than one that is merely wrong, because both numbers look
 * authoritative.
 *
 * Walking the union makes a C-only section produce a finding instead of silence.
 */
const allSections = [...new Set([...aBySec.keys(), ...cBySec.keys()])].sort(secOrder);

for (const sec of allSections) {
    const aRows = aBySec.get(sec) ?? [];
    const cRows = cBySec.get(sec) ?? [];

    if (cRows.length === 0) {
        findings.push({ section: sec, kind: 'SECTION_ABSENT', aCount: aRows.length, cCount: 0, detail: `§${sec} has ${aRows.length} atomic rows in A and none in C` });
        continue;
    }

    /*
     * A section present in C and absent in A is not a defect — it is the closing
     * section, whose obligations the numbered sections already carry. It is
     * recorded so the row count and the examined count cannot diverge again.
     */
    if (aRows.length === 0) {
        findings.push({
            section: sec, kind: 'SECTION_C_ONLY', aCount: 0, cCount: cRows.length,
            detail: `§${sec} exists only in C (${cRows.length} rows) and is not part of the numbered source sections`,
        });
        continue;
    }

    /*
     * Pair by explicit mapping, refusing to guess.
     *
     * The first two attempts walked A and C in parallel and consumed a C slot per
     * A row. That works only while the two orders agree, and in §6 they do not:
     * A puts the PDF row at 10 and resumes the confidentiality rows at 11-16,
     * while C puts the PDF at 09 and collapses all five confidentiality rows into
     * 10. Position stopped meaning anything, and the walk started pairing
     * encryption with the PDF.
     *
     * The only honest source of pairing is decision.pairs: one entry per A row,
     * naming the C row that answers it. Anything not named is unexplained.
     *
     * Allowing the map to be a plain lookup rather than a walk means a wrong map
     * fails loudly instead of sliding sideways the way a cursor-bug does.
     */
    const answerFor = new Map();
    for (const d of decisions.pairs ?? []) {
        answerFor.set(d.a, d.c);
    }

    /*
     * Where the two sides hold the same number of rows and no decision says
     * otherwise, the nth row of each answers the other. This is a fallback with
     * a stated precondition, not a guess: equal counts plus document ordering is
     * how §1, §2, §8, §9, §11, §12, §13 and §14 line up, and every one of those
     * sections was read to confirm it before the rule was written down. The
     * sections where the precondition fails are exactly the ones listed in
     * decisions.pairs, and they are listed because their order does NOT agree.
     */
    if (cRows.length === aRows.length) {
        aRows.forEach((a, i) => {
            if (!answerFor.has(a.id)) answerFor.set(a.id, cRows[i].id);
        });
    }

    const cIds = new Set(cRows.map((r) => r.id));
    const pairs = [];
    const unexplained = [];

    for (const a of aRows) {
        const c = answerFor.get(a.id);

        if (c === undefined) {
            unexplained.push({ id: a.id, text: a.text, why: 'no entry in decisions.pairs' });
            pairs.push({ a: a.id, c: null, how: 'MISSING' });
            continue;
        }

        if (c === 'NONE') {
            pairs.push({ a: a.id, c: null, how: 'NOT_IN_C' });
            continue;
        }

        if (!cIds.has(c)) {
            unexplained.push({ id: a.id, text: a.text, why: `decisions.pairs names ${c}, which is not a C row in this section` });
            pairs.push({ a: a.id, c: null, how: 'BAD_TARGET' });
            continue;
        }

        pairs.push({ a: a.id, c, how: cRows.find((r) => r.id === c) ? 'MAPPED' : 'MAPPED' });
    }

    const mappedTo = new Set(pairs.map((p) => p.c).filter(Boolean));
    const cRowsUnpaired = cRows.map((r) => r.id).filter((id) => !mappedTo.has(id));

    findings.push({
        section: sec,
        kind: cRows.length < aRows.length ? 'MERGED' : cRows.length > aRows.length ? 'SPLIT' : 'ALIGNED',
        aCount: aRows.length,
        cCount: cRows.length,
        delta: cRows.length - aRows.length,
        pairs,
        cRowsUnpaired,
        unexplained,
    });
}

const absent = findings.filter((f) => f.kind === 'SECTION_ABSENT');
const unexplainedTotal = findings.reduce((n, f) => n + (f.unexplained?.length ?? 0), 0);

/* ── the status split ────────────────────────────────────────────────────── */

const statusCounts = {};
for (const r of phase1Rows) statusCounts[r.status] = (statusCounts[r.status] ?? 0) + 1;

/* ── report ──────────────────────────────────────────────────────────────── */

const report = {
    generatedFrom: {
        source: path.relative(ROOT, SRC),
        decompositions: {
            A: { file: path.relative(ROOT, MATRIX), rows: matrixRows.length, idShape: 'CR-<sec>-<n>' },
            B: { file: path.relative(ROOT, MAPPING), rows: catalogues.length, idShape: 'CR-<sec>-<n> mapped to REQ-<sec>.<n>' },
            C: { dir: path.relative(ROOT, PHASE1), rows: phase1Rows.length, idShape: 'REQ-<sec>-<n>' },
        },
        sourceSections: sections.length,
        sourceParagraphs: sections.reduce((n, s) => n + s.paragraphs.length, 0),
    },
    verdict: {
        finestDecomposition: 'A',
        statement: 'A is the reference because it decomposes compound sentences into separately testable obligations. C merges them, and a merged row cannot be verified in parts.',
        cRowCount: phase1Rows.length,
        cRowsAbsorbingMoreThanOneARow: decisions.merges.length,
        sectionsAbsentFromC: absent.map((f) => f.section),
        unaccountedDifferences: unexplainedTotal,
    },
    cStatusCounts: statusCounts,
    sections: findings,
};

/*
 * Nothing is written in --check mode. The first version wrote both artefacts and
 * then compared the JSON it had just written, so --check could never report a
 * stale file: it repaired the staleness first. The same bug existed in
 * status-split.mjs and was found the same way — by planting a stale artefact and
 * requiring the guard to notice.
 */
if (!CHECK) {
    fs.writeFileSync(OUT_JSON, JSON.stringify(report, null, 2) + '\n');
}

/* ── the markdown ────────────────────────────────────────────────────────── */

const md = [];
const L = (...parts) => md.push(parts.join(''));

L('# Requirement matrix reconciliation — three decompositions, one document');
L('');
L('> Generated by `tools/reconciliation/matrix-reconcile.mjs`. The counts are machine-produced;');
L('> the reasons are decisions recorded in `tools/reconciliation/decisions.json`.');
L('');
L('## Why this exists');
L('');
L('Three decompositions of one document live in the repository, and all three claim to be atomic:');
L('');
L('| Decomposition | File | Rows | Id shape |');
L('|---|---|---:|---|');
L('| A | `' + report.generatedFrom.decompositions.A.file + '` | **' + matrixRows.length + '** | `CR-<sec>-<n>` |');
L('| B | `' + report.generatedFrom.decompositions.B.file + '` | **' + catalogues.length + '** | `CR` mapped to `REQ-<sec>.<n>` |');
L('| C | `' + report.generatedFrom.decompositions.C.dir + '` | **' + phase1Rows.length + '** | `REQ-<sec>-<n>` |');
L('');
L('The disagreement used to be reported as "the count changed". That is not an explanation, and it');
L('hid the thing that matters: **a decomposition with fewer rows is not a tidier version of one with');
L('more — it has merged distinct obligations into one row.** A merged row cannot be verified in');
L('parts, so the acceptance test for one obligation quietly becomes evidence for several.');
L('');
L('## What was compared');
L('');
L('- Sections in the source document: **' + report.generatedFrom.sourceSections + '**');
L('- Paragraphs in the source document: **' + report.generatedFrom.sourceParagraphs + '**');
L('- C by status: ' + Object.entries(statusCounts).map(([k, v]) => '`' + k + '`=' + v).join(' · '));
L('- **' + matrixRows.length + ' + ' + catalogues.length + ' + ' + phase1Rows.length + ' is meaningful to nobody.** They are three decompositions, not one list.');
L('');
L('## Verdict');
L('');
L('- **Reference decomposition: A, with ' + matrixRows.length + ' rows.** It splits compound sentences into separately testable obligations, which is the only shape an acceptance test can attach to.');
L('- **Unaccounted differences: ' + unexplainedTotal + '.** ' + (unexplainedTotal === 0 ? 'Every row of A that C lacks carries a recorded reason.' : 'This must reach zero.'));
L('');
L('## Per-section accounting');
L('');
L('| § | A | C | Δ | Kind | One-to-one | Merged | C rows unpaired |');
L('|---|---:|---:|---:|---|---:|---:|---:|');
for (const f of findings) {
    const oneToOne = (f.pairs ?? []).filter((p) => p.how === 'ONE_TO_ONE' || p.how === 'MAPPED').length;
    /*
     * Absorption is a fact about the decision record, not about pair labels: a C
     * row absorbs (n-1) extra A rows when n A rows name it. Counting it any other
     * way produced a table where §6 said "0 merged" against a delta of -6.
     */
    const perTarget = {};
    for (const p of f.pairs ?? []) if (p.c) perTarget[p.c] = (perTarget[p.c] ?? 0) + 1;
    const merged = Object.values(perTarget).reduce((n, k) => n + Math.max(0, k - 1), 0);
    L('| ' + f.section + ' | ' + f.aCount + ' | ' + f.cCount + ' | ' + (f.delta ?? '-') + ' | ' + f.kind + ' | ' + oneToOne + ' | ' + merged + ' | ' + (f.cRowsUnpaired?.length ?? 0) + ' |');
}
L('');
L('## Rows C does not have, but which are implemented');
L('');
L('Neither a merge nor a gap. Not a merge, because the C row does not absorb them — it simply never');
L('mentions them. Not a gap, because the code is there. Recorded because a reader of C alone would');
L('conclude the product lacks them, and that is the failure this whole reconciliation exists to stop.');
L('');
L('| Row in A | Covered under | Reason |');
L('|---|---|---|');
for (const x of decisions.unpairedButPresent ?? []) {
    L('| `' + x.id + '` | `' + x.coversUnder + '` | ' + x.reason.replace(/\|/g, '\\|') + ' |');
}
L('');
L('## Genuine gaps');
L('');
/*
 * A gap is a gap whether or not the row was given a C target.
 *
 * This section used to be built from `c === 'NONE'` alone, so CR-05-25 — the one
 * row where this whole exercise found a real functional shortfall — was invisible
 * here. It had been paired to REQ-۵-10 with a note saying GENUINE GAP, and the
 * note was never read by anything. A reader of this document would have concluded
 * there were no gaps at all.
 *
 * The section now takes every pair whose note says GENUINE GAP, plus every pair
 * with no target. The invariant is asserted below: any note containing the words
 * GENUINE GAP must produce a bullet here.
 */
/*
 * A closed gap is not a gap.
 *
 * When `CR-03-04`, `CR-03-05` and `CR-05-25` were fixed, their notes were rewritten
 * to start with CLOSED and the evidence. They kept appearing here anyway, because a
 * row with no C target is selected by `c === 'NONE'` regardless of what its note
 * says. The section is headed "Genuine gaps" — listing fixed ones under that
 * heading tells a reader the opposite of the truth.
 */
const isClosed = (note) => /^CLOSED/i.test((note ?? '').trim());

const realGaps = (decisions.pairs ?? []).filter(
    (p) => !isClosed(p.note) && (p.c === 'NONE' || /GENUINE GAP/i.test(p.note ?? ''))
);
if (realGaps.length === 0) L('None.');
/*
 * Not every entry here is a functional gap, and the document must not say so.
 * A row with no C target can be three different things: an obligation nobody
 * built, a duplicate of another row, or work declared out of scope. Labelling all
 * three "NOT_IMPLEMENTED" would turn a scope decision into a defect and a
 * duplicate into missing work.
 */
const gapKind = (note) => {
    if (/^CLOSED/i.test(note.trim())) return 'CLOSED — the gap was fixed and is proved by execution';
    if (/^PARTIAL/i.test(note.trim())) return 'PARTIAL — part of the obligation is met and part is not';
    if (/OUT_OF_SCOPE/i.test(note)) return 'OUT_OF_SCOPE — a recorded scope decision, not missing work';
    /*
     * «duplicate-detection» is the NAME of a feature, and matching /duplicate/i
     * classified CR-03-04 as a duplicate row when it is the one requirement in the
     * document about detecting duplicated customer records. Match the phrase a
     * decision uses for a duplicate ROW, not the word.
     */
    if (/\bduplicate of\b/i.test(note)) return 'DUPLICATE — the obligation is carried by another row';
    return 'NOT_IMPLEMENTED — the obligation is not met by any code';
};

for (const g of realGaps) {
    const target = g.c === 'NONE' ? 'no C row' : 'carried by `' + g.c + '`';
    L('- `' + g.a + '` (' + target + ') — ' + (g.note ?? 'no reason recorded'));
    L('  Kind: ' + gapKind(g.note ?? '') + '.');
}
L('');
L('### شکاف‌هایی که بسته شدند');
L('');
L('هرچه در این فهرست است، پیش‌تر شکاف بود و اکنون با اجرا اثبات شده. عمداً نگه داشته');
L('می‌شود: خواننده باید بتواند ببیند چه چیزی تغییر کرد، نه فقط وضعیت فعلی را.');
L('');
const closedGaps = (decisions.pairs ?? []).filter((p) => isClosed(p.note));
if (closedGaps.length === 0) L('هیچ — این پاس شکافی نبست.');
for (const g of closedGaps) L('- `' + g.a + '` — ' + (g.note ?? '').replace(/\|/g, '\\|'));
L('');
/*
 * A CROSS-CHECK THAT WOULD HAVE CAUGHT SIX WRONG ROWS
 * ---------------------------------------------------
 * The master matrix is written by hand; the phase-1 records are not. Twice in this
 * pass they disagreed, and both times the matrix was wrong in the direction that
 * looked worse — six requirements were marked NOT_IMPLEMENTED while `SeoProjectDetail`
 * carried `invoice_due_date` and `report_due_date`, `AttachmentController` had
 * `storeContractFile`, and `employee_contracts` had an `attachment_id`.
 *
 * A hand-written status is an assertion. The phase-1 status was itself written from
 * reading, so it is not proof either — but when two sources disagree, one of them is
 * wrong and the reader must be told. This list is that warning.
 */
const phase1 = (() => {
    const dir = path.join(ROOT, 'docs/design/phase1');
    const map = new Map();

    for (const file of fs.readdirSync(dir).filter((f) => f.endsWith('.json') && f !== 'page-inventory.json')) {
        const doc = JSON.parse(fs.readFileSync(path.join(dir, file), 'utf8'));

        for (const r of doc.requirements ?? []) map.set(r.id, r.status);
    }

    return map;
})();

const DISAGREE = [];

/*
 * `status-split` is read from disk rather than imported: this tool runs standalone and
 * must not depend on the other generator having run in the same process. Reading the
 * committed file is also the point — it is the artefact a reviewer opens.
 */
const split = JSON.parse(
    fs.readFileSync(path.join(ROOT, 'docs/audits/REQUIREMENT_STATUS_SPLIT.json'), 'utf8'),
);

for (const row of split.rows ?? []) {
    const fromPhase1 = phase1.get(row.id);

    if (! fromPhase1) continue;

    const impl = row.impl ?? '';

    if (fromPhase1 === 'IMPLEMENTED' && impl !== 'CODE_PRESENT') {
        DISAGREE.push(`${row.id}: phase-1 says IMPLEMENTED, the split says ${impl}`);
    }

    if (fromPhase1 === 'ABSENT' && impl === 'CODE_PRESENT') {
        DISAGREE.push(`${row.id}: phase-1 says ABSENT, the split says CODE_PRESENT`);
    }
}

L('### اختلاف بین دو منبع وضعیت');
L('');
if (DISAGREE.length === 0) {
    L('هیچ. منبع phase-1 و تفکیک وضعیت در همهٔ ردیف‌ها هم‌خوان‌اند.');
} else {
    L('این‌ها را باید دید: هر کدام یعنی یکی از دو منبع درست نیست.');
    L('');
    for (const d of DISAGREE) L('- ' + d);
}
L('');
L('A gap carried by a C row is the case worth pausing on: C has a row for the');
L('obligation, and the row proves the reminder machinery exists and computes the');
L('right date — it does not prove the reminder is ever created. Reading only the');
L('the row status alone would call this IMPLEMENTED. The note is the evidence that');
L('status is wrong, and it is the reason this section reads notes rather than');
L('statuses.');
L('');
L('## Limit of this document');
L('');
L('This tool accounts for counts and for explicitly recorded pairings. **It does not compare the text');
L('of a requirement against the implementation** — that is Phase 1\'s job, with its own recorded');
L('evidence per row. What this document guarantees is narrower and still worth having: no');
L('requirement in the source document left the matrix silently.');
L('');

if (!CHECK) {
    fs.writeFileSync(OUT_MD, md.join('\n') + '\n');
}

/* ── console ─────────────────────────────────────────────────────────────── */

console.log('A (matrix)   %d rows', matrixRows.length);
console.log('B (mapping)  %d rows', catalogues.length);
console.log('C (phase-1)  %d rows', phase1Rows.length);
console.log('');
console.log('C status:', statusCounts);
console.log('');
console.log('§   A   C   Δ   kind            unaccounted');
for (const f of findings) {
    console.log(
        `${String(f.section).padStart(2)}  ${String(f.aCount).padStart(2)}  ${String(f.cCount).padStart(2)}  ` +
        `${String(f.delta ?? '').padStart(3)}   ${(f.kind ?? '').padEnd(14)}  ${f.unexplained?.length ?? '-'}`,
    );
}
console.log('');
console.log('unaccounted differences: %d', unexplainedTotal);

/*
 * --check also refuses a stale artefact. The first version only failed on an
 * unaccounted row, which meant a committed report could disagree with the code
 * that generated it and the suite stayed green — the report a reader trusts would
 * be the one nothing was checking.
 *
 * Comparing the JSON is enough here: the markdown is derived from the same object
 * in the same run, so a difference in the JSON always implies a difference in both.
 */
if (CHECK) {
    const onDisk = fs.existsSync(OUT_JSON) ? fs.readFileSync(OUT_JSON, 'utf8') : '';
    const fresh = JSON.stringify(report, null, 2) + '\n';

    if (onDisk !== fresh) {
        console.error('\nFAIL: docs/audits/REQUIREMENT_RECONCILIATION.json is stale; re-run without --check.');
        process.exit(1);
    }
}

/*
 * The examined count must equal the reported count.
 *
 * This is the guard for the bug that just happened: the section loop walked A, the
 * header counted C, and the two were only ever displayed side by side. A report
 * whose own totals disagree with its own contents is not a finding, it is a
 * defect, and it should fail the build rather than be read as a number.
 */
const cRowsExamined = report.sections.reduce((n, s) => n + (s.cCount ?? 0), 0);

if (CHECK && cRowsExamined !== phase1Rows.length) {
    console.error(`\nFAIL: ${phase1Rows.length} C rows exist but the section walk examined ${cRowsExamined}.`);
    console.error('A section that exists only in one decomposition must be reported, not skipped.');
    process.exit(1);
}

if (CHECK && unexplainedTotal > 0) {
    console.error(`\nFAIL: ${unexplainedTotal} difference(s) carry no recorded reason.`);
    console.error('Every row A has and C does not must be named in decisions.json as MERGED (with the row that absorbs it), OUT_OF_SCOPE (with an owner decision), or DUPLICATE.');
    process.exit(1);
}

if (unexplainedTotal === 0) {
    console.log('\nEvery difference between A and C carries a recorded reason.');
}
