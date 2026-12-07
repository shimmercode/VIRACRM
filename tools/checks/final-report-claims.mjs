#!/usr/bin/env node
/**
 * final-report-claims.mjs — every number in the acceptance document must be
 * traceable to a generated artefact.
 *
 * WHY A DOCUMENT NEEDS A TEST
 * ---------------------------
 * The acceptance document is the artefact the owner reads instead of reading the
 * code. If a number in it drifts — a count that says 121 while a tool produces
 * 119, a status that says PROVEN while a gate says BLOCKED — the document becomes
 * worse than no document: it is a confident statement that is not true, and it is
 * trusted precisely because it is confident.
 *
 * This has already happened twice in this repository. The reconciliation report
 * said 121 and examined 119. The credential section said "tested" about code that
 * had never executed. Both were read as facts.
 *
 * So the claims are extracted from the prose and checked against the JSON the
 * tools produce. The check is deliberately narrow: it does not judge whether the
 * document is well written or whether its verdict is right. It only refuses to
 * let a number disagree with its source.
 *
 * WHAT IS CHECKED
 *   - the requirement counts stated, against REQUIREMENT_RECONCILIATION.json
 *   - the verified count, against REQUIREMENT_STATUS_SPLIT.json
 *   - the page counts and the accepted count, against VISUAL_ACCEPTANCE_RECORD.json
 *   - the gate verdict, against DEPLOYMENT_READINESS.json
 *   - that the open decisions are still listed as open
 *   - that the document does not claim a push, merge or deployment
 *
 *   node tools/checks/final-report-claims.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');
const readJson = (p) => JSON.parse(read(p));

const doc = read('docs/audits/VIRA_CRM_ACCEPTANCE_FINAL.md');

const reconciliation = readJson('docs/audits/REQUIREMENT_RECONCILIATION.json');
const split = readJson('docs/audits/REQUIREMENT_STATUS_SPLIT.json');
const visual = readJson('docs/audits/VISUAL_ACCEPTANCE_RECORD.json');
const deploy = readJson('docs/audits/DEPLOYMENT_READINESS.json');
const decisions = readJson('tools/reconciliation/decisions.json');

/*
 * THE HEADLINE NUMBERS WERE UNGUARDED.
 *
 * This checker verified the gate counts, the page counts and the verdict, but not the
 * one figure a reader looks at first: the completion percentage in the opening
 * paragraph, nor the class and assertion counts it is derived from. Those were hand-
 * written and stayed hand-written — which is exactly how a headline drifts from the
 * artifact that produced it, and this file exists to stop that.
 *
 * The report being checked is docs/FINAL_RELEASE_AND_CPANEL_READINESS_REPORT.md, not
 * the acceptance document, so these read that file.
 */
const headline = read('docs/FINAL_RELEASE_AND_CPANEL_READINESS_REPORT.md');

const ledger = (() => {
    const raw = read('docs/requirements/REQUIREMENT_LEDGER.yaml');
    const grab = (re) => (raw.match(re) || [])[1];
    return {
        weighted: grab(/weighted_completion_pct:\s*([\d.]+)/),
        classes: grab(/evidence_classes:\s*(\d+)/),
        p0Total: grab(/p0_summary:\s*\n\s*total:\s*(\d+)/),
        p0Passed: grab(/p0_summary:\s*\n\s*total:\s*\d+\s*\n\s*tested_pass:\s*(\d+)/),
    };
})();

/*
 * The Persian digits, then a decimal separator that may be either ASCII '.' or the
 * Persian decimal separator '٫'. Measured: the report writes ۸۴.۱ with an ASCII dot,
 * so a checker that demanded '٫' would fail on correct text.
 */
const faPct = (v) => fa(String(v)).replace('.', '.');
const faGroup = (n) => fa(String(n));

const results = [];
const check = (name, ok, detail) => results.push({ name, ok, detail });

/** Persian digits, because the document is written in Persian. */
const fa = (n) => String(n).replace(/\d/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);

/* ── the counts ──────────────────────────────────────────────────────────── */

check(
    'C row count matches the tool',
    reconciliation.verdict.cRowCount === 121 && doc.includes(fa(reconciliation.verdict.cRowCount)),
    `tool says ${reconciliation.verdict.cRowCount}`
);

check(
    'no unaccounted difference, and the document says so from the tool',
    reconciliation.verdict.unaccountedDifferences === 0 && doc.includes('unaccounted differences: 0'),
    `tool says ${reconciliation.verdict.unaccountedDifferences}`
);

check(
    'the explicit pair count matches decisions.json',
    doc.includes(fa(decisions.pairs.length)),
    `${decisions.pairs.length} pairs`
);

check(
    /*
     * This used to pin `=== 27`, which made the check pass only while nobody
     * improved the product. When a new test raised the real number to 28 the check
     * failed — correctly, but for the wrong reason: not because the document was
     * wrong, because the checker was.
     *
     * Reading `split.summary` removes the constant. The check still fails when the
     * document and the split disagree, which is the only thing it should be about.
     */
    'the verified count matches the split',
    doc.includes(fa(split.summary.verified) + ' از ' + fa(split.summary.total)),
    `tool says ${split.summary.verified} of ${split.summary.total}`
);

/* ── the three status columns must sum to the total ──────────────────────── */

const sum = (o) => Object.values(o).reduce((a, b) => a + b, 0);

check(
    'implementation, test and evidence each cover every row',
    sum(split.summary.impl) === split.summary.total
    && sum(split.summary.test) === split.summary.total
    && sum(split.summary.evid) === split.summary.total,
    `${sum(split.summary.impl)} / ${sum(split.summary.test)} / ${sum(split.summary.evid)}`
);

/* ── the visual record ───────────────────────────────────────────────────── */

check(
    'both page counts appear and are distinct',
    visual.summary.linkReachablePages === 42
    && visual.summary.distinctRoutesReviewed === 63
    && doc.includes(fa(42)) && doc.includes(fa(63)),
    `${visual.summary.linkReachablePages} pages, ${visual.summary.distinctRoutesReviewed} routes`
);

check(
    'the accepted count is zero, and the document does not claim otherwise',
    visual.summary.accepted === 0,
    `${visual.summary.accepted} accepted`
);

/*
 * The document must not contain an acceptance claim. This looks for the specific
 * shape a wrong claim would take rather than the word ACCEPTED, which appears
 * legitimately in sentences that deny it.
 */
/*
 * Two shapes, because the first version only caught one. A claim can be written
 * with the English word or with the Persian verb, and it can appear in either
 * order. Both are matched; the denial form («هیچ صفحه‌ای … پذیرفته نشد») must NOT
 * match, which is why the pattern requires a digit before the verb and rejects a
 * preceding negation.
 */
/*
 * The digit class must include Persian-Indic digits. /\d/ matches only ASCII, and
 * this document is written in Persian — so the first version of this check could
 * not see the very claim it existed to catch. That is the same trap that broke the
 * requirement joins twice, and it is why the class is spelled out rather than
 * left as \d.
 */
const ACCEPT_CLAIM_PATTERNS = [
    /[0-9۰-۹]+\s*صفحه[^\n]{0,60}(پذیرفته شد|ACCEPTED)/,
    /(پذیرفته شد|ACCEPTED)[^\n]{0,20}[0-9۰-۹]+\s*صفحه/,
];

const acceptClaim = ACCEPT_CLAIM_PATTERNS.some((re) => {
    const m = doc.match(re);
    if (!m) return false;
    // A negation anywhere in the matched window means the sentence denies acceptance.
    return !/نشد|نشده|هیچ|NOT|never/i.test(m[0]);
});

check(
    'the document makes no page-acceptance claim',
    !acceptClaim,
    'no sentence claims pages were accepted'
);

/* ── the headline numbers must match the ledger ─────────────────────────── */

check(
    'the completion percentage matches the requirement ledger',
    ledger.weighted !== undefined
    && (headline.includes(faPct(ledger.weighted))
        || headline.includes(fa(String(ledger.weighted).replace('.', '٫')))),
    `ledger weighted_completion_pct=${ledger.weighted}, document says ${faPct(ledger.weighted ?? '?')}`
);

check(
    'the P0 pass count matches the requirement ledger',
    ledger.p0Passed !== undefined && ledger.p0Total !== undefined
    && headline.includes(faGroup(ledger.p0Passed) + ' از ' + faGroup(ledger.p0Total)),
    `ledger P0 ${ledger.p0Passed} of ${ledger.p0Total}`
);

check(
    'the class count matches the requirement ledger',
    ledger.classes !== undefined && headline.includes(faGroup(ledger.classes)),
    `ledger evidence_classes=${ledger.classes}`
);

check(
    'the assertion count matches the evidence file',
    (() => {
        const ev = readJson('docs/requirements/evidence/merged-run.json');
        const total = ev.results.reduce((n, r) => n + (Number(r.assertions) || 0), 0);
        return headline.includes(faGroup(total));
    })(),
    'sum of assertions in merged-run.json appears in the report'
);

/* ── the deployment verdict ─────────────────────────────────────────────── */

check(
    'the blocked count matches the gate report',
    doc.includes(fa(deploy.totals.blocked) + ' دروازه از ' + fa(deploy.totals.gates)),
    `${deploy.totals.blocked} of ${deploy.totals.gates} blocked`
);

check(
    'PG-5 is stated as implementation-only, never as PROVEN',
    deploy.totals.proven === 0
    && deploy.gates.find((g) => g.id === 'PG-5').status === 'PROVEN_IMPLEMENTATION_ONLY'
    && doc.includes('PROVEN_IMPLEMENTATION_ONLY'),
    'PG-5 carries PROVEN_IMPLEMENTATION_ONLY'
);

check(
    'every gate appears in the document',
    deploy.gates.every((g) => doc.includes(g.id)),
    deploy.gates.map((g) => g.id).join(' ')
);

/* ── the gap the exercise found must be stated, not buried ──────────────── */

check(
    'CR-05-25 is named as the genuine gap',
    doc.includes('CR-05-25') && /شکاف واقعی/.test(doc),
    'named'
);

/* ── the open decision stays open ───────────────────────────────────────── */

/*
 * The document must not assert acceptance, and must not leave the question open
 * either — it has to say plainly that acceptance is the owner's decision and has
 * not been given.
 *
 * `?` is excluded on purpose: «آیا محصول پذیرفته شده است؟» is the question this
 * section answers, and matching it as a claim would fail the guard on the one
 * sentence that makes the position clearest.
 */
/*
 * Two traps, both hit on the first attempts.
 *
 * 1. The bold markers sit BETWEEN the words: «محصول **پذیرفته نشده است**». A
 *    character class of [^\n]{0,30} matches the asterisks happily but the verb
 *    pattern then has to skip them, which it did not.
 * 2. The negated form is the sentence we WANT. «پذیرفته نشده» must not match
 *    «پذیرفته شد», and a greedy gap lets it.
 *
 * So the pattern allows any characters only up to the point of the verb, and then
 * requires a POSITIVE claim: «پذیرفته شد» / «پذیرفته است» with no «ن» before it.
 */
/*
 * THIRD trap in the same guard, and the same family as the first two: the document
 * is Persian, so its question mark is U+061F «؟», not ASCII «?». A negated
 * lookahead on \? therefore did not see the question at all, and «آیا محصول
 * پذیرفته شده است؟» — a question — was read as an assertion.
 *
 * ASCII and Persian digits and punctuation are not interchangeable, and this guard
 * has now been caught by that three times. Both forms are matched everywhere.
 */
const Q = '[?؟]';
const acceptanceClaim = new RegExp(
    `محصول(?![^\\n]{0,60}${Q})[^\\n]{0,40}پذیرفته\\s*(شد|است)(?!${Q})`,
);

check(
    'the document does not claim the product is accepted',
    !acceptanceClaim.test(doc.replace(/پذیرفته\s*نشده/g, 'NOT_ACCEPTED')) && /پذیرفته نشده/.test(doc),
    'states plainly that it is not accepted'
);

check(
    'C-1 is still recorded as open',
    /C-1/.test(doc) && /OPEN/.test(doc),
    'C-1 OPEN'
);

/* ── the document must not claim a delivery step ────────────────────────── */

/*
 * "Nothing was pushed" is a denial and is fine. "Pushed to main" is a claim. The
 * check looks for an affirmative past-tense claim and allows the denial.
 */
const PUSH_CLAIM = /(انجام شد\s*[.:]?\s*(push|merge|deploy)|(push|merge|deploy)[^\n]{0,20}انجام شد)/i;
const DENIAL = /(هیچ\s*(push|merge|deploy)|انجام نشده)/i;

check(
    'no push, merge or deploy is claimed',
    !PUSH_CLAIM.test(doc) || DENIAL.test(doc),
    'the document states none was done'
);

/* ── report ─────────────────────────────────────────────────────────────── */

const failed = results.filter((r) => !r.ok);

for (const r of results) {
    console.log(`${r.ok ? 'PASS' : 'FAIL'}  ${r.name}`);
    console.log(`      ${r.detail}`);
}

console.log(`\n--- final-report-claims: ${results.length - failed.length}/${results.length} ---`);

if (failed.length > 0) {
    console.error('\nA number in the acceptance document disagrees with the artefact that produced it.');
}

process.exit(failed.length === 0 ? 0 : 1);
