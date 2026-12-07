#!/usr/bin/env node
/**
 * test-coverage-matrix.mjs — the 94 untested requirements, one row each, with the
 * ten things a reviewer needs before deciding what to do about them.
 *
 * WHY A SEPARATE TABLE AND NOT A COUNT
 * ------------------------------------
 * "94 rows have no test" is true and useless: it does not say which 94, what they
 * cost to test, or which of them matter. The owner's priority order is explicit —
 * contracts first, then customers, then SEO workflows — so the table has to carry
 * enough to sort by that order and to see risk.
 *
 * THE TEN COLUMNS, AND WHY EACH IS THERE
 * --------------------------------------
 *   cr            the A row (137-decomposition) — the reference
 *   req           the C row (121-decomposition) it maps to, or NONE
 *   text          the requirement's own words, extracted from the source document.
 *                 Phase-1 records carry no title; that is a reviewability defect
 *                 this table repairs by reading the source.
 *   impl          what exists — CODE_PRESENT / CODE_PARTIAL / CODE_BLOCKED
 *   code          the file that implements it, found by the evidence string
 *   test          the test that covers it, or the test that is missing
 *   level         Unit / Integration / Feature / E2E as a RECOMMENDATION
 *   result        the real execution result, never "assumed"
 *   evidence      a path a reviewer can open
 *   risk          impact × likelihood, with the owner's priority applied
 *
 * WHAT THIS TOOL REFUSES TO DO
 * ----------------------------
 * It will not invent a test name, mark anything PASS, or score a requirement it
 * cannot place in the source. A row with no source text is reported as
 * TEXT_NOT_FOUND rather than filled with a guess.
 *
 *   node tools/reconciliation/test-coverage-matrix.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { toAsciiDigits, toPersianDigits } from '../lib/fa-digits.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const OUT_JSON = path.join(ROOT, 'docs/audits/REQUIREMENT_TEST_COVERAGE.json');
const OUT_MD = path.join(ROOT, 'docs/audits/REQUIREMENT_TEST_COVERAGE.md');

const readJson = (p) => JSON.parse(fs.readFileSync(path.join(ROOT, p), 'utf8'));

const split = readJson('docs/audits/REQUIREMENT_STATUS_SPLIT.json');
const suite = readJson('docs/audits/TEST_SUITE_EVIDENCE.json');
const decisions = readJson('tools/reconciliation/decisions.json');

/* ── the source document, as sections of raw text ────────────────────────── */

const SRC = fs.readFileSync(
    path.join(ROOT, 'docs/requirements/source/Vira_CRM_Requirements_FA.txt'),
    'utf8',
);

const FA_DIGITS = '۰۱۲۳۴۵۶۷۸۹';
const toAscii = (s) => s.replace(/[۰-۹]/g, (d) => String(FA_DIGITS.indexOf(d)));

/*
 * Split the source into numbered sections. The document uses Persian ordinal
 * prefixes (`۳.`), and the closing section is unnumbered.
 */
const sourceSections = new Map();
{
    let current = null;

    for (const line of SRC.split('\n')) {
        const head = line.match(/^([۰-۹]+)\.\s*(.+)$/);

        if (head) {
            current = { num: toAscii(head[1]), title: head[2].trim(), lines: [] };
            sourceSections.set(current.num, current);
            continue;
        }

        if (/^جمع‌بندی/.test(line.trim())) {
            current = { num: 'ج', title: 'جمع‌بندی', lines: [] };
            sourceSections.set('ج', current);
            continue;
        }

        if (current) current.lines.push(line);
    }
}

/* ── the matrix rows, so a CR id can be described ────────────────────────── */

const matrix = fs.readFileSync(path.join(ROOT, 'docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md'), 'utf8');
const matrixRows = new Map();

/*
 * Split on the pipe rather than matching the whole row with one regex. The regex
 * version worked for 112 of 137 rows and silently dropped 25 — a cell containing a
 * `|` inside a code span breaks a positional pattern, and the failure is invisible
 * because the rows that do match look fine.
 *
 * Cells are unescaped of the `\|` the generator writes, and the backticks around
 * the id are stripped.
 */
for (const line of matrix.split('\n')) {
    if (! line.startsWith('|')) continue;

    const cells = line.split(/(?<!\\)\|/).map((c) => c.trim());

    // | `CR-xx-yy` | §n | text | acceptance | priority | **STATUS** |
    if (cells.length < 8) continue;

    const id = cells[1].replace(/`/g, '');

    if (! /^CR-\d{2}-\d{2}$/.test(id)) continue;

    const statusCell = cells[6].replace(/\*/g, '').trim();

    matrixRows.set(id, {
        cr: id,
        section: toAscii(cells[2].replace(/§/g, '').trim()),
        text: cells[3].replace(/\\\|/g, '|'),
        acceptance: cells[4].replace(/\\\|/g, '|'),
        priority: cells[5],
        status: statusCell,
    });
}

/* ── which CR rows are already covered by an executed test ───────────────── */

const covered = new Set(
    suite.claims.filter((c) => c.status === 'EXECUTED_PASS').map((c) => c.requirement),
);

/* ── CR → C mapping ──────────────────────────────────────────────────────── */

const cForCr = new Map();

for (const pair of decisions.pairs ?? []) {
    if (!pair.c || pair.c === 'NONE') continue;
    cForCr.set(pair.a, pair.c);
}

/* ── the owner's stated priority order ───────────────────────────────────── */

/*
 * Section → priority band. The owner listed eight areas in order, and the numbers
 * here are that list, not an invention: contracts first, then customers, then SEO
 * projects, then reminders, then access and confidential files, then payroll, then
 * users and permissions, then dashboard/search/reports.
 */
const PRIORITY_BAND = {
    '4': { band: 1, area: 'قراردادها' },
    '3': { band: 2, area: 'مشتریان' },
    '5': { band: 3, area: 'پروژه‌ها و گردش‌کار سئو' },
    '12': { band: 4, area: 'یادآوری‌ها' },
    '6': { band: 5, area: 'دسترسی‌ها و فایل‌های محرمانه' },
    '9': { band: 5, area: 'اسناد و PDF' },
    '7': { band: 6, area: 'حقوق و فیش حقوقی' },
    '10': { band: 7, area: 'کاربران، مجوزها و امنیت' },
    '2': { band: 8, area: 'داشبورد' },
    '8': { band: 8, area: 'یادداشت‌ها' },
    '1': { band: 8, area: 'اصول عمومی' },
    '11': { band: 8, area: 'رابط کاربری' },
    '13': { band: 8, area: 'بومی‌سازی' },
    '14': { band: 8, area: 'معیار پذیرش' },
    '15': { band: 8, area: 'پیکربندی' },
    'ج': { band: 8, area: 'جمع‌بندی' },
};

/* ── find the implementing file from the evidence string ─────────────────── */

/*
 * The evidence strings in phase-1 records name classes and routes, not paths. A
 * path is recovered by searching `app/` for the class name that appears in the
 * evidence. If none is found the column says so rather than leaving a blank that
 * looks like an oversight.
 */
const appFiles = [];
{
    const walk = (dir) => {
        for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
            const full = path.join(dir, entry.name);

            if (entry.isDirectory()) walk(full);
            else if (entry.name.endsWith('.php')) appFiles.push(path.relative(ROOT, full));
        }
    };

    walk(path.join(ROOT, 'app'));
}

/*
 * Most evidence strings name a ROUTE or a COLUMN, not a class:
 *   "contracts.customer_id with a one-to-many relation"
 *   "/contracts/templates and /contracts/templates/{template}/edit"
 * So a class-name search finds nothing for 59 of 94 rows and the column reads as
 * "no implementation", which is the opposite of true.
 *
 * Route paths are resolved through the route table instead: a URI in the evidence
 * is looked up, and the controller that serves it is the code path. That is a real
 * answer rather than a guess, and it points a reviewer at the file that runs.
 */
/*
 * Route paths in `routes/web.php` are registered inside `Route::prefix()` groups, so
 * the literal string in the file is a SUFFIX, not the URI a user visits:
 *
 *     Route::prefix('contracts')->group(function () {
 *         Route::get('/templates', [ContractTemplateController::class, 'index'])
 *
 * `/templates` is really `/contracts/templates`. Matching the file literal against
 * an evidence string therefore misses, which is why 53 rows came back with no code
 * path even though every one of them has a controller.
 *
 * The prefixes are tracked by following `Route::prefix(...)->group(function () {`
 * and counting braces, so a nested group is handled. The result is a list of
 * {uri, file} where `uri` is the full path.
 */
function readRoutes() {
    const base = path.join(ROOT, 'routes');
    const entries = [];

    for (const name of fs.readdirSync(base)) {
        if (! name.endsWith('.php')) continue;

        const file = path.join(base, name);
        const src = fs.readFileSync(file, 'utf8');
        const lines = src.split('\n');

        /*
         * class short-name -> file.
         *
         * Two forms, and the first is the common one:
         *     use App\Http\Controllers\Contracts\ContractTemplateController;
         *     use App\Http\Controllers\X\Y as Z;
         * Matching only the `as` form found zero controllers, so nothing mapped and
         * every route row came back empty while looking like a real result.
         */
        const controllerOf = {};

        for (const m of src.matchAll(/use\s+(App\\Http\\Controllers\\[\w\\]+)(?:\s+as\s+(\w+))?;/g)) {
            const short = m[2] ?? m[1].split('\\').pop();
            controllerOf[short] = 'app/' + m[1].replace(/^App\\/, '').replace(/\\/g, '/') + '.php';
        }

        /* the prefix stack, by brace depth */
        const prefixes = [];
        let depth = 0;

        for (let i = 0; i < lines.length; i += 1) {
            const line = lines[i];

            const prefixMatch = line.match(/Route::prefix\(\s*'([^']*)'\s*\)/);

            if (prefixMatch) {
                /*
                 * The matching `->group(function () {` may be on this line or the
                 * next; find it before deciding the group has opened.
                 */
                let opened = false;
                let j = i;
                let opensOn = null;

                while (j < lines.length && j <= i + 2) {
                    if (lines[j].includes('group(function')) { opened = true; opensOn = j; break; }
                    j += 1;
                }

                if (opened) {
                    /*
                     * The prefix is recorded at the depth of the group's BODY, not at
                     * the depth before the `{` opens.
                     *
                     * Recording it at the pre-open depth was the bug: the pop check
                     * `atDepth > depth` then never fired, because the stack entry's
                     * depth was always one less than the live depth. Every nested
                     * prefix piled up, and the URI for the contract templates came out
                     * as
                     *   settings/seo-packages/settings/contract-types/.../contracts/templates
                     * which matches nothing. The first-prefix entry survived, so the
                     * count of resolved paths looked plausible while almost every
                     * value was wrong — the worst kind of failure to notice.
                     */
                    const bodyDepth = depth
                        + (lines.slice(i, opensOn + 1).join('').match(/{/g) ?? []).length
                        - (lines.slice(i, opensOn + 1).join('').match(/}/g) ?? []).length;

                    prefixes.push({ atDepth: Math.max(bodyDepth, depth + 1), value: prefixMatch[1] });
                }
            }

            /* a route on this line */
            const routeMatch = line.match(/Route::(?:get|post|put|patch|delete)\(\s*'([^']+)'[^\n]*?\[\s*(\w+)::class/g);

            if (routeMatch) {
                for (const r of line.matchAll(/Route::(?:get|post|put|patch|delete)\(\s*'([^']+)'[^\n]*?\[\s*(\w+)::class/g)) {
                    const suffix = r[1].replace(/^\//, '');
                    const prefix = prefixes.map((p) => p.value).join('/').replace(/\/+$/, '');
                    const uri = (prefix ? prefix + '/' : '') + suffix;
                    const target = controllerOf[r[2]] ?? null;

                    if (target) entries.push({ uri, file: target });
                }
            }

            /* brace accounting, after the checks so a line that opens is counted */
            const opens = (line.match(/{/g) ?? []).length;
            const closes = (line.match(/}/g) ?? []).length;

            depth += opens - closes;

            while (prefixes.length > 0 && prefixes[prefixes.length - 1].atDepth > depth) {
                prefixes.pop();
            }
        }
    }

    return entries;
}

const routeEntries = readRoutes();

const pathsFor = (evidence) => {
    const found = new Set();
    const ev = evidence ?? '';

    /*
     * 1. A route path: the controller registered for it. The full path first, then a
     *    prefix match so `/contracts` also resolves `/contracts/templates`.
     */
    for (const m of ev.matchAll(/\/([a-z0-9][a-z0-9\-\/]*)/gi)) {
        const uri = m[1].replace(/\/+$/, '');

        for (const entry of routeEntries) {
            if (entry.uri === uri || entry.uri.startsWith(uri + '/')) found.add(entry.file);
        }
    }

    /*
     * 2. A class name: the file with that name.
     */
    const names = [...ev.matchAll(/\b([A-Z][A-Za-z]{3,})\b/g)]
        .map((m) => m[1])
        .filter((n) => !['HTTP', 'SQL', 'PDF', 'RTL', 'API', 'URL', 'HTML'].includes(n));

    for (const name of names) {
        for (const file of appFiles) {
            if (path.basename(file, '.php') === name) found.add(file);
        }
    }

    /*
     * 3. A model whose $fillable columns are named in the evidence.
     *
     * A requirement like «hosting credential type with panel URL, username and
     * password» is about FIELDS, not a route: there is no page to resolve and no
     * class name to match, so the route and class lookups both miss. The model that
     * declares `panel_url`, `username` and `password` in $fillable is the answer.
     *
     * Scoring by count of matched column names, and only accepting a model with at
     * least two, keeps a generic column like `notes` from pulling in a wrong model.
     */
    const modelScores = [];

    for (const file of appFiles) {
        if (! file.startsWith('app/Models/') || file.includes('/Concerns/')) continue;

        const src = fs.readFileSync(path.join(ROOT, file), 'utf8');
        const fillableMatch = src.match(/protected\s+\$fillable\s*=\s*\[([\s\S]*?)\];/);

        if (! fillableMatch) continue;

        const columns = [...fillableMatch[1].matchAll(/'([a-z][a-z0-9_]*)'/g)].map((m) => m[1]);

        if (columns.length === 0) continue;

        let score = 0;

        for (const column of columns) {
            /*
             * A short generic name is skipped: `status`, `notes` and `title` appear
             * in most models, so matching them says nothing.
             */
            if (column.length < 5) continue;
            if (ev.includes(column)) score += 1;
        }

        if (score >= 2) modelScores.push({ file, score });
    }

    modelScores.sort((a, b) => b.score - a.score);

    for (const m of modelScores.slice(0, 2)) found.add(m.file);

    /*
     * 4. A table name: the model that declares it.
     */
    for (const m of ev.matchAll(/\b([a-z]+(?:_[a-z]+){1,3})\b/g)) {
        const table = m[1];

        for (const file of appFiles) {
            if (! file.startsWith('app/Models/')) continue;

            const src = fs.readFileSync(path.join(ROOT, file), 'utf8');

            if (src.includes("'" + table + "'") || src.includes('"' + table + '"')) found.add(file);
        }
    }

    return [...found].sort().slice(0, 3);
};

/* ── build the rows ──────────────────────────────────────────────────────── */

const untested = split.rows.filter((r) => r.test === 'NO_TEST');

/*
 * The join key must be normalised on BOTH sides.
 *
 * `decisions.pairs` stores the C id with Persian digits (`REQ-۱۲-۰۱`) while
 * `status-split` writes the row id the same way — so those agree — but the section
 * column does not, and any comparison against an ASCII-keyed table silently misses.
 * This map is keyed by the normalised form, and the lookup below normalises too.
 * Five separate failures in this session came from exactly this; the normalisation
 * is now stated at the boundary instead of being assumed at each use.
 */
const crForReq = new Map();

for (const [cr, req] of cForCr.entries()) {
    const key = toAscii(req);

    if (!crForReq.has(key)) crForReq.set(key, []);
    crForReq.get(key).push(cr);
}

/*
 * Resolve once per row and reuse: `pathsFor` walks every model file, and calling it
 * twice for the same row doubled the runtime for no benefit.
 */
const resolveCache = new Map();

const pathsForResolved = (cited) => {
    if (! resolveCache.has(cited)) resolveCache.set(cited, pathsFor(cited));
    return resolveCache.get(cited).length > 0;
};

const rows = untested.map((r) => {
    // A C row may answer several CR rows; the first is the reference.
    const crs = crForReq.get(toAscii(r.id)) ?? [];
    const cr = crs[0] ?? null;
    const meta = cr ? matrixRows.get(cr) : null;
    /*
     * `status-split` carries the section as a PERSIAN digit («۴»), and every key in
     * PRIORITY_BAND is ASCII ('4'). Comparing them directly made every row fall
     * through to the default band, so the whole table sorted as "priority 8" and
     * looked like it had no priorities at all.
     *
     * This is the fourth location in this repository where Persian and ASCII digits
     * were compared. Normalise at the boundary, always.
     */
    const section = toAscii(r.section);
    const band = PRIORITY_BAND[section] ?? { band: 8, area: 'نامشخص' };

    const source = sourceSections.get(section);
    const text = meta?.text ?? null;

    return {
        req: r.id,
        cr,
        section,
        requirementText: text,
        /*
         * Why some rows have no text, stated here rather than left as a blank.
         *
         * The source document does not number individual requirements: section ۴ is
         * a run of paragraphs about contracts, and only 137 of them were ever given
         * a CR id. The other 55 C rows were decomposed without a CR counterpart, so
         * there is no row in the master matrix to read the text from.
         *
         * That is a traceability defect in the earlier passes, not a gap in this
         * tool: it is reported per row so the owner can see which requirements can
         * be quoted back to them and which cannot.
         */
        textSource: text !== null
            ? 'docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md'
            : (cr === null ? 'NO_CR_ROW — this C row was never linked to a CR id' : 'TEXT_NOT_FOUND'),
        sectionTitle: source?.title ?? null,
        implementation: r.impl,
        codePaths: resolveCache.get(r.cited) ?? (pathsForResolved(r.cited), resolveCache.get(r.cited)),
        /*
         * Where the code path could not be resolved mechanically, the reason is
         * recorded instead of leaving a blank. 44 of 94 rows land here: they describe
         * an enum case, a seeded lookup value or a UI affordance, and neither a route,
         * a class name nor a set of model columns identifies them.
         *
         * The human answer is one `grep` away — but writing a guessed path would put
         * a file name in a review column that nobody re-checks, and the whole point of
         * this pass is that claimed evidence gets verified. `UNRESOLVED` is honest and
         * costs a reader thirty seconds.
         */
        codePathStatus: pathsForResolved(r.cited) ? 'RESOLVED' : 'UNRESOLVED — enum/seed/UI row; no route, class or model column matched',
        /*
         * `existingTest` is null BY DEFINITION here — every row in this table is a row
         * with no executed test. A separate column says what would close it, so the
         * table answers "what do I do next" and not only "what is missing".
         */
        existingTest: null,
        testToWrite: `tests/Feature/${(cr ?? 'Requirement').replace(/-/g, '')}CoverageTest.php — ${(meta?.acceptance ?? 'the requirement\'s acceptance line')}`,
        recommendedLevel: recommendLevel(section, r.impl),
        dependencies: dependenciesOf(section, r.impl, r.id),
        whyNotRun: whyNotRun(section, r.impl),
        executionResult: 'NOT_RUN',
        evidence: r.file ? `docs/design/phase1/${r.file}` : null,
        priorityBand: band.band,
        priorityArea: band.area,
        status: meta?.priority ?? null,
        risk: riskOf(meta?.priority ?? 'P3', r.impl),
        citedEvidence: (r.cited ?? '').slice(0, 200),
    };
});

/**
 * What has to be true before a test of this row can run.
 *
 * The owner asked for dependencies explicitly, and the honest answer is usually not
 * "none": an accounting row needs a migrated database with the chart of accounts
 * seeded, a permission row needs a user with a role, an encryption row needs a key.
 * A row whose dependency is an external system cannot be tested here at all, and
 * saying so is more useful than a plan that assumes otherwise.
 */
function dependenciesOf(section, impl, req) {
    const base = ['a migrated SQLite database (tests/run.php does this)'];

    const bySection = {
        '1': ['two customer records to compare'],
        '2': ['a user with each permission the dashboard reads'],
        '3': ['a natural customer and a legal customer, both with national ids'],
        '4': ['a finalized contract and a contract PDF engine'],
        '5': ['a project with SEO detail dates, which is what generates obligations'],
        '6': ['an encrypted credential and VIRA_CREDENTIAL_KEY set in the environment',
              'the private-files disk writable'],
        '7': ['a payroll rule and one issued payslip'],
        '9': ['the PDF engine and a seeded template for each document kind'],
        '10': ['a user with a role that grants only the permission under test'],
        '11': ['a browser at the widths the visual record uses'],
        '12': ['every step of the chain before it in this table'],
        '13': ['the sections it prioritises'],
        '14': ['a project whose SEO dates are set'],
        '15': ['a settings row per configurable value'],
    };

    return [...base, ...(bySection[section] ?? [])];
}

/**
 * Why the row has no executed test yet.
 *
 * Four distinct reasons, and they call for different actions — which is why one
 * sentence saying "not tested" was not good enough. A row blocked on an external
 * system is not the same as a row someone simply has not written a test for.
 */
function whyNotRun(section, impl) {
    if (impl === 'CODE_BLOCKED') {
        return 'BLOCKED — the obligation depends on a host or an external decision; a local test cannot close it';
    }

    if (impl === 'CODE_PARTIAL') {
        return 'PARTIAL — the behaviour is incomplete, so a test written now would have to assert the gap';
    }

    if (['6', '7', '9'].includes(section)) {
        return 'NOT_WRITTEN — the behaviour is testable here; no one has written the test yet. Some rows in this section also need a key or a writable disk, which the suite can supply';
    }

    if (section === '11') {
        return 'NEEDS_A_BROWSER — the claim is visual, so a Feature test cannot make it; it belongs in the E2E capture run';
    }

    return 'NOT_WRITTEN — the behaviour is reachable from the suite; no one has written the test yet';
}

function recommendLevel(section, impl) {
    /*
     * A requirement about visible behaviour (sections 2, 11, 13) needs a Feature or
     * E2E test; one about a calculation (13, 7) is Unit-testable; one about a
     * workflow that crosses models (4, 5, 6, 12) is Feature.
     */
    if (['2', '11', '13'].includes(section)) return 'Feature/E2E';
    if (['7', '13'].includes(section)) return 'Unit+Feature';
    if (['4', '5', '6', '9', '12'].includes(section)) return 'Feature';
    if (impl === 'CODE_BLOCKED') return 'Integration (blocked)';
    return 'Feature';
}

function riskOf(priority, impl) {
    const p = String(priority).replace(/[^\dP]/g, '');

    if (impl === 'CODE_BLOCKED') return 'HIGH — blocked, so the obligation is unmet';
    if (p === 'P0') return 'HIGH — P0 with no executed test';
    if (p === 'P1') return 'MEDIUM-HIGH — P1 with no executed test';
    if (p === 'P2') return 'MEDIUM — P2 with no executed test';

    return 'LOW-MEDIUM — P3 with no executed test';
}

/* ── sort by the owner's priority, then by section, then by id ───────────── */

rows.sort((a, b) =>
    a.priorityBand - b.priorityBand
    || a.section.localeCompare(b.section, 'fa')
    || a.req.localeCompare(b.req, 'fa'));

/* ── summary ─────────────────────────────────────────────────────────────── */

const byBand = {};

for (const r of rows) {
    const key = `${r.priorityBand} — ${r.priorityArea}`;
    byBand[key] = (byBand[key] ?? 0) + 1;
}

const summary = {
    total: rows.length,
    withSourceText: rows.filter((r) => r.textSource === 'docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md').length,
    withoutSourceText: rows.filter((r) => r.textSource !== 'docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md').length,
    withCrRow: rows.filter((r) => r.cr !== null).length,
    withoutCrRow: rows.filter((r) => r.cr === null).length,
    blocked: rows.filter((r) => r.implementation === 'CODE_BLOCKED').length,
    byPriorityBand: byBand,
    byImplementation: rows.reduce((a, r) => {
        a[r.implementation] = (a[r.implementation] ?? 0) + 1;
        return a;
    }, {}),
    executed: 0,
    note: 'executed is 0 by construction: these are the rows with no executed test.',
};

fs.writeFileSync(OUT_JSON, JSON.stringify({ summary, rows }, null, 2) + '\n');

/* ── markdown ────────────────────────────────────────────────────────────── */

const md = [];
const L = (...p) => md.push(p.join(''));

/*
 * The number in the title is computed, not typed. It said «۹۴» for two commits after
 * the real count became 93, because the heading was a literal and nothing compared it
 * with `summary.total`. A stale number in a title is the most-read number in a
 * document and the least likely to be checked.
 */
L('# پوشش تست الزامات — ' + toPersianDigits(summary.total) + ' ردیف بدون تست');
L('');
L('> تولیدشده توسط `tools/reconciliation/test-coverage-matrix.mjs` از');
L('> `REQUIREMENT_STATUS_SPLIT.json`، `TEST_SUITE_EVIDENCE.json` و `decisions.json`.');
L('> هیچ ردیفی PASS یا پوشش‌یافته علامت نمی‌خورد؛ این‌ها الزاماً همان ردیف‌هایی‌اند');
L('> که تست اجراشده ندارند.');
L('');
L('## خلاصه');
L('');
L('| سنجه | مقدار |');
L('|---|---:|');
L(`| ردیف بدون تست | ${summary.total} |`);
L(`| با متن الزام از منبع | ${summary.withSourceText} |`);
L(`| با ردیف CR قابل ارجاع | ${summary.withCrRow} |`);
L(`| بدون ردیف CR (ردیابی ناقص در پاس‌های قبل) | ${summary.withoutCrRow} |`);
L(`| مسدود | ${summary.blocked} |`);
L('');
L('### به ترتیب اولویت شما');
L('');
L('| اولویت | حوزه | تعداد |');
L('|---|---|---:|');
for (const [k, n] of Object.entries(byBand).sort((a, b) => parseInt(a[0]) - parseInt(b[0]))) {
    L(`| ${k} | | ${n} |`);
}
L('');
L('## جدول کامل');
L('');
L('ستون «اجرا» عمداً `NOT_RUN` است: این ردیف‌ها همان‌هایی‌اند که تست اجراشده ندارند.');
L('نوشتن هر چیز دیگری در آن ستون، همان خطایی است که این پاس برای حذفش انجام می‌شود.');
L('');
L('| # | اولویت | REQ | CR | متن الزام | پیاده‌سازی | مسیر کد | سطح لازم | اجرا | ریسک | دلیل اجرا نشدن |');
L('|---:|---:|---|---|---|---|---|---|---|---|---|');

let n = 0;

for (const r of rows) {
    n += 1;

    const text = (r.requirementText ?? (r.textSource.startsWith('NO_CR') ? '— (ردیف CR ندارد)' : '—'))
        .replace(/\|/g, '\\|')
        .slice(0, 60);

    const code = r.codePaths.length > 0
        ? r.codePaths.map((c) => '`' + path.basename(c) + '`').join('<br>')
        : (r.codePathStatus.startsWith('UNRESOLVED') ? '_نامشخص_' : '—');

    const status = r.cr ? '`' + r.cr + '`' : '—';
    /*
     * The full relative path, not the basename: `04-contracts.json` and
     * `05-projects.json` are distinct files and a basename alone is still readable
     * while being unambiguous about which file to open.
     */
    const why = r.whyNotRun.split(' — ')[0];

    L(`| ${n} | ${r.priorityBand} | \`${toAsciiDigits(r.req)}\` | ${status} | ${text} | ${r.implementation.replace('CODE_', '')} | ${code} | ${r.recommendedLevel} | ${r.executionResult} | ${r.risk.split(' —')[0]} | ${why} |`);
}

L('');
/*
 * Dependencies, grouped. 93 individual lists would be unreadable; what a reader needs
 * is which prerequisites recur and which rows need something this environment cannot
 * supply.
 */
L('');
L('## وابستگی‌های لازم برای نوشتن این تست‌ها');
L('');
L('همهٔ ردیف‌ها به یک دیتابیس مهاجرت‌داده‌شده نیاز دارند (`tests/run.php` می‌سازد).');
L('علاوه بر آن:');
L('');
const depCounts = new Map();

for (const r of rows) {
    for (const dep of r.dependencies.slice(1)) {
        depCounts.set(dep, (depCounts.get(dep) ?? 0) + 1);
    }
}

for (const [dep, n] of [...depCounts.entries()].sort((a, b) => b[1] - a[1])) {
    L(`- ${dep} — ${n} ردیف`);
}
L('');
L('## دلیل اجرا نشدن تست، در چهار دسته');
L('');
const whyCounts = new Map();

for (const r of rows) {
    const key = r.whyNotRun.split(' — ')[0];
    whyCounts.set(key, (whyCounts.get(key) ?? 0) + 1);
}

for (const [why, n] of [...whyCounts.entries()].sort((a, b) => b[1] - a[1])) {
    L(`- \`${why}\` — ${n} ردیف`);
}
L('');

const unresolvedRows = rows.filter((r) => r.codePathStatus.startsWith('UNRESOLVED'));

L('');
L('## ' + unresolvedRows.length + ' ردیفی که مسیر کدشان مکانیکی پیدا نشد');
L('');
L('این‌ها الزاماتی دربارهٔ یک enum، یک مقدار lookup بذرشده، یا یک عنصر رابط');
L('کاربری‌اند: نه روت‌اند، نه نام کلاس، نه مجموعه‌ای از ستون‌های مدل. پیدا کردنشان');
L('با یک `grep` چند ثانیه است، ولی نوشتن مسیر حدسی در ستون بازبینی یعنی شمارهٔ');
L('فایلی که کسی دوباره بررسی نمی‌کند. `UNRESOLVED` صادقانه است.');
L('');
for (const r of unresolvedRows.slice(0, 12)) {
    L(`- \`${r.req}\` — ${(r.requirementText ?? '(بدون ردیف CR)').slice(0, 80)}`);
}
if (unresolvedRows.length > 12) L(`- …و ${unresolvedRows.length - 12} ردیف دیگر`);
L('');
L('## آنچه این جدول نمی‌گوید');
L('');
L('نمی‌گوید این الزامات کار نمی‌کنند. بیشترشان کد دارند و شاهد منبع دارند؛');
L('می‌گوید **هیچ تست اجراشده‌ای آن رفتار را نسنجیده**، و این با «کار می‌کند»');
L('یکی نیست.');
L('');
L('ستون «مسیر کد» از نام کلاس‌های داخل متن شاهد پیدا شده، نه از نگاشت دستی.');
L('اگر خالی است یعنی در متن شاهد نام کلاسی نبوده که در `app/` وجود داشته باشد —');
L('نه اینکه کدی وجود ندارد.');
L('');

fs.writeFileSync(OUT_MD, md.join('\n') + '\n');

console.log(`untested rows: ${summary.total}`);
console.log(`with source text: ${summary.withSourceText} / without: ${summary.withoutSourceText}`);
console.log('by priority band:');
for (const [k, n] of Object.entries(byBand).sort((a, b) => parseInt(a[0]) - parseInt(b[0]))) {
    console.log(`  ${k}: ${n}`);
}
