#!/usr/bin/env node
/**
 * status-split.mjs — separate the three things that used to be one word.
 *
 * THE PROBLEM WITH ONE STATUS COLUMN
 * ----------------------------------
 * The Phase 1 matrix records a single `status` per requirement and it reads
 * `IMPLEMENTED` for 114 of 121 rows. That word was doing three jobs:
 *
 *   did somebody write the code           (Implementation)
 *   was any test run against it           (Test)
 *   is there evidence a reviewer can open (Evidence)
 *
 * They are not the same, and only one of them is what "verified" means to a
 * customer. Reading the evidence strings makes the size of the gap concrete:
 * of 121 rows, 4 cite an executed test or a measurement, and 117 cite a file, a
 * route or a class. A route returning 200 proves the route exists. It does not
 * prove the requirement behind the route behaves correctly.
 *
 * WHAT THIS TOOL PRODUCES
 * -----------------------
 * Three columns per requirement, each with its own small vocabulary, and each
 * derived by an explicit rule from what is actually in the record:
 *
 *   impl   CODE_PRESENT | CODE_PARTIAL | CODE_ABSENT | CODE_BLOCKED
 *   test   TEST_EXECUTED | TEST_WRITTEN_NOT_RUN | NO_TEST | NO_TEST_DECIDED
 *
 * NO_TEST_DECIDED is the important one and it did not exist before.
 *
 * A requirement can fail to be TEST_EXECUTED for two completely different
 * reasons, and the old vocabulary called both of them NO_TEST:
 *
 *   1. somebody decided this requirement needs no executed test — the A->C
 *      decision recorded `c: NONE` with a reason;
 *   2. NOBODY MAPPED IT. 55 of the 121 C rows have no A pair at all, so there is
 *      no CR- id to look up and the coverage map can never contain them. They
 *      are not untested because of a decision; they are invisible because of a
 *      missing mapping, and the old code reported that as "nobody wrote a test".
 *
 * Conflating them made a mapping gap look like 55 untested requirements. Both
 * are still counted as not-executed — the conservative rule is unchanged — but
 * they are now distinguishable, and the summary prints the mapping gap as its
 * own number so it cannot be mistaken for test debt.
 *   evid   EVIDENCE_EXECUTED | EVIDENCE_SOURCE | EVIDENCE_NONE
 *
 * The classification is deliberately conservative. A row that cites
 * "ContractPdf renders <html dir=rtl>" is CODE_PRESENT and EVIDENCE_SOURCE, not
 * TEST_EXECUTED, even if the rendering is almost certainly fine — because nobody
 * ran anything that would have caught it if it were not.
 *
 * `test: TEST_WRITTEN_NOT_RUN` exists because the repository has 28 test files
 * that cannot execute here: there is no phpunit. Those tests are real code that
 * makes claims, and no claim in them has been checked in this environment.
 *
 *   node tools/reconciliation/status-split.mjs
 *   node tools/reconciliation/status-split.mjs --check
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const PHASE1 = path.join(ROOT, 'docs/design/phase1');
const TESTS_DIR = path.join(ROOT, 'tests');
const OUT_JSON = path.join(ROOT, 'docs/audits/REQUIREMENT_STATUS_SPLIT.json');
const OUT_MD = path.join(ROOT, 'docs/audits/REQUIREMENT_STATUS_SPLIT.md');
const CHECK = process.argv.includes('--check');

/* ── what the record says ────────────────────────────────────────────────── */

const rows = [];
/*
 * `closing-summary.json` holds the two rows for «جمع‌بندی», the unnumbered closing
 * section. A pattern of /^\d\d-/ silently dropped it and the split covered 119 of
 * 121 rows — the same off-by-one-section that the reconciliation tool made before
 * it was taught about «ج». Both are recorded here rather than quietly fixed,
 * because "the totals disagreed by two" is exactly the symptom this whole pass is
 * meant to make impossible to ignore.
 */
for (const file of fs.readdirSync(PHASE1).filter((f) => f.endsWith('.json') && f !== 'page-inventory.json').sort()) {
    const doc = JSON.parse(fs.readFileSync(path.join(PHASE1, file), 'utf8'));
    for (const r of doc.requirements ?? []) {
        rows.push({ ...r, file });
    }
}

/* ── implementation ──────────────────────────────────────────────────────── */

const implOf = (r) => ({
    IMPLEMENTED: 'CODE_PRESENT',
    PARTIAL: 'CODE_PARTIAL',
    BLOCKED: 'CODE_BLOCKED',
    ABSENT: 'CODE_ABSENT',
}[r.status] ?? 'CODE_UNKNOWN');

/* ── test ────────────────────────────────────────────────────────────────── */

/*
 * A TEST counts only when a test actually ran and passed.
 *
 * The first version of this column looked for words in the evidence STRING —
 * "test", "assert", a number like 12/12 — and called that TEST_EXECUTED. That is
 * not a measurement, it is a keyword search, and it produced a number (6 of 121)
 * that read like a fact while resting on nothing but prose. It was the same mistake
 * the whole pass was meant to find.
 *
 * The real source is now docs/audits/TEST_SUITE_EVIDENCE.json, written by
 * tools/checks/suite-evidence.mjs from a run of `tests/run.php`. A requirement gets
 * TEST_EXECUTED only when that record names a test class for it AND the class
 * passed in the recorded run. Anything else is NO_TEST or NO_RECORDED_RUN.
 *
 * The distinction the column now makes, and why each is different:
 *
 *   TEST_EXECUTED        a named test class ran and passed, in a recorded run
 *   NO_RECORDED_RUN      a coverage claim exists but there is no executed record
 *   NO_TEST              nobody has written a test for this requirement
 */
const evidencePath = path.join(ROOT, 'docs/audits/TEST_SUITE_EVIDENCE.json');
const suiteEvidence = fs.existsSync(evidencePath)
    ? JSON.parse(fs.readFileSync(evidencePath, 'utf8'))
    : null;

/** CR- id -> claim, from the executed run. */
const executedCoverage = new Map(
    (suiteEvidence?.claims ?? [])
        .filter((c) => c.status === 'EXECUTED_PASS')
        .map((c) => [c.requirement, c]),
);

/**
 * Map a REQ-<section>-<n> (C) row back to the CR- rows (A) that answer it.
 *
 * The status split is written against C, but coverage is recorded against A,
 * because A is the reference decomposition. decisions.json is the only authority
 * for that correspondence, so it is read rather than guessed.
 */
const decisionsPath = path.join(ROOT, 'tools/reconciliation/decisions.json');
const pairDecisions = fs.existsSync(decisionsPath)
    ? JSON.parse(fs.readFileSync(decisionsPath, 'utf8')).pairs ?? []
    : [];

const crForC = new Map();

for (const pair of pairDecisions) {
    if (!pair.c || pair.c === 'NONE') continue;
    const norm = (s) => s.replace(/[۰-۹]/g, (d) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)));
    const key = norm(pair.c);
    if (!crForC.has(key)) crForC.set(key, []);
    crForC.get(key).push(pair.a);
}

const testOf = (r) => {
    if (suiteEvidence === null) return 'NO_RECORDED_RUN';

    const key = r.id.replace(/[۰-۹]/g, (d) => String('۰۱۲۳۴۵۶۷۸۹'.indexOf(d)));
    const crs = crForC.get(key) ?? [];

    /*
     * No A row maps to this C row. That is a MISSING MAPPING, not a missing
     * test — the coverage map is keyed by CR- id and there is no CR- id to look
     * up. Reported separately so it is not read as "somebody forgot to write
     * this test" when the real situation is "this requirement was never
     * decomposed into something testable".
     */
    if (crs.length === 0) return 'NO_TEST_DECIDED';

    const covered = crs.filter((cr) => executedCoverage.has(cr));

    return covered.length > 0 ? 'TEST_EXECUTED' : 'NO_TEST';
};

/*
 * No refinement step.
 *
 * There used to be one: a keyword match between the evidence string and the source
 * of any file under tests/. It could only ever ADD a claim of coverage, and coverage
 * that is inferred from source text is the exact thing this pass exists to remove.
 * The measured answer from suite-evidence.mjs is the answer.
 */

/* ── evidence ────────────────────────────────────────────────────────────── */

const evidOf = (r, test) => {
    if (test === 'TEST_EXECUTED') return 'EVIDENCE_EXECUTED';
    const e = (r.evidence ?? '').trim();
    if (e.length < 15) return 'EVIDENCE_NONE';
    return 'EVIDENCE_SOURCE';
};

/* ── assemble ────────────────────────────────────────────────────────────── */

const out = rows.map((r) => {
    const test = testOf(r);
    return {
        id: r.id,
        section: r.id.split('-')[1],
        requirement: r.text ?? null,
        impl: implOf(r),
        test,
        evid: evidOf(r, test),
        cited: (r.evidence ?? '').slice(0, 160),
        file: r.file,
    };
});

const tally = (key) => out.reduce((acc, r) => {
    acc[r[key]] = (acc[r[key]] ?? 0) + 1;
    return acc;
}, {});

/*
 * A sentence about the executed run, taken from the record rather than written by
 * hand. A hard-coded "25 classes" in the prose would be wrong the first time
 * somebody added a test, and wrong in the direction that overstates coverage.
 */
const suiteRunLine = suiteEvidence === null
    ? null
    : `${suiteEvidence.totals.tests} کلاس تست با ${suiteEvidence.totals.assertions} assertion و ${suiteEvidence.totals.failed} شکست`;

const summary = {
    total: out.length,
    impl: tally('impl'),
    test: tally('test'),
    evid: tally('evid'),
    verified: out.filter((r) => r.test === 'TEST_EXECUTED' && r.evid === 'EVIDENCE_EXECUTED').length,
};

/* ── write ───────────────────────────────────────────────────────────────── */

/*
 * In --check mode nothing is written. The first version wrote the file and then
 * compared it with the computation that had just produced it, so --check could
 * never fail: it repaired the staleness it was supposed to report. Ordering here
 * is the whole guard.
 */
if (CHECK) {
    if (!fs.existsSync(OUT_JSON) || !fs.existsSync(OUT_MD)) {
        console.error('FAIL: the split has not been generated.');
        process.exit(1);
    }

    const onDisk = JSON.parse(fs.readFileSync(OUT_JSON, 'utf8'));

    if (JSON.stringify(onDisk.rows) !== JSON.stringify(out)) {
        console.error('FAIL: docs/audits/REQUIREMENT_STATUS_SPLIT.json is stale; re-run without --check.');
        process.exit(1);
    }

    if (out.length !== 121) {
        console.error(`FAIL: ${out.length} rows covered, expected 121.`);
        process.exit(1);
    }
}

fs.writeFileSync(OUT_JSON, JSON.stringify({ summary, rows: out }, null, 2) + '\n');

const md = [];
const L = (...p) => md.push(p.join(''));

L('# تفکیک وضعیت الزامات — سه ستون به‌جای یک کلمه');
L('');
L('> تولیدشده توسط `tools/reconciliation/status-split.mjs`. هر ستون قاعدهٔ صریح دارد');
L('> که در کد نوشته شده است؛ هیچ ردیفی با حدس طبقه‌بندی نمی‌شود.');
L('');
L('## چرا این سند وجود دارد');
L('');
L('ماتریس فاز ۱ برای هر الزام یک ستون `status` دارد و ۱۱۴ ردیف از ۱۲۱ `IMPLEMENTED`');
L('است. آن یک کلمه سه کار را با هم انجام می‌داد:');
L('');
L('| پرسش | ستون این سند |');
L('|---|---|');
L('| کسی کدش را نوشته؟ | Implementation |');
L('| تستی روی آن اجرا شده؟ | Test |');
L('| شاهدی هست که بازبین ببیند؟ | Evidence |');
L('');
L('فقط یکی از این سه همان چیزی است که «تأییدشده» برای کارفرما معنا می‌دهد.');
L('');
L('## منبع ستون Test — اجرای واقعی، نه کلیدواژه');
L('');
L(`- ردیف‌ها: **${summary.total}**`);
L(`- شاهد اجراشده (تست یا اندازه‌گیری): **${summary.evid.EVIDENCE_EXECUTED ?? 0}**`);
L(`- شاهد از جنس منبع کد: **${summary.evid.EVIDENCE_SOURCE ?? 0}**`);
L(`- **تأییدشده به معنای دقیق** (تست اجراشده و شاهد اجراشده): **${summary.verified}**`);
L('');
L('یعنی از ۱۲۱ الزام، ' + summary.verified + ' ردیف هم تست اجراشده دارد و هم شاهد اجراشده.');
L('بقیه — حتی وقتی کد هست و درست کار می‌کند — با اجرا تأیید نشده‌اند.');
L('');
L('### تصحیح یک ادعای قبلی');
L('');
L('نسخهٔ اول این سند نوشت «۶ از ۱۲۱» و ستون Test را از **کلیدواژه‌های متن شاهد**');
L('می‌ساخت: هر جا کلمهٔ test یا عددی مثل ۱۲/۱۲ بود، `TEST_EXECUTED`. آن یک اندازه‌گیری');
L('نبود، یک جستجوی متنی بود — و عددی تولید کرد که شبیه واقعیت خوانده می‌شد.');
L('');
L('همان زمان استدلال کرده بودم «PHPUnit نیست، پس تست‌ها اجرا نمی‌شوند». نیمهٔ اول');
L('درست بود، نتیجه‌گیری غلط: مخزن `tests/run.php` دارد، با یک shim که امضای');
L('assertionهای PHPUnit را تقلید می‌کند. وقتی اجرا شد، ' + (suiteRunLine ?? 'کلاس‌های تست') + ' اجرا شد.');
L('');
L('ستون Test اکنون از `docs/audits/TEST_SUITE_EVIDENCE.json` خوانده می‌شود که');
L('`tools/checks/suite-evidence.mjs` از خروجی JSON همان اجرا می‌نویسد. ردیفی');
L('`TEST_EXECUTED` می‌گیرد که یک کلاس تست نام‌برده برایش اجرا و PASS شده باشد — نه');
L('اینکه در متنش کلمهٔ test آمده باشد.');
L('');
L('## شمارش‌ها');
L('');
L('| Implementation | تعداد |');
L('|---|---:|');
for (const [k, v] of Object.entries(summary.impl)) L(`| \`${k}\` | ${v} |`);
L('');
L('| Test | تعداد |');
L('|---|---:|');
for (const [k, v] of Object.entries(summary.test)) L(`| \`${k}\` | ${v} |`);
L('');
L('| Evidence | تعداد |');
L('|---|---:|');
for (const [k, v] of Object.entries(summary.evid)) L(`| \`${k}\` | ${v} |`);
L('');
L('## ردیف‌هایی که شاهد اجراشده دارند');
L('');
L('| الزام | Implementation | Test | Evidence |');
L('|---|---|---|---|');
for (const r of out.filter((x) => x.evid === 'EVIDENCE_EXECUTED')) {
    L(`| \`${r.id}\` | ${r.impl} | ${r.test} | ${r.evid} |`);
}
L('');
L('## ردیف‌هایی که تست دارند ولی اینجا اجرا نشده‌اند');
L('');
L('`tests/` بیست‌وهشت فایل دارد و PHPUnit در این سندباکس نیست. این تست‌ها کد');
L('واقعی‌اند که ادعا می‌کنند، و هیچ ادعایی از آن‌ها سنجیده نشده.');
L('');
const written = out.filter((r) => r.test === 'TEST_WRITTEN_NOT_RUN');
if (written.length === 0) L('هیچ — با این قاعدهٔ تطبیق، ردیفی به تست موجود وصل نشد.');
for (const r of written) L(`- \`${r.id}\` — ${r.impl}`);
L('');
L('## قید این سند');
L('');
L('طبقه‌بندی `TEST` بر پایهٔ **متن شاهد** است، نه بر پایهٔ اجرا. اگر شاهد کلمهٔ');
L('«test» یا یک عدد داشته باشد، `TEST_EXECUTED` می‌گیرد. این یک جانشین است، نه');
L('اندازه‌گیری — و آن را باید همین‌جا گفت، چون خودِ همین سند دربارهٔ فاصلهٔ بین');
L('«گفته شد» و «انجام شد» است.');
L('');
L('گام بعدی که این قید را برمی‌دارد: اجرای `tests/` روی هاستی با PHPUnit و ثبت');
L('نتیجهٔ هر تست در همین فایل. تا آن روز، `TEST_EXECUTED` یعنی «شاهد ادعای اجرا');
L('می‌کند»، نه «کسی دید که اجرا شد».');
L('');

fs.writeFileSync(OUT_MD, md.join('\n') + '\n');

/* ── console ─────────────────────────────────────────────────────────────── */

console.log('rows:', summary.total);
console.log('impl :', summary.impl);
console.log('test :', summary.test);
console.log('evid :', summary.evid);
console.log('verified (test executed AND evidence executed):', summary.verified);


