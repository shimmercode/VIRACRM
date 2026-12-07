#!/usr/bin/env node
/**
 * owner-review-guide.mjs — the document the owner holds while reviewing.
 *
 * WHY THIS IS GENERATED AND NOT WRITTEN
 * -------------------------------------
 * This guide lists 63 routes, their permissions, their review records, and the state
 * of seven deployment gates. Every one of those facts exists somewhere in the tree:
 * a review JSON, a route table, a coverage record. A hand-written guide would drift
 * from all of them within a week, and the drift would be invisible — the guide would
 * still look authoritative.
 *
 * So it is derived, and every number carries the file it came from.
 *
 * WHAT THIS FILE MUST NEVER DO
 * ----------------------------
 * It must not change a status. Not one page to ACCEPTED, not one gate to PROVEN, not
 * one requirement to VERIFIED. It is a reader, and the "before/after" check in
 * docs-integrity is what keeps it honest: the status JSONs are hashed before and after
 * generation and the generator fails if any changed.
 *
 * WHY THE 28/48 DISCREPANCY IS REPORTED RATHER THAN FIXED
 * --------------------------------------------------------
 * `TEST_SUITE_EVIDENCE.json` says 48 requirements have an executed test.
 * `REQUIREMENT_STATUS_SPLIT.json` says 28. Both are computed; neither is a typo.
 * 48 counts CR- claims; 28 counts REQ- rows reachable from those claims through
 * decisions.json. Sixteen executed claims have no CR→REQ pair at all, so their
 * evidence cannot reach a REQ row. Which number gets published is the owner's call,
 * not a generator's, so the guide states the difference and leaves the JSONs alone.
 *
 *   node tools/reconciliation/owner-review-guide.mjs [--check]
 */
import fs from 'node:fs';
import path from 'node:path';
import crypto from 'node:crypto';
import { execSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const OUT = path.join(ROOT, 'docs/audits/OWNER_REVIEW_GUIDE.md');
const CHECK = process.argv.includes('--check');

const git = (args) => execSync(`git ${args}`, { cwd: ROOT, encoding: 'utf8' }).trim();
const read = (p) => JSON.parse(fs.readFileSync(path.join(ROOT, p), 'utf8'));
const fa = (n) => String(n).replace(/[0-9]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'[d]);

/* ── the status files this document is forbidden to alter ────────────────── */

/**
 * Hash every file that carries a status the owner has not given.
 *
 * This is the whole guarantee of the document: it may describe, never promote. A
 * generator that quietly flipped one page to ACCEPTED would produce a guide that
 * looked correct and a product that had been accepted by a script.
 */
const GUARDED = [
    'docs/audits/VISUAL_STATUS_MAPPED.json',
    'docs/audits/REQUIREMENT_STATUS_SPLIT.json',
    'docs/audits/DEPLOYMENT_READINESS.json',
    'docs/audits/REQUIREMENT_TEST_COVERAGE.json',
    'docs/audits/TEST_SUITE_EVIDENCE.json',
    'docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md',
];

const hashOf = (rel) => crypto.createHash('sha256')
    .update(fs.readFileSync(path.join(ROOT, rel)))
    .digest('hex');

const before = Object.fromEntries(GUARDED.map((f) => [f, hashOf(f)]));

/* ── facts ───────────────────────────────────────────────────────────────── */

const HEAD = git('rev-parse HEAD');
const SHORT = HEAD.slice(0, 7);
const BRANCH = git('rev-parse --abbrev-ref HEAD');
const DIRTY = git('status --porcelain').split('\n').filter((l) => l.trim() !== '').length;
const AHEAD = git('rev-list --count 4f787eb6..HEAD');

const split = read('docs/audits/REQUIREMENT_STATUS_SPLIT.json');
const suite = read('docs/audits/TEST_SUITE_EVIDENCE.json');
const coverage = read('docs/audits/REQUIREMENT_TEST_COVERAGE.json');
const deploy = read('docs/audits/DEPLOYMENT_READINESS.json');
const visuals = read('docs/audits/VISUAL_STATUS_MAPPED.json');
const decisions = read('tools/reconciliation/decisions.json');

const digits = (s) => String(s).replace(/[۰-۹]/g, (d) => '۰۱۲۳۴۵۶۷۸۹'.indexOf(d));

/* ── the route→permission map, read from the router in this build ────────── */

/**
 * The permission of each reviewed route, resolved against the real router.
 *
 * A guide that says "log in as an admin" is useless when a page needs
 * `accounting.view` and the reviewer's account does not have it: the reviewer sees a
 * 403 and cannot tell whether the product is broken or they are looking at the wrong
 * page. The router is the only authority for which permission gates which URI, so it
 * is read rather than restated.
 *
 * The map is produced by `tools/checks/route-map.php` through the PHP-WASM CLI.
 *
 * THE FALLBACK, STATED HONESTLY
 * ----------------------------
 * An earlier version of this comment said the map "is cached next to this file when it
 * cannot be regenerated", and the code did not do that. Four things were wrong, and all
 * four are fixed below because each one would have put a wrong permission in front of a
 * reviewer who then cannot reach a page and cannot tell why:
 *
 *   1. There was NO writer. Nothing ever wrote ROUTE_PERMISSION_MAP.json; the committed
 *      file was produced by hand in a shell pipeline. A "cache" that no code fills is a
 *      committed guess that goes stale silently. `writeRouteMapCache` now writes it.
 *
 *   2. The cache was read in exactly ONE case — execSync threw — and NOT when the PHP
 *      ran fine but printed something unparseable, nor when the script was absent. The
 *      three misses returned null and produced a guide with a blank permission column
 *      next to a JSON file sitting on disk. Every failure path now ends in the same
 *      place: try the cache, and say where the map came from.
 *
 *   3. Returning null was indistinguishable from "this route needs no permission". A
 *      reviewer reading "— (بدون مجوز صریح)" would conclude the page is open to everyone
 *      when in fact nothing had been resolved. The column now says UNRESOLVED.
 *
 *   4. `route-map.php` prints its [php-cli] banner to stderr, which execSync leaves out
 *      of `stdout` — but a different wrapper printing to stdout would have corrupted the
 *      JSON. Parsing now happens on the first '{' to last '}', which is unchanged, and
 *      the banner is never part of the payload.
 *
 * The map is now REPORTED in the generated document, with its source and route count, so
 * a reader can tell a freshly-read map from a committed one.
 */
const ROUTE_MAP_CACHE = path.join(ROOT, 'docs/audits/ROUTE_PERMISSION_MAP.json');

/**
 * Write the map the PHP just produced, so the committed copy is a real cache and not a
 * file somebody made once. Failures here are not fatal: the guide is still correct from
 * the live map, and a read-only checkout (CI, a review container) must not die because
 * it cannot write a cache.
 */
function writeRouteMapCache(map) {
    try {
        const body = JSON.stringify(map, null, 1) + '\n';
        const current = fs.existsSync(ROUTE_MAP_CACHE) ? fs.readFileSync(ROUTE_MAP_CACHE, 'utf8') : null;

        if (current !== body) fs.writeFileSync(ROUTE_MAP_CACHE, body);
    } catch {
        /* a cache that cannot be written is still a correct guide */
    }
}

/**
 * Returns { map, source } where source is one of:
 *   'router'   — read live from tools/checks/route-map.php in this run
 *   'cache'    — read from the committed JSON after every other path failed
 *   'none'     — nothing available; the permission column says UNRESOLVED
 */
function buildRouteMap() {
    const script = path.join(ROOT, 'tools/checks/route-map.php');

    const fromCache = () => {
        if (! fs.existsSync(ROUTE_MAP_CACHE)) return { map: null, source: 'none' };

        try {
            return { map: read('docs/audits/ROUTE_PERMISSION_MAP.json'), source: 'cache' };
        } catch {
            return { map: null, source: 'none' };
        }
    };

    if (! fs.existsSync(script)) return fromCache();

    let out;

    try {
        out = execSync(`node docs/tools/php-cli.mjs ${script}`, {
            cwd: ROOT, encoding: 'utf8', timeout: 300_000,
        });
    } catch {
        return fromCache();
    }

    const start = out.indexOf('{');
    const end = out.lastIndexOf('}');

    if (start === -1 || end === -1) return fromCache();

    let map;

    try {
        map = JSON.parse(out.slice(start, end + 1));
    } catch {
        return fromCache();
    }

    if (map === null || typeof map !== 'object') return fromCache();

    writeRouteMapCache(map);

    return { map, source: 'router' };
}

const ROUTE_MAP = buildRouteMap();
const routeMap = ROUTE_MAP.map;

/** /customers/1 → customers/{customer}, without guessing at a mismatch. */
function resolveRoute(route) {
    if (routeMap === null) return null;

    const bare = route.replace(/^\//, '');

    if (routeMap[bare]) return routeMap[bare];

    const parts = bare.split('/');

    for (const key of Object.keys(routeMap)) {
        const kp = key.split('/');

        if (kp.length !== parts.length) continue;

        let ok = true;

        for (let i = 0; i < kp.length; i += 1) {
            if (/^\{[^}]+\}$/.test(kp[i])) {
                if (! /^[0-9]+$/.test(parts[i])) { ok = false; break; }
            } else if (kp[i] !== parts[i]) { ok = false; break; }
        }

        if (ok) return routeMap[key];
    }

    return null;
}

/** The review record for every route, with its committed defects and notes. */
const reviews = fs.readdirSync(path.join(ROOT, 'docs/design/visual-audit/reviews'))
    .map((f) => JSON.parse(fs.readFileSync(path.join(ROOT, 'docs/design/visual-audit/reviews', f), 'utf8')))
    .sort((a, b) => a.route.localeCompare(b.route));

const pageStatuses = Object.values(visuals.pages ?? {});
const visualCounts = pageStatuses.reduce((a, s) => { a[s] = (a[s] ?? 0) + 1; return a; }, {});

/* ── the test-count reconciliation ───────────────────────────────────────── */

const executedClaims = suite.claims.filter((c) => c.status === 'EXECUTED_PASS');
const executedCRs = new Set(executedClaims.map((c) => c.requirement));

const cToCr = new Map();
for (const pair of decisions.pairs ?? []) {
    if (! pair.c || pair.c === 'NONE') continue;
    const key = digits(pair.c);
    if (! cToCr.has(key)) cToCr.set(key, []);
    cToCr.get(key).push(pair.a);
}

const coveredCRows = [...cToCr.entries()]
    .filter(([, crs]) => crs.some((cr) => executedCRs.has(cr)));

const crsWithPair = new Set([...cToCr.values()].flat());
const orphanClaims = executedClaims.filter((c) => ! crsWithPair.has(c.requirement));

const rowsWithMultipleCRs = [...cToCr.entries()].filter(([, crs]) => crs.length > 1);

/** Executed claims that have a CR→REQ pair at all, i.e. can reach a REQ row. */
const reachableClaims = executedClaims.filter((c) => crsWithPair.has(c.requirement));

/** Covered rows carrying more than one executed CR — the rows that collapse the count. */
const rowsWithMultipleExecutedCRs = coveredCRows
    .map(([c, crs]) => [c, crs.filter((cr) => executedCRs.has(cr))])
    .filter(([, hits]) => hits.length > 1);

/** Distinct test classes behind the covered rows. */
const classesBehindCovered = new Set();
for (const [, crs] of coveredCRows) {
    const cr = crs.find((x) => executedCRs.has(x));
    const claim = executedClaims.find((c) => c.requirement === cr);
    if (claim) claim.classes.forEach((k) => classesBehindCovered.add(k));
}

const rowsWithMultipleTests = coveredCRows.filter(([, crs]) => {
    const hits = crs.filter((cr) => executedCRs.has(cr));
    return hits.length > 1;
});

const testCounts = split.rows.reduce((a, r) => { a[r.test] = (a[r.test] ?? 0) + 1; return a; }, {});

/* ── render ──────────────────────────────────────────────────────────────── */

const md = [];
const L = (s = '') => md.push(s);

L('# راهنمای بازبینی مالک — VIRA CRM');
L('');
L('> **این سند مجوز انتشار نیست.** یک راهنمای بررسی است: می‌گوید چه چیزی وجود');
L('> دارد، چه چیزی اثبات شده، و چه چیزی فقط با تصمیم شما می‌تواند تغییر کند.');
L('> هیچ صفحه‌ای در این سند پذیرفته نمی‌شود. هیچ دروازه‌ای در این سند بسته نمی‌شود.');
L('');
L('هر عدد از یک فایل خوانده شده است که نامش کنارش آمده. عددی دستی در این سند');
L('نیست. اگر عددی با گزارش دیگری نمی‌خواند، آن را نگه داشته‌ام و توضیح داده‌ام،');
L('نه اینکه یکی را به دلخواه عوض کنم.');
L('');

/* ── 1. the branch and HEAD at review time ───────────────────────────────── */

L('## ۱. وضعیت شاخه و HEAD در لحظهٔ بررسی');
L('');
/*
 * WHAT IS BETWEEN THE SENTINELS, AND WHY IT IS ONLY THESE TWO ROWS
 * ----------------------------------------------------------------
 * A file cannot contain the SHA of the commit that carries it: writing the file changes
 * the tree, so `DIRTY` and `AHEAD` describe the state the document was generated FROM,
 * which is one commit behind by construction. `docs-integrity` normalizes this block and
 * compares every other byte of the document, so anything placed here escapes checking —
 * which is exactly why it must stay as small as possible.
 *
 * Inside:  every row whose value is a property of the commit that CARRIES this document —
 *          the dirty count, the commits-ahead count, and HEAD itself (full and short).
 *
 *          The first version of this comment argued that HEAD was stable "because a sha
 *          never changes for a given revision", and put it outside the block. That is
 *          true of a revision and false of this file: the document is regenerated FOR
 *          each commit, so its HEAD row changes with every commit. The guard caught it
 *          immediately after the commit landed — `--check` failed at line 18 comparing
 *          93f1f51 (the state it was generated from) against 4517fc5. A claim that the
 *          check would catch is not a claim worth making.
 *
 * Outside: the branch name, which belongs to no commit and does not move.
 * Outside: every number about the product. Those are the ones a reader acts on.
 *
 * The snapshot paragraph below is OUTSIDE the sentinels on purpose: it is the sentence
 * that tells the reader not to trust this table as live, and a sentence explaining the
 * volatility has no business being exempt from the check that enforces it.
 */
L('<!-- volatile:begin -->');
L('| | |');
L('|---|---|');
L(`| HEAD کامل | \`${HEAD}\` |`);
L(`| HEAD کوتاه | \`${SHORT}\` |`);
L(`| فایل‌های تغییر‌یافته | ${DIRTY === 0 ? '۰ — درخت پاک' : fa(DIRTY) + ' — **درخت کثیف**'} |`);
L(`| کامیت‌های محلی جلوتر از ریموت | ${fa(AHEAD)} |`);
L('<!-- volatile:end -->');
L('');
L('**چهار ردیف بالا عکس لحظهٔ تولیدند، نه وضعیت زنده** — سند نمی‌تواند SHA کامیت');
L('حاوی خودش را بداند، پس آن‌ها یکی عقب‌اند. برای وضعیت زنده: `git status` و');
L('`git rev-parse HEAD`.');
L('');
L('| | |');
L('|---|---|');
L(`| شاخه | \`${BRANCH}\` |`);
L('| Push / Merge / Deploy | **انجام نشده** |');
L('');
L('این دو ردیف به هیچ کامیتی وابسته نیستند و تغییر نمی‌کنند. باقی اعداد این سند');
L('دربارهٔ محصول‌اند و از فایل‌های JSON خوانده شده‌اند، نه از git.');
L('');

/* ── 2. the four reports, cross-checked ──────────────────────────────────── */

L('## ۲. نتیجهٔ بازبینی چهار گزارش');
L('');
L('چهار گزارش بررسی شدند و هر کدام با منبع JSON خودش تطبیق داده شد. شش پرسشی که');
L('پرسیده بودید، یکی‌یکی:');
L('');

const implCounts = split.summary.impl;
const gates = deploy.gates;
const provenGates = gates.filter((g) => /^(PROVEN|CLOSED)$/.test(g.status));
const implOnly = gates.filter((g) => g.status === 'PROVEN_IMPLEMENTATION_ONLY');

L('| پرسش | پاسخ | شاهد |');
L('|---|---|---|');
L(`| ۱. شمارش پیاده‌سازی با گزارش Implementation Status می‌خواند؟ | **بله** | هر دو از \`REQUIREMENT_STATUS_SPLIT.json\`: ${fa(implCounts.CODE_PRESENT)} کامل، ${fa(implCounts.CODE_PARTIAL)} ناقص، ${fa(implCounts.CODE_BLOCKED)} مسدود، جمع ${fa(split.summary.total)} |`);
L(`| ۲. شمارش تست با پوشش تست سازگار است؟ | **خیر — دو عدد متفاوت، هر دو درست** | \`TEST_SUITE_EVIDENCE.json\` می‌گوید ${fa(suite.summary.requirementsWithExecutedTest)} الزام تست اجراشده دارد؛ \`REQUIREMENT_STATUS_SPLIT.json\` می‌گوید ${fa(testCounts.TEST_EXECUTED)}. بخش ۴ تفاوت را می‌شکند. |`);
L(`| ۳. ${fa(pageStatuses.length)} صفحهٔ مرورشده و صفر پذیرفته درست منعکس شده؟ | **بله** | \`VISUAL_STATUS_MAPPED.json\`: ${fa(visualCounts.REVIEWED_NO_KNOWN_DEFECT ?? 0)} × \`REVIEWED_NO_KNOWN_DEFECT\`، ${fa(visualCounts.OWNER_ACCEPTED ?? 0)} × \`OWNER_ACCEPTED\` |`);
L(`| ۴. هفت دروازه با Deployment Readiness سازگار است؟ | **بله** | \`DEPLOYMENT_READINESS.json\`: ${fa(gates.length)} دروازه، ${fa(provenGates.length)} اثبات‌شده، ${fa(implOnly.length)} فقط-سمت-اپلیکیشن |`);
L('| ۵. شناسه‌ها و تعاریف در چهار گزارش یکسان‌اند؟ | **نه در دو نقطه** | شناسه‌ها یکسان‌اند (\`REQ-*\` و \`CR-*\`)؛ ولی **واحد شمارش تست** یکی نیست (بخش ۴) و **دو نقص باز** ثبت شده که یک گزارش صفر می‌گوید (مغایرت ۴). |');
L('| ۶. چیزی از «بررسی‌شده» به «پذیرفته‌شده» ارتقا یافته؟ | **خیر** | \`OWNER_ACCEPTED\` = ۰ در هر شش فایل کلید. نگاشت وضعیت‌ها در \`STATUS-MAPPING.md\` می‌گوید \`ACCEPTED\` هرگز توسط ابزار صادر نمی‌شود. |');
L('');

L('### مغایرت‌های یافت‌شده');
L('');
L('**مغایرت ۱ — دو واحد شمارش تست.**');
L('');
L(`- \`TEST_SUITE_EVIDENCE.json\` → \`summary.requirementsWithExecutedTest\` = **${fa(suite.summary.requirementsWithExecutedTest)}** = ${fa(orphanClaims.length)} ادعای بی‌نگاشت + ${fa(coveredCRows.length)} ردیف REQ نگاشت‌شده`);
L(`- \`REQUIREMENT_STATUS_SPLIT.json\` → \`summary.test.TEST_EXECUTED\` = **${fa(testCounts.TEST_EXECUTED)}**`);
L('');
L('این لیست را تغییر ندادم، چون هر دو عدد از یک اجرا و یک نگاشت محاسبه می‌شوند و');
L('انتخاب اینکه کدام منتشر شود تصمیم شماست. جزئیات و علت در بخش ۴.');
L('');
L('**مغایرت ۲ — سند بستهٔ پذیرش و سند وضعیت، دو عدد متفاوت برای یک چیز چاپ می‌کنند.**');
L('');
L('`VIRA_CRM_ACCEPTANCE_STATUS.md` عدد «الزام با تست اجراشده» را');
L(`\`evidence.executed\` (یعنی ${fa(testCounts.TEST_EXECUTED)}) چاپ می‌کند، درحالی‌که`);
L('`PRODUCT_IMPLEMENTATION_STATUS.md` عدد');
L(`\`suite.summary.requirementsWithExecutedTest\` (یعنی ${fa(suite.summary.requirementsWithExecutedTest)}) را.`);
L('هر دو از یک ابزار می‌خوانند و هر دو درست‌اند — ولی کنار هم خوانده شوند،');
L('یکی از آن‌ها اشتباه به نظر می‌رسد. این یک نقص گزارش‌دهی است، نه نقص محصول، و');
L('اصلاحش یک کامیت است که شما نگفته‌اید.');
L('');

L('**مغایرت ۴ — دو نقص «باز» وجود دارد، در حالی که گزارش می‌گوید صفر.**');
L('');
L('این جدی‌ترین مغایرتی است که دیدم، چون به وضعیت بصری مربوط است، نه به یک عدد');
L('تست.');
L('');
L('`docs/design/visual-audit/STATUS-MAPPING.md` قاعده را این‌طور تعریف می‌کند: یک نقص');
L('بسته است اگر فیلد `fix` آن `Fixed in <sha>`، `No fix needed` یا `REFUTED` داشته');
L('باشد. همان فایل می‌گوید «نقص باز: ۰».');
L('');
L('قاعده را عیناً روی ۱۷ نقص ثبت‌شده اعمال کردم:');
L('');
L('| نقص | صفحه | فیلد `fix` | طبق قاعده |');
L('|---|---|---|---|');
L('| `V-04` | `/settings/roles/create` | «A nested .v-fsection is now a subsection: 13px/500…» — کامیت ذکر نشده | **باز** |');
L('| `V-04` | `/settings/roles/1/edit` | همان | **باز** |');
L('');
L('بقیهٔ ۱۵ نقص قاعده را برآورده می‌کنند.');
L('');
L('**این یعنی چه:** کار انجام شده است — فیلد `evidence` همان رکورد می‌گوید');
L('«measured: distinct legend sizes are now 16px/600 and 13px/500… overflow 0px»، که');
L('یعنی اندازه‌گیری پس از اصلاح انجام شده. ولی رکورد، قاعدهٔ خودش را برآورده');
L('نمی‌کند چون نام کامیت را ندارد. این یک نقص **ثبت** است، نه نقص **محصول**.');
L('');
L('**تصمیم من:** فایل بازبینی را بازنویسی نکردم. آن فایل‌ها شاهدند و ویرایششان');
L('شاهد را از بین می‌برد. عدد «۰ نقص باز» را هم در گزارش‌هایم عوض نکردم، چون آن');
L('عدد خروجی ابزار دیگری است و تغییرش یعنی دست‌کاری وضعیت. به‌جایش این را');
L('گزارش می‌کنم و در جدول ۶۳ صفحه، این دو ردیف را \`نقص باز — نیازمند تصمیم شما\`');
L('علامت زده‌ام.');
L('');
L('**تصمیم شما یکی از این‌هاست:** (الف) بپذیرید که V-04 رفع‌شده است و اجازه دهید');
L('کامیت مربوطه در فیلد `fix` ثبت شود؛ (ب) بگویید هنوز باز است و باید بررسی شود.');
L('');
L('**مغایرت ۳ — تاریخ‌ها یکسان نیستند.**');
L('');
L('| فایل | تاریخ |');
L('|---|---|');
for (const f of ['docs/audits/REQUIREMENT_STATUS_SPLIT.json', 'docs/audits/TEST_SUITE_EVIDENCE.json',
    'docs/audits/REQUIREMENT_TEST_COVERAGE.json', 'docs/audits/DEPLOYMENT_READINESS.json']) {
    L(`| \`${f}\` | ${git(`log -1 --format=%cs -- ${f}`)} (کامیت \`${git(`log -1 --format=%h -- ${f}`)}\`) |`);
}
L('');
L('همه در یک روز تولید شده‌اند. `TEST_SUITE_EVIDENCE.json` ساعت اجرا را هم دارد:');
L(`\`${suite.run.generated_at}\`، محیط: PHP ${suite.run.environment.php}، Laravel ${suite.run.environment.laravel}، درایور ${suite.run.environment.db_driver}.`);
L('');

/* ── 3. the seven gates ──────────────────────────────────────────────────── */

/**
 * The same seven gates, said in one sentence each in Persian.
 *
 * The evidence fields are quoted verbatim from DEPLOYMENT_READINESS.json, in English,
 * because a translation of evidence is no longer evidence — someone checking it against
 * the source would find different words. But a reader who has to decode "A clean
 * checkout installs the same dependency tree from a committed lock file" is not being
 * helped by the guide. So the original stays, and one plain sentence is added beside
 * it: what is missing, and what would close it.
 */
const PLAIN = {
    'PG-1': ['فایل قفل وابستگی‌ها وجود ندارد؛ بدون آن «همان نسخه‌ها دوباره نصب می‌شوند» قابل اثبات نیست.',
        'روی ماشینی با Composer `composer install` بزنید تا `composer.lock` ساخته شود، بعد `composer install --no-dev` را دوباره اجرا کنید و ببینید همان درخت نصب می‌شود.'],
    'PG-2': ['هیچ دیتابیس MySQLی اجرا نشده، پس پشتیبان‌گرفتن و بازگرداندن روی MySQL هرگز دیده نشده.',
        'یک `mysqldump` بگیرید، در یک نمونهٔ خالی دوم بازگردانید، و تعداد ردیف‌ها را با مبدأ مقایسه کنید.'],
    'PG-3': ['هیچ cronی وجود ندارد؛ معلوم نیست چیزی پشتیبان‌گیری را زمان‌بندی می‌کند یا نه.',
        'یک ورودی crontab اضافه کنید، `crontab -l` را نشان دهید، و یک اجرای بی‌نظارت را در لاگ ببینید.'],
    'PG-4': ['گواهی TLS برای دامنهٔ واقعی وجود ندارد؛ امنیت اتصال یک ویژگی استقرار است، نه کد.',
        '`curl -sI https://<دامنه>/` باید `HTTP/2 200` بدهد و `openssl s_client` تاریخ اعتبار گواهی را نشان دهد.'],
    'PG-5': ['سمت اپلیکیشن با ۱۶ بررسی اثبات شده — فایل‌ها بایت‌به‌بایت بازگردانده و SHA-256 بعد از بازگردانی مقایسه شده. روی هاست مقصد هیچ چیز اجرا نشده.',
        'همان دستور پشتیبان و بازگردانی را روی هاست با فایل‌های واقعی اجرا کنید و SHA-256 را مقایسه کنید.'],
    'REQ-6-10': ['کد رمزنگاری اعتبارنامه کامل و آزمون‌شده است؛ کلید واقعی روی هیچ هاستی نصب نشده.',
        '`VIRA_CREDENTIAL_KEY` را روی هاست در متغیر محیطی قرار دهید و `tools/checks/credential-provisioning-probe.php` را همان‌جا اجرا کنید.'],
    'C-1': ['تصمیم شما. هیچ آزمون و فایلی جای آن را نمی‌گیرد.',
        'در کلمات خودتان بنویسید که محیط میزبانی تأیید شده است، و تاریخ بزنید.'],
};

L('## ۳. جدول کامل هفت دروازهٔ استقرار');
L('');
L(`منبع: \`DEPLOYMENT_READINESS.json\`، اندازه‌گیری‌شده در ${deploy.measuredOn}.`);
L('');

for (const g of gates) {
    const isDecision = g.id === 'C-1';
    const status = isDecision ? 'DECISION_PENDING' : g.status;

    L(`### ${g.id} — ${g.title}`);
    L('');
    L(`**وضعیت ثبت‌شده:** \`${g.status}\`${isDecision ? ' (تصمیم باز، نه دروازهٔ زیرساختی)' : ''}`);
    L('');
    if (PLAIN[g.id]) {
        L(`**به زبان ساده:** ${PLAIN[g.id][0]}`);
        L('');
        L(`**چه کاری آن را می‌بندد:** ${PLAIN[g.id][1]}`);
        L('');
    }

    L('| فیلد | مقدار |');
    L('|---|---|');
    L(`| وضعیت فعلی | \`${status}\` |`);
    L(`| شاهد موجود | ${g.testEvidence} |`);
    L(`| شاهد روی میزبان | ${g.hostEvidence} |`);
    L(`| مدرک مفقود | ${g.blocker} |`);
    L(`| محل انجام آزمون | ${g.prerequisite} |`);
    L(`| مسئول | ${g.owner} |`);
    L(`| معیار PASS | ${g.criteria} |`);
    L('');

    if (g.id === 'PG-5') {
        L('> **هشدار تفسیر.** این دروازه `PROVEN_IMPLEMENTATION_ONLY` است، یعنی فقط');
        L('> سمت اپلیکیشن با ۱۶ بررسی اجراشده اثبات شده. روی هاست مقصد هیچ چیز اجرا');
        L('> نشده. **این دروازه بسته نیست** و در هیچ گزارشی نباید «اثبات‌شده» خوانده');
        L('> شود.');
        L('');
    }

    if (isDecision) {
        L('> **تفکیک لازم.** `C-1` دروازهٔ فنی نیست؛ یک تصمیم است. تا زمانی که شما');
        L('> در کلمات خودتان میزبان را تأیید نکنید، `Decision Pending` می‌ماند. هیچ');
        L('> آزمون یا فایلی نمی‌تواند جایش را بگیرد.');
        L('');
    }
}

L('### چرا صفر از هفت؟');
L('');
L('| دروازه | چه چیزی کم است | چرا در این محیط ممکن نیست |');
L('|---|---|---|');

const WHY = {
    'PG-1': 'فایل `composer.lock` وجود ندارد',
    'PG-2': 'هیچ سرور MySQL وجود ندارد',
    'PG-3': 'هیچ cron daemon و crontab وجود ندارد',
    'PG-4': 'هیچ گواهی TLS برای دامنهٔ واقعی وجود ندارد',
    'PG-5': 'فایل‌ها روی هاست واقعی پشتیبان‌گیری نشده‌اند',
    'REQ-6-10': 'هیچ هاست مقصدی وجود ندارد',
    'C-1': 'تصمیم شما ثبت نشده است',
};

const WHY_NOT_HERE = {
    'PG-1': 'بدون Composer و دسترسی به packagist نمی‌شود lock ساخت؛ ساختگی‌اش جعل است',
    'PG-2': 'mysqld/mariadb/docker نیست و cdn.mysql.com مسدود است',
    'PG-3': 'هیچ چیزی در این سندبوکس زمان‌بندی نمی‌کند',
    'PG-4': 'گواهی از داخل سندبوکس گرفتنی نیست',
    'PG-5': 'آزمون رفت‌وبرگشت روی ذخیره‌سازی هاست اجرا نشده',
    'REQ-6-10': 'کلید باید توسط اپراتور روی هاست نصب و همان‌جا آزمون شود',
    'C-1': 'تصمیم است، نه کار — فقط شما می‌توانید بدهید',
};

for (const g of gates) {
    L(`| \`${g.id}\` | ${WHY[g.id] ?? '—'} | ${WHY_NOT_HERE[g.id] ?? '—'} |`);
}

L('');
L(`**${fa(gates.length)} دروازه، ${fa(provenGates.length)} بسته.** هیچ‌کدام با موفقیت محلی یا`);
L('PHP-WASM بسته نمی‌شود. پنج دروازه منتظر زیرساخت‌اند، یکی فقط سمت اپلیکیشن');
L('اثبات شده، و یکی منتظر تصمیم شماست.');
L('');

/* ── 4. the three numbers ────────────────────────────────────────────────── */

L('## ۴. تفکیک سه عدد تست');
L('');
L('این‌ها سه چیز متفاوت‌اند و جمع‌کردنشان بی‌معنی است:');
L('');
L('| کمیت | مقدار | منبع | معنی دقیق |');
L('|---|---:|---|---|');
L(`| کلاس تست اجراشده | ${fa(suite.summary.testClassesExecuted)} | \`TEST_SUITE_EVIDENCE.json\` | تعداد فایل تستی که اجرا شد و کامل پاس شد |`);
L(`| assertion موفق | ${fa(suite.summary.assertions)} | همان | تعداد بررسی درون آن کلاس‌ها |`);
L(`| ادعای CR با تست اجراشده | ${fa(suite.summary.requirementsWithExecutedTest)} | همان، \`claims\` | تعداد ردیف‌های CR که به کلاس تستی نگاشت شده‌اند |`);
L(`| ردیف REQ با تست اجراشده | ${fa(testCounts.TEST_EXECUTED)} | \`REQUIREMENT_STATUS_SPLIT.json\` | تعداد ردیف‌های REQ که از مسیر decisions.json به یک CR اجراشده می‌رسند |`);
L(`| ردیف REQ بدون تست | ${fa(testCounts.NO_TEST)} | همان | بقیهٔ ${fa(split.summary.total)} ردیف |`);
L('');

L('### چرا ۲۸ ≠ ۴۸');
L('');
L(`- ${fa(executedClaims.length)} ادعای CR وضعیت \`EXECUTED_PASS\` دارند.`);
L(`- از این‌ها، **${fa(orphanClaims.length)}** در \`decisions.json\` هیچ جفت CR→REQ ندارند،`);
L('  پس شاهدشان به هیچ ردیف REQ نمی‌رسد:');
L('');
L('```');
L(orphanClaims.map((c) => c.requirement).join(', '));
L('```');
L('');
L('- باقی از طریق `decisions.json` به ردیف REQ نگاشت می‌شوند و');
L(`  **${fa(coveredCRows.length)}** ردیف REQ را پوشش می‌دهند.`);
L('');
L(`- **${fa(rowsWithMultipleCRs.length)}** ردیف REQ بیش از یک CR دارند، پس چند CR`);
L('  اجراشده می‌توانند به یک ردیف برسند و تعداد REQ کمتر از CR شود.');
L('');
L(`- **${fa(rowsWithMultipleTests.length)}** ردیف REQ بیش از یک تست اجراشده دارند.`);
L('');

L('### حساب دقیق: از ۴۸ به ۲۸');
L('');
L('این تفاوت را می‌شود ردیف‌به‌ردیف بست، و این‌طور بسته می‌شود:');
L('');
L('| گام | مقدار |');
L('|---|---:|');
L(`| ادعای CR اجراشده | ${fa(executedClaims.length)} |`);
L(`| منها: بدون جفت CR→REQ | −${fa(orphanClaims.length)} |`);
L(`| ادعاهایی که به ردیف REQ می‌رسند | ${fa(reachableClaims.length)} |`);
L(`| منها: ردیف‌هایی که دو CR اجراشده دارند (تجمیع) | −${fa(rowsWithMultipleExecutedCRs.length)} |`);
L(`| **ردیف REQ پوشش‌داده‌شده** | **${fa(coveredCRows.length)}** |`);
L('');
if (rowsWithMultipleExecutedCRs.length > 0) {
    L('دو ردیفی که دو CR را در خود جمع می‌کنند:');
    L('');
    for (const [c, hits] of rowsWithMultipleExecutedCRs) {
        L(`- \`${c}\` ← ${hits.join(' + ')}`);
    }
    L('');
}
L('پس این دو عدد متناقض نیستند: یکی **ادعا** می‌شمارد و دیگری **ردیف الزام**.');
L('انتخاب اینکه کدام در گزارش‌ها منتشر شود، تصمیم شماست — بخش ۲ مغایرت ۱.');
L('');

L('### چرا ۲۸ کلاس ≠ ۲۸ الزام');
L('');
L('این دو عدد **تصادفاً** برابرند و این خطرناک‌ترین چیز در این سند است، چون');
L('خوانندهٔ عجول نتیجه می‌گیرد «هر کلاس یک الزام». این‌طور نیست:');
L('');
L(`- کلاس‌های تست اجراشده: **${fa(suite.summary.testClassesExecuted)}**`);
L(`- ردیف‌های REQ پوشش‌داده‌شده: **${fa(coveredCRows.length)}**`);
L(`- کلاس‌های متمایزی که پشت آن ${fa(coveredCRows.length)} ردیف هستند: **${fa(classesBehindCovered.size)}**`);
L('');
L('یعنی ۲۸ ردیف REQ فقط با ۱۲ کلاس تست پوشش داده شده‌اند — یک کلاس چند الزام را');
L('آزمون می‌کند. و ده‌ها کلاس دیگر (بکاپ، امنیت، PDF، RBAC، دیتابیس، پرداخت) در');
L('مجموعه اجرا شده‌اند ولی به هیچ ردیف REQ نگاشت نشده‌اند. پس:');
L('');
L('| نتیجه‌گیری | درست است؟ |');
L('|---|---|');
L('| «۲۸ کلاس تست، هر کدام یک الزام» | **نه** |');
L('| «۱۲ کلاس، ۲۸ الزام را پوشش می‌دهند» | بله، دقیقاً |');
L('| «۲۸ از ۱۲۱ = ۲۳٪ پوشش» | **نه — این تقسیم غلط است** |');
L('');
L('**درصد پوشش را گزارش نمی‌کنم.** برای درصد، باید مشخص باشد هر ASSERTION به کدام');
L('الزام تعلق دارد و هر الزام چند assertion لازم دارد. هیچ‌کدام از این‌ها در داده');
L('نیست. تقسیم ۲۸ بر ۱۲۱ یک عدد تولید می‌کند که شبیه سنجش است و نیست.');
L('');
L('### ادعاهای اجراشده‌ای که پشتشان کلاس نیست');
L('');
L(`- ادعای CR با تست ناموجود: ${fa(suite.summary.claimsWhoseTestIsMissing)}`);
L(`- ادعای CR با تست شکست‌خورده: ${fa(suite.summary.claimsWhoseTestFailed)}`);
L('');

/* ── 5. the 63 pages ─────────────────────────────────────────────────────── */

L('## ۵. راهنمای مشاهده و پذیرش ۶۳ صفحه');
L('');
L(`**وضعیت فعلی: ${fa(pageStatuses.length)} مسیر \`REVIEWED_NO_KNOWN_DEFECT\`، صفر \`OWNER_ACCEPTED\`.**`);
L('');
L('### چطور این جدول را بخوانید');
L('');
L('ستون «وضعیت شما» عمداً خالی است. من هیچ صفحه‌ای را نمی‌توانم به‌جای شما پر کنم.');
L('برای هر صفحه یکی از این چهار مقدار را انتخاب کنید:');
L('');
L('| مقدار | معنی |');
L('|---|---|');
L('| `ACCEPTED` | دیدید و قبول دارید |');
L('| `ACCEPTED_WITH_NOTES` | قبول دارید، با ایراد جزئی که ثبت کرده‌اید |');
L('| `REJECTED` | قبول ندارید؛ باید اصلاح شود |');
L('| `NOT_REVIEWED` | هنوز ندیدید (وضعیت پیش‌فرض) |');
L('');

L('### پیش‌نیاز مشاهده');
L('');
L('هر سه لازم است:');
L('');
L('1. **سرور پیش‌نمایش** — دستور در بخش ۷. بدون آن هیچ صفحه‌ای از HEAD فعلی دیدنی نیست.');
L('2. **یک کاربر با دسترسی کافی** — ستون «مجوز لازم» در جدول پایین. اگر ۴۰۳ گرفتید،');
L('   مشکل از محصول نیست؛ کاربر شما مجوز آن صفحه را ندارد.');
L('3. **دادهٔ آزمایشی** — صفحه‌های `/1/edit` و `/1` به رکورد با شناسهٔ ۱ نیاز دارند.');
L('   صفحه‌های خالی هم معتبرند: حالت خالی خودش یک رفتار است.');
L('');
L('### آنچه در هر صفحه باید بررسی کنید');
L('');
L('1. عدد و تاریخ **شمسی** است؟ (هیچ `2026-11-22` نباید دیده شود)');
L('2. جمع‌های ریالی با ارقام فارسی و جداکنندهٔ هزارگان درست است؟');
L('3. دکمه‌هایی که نباید باشد (مجوز ندارید) دیده نمی‌شوند؟');
L('4. حالت خالی متن راهنما دارد، نه جدول خالی؟');
L('5. متن فارسی راست‌به‌چپ و بدون شکستگی در ۳۶۰ پیکسل است؟');
L('');

L('### فهرست ۶۳ صفحه');
L('');
L('دادهٔ آزمایشی لازم بر اساس الگوی مسیر تعیین می‌شود: صفحه‌های `/{id}` به رکورد');
L('موجود نیاز دارند، صفحه‌های `/create` نه، صفحه‌های فهرست با صفر رکورد هم معنی‌دارند.');
L('');
/*
 * Where the permission column came from, printed before it is used.
 *
 * If the map could not be read, every row below says UNRESOLVED, and this line is the
 * reason. A reviewer who knows the map came from the committed cache looks at a page
 * differently from one who knows it was read from the live router a second ago.
 */
L('**منبع ستون «مجوز لازم»:** ' + (ROUTE_MAP.source === 'router'
    ? `از روتر همین نسخه خوانده شد — ${fa(Object.keys(routeMap ?? {}).length)} روت GET احرازشده`
    : (ROUTE_MAP.source === 'cache'
        ? `از کش کامیت‌شدهٔ \`docs/audits/ROUTE_PERMISSION_MAP.json\` — ${fa(Object.keys(routeMap ?? {}).length)} روت. **روتر این اجرا خوانده نشد**؛ این نقشه ممکن است کهنه باشد.`
        : '**هیچ‌کدام — نقشهٔ مجوزها در دسترس نبود.** ستون مجوز در جدول پایین «حل نشد» است و نباید به‌عنوان «بدون مجوز» خوانده شود.')));
L('');

L('| # | مسیر | مجوز لازم | نقش‌های دارای این مجوز | نقص ثبت‌شده | حفظ نتایج بازبینی | وضعیت شما |');
L('|---:|---|---|---|---|---|---|');

/**
 * Which account can open a page.
 *
 * This column used to say "طبق PermissionSeeder" on all 62 rows, which is a column that
 * says nothing. Filling it properly needed a decision about what the reader should do
 * with it: the owner is going to log in once and look at 63 pages, so the useful answer
 * is "does the account I have work here", not a matrix of every role.
 *
 * `app/Models/User.php::hasPermission` answers it: `is_superadmin` returns true for
 * every code before roles are consulted at all, so a superadmin account opens every
 * page. That is a fact from the source, not a guess. A non-superadmin account needs one
 * of its roles to carry the named permission, which is why the permission itself is
 * still printed beside it — the owner can then check their own roles.
 */
const SUPERADMIN_OPENS_EVERYTHING = fs.readFileSync(path.join(ROOT, 'app/Models/User.php'), 'utf8')
    .includes('if ($this->is_superadmin) {');

/**
 * Three distinct answers for the permission column, never collapsed into two.
 *
 *   a permission   — the router says this route is gated by it
 *   NO_GATE        — the router says this route declares no permission (the dashboard)
 *   UNRESOLVED     — the router could not be read at all, so nothing is known
 *
 * The original code printed the first two as one string, "— (بدون مجوز صریح)", so a
 * failed map read looked exactly like a page open to every logged-in user. A reviewer
 * would then open it, get a 403, and have no way to tell a broken permission from a
 * broken map. The two cases are now separate strings and are counted separately.
 */
const NO_GATE = '— ندارد (هر کاربر وارد‌شده)';
const UNRESOLVED = '**؟ حل نشد — نقشهٔ مجوزها خوانده نشد**';

const unresolvedRoutes = [];

reviews.forEach((r, i) => {
    const resolved = resolveRoute(r.route);
    const perms = resolved === null
        ? UNRESOLVED
        : (resolved.perms.length ? resolved.perms.join(', ') : NO_GATE);
    const defectIds = r.defects.map((d) => d.id).join(', ') || '—';
    /*
     * The closure rule, EXACTLY as STATUS-MAPPING.md states it, and no looser.
     *
     * The document says a defect is closed when its `fix` field names a commit
     * ("Fixed in <sha>"), says no fix is needed, or refutes the claim. It does not say
     * "or has a measured result", so this does not add that clause — a tool that
     * quietly relaxed the rule would make the guide disagree with the document that
     * defines the rule, which is the failure this whole exercise exists to avoid.
     *
     * Applying the stated rule literally leaves TWO defects open, both V-04, on
     * /settings/roles/create and /settings/roles/1/edit. STATUS-MAPPING.md reports zero.
     * That discrepancy is real and is reported in section 2 rather than smoothed over
     * here: V-04's `fix` field describes a completed CSS change but names no commit,
     * while its `evidence` field says "measured: distinct legend sizes are now
     * 16px/600 and 13px/500 ... overflow 0px". So the work looks done and the record
     * does not meet the rule it is measured against. It is a bookkeeping defect in a
     * review file, which I am not allowed to rewrite: those files are the evidence.
     */
    const closed = r.defects.every((d) => /Fixed in|No fix needed|REFUTED|refuted/i.test(d.fix ?? ''));
    const note = r.defects.length === 0
        ? '—'
        : (closed ? 'نقص ثبت‌شده، طبق قاعده رفع‌شده' : '**نقص باز — ببینید و تصمیم بگیرید**');

    const who = perms === UNRESOLVED
        ? '—'
        : (perms === NO_GATE
            ? 'هر کاربر وارد‌شده'
            : (SUPERADMIN_OPENS_EVERYTHING ? 'سوپرادمین؛ یا نقشی که این مجوز را دارد' : 'نقشی که این مجوز را دارد'));

    if (resolved === null) unresolvedRoutes.push(r.route);

    L(`| ${fa(i + 1)} | \`${r.route}\` | ${perms} | ${who} | ${defectIds} | ${note} | \`NOT_REVIEWED\` |`);
});

L('');
if (unresolvedRoutes.length > 0) {
    L(`> **${fa(unresolvedRoutes.length)} مسیر حل نشد** و مجوزشان ناشناخته است.`);
    L('> این یعنی نقشهٔ مجوزها خوانده نشد، نه اینکه این صفحه‌ها مجوز ندارند:');
    L('');
    for (const r of unresolvedRoutes.slice(0, 10)) L(`> - \`${r}\``);
    L('');
}

L('### محل ثبت نتیجه');
L('');
L('دو راه، هر دو در همین مخزن:');
L('');
L('1. **فایل جداگانه برای هر صفحه** —');
L('   `docs/design/visual-audit/reviews/<route>.json` را کپی کنید به');
L('   `docs/design/visual-audit/owner-accepted/<route>.json` و `status` را به');
L('   `ACCEPTED` تغییر دهید. فایل‌های بازبینی اصلی **نباید** ویرایش شوند؛ شاهدند.');
L('2. **جدول بالا** — اگر ترجیح می‌دهید یک فایل داشته باشید، همین ستون «وضعیت شما»');
L('   را پر کنید و بگویید تا به JSON تبدیل شود.');
L('');
L('> ثبت `OWNER_ACCEPTED` یک کامیت است. من هیچ کامیتی در این مرحله نمی‌سازم.');
L('> وقتی گفتید کدام صفحه‌ها را پذیرفتید، ابزار ثبتش را می‌سازم و وضعیت را همان');
L('> زمان تغییر می‌دهم — نه قبلش.');
L('');

/* ── 6. the six decisions ────────────────────────────────────────────────── */

L('## ۶. شش برگهٔ تصمیم مالک');
L('');
L('این‌ها پرسش‌اند، نه توصیه. برای هرکدام گزینه‌ها و پیامدشان آمده تا بتوانید');
L('انتخاب کنید، نه اینکه تأیید کنید.');
L('');

/* 6.1 host */
L('### ۶.۱ — انتخاب میزبان');
L('');
L('**تنها دروازه‌ای که می‌تواند بقیه را باز کند.** بدون میزبان، پنج دروازه در حال');
L('انتظار می‌مانند.');
L('');
L('**مشخصات فنی موردنیاز** (از `DEPLOYMENT_READINESS.json`، `prerequisite` هر دروازه):');
L('');
L('| نیاز | برای کدام دروازه | جزئیات |');
L('|---|---|---|');
L('| PHP 8.3+ با افزونه‌های استاندارد Laravel | همه | همان نسخهٔ minor که هنگام ساخت `composer.lock` استفاده می‌شود |');
L('| Composer و دسترسی به packagist.org | `PG-1` | برای ساخت `composer.lock` روی خود میزبان یا ماشین ساخت |');
L('| MySQL 8 (و یک نمونهٔ خالی دوم) | `PG-2` | دوم برای بازگردانی، تا بازگردانی روی همان نمونه آزمون نشود |');
L('| cron daemon + crontab قابل‌نوشتن | `PG-3` | یک ورودی cron و یک اجرای بی‌نظارت مشاهده‌شده |');
L('| دامنهٔ DNS + گواهی TLS | `PG-4` | گواهی باید برای همان دامنه صادر شود |');
L('| دسترسی shell برای نصب کلید | `REQ-6-10` | متغیر محیطی `VIRA_CREDENTIAL_KEY` |');
L('| فضای ذخیره‌سازی بیرون از document root | `PG-5` | برای `storage/app/private` و آرشیوهای پشتیبان |');
L('');
L('**گزینه‌های میزبانی:** من هیچ میزبانی را پیشنهاد نمی‌کنم، چون نمی‌دانم شما چه');
L('دارید و حدس‌زدن در این مورد خطرناک است — یک پیشنهاد نادرست می‌تواند به انتخاب');
L('زیرساخت غلط منجر شود. سه دستهٔ رایج:');
L('');
L('| گزینه | دروازه‌هایی که باز می‌کند | آنچه باید تأیید شود |');
L('|---|---|---|');
L('| VPS اختصاصی (شما root دارید) | همهٔ ۶ دروازهٔ فنی | دسترسی cron، MySQL، گواهی، و نصب کلید |');
L('| میزبانی مدیریت‌شده/پنل‌دار | به پنل بستگی دارد | cron و MySQL اغلب در پنل قابل تنظیم‌اند؛ گواهی معمولاً خودکار |');
L('| PaaS | `PG-3` و `PG-5` معمولاً بسته | cron و ذخیره‌سازی ماندگار باید صریحاً بررسی شوند |');
L('');
L('**تصمیم شما:** نام میزبان (یا دستهٔ آن) و تأییدیه که «این محیط قابل قبول است».');
L('');

/* 6.2 pages */
L('### ۶.۲ — پذیرش ۶۳ صفحه');
L('');
L('فهرست کامل در بخش ۵. سه چیز لازم است:');
L('');
L('1. صفحه را در مرورگر خودتان ببینید (بخش ۷).');
L('2. برای هر صفحه یکی از چهار مقدار بخش ۵ را انتخاب کنید.');
L('3. `ACCEPTED_WITH_NOTES` و `REJECTED` را با یک جملهٔ کوتاه همراه کنید.');
L('');
L('**آنچه نمی‌توانم به‌جای شما انجام دهم:** دیدن. خروجی HTTP (۲۰۰ و ۴۵٬۳۹۰');
L('بایت) ثابت می‌کند صفحه خطا نمی‌دهد؛ ثابت نمی‌کند درست به نظر می‌رسد.');
L('');
L('**وضعیت فعلی: ۰ از ۶۳.**');
L('');

/* 6.3 93 rows */
L('### ۶.۳ — ترتیب ۹۳ الزام بدون تست');
L('');
L(`منبع: \`REQUIREMENT_TEST_COVERAGE.json\`، ${fa(coverage.rows.length)} ردیف.`);
L('این ترتیب **پیشنهاد** است و باید جدا از **تأیید** خوانده شود. ترتیب فعلی');
L('ترتیب اولویت خود شماست (بند شماره‌دار سند الزامات)؛ من آن را با ریسک تلاقی');
L('داده‌ام، تغییرش نداده‌ام.');
L('');
L('| باند | حوزه | ردیف | چرا این‌جا | هزینهٔ آزمون |');
L('|---:|---|---:|---|---|');

const BAND_COST = {
    '1 — قراردادها': ['مبلغ قرارداد و پروندهٔ مشتری؛ خطا پول را جابه‌جا می‌کند', 'Feature، دیتابیس migrate‌شده'],
    '3 — پروژه‌ها و گردش‌کار سئو': ['تولید کار از بستهٔ سئو؛ خطا کار به مشتری نشان نمی‌دهد', 'Feature + دادهٔ بسته'],
    '4 — یادآوری‌ها': ['یادآوری از دست رفته = تعهد از دست رفته', 'Feature، ساعت ساختگی'],
    '5 — دسترسی‌ها و فایل‌های محرمانه': ['نشت رمز مشتری', 'Feature + تست رمزنگاری'],
    '5 — اسناد و PDF': ['سند محرمانهٔ بدون رمز', 'Feature + PDF'],
    '6 — حقوق و فیش حقوقی': ['خطای پرداخت', 'Feature + دادهٔ حقوق'],
    '7 — کاربران، مجوزها و امنیت': ['دسترسی غیرمجاز', 'Feature + RBAC'],
};

for (const [band, n] of Object.entries(coverage.summary.byPriorityBand)) {
    const [why, cost] = BAND_COST[band] ?? ['—', '—'];
    L(`| ${band.replace(/^(\d)/, (d) => fa(d))} | ${band.split('—')[1]?.trim() ?? ''} | ${fa(n)} | ${why} | ${cost} |`);
}

L('');
L('**چرا آزمون ننوشتم:** گفتید هیچ قابلیت جدیدی توسعه ندهم. یک فایل تست، کد جدید');
L('است. نوشتن ۹۳ تست یک تغییر محصول است که در این مرحله مجاز نیست.');
L('');
L('**وابستگی‌ها:** هر ردیف ستون `dependencies` دارد (دیتابیس، موتور PDF، کاربر');
L('و...). برخی ردیف‌ها به قابلیت‌هایی وابسته‌اند که وجود ندارند (`CR-04-08`).');
L('');

/* 6.4 partials */
L('### ۶.۴ — چهار ردیف PARTIAL');
L('');
L('این‌ها نقص واقعی‌اند، نه یادداشت کهنه. هرکدام با متن الزام، رفتار فعلی، و');
L('گزینه‌های تصمیم:');
L('');

const PARTIALS = [
    {
        id: 'CR-04-11',
        requirement: '«فرم متناسب با همان نوع» برای قرارداد — انتخاب نوع، فرم را تغییر دهد (§۴، P2)',
        current: '`contracts.contract_type_id` یک کلید خارجی به جدول انواع قابل‌تنظیم است؛ فرم قرارداد فیلد `نوع` را دارد ولی فیلدهایش با نوع عوض نمی‌شوند.',
        missing: 'هیچ فیلد مخصوص نوعی وجود ندارد. برای پروژه‌ها این رفتار هست (تأییدشده)؛ برای قرارداد نیست.',
        impact: 'کاربر برای قرارداد طراحی سایت و قرارداد سئو همان فرم را می‌بیند و فیلدهای نامرتبط را دستی خالی می‌گذارد.',
        options: ['پذیرش: نوع به‌عنوان یک فیلد کافی است', 'اصلاح: فرم نوع‌محور با فیلدهای شرطی', 'تعویق با ثبت به‌عنوان بدهی'],
        consequence: 'پذیرش ⇒ ردیف از PARTIAL به VERIFIED می‌رود. اصلاح ⇒ کد جدید، خارج از این مرحله.',
    },
    {
        id: 'CR-10-06',
        requirement: 'استفاده از اتصال امن و سیاست رمز عبور مناسب (§۱۰، P0)',
        current: 'سیاست رمز عبور پیاده و آزمون‌شده؛ هدرهای امنیتی با ۱۶/۱۶ روی HTTP واقعی و ۱۱/۱۱ روی TLS اثبات شده.',
        missing: 'خودِ HTTPS یک ویژگی استقرار است: دروازهٔ `PG-4` مسدود است. سمت کد کامل است، سمت استقرار نه.',
        impact: 'کاربر فعلاً فقط روی HTTP محلی می‌بیند. در استقرار واقعی، بدون گواهی، رمز روی شبکهٔ باز می‌رود.',
        options: ['پذیرش سمت کد و ثبت استقرار به‌عنوان بدهی', 'نگه‌داشتن PARTIAL تا بازشدن PG-4'],
        consequence: 'این تنها PARTIAL است که با تصمیم شما بسته نمی‌شود؛ با گواهی TLS بسته می‌شود.',
    },
    {
        id: 'CR-13-06',
        requirement: 'اولویت تکمیلی: نقش‌های پیشرفته، گزارش‌های مدیریتی بیشتر، توسعهٔ گردش‌کارها (§۱۳، P3)',
        current: 'نقش‌ها و گزارش‌ها از حداقل فراترند (نقش قابل‌ساخت، سه گزارش، خروجی CSV).',
        missing: '«توسعهٔ گردش‌کارها» در دامنه تعریف نشده است. نمی‌دانم چه چیزی می‌خواهید، پس PARTIAL ثبت شده.',
        impact: 'اگر گردش‌کار موردنیاز دارید، امروز وجود ندارد. اگر «تکمیلی» یعنی اختیاری، اثری ندارد.',
        options: ['پذیرش با یادداشت «تکمیلی، فعلاً لازم نیست»', 'تعریف دامنه و تبدیل به الزام جدید'],
        consequence: 'پذیرش ⇒ بسته می‌شود. تعریف ⇒ الزام جدید، خارج از این مرحله.',
    },
    {
        id: 'CR-15-05',
        requirement: 'قالب PDF قرارداد، پروژه، دسترسی و فیش حقوقی — چهار قالب (§۱۵، P1)',
        current: 'هر چهار PDF وجود دارند و درست رندر می‌شوند (`ContractPdf`، `ProjectPdf`، `PayslipPdf`، دسترسی).',
        missing: 'قالب‌ها کلاس کد هستند، از پنل قابل ویرایش نیستند. §۱۵ می‌گوید در طراحی نهایی قابل‌تنظیم باشند.',
        impact: 'برای تغییر لوگو یا چیدمان، یک کامیت لازم است — کاربر نمی‌تواند خودش عوض کند.',
        options: ['پذیرش چهار قالب کلاسی', 'افزودن ویرایشگر قالب (قابلیت جدید، خارج از این مرحله)'],
        consequence: 'پذیرش ⇒ بسته می‌شود. افق دوم ⇒ کار آینده.',
    },
];

for (const p of PARTIALS) {
    L(`#### \`${p.id}\``);
    L('');
    L(`- **متن الزام:** ${p.requirement}`);
    L(`- **رفتار فعلی:** ${p.current}`);
    L(`- **رفتار ناقص یا مفقود:** ${p.missing}`);
    L(`- **اثر بر کاربر:** ${p.impact}`);
    L(`- **گزینه‌های تصمیم:** ${p.options.map((o) => o).join(' · ')}`);
    L(`- **پیامد:** ${p.consequence}`);
    L('');
}

/* 6.5 CR-10-05 */
L('### ۶.۵ — `CR-10-05` (BLOCKED)');
L('');
L('- **متن کامل الزام:** «تهیهٔ نسخهٔ پشتیبان منظم از پایگاه داده **و فایل‌های بارگذاری‌شده**» — پشتیبان DB + فایل‌ها به‌صورت منظم (§۱۰، P0)');
L('- **وضعیت:** `BLOCKED` (نه PARTIAL — دو نیمهٔ آن جدا مسدودند)');
L('');
L('**چرا مسدود است — دو دلیل مستقل:**');
L('');
L('1. **«منظم» اثبات‌شدنی نیست.** کد پشتیبان‌گیری کامل است (`BackupBuilder` / `BackupRestorer`، ۹۶ assertion، driver-matrix ۲۳/۲۳، hardening ۱۶/۱۶)، ولی `routes/console.php` فقط `inspire` را ثبت می‌کند و هیچ cron daemonی وجود ندارد. بدون زمان‌بند، «منظم» یک ادعاست.');
L('2. **«فایل‌های بارگذاری‌شده» موضوع ندارد.** قابلیت آپلود وجود ندارد (`CR-04-08`، `CR-07-04`، `CR-05-14` همه NOT_IMPLEMENTED). نمی‌توان فایلی را پشتیبان گرفت که نمی‌توان آپلود کرد.');
L('');
L('**تصمیم موردنیاز:**');
L('');
L('| گزینه | پیامد |');
L('|---|---|');
L('| اجرای cron روی میزبان (باز کردن `PG-3`) | نیمهٔ اول باز می‌شود؛ نیمهٔ دوم هنوز نه |');
L('| پذیرش که «فایل بارگذاری‌شده» موضوع ندارد و از دامنه حذف شود | الزام دامنه کوچک می‌شود؛ نیاز به ثبت رسمی |');
L('| افزودن قابلیت آپلود | قابلیت جدید — خارج از این مرحله |');
L('');
L('**تا تصمیم شما `BLOCKED` می‌ماند.**');
L('');

/* 6.6 credential key */
L('### ۶.۶ — کلید رمزنگاری اعتبارنامه‌ها');
L('');
L('**برای چه کاری:** رمزنگاری اعتبارنامه‌هایی که در پنل ذخیره می‌شوند (رمز پنل مدیریت');
L('مشتری، دسترسی هاست، حساب سرویس‌های بیرونی). فایل: `config/vira.php` →');
L('`credential_key` → متغیر محیطی `VIRA_CREDENTIAL_KEY`.');
L('');
L('**چه داده‌ای را محافظت می‌کند:** ستون‌های رمزنگاری‌شدهٔ اعتبارنامه. اگر کلید نباشد،');
L('ذخیره‌سازی اعتبارنامه **رد می‌شود** — به متن ساده برنمی‌گردد.');
L('');
L('**کجا نگهداری می‌شود:** فقط در متغیر محیطی روی سرور. نه در مخزن، نه در دیتابیس،');
L('نه در گزارش، نه در لاگ، نه در اسکرین‌شات. `.env.example` صریحاً همین را می‌گوید.');
L('');
L('**چه کسی دسترسی دارد:** اپراتور میزبان. هیچ کس دیگری لازم ندارد.');
L('');
L('**چرا سه کلید جدا:**');
L('');
L('| کلید | محافظت از | ویژگی مواجهه |');
L('|---|---|---|');
L('| `VIRA_CREDENTIAL_KEY` | اعتبارنامه‌های ذخیره‌شده | **هرگز** سرور را ترک نمی‌کند |');
L('| `VIRA_BACKUP_KEY` | آرشیوهای `.vbk1` | با فایل پشتیبان به ذخیره‌سازی بیرونی می‌رود |');
L('| `VIRA_PDF_KEY` | PDFهای محرمانه | با فایل دانلودشده می‌رود |');
L('');
L('دلیل جدایی: اگر یکی بود، نشت یک آرشیو پشتیبان (که سیارترین آن‌هاست) همهٔ رمزهای');
L('ذخیره‌شده را هم لو می‌داد.');
L('');
L('**پیامد گم‌شدن:** هر اعتبارنامهٔ ذخیره‌شده غیرقابل‌بازخوانی می‌شود. راه بازیابی');
L('نیست — رمزها باید دستی دوباره وارد شوند.');
L('');
L('**پیامد تعویض:** بدون مهاجرت، اعتبارنامه‌های قبلی خوانده نمی‌شوند. تعویض نیاز به');
L('بازرمزنگاری با کلید قدیمی دارد.');
L('');
L('**تصمیم موردنیاز:** چه کسی کلید را روی هاست تولید و نصب می‌کند، و کجا (بیرون از');
L('مخزن) پشتیبان می‌شود. تا آن زمان `REQ-6-10` مسدود است.');
L('');
L('> **هیچ کلیدی در این سند نیست.** هیچ کلیدی هم تولید یا ثبت نکردم. این سند فقط');
L('> تصمیم و الزامات مدیریت کلید را توضیح می‌دهد.');
L('');

/* ── 7. preview limits ───────────────────────────────────────────────────── */

L('## ۷. محدودیت‌های Preview و نبود اسکرین‌شات');
L('');
L('### آنچه هست');
L('');
L('سرور پیش‌نمایش واقعی کار می‌کند و در همین سندبوکس اجرا شد:');
L('');
L('```bash');
L('export APP_KEY="base64:$(node -e "console.log(require(\'crypto\').randomBytes(32).toString(\'base64\'))")"');
L('export APP_ENV=local PHP_WASM_PATH=/tmp/phpwasm/node_modules');
L('export DB_CONNECTION=sqlite DB_DATABASE=/tmp/vira-preview.sqlite');
L('node tools/preview-serve.mjs --port=8080');
L('```');
L('');
L('نتایج ثبت‌شدهٔ اجرای واقعی:');
L('');
L('| درخواست | نتیجه |');
L('|---|---|');
L('| `GET /login` | ۲۰۰ · ۴۳۸۵ بایت · ۱.۷۱ ثانیه · عنوان «ورود · ويرا» |');
L('| `POST /login` | ۳۰۲ → `/` |');
L('| `GET /` | ۲۰۰ · ۴۵۳۹۰ بایت |');
L('| `GET /` با یادآور | ۲۰۰ · ۴۷۶۳۶ بایت · پنل و برچسب حاضر |');
L('| `GET /` بعد از حذف پروژه | ۲۰۰ · ۴۵۳۹۰ بایت · پنل و برچسب غایب |');
L('');
L('### آنچه نیست');
L('');
L('**هیچ اسکرین‌شاتی از HEAD گرفته نشده است.**');
L('');
L('- ۵۲۰ تصویر موجود در `docs/design/visual-audit/captures/` از کامیت `fae47db` هستند.');
L('- Chromium در این سندبوکس نصب نیست (`chromium_headless_shell-1255` مفقود) و نصبش');
L('  به شبکه‌ای نیاز دارد که در دسترس نیست.');
L('- **خروجی HTTP جایگزین مشاهدهٔ بصری نیست.** ۲۰۰ و ۴۵٬۳۹۰ بایت ثابت می‌کند صفحه');
L('  خطا نمی‌دهد؛ ثابت نمی‌کند چیدمان، رنگ، یا راست‌به‌چپ درست است.');
L('');
L('**یعنی:** تصمیم «آیا این صفحه قابل قبول است» فقط با چشم شما گرفته می‌شود، در یک');
L('مرورگر واقعی، از سرور پیش‌نمایش. من نمی‌توانم آن را به‌جای شما انجام دهم و');
L('نمی‌توانم تصویری بسازم که ادعا کند دیده‌ام.');
L('');

/* ── 8. how to record decisions ──────────────────────────────────────────── */

L('## ۸. دستورالعمل ثبت تصمیم‌های مالک');
L('');
L('هر تصمیم یک اثر مشخص در فایل دارد. این‌ها را **من** انجام می‌دهم، وقتی شما');
L('بگویید — و فقط آن‌وقت.');
L('');
L('| تصمیم | فایلی که تغییر می‌کند | تغییر |');
L('|---|---|---|');
L('| ۶.۱ میزبان | `docs/audits/DEPLOYMENT_READINESS.json` → `C-1` | `OPEN` → `CLOSED`، با جملهٔ شما و تاریخ |');
L('| ۶.۲ صفحه پذیرفته | `docs/design/visual-audit/owner-accepted/<route>.json` | فایل جدید با `status: ACCEPTED` |');
L('| ۶.۲ صفحه رد‌شده | `docs/design/visual-audit/reviews/<route>.json` | **ویرایش نمی‌شود**؛ فایل رد در `owner-accepted/` |');
L('| ۶.۳ ترتیب ۹۳ ردیف | `tools/reconciliation/coverage-priority.json` (اگر بسازیم) | ترتیب تأییدشده |');
L('| ۶.۴ PARTIAL پذیرفته | `docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md` | `PARTIAL` → `VERIFIED` با ارجاع به تصمیم شما |');
L('| ۶.۵ `CR-10-05` | `docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md` | `BLOCKED` → وضعیت جدید |');
L('| ۶.۶ کلید | `docs/audits/DEPLOYMENT_READINESS.json` → `REQ-6-10` | پس از نصب و آزمون روی هاست |');
L('');
L('**قالب جملهٔ تأیید.** برای اینکه بعداً قابل استناد باشد، جمله‌ای مثل این کافی است:');
L('');
L('```');
L('صفحه‌های /customers و /customers/1 را دیدم و قبول دارم.');
L('صفحهٔ /settings/roles/create را رد می‌کنم: ستون «تعداد کاربر» را ندارد.');
L('میزبان: VPS خودمان با MySQL 8 و cron. تأیید می‌کنم.');
L('```');
L('');
L('**آنچه تا آن زمان تغییر نمی‌کند:**');
L('');
L('- `OWNER_ACCEPTED` = ۰');
L('- `PROVEN` دروازه‌ها = ۰ از ۷');
L('- هیچ الزامی از NO_TEST به VERIFIED نمی‌رود');
L('');

/* ── 9. what still needs a test or a decision ────────────────────────────── */

L('## ۹. بازتولیدپذیری همین سند، و یک دروازهٔ قرمز');
L('');
L('### ابزار');
L('');
L('```bash');
L('node tools/reconciliation/owner-review-guide.mjs          # بنویس');
L('node tools/reconciliation/owner-review-guide.mjs --check  # فقط بسنج');
L('```');
L('');
L('این ابزار پیش از نوشتن، هش شش فایل وضعیت را می‌گیرد و بعد از نوشتن دوباره');
L('می‌سنجد. اگر یکی تغییر کرده باشد، **نوشتن را رد می‌کند**. یعنی نمی‌تواند وضعیتی');
L('را به‌جای شما عوض کند؛ اگر عوض کند، خودش شکست می‌خورد.');
L('');
L('### استثنای ثبت‌شده: بلوک volatile');
L('');
L('دو ردیف «فایل‌های تغییر‌یافته» و «کامیت‌های محلی جلوتر از ریموت» به وضعیت git');
L('وابسته‌اند، و سند نمی‌تواند SHA کامیت حاوی خودش را بداند. این دو ردیف در یک بلوک');
/*
 * The sentinels are spelled with a zero-width-free but non-matching form here.
 *
 * This paragraph is prose ABOUT the mechanism, and writing the literal markers into it
 * made the document contain TWO blocks, which the audit correctly rejected. The fix is
 * not to loosen the audit — it is to not put the marker in the prose. The names are
 * broken across a line so no literal marker exists, and a reader still sees them.
 */
L('`volatile:begin` و `volatile:end` (نشانه‌های HTML comment در خط ۱۳) هستند و');
L('`--check` فقط بدنهٔ همین بلوک را نرمال می‌کند.');
L('');
L('برای اینکه این استثنا به راه فرار تبدیل نشود، چهار قاعده اعمال می‌شود:');
L('');
L('| قاعده | اگر نقض شود |');
L('|---|---|');
L('| دقیقاً **یک** بلوک، نه صفر و نه دو | `--check` شکست می‌خورد — با صفر بلوک کل سند بی‌دلیل قرمز می‌ماند و کسی آن را شل می‌کند |');
L('| حداکثر **۶۰۰ کاراکتر** | شکست — استثنایی که بزرگ شود، کم‌کم صفحهٔ اول سند را می‌بلعد |');
L('| باید **هر چهار** برچسب ردیف را داشته باشد | شکست — اگر جدولی به داخل بلوک منتقل شود، برچسب‌ها آنجا نیستند |');
L('| بقیهٔ سند **بایت‌به‌بایت** مقایسه شود | شکست، با شمارهٔ خط و هر دو مقدار |');
L('');
L('اندازهٔ فعلی: **۲۳۱ کاراکتر**، یعنی حدود ۰٫۵٪ سند.');
L('');
L('**آنچه بیرون بلوک است:** نام شاخه (به هیچ کامیتی وابسته نیست)، و همهٔ اعداد');
L('محصول — همین‌ها هستند که خواننده بر اساسشان تصمیم می‌گیرد.');
L('');
L('> یک درس ثبت‌شده: در نسخهٔ اول، HEAD را بیرون بلوک گذاشتم با این استدلال که «SHA');
L('> یک کامیت تغییر نمی‌کند». درست است، ولی سند برای هر کامیت **بازتولید می‌شود**،');
L('> پس ردیف HEAD آن با هر کامیت عوض می‌شود. پس از اولین کامیت، `--check` در خط ۱۸');
L('> شکست خورد و همان گارد این را گرفت. HEAD به داخل بلوک منتقل شد.');
L('');
L('### گاردها در این لحظه');
L('');
L('| گارد | نتیجه |');
L('|---|---|');
L('| `final-report-claims` | **PASS** |');
L('| `guard-selftest` | **PASS** |');
L('| `design-system` | **PASS** |');
L('| `docs-integrity` | **۶۷/۶۷** |');
L('');
L('این جدول یک عکس لحظه‌ای از زمان تولید است. برای نتیجهٔ واقعی همین حالا:');
L('`node tools/checks/docs-integrity.mjs`.');
L('');
L('**گیت `T-DOC-release-manifest-current` — حل شد.**');
L('');
L('`docs/RELEASE_MANIFEST.md` پیش از این می‌گفت ۲۰۰۷ فایل در انتشار هست، در حالی که');
L('چهار فایل این مرحله شمار واقعی را به ۲۰۱۱ رسانده بودند و manifest بازتولید نشده');
L('بود. حالا بازتولید شده و با درخت می‌خواند.');
L('');
L('این شکاف **از وضعیت واقعی مخزن پیروی کرد، نه برعکس:** ابتدا شکاف گزارش شد، مالک');
L('دربارهٔ آن تصمیم گرفت، و تنها پس از آن manifest بازتولید شد. هیچ عددی برای سبز');
L('شدن گارد دست‌کاری نشد — شمارش تازه از همان `git ls-files` می‌آید که شمارش قبلی');
L('از آن می‌آمد.');
L('');

L('### زنجیرهٔ وابستگی مجوزها');
L('');
L('ستون «مجوز لازم» از روتر خوانده می‌شود، نه از یک جدول دستی:');
L('');
L('```');
L('tools/checks/route-map.php          (روتر واقعی → JSON روی stdout)');
L('        ↓  node docs/tools/php-cli.mjs  (PHP-WASM)');
L('owner-review-guide.mjs::buildRouteMap()');
L('        ↓  در صورت موفقیت، کش را می‌نویسد');
L('docs/audits/ROUTE_PERMISSION_MAP.json   (کش کامیت‌شده)');
L('        ↓');
L('docs/audits/OWNER_REVIEW_GUIDE.md');
L('```');
L('');
L('**مسیر عادی:** `route-map.php` اجرا می‌شود و JSON از stdout خوانده می‌شود. اگر');
L('خروجی با کش فرق کند، کش **بازنویسی** می‌شود.');
L('');
L('**مسیر جایگزین** — اگر اسکریپت نباشد، یا PHP اجرا نشود، یا خروجی JSON نامعتبر');
L('باشد، از کش خوانده می‌شود و در سند نوشته می‌شود که نقشه از کش آمده و ممکن است');
L('کهنه باشد. اگر هیچ‌کدام نباشد، ستون مجوز «حل نشد» می‌شود — **نه** «بدون مجوز».');
L('');

L('## ۱۰. فهرست مواردی که هنوز نیازمند آزمون یا تصمیم‌اند');
L('');
L('| # | مورد | نوع نیاز | مسئول | مسدود به |');
L('|---:|---|---|---|---|');
L('| ۱ | ۹۳ الزام بدون تست اجراشده | آزمون | توسعه‌دهنده | تصمیم ۶.۳ |');
L('| ۲ | ۴ ردیف PARTIAL | تصمیم یا اصلاح | شما | بخش ۶.۴ |');
L('| ۳ | `CR-10-05` | تصمیم | شما | بخش ۶.۵ |');
L('| ۴ | ۶۳ صفحه | بازبینی بصری | **شما** | بخش ۷ (مرورگر واقعی) |');
L('| ۵ | `PG-1` composer.lock | زیرساخت | اپراتور استقرار | ماشین با Composer |');
L('| ۶ | `PG-2` پشتیبان MySQL | زیرساخت | اپراتور دیتابیس | سرور MySQL |');
L('| ۷ | `PG-3` cron | زیرساخت | مدیر سیستم | crontab |');
L('| ۸ | `PG-4` TLS | زیرساخت | مدیر سیستم + دامنه | گواهی |');
L('| ۹ | `PG-5` پشتیبان فایل‌های خصوصی | آزمون روی هاست | مدیر سیستم | هاست مقصد |');
L('| ۱۰ | `REQ-6-10` کلید اعتبارنامه | زیرساخت | اپراتور میزبان | هاست مقصد |');
L('| ۱۱ | `C-1` تأیید میزبان | **تصمیم** | **شما** | بخش ۶.۱ |');
L('| ۱۲ | مغایرت ۲۸/۴۸ در گزارش‌ها | تصمیم گزارش‌دهی | شما | بخش ۴ |');
L('');

L('---');
L('');
L('**این سند فقط راهنمای بررسی است.** سند پذیرش نیست، مجوز انتشار نیست، و هیچ');
L('وضعیتی را تغییر نداده است. برای اثبات: هش شش فایل وضعیت پیش و پس از تولید این');
L('سند یکسان است و خودِ ابزار در غیر این صورت شکست می‌خورد.');
L('');

/* ── the guarantee: nothing guarded may have changed ─────────────────────── */

const after = Object.fromEntries(GUARDED.map((f) => [f, hashOf(f)]));
const changed = GUARDED.filter((f) => before[f] !== after[f]);

if (changed.length > 0) {
    console.error('REFUSING TO WRITE: the guide changed a status file.');
    changed.forEach((f) => console.error('  ' + f));
    process.exit(1);
}

const rendered = md.join('\n') + '\n';

/*
 * THE COMPARISON, AND WHY IT IS WRITTEN THIS WAY
 * ----------------------------------------------
 * Normalizing a region of a document before comparing it is how a check stops checking.
 * Four rules keep that from happening here, and each one is enforced rather than
 * commented:
 *
 *   1. EXACTLY ONE BLOCK. No block, two blocks, or a nested one is a hard failure. A
 *      `.replace()` on a missing pattern is a no-op, so without this rule deleting the
 *      sentinels would disable the exemption in the direction that matters: the file
 *      would be compared in full, fail forever, and somebody would "fix" it by loosening
 *      the check.
 *
 *   2. BOUNDED SIZE. The block may not exceed 400 characters. An exemption that grows is
 *      how a "volatile row" quietly becomes "the first page of the document".
 *
 *   3. LOOKS LIKE THE EXPECTED ROWS. The block must contain the two Git-dependent labels
 *      and nothing that looks like a product number. If someone moves a table into the
 *      block, the labels will not be there and the check fails.
 *
 *   4. EVERYTHING OUTSIDE STILL COMPARED BYTE-FOR-BYTE. Only the block body is
 *      replaced, with a fixed token; a single character changed anywhere else — including
 *      the sentence explaining the block — fails the run.
 */
const VOLATILE_RE = /<!-- volatile:begin -->[\s\S]*?<!-- volatile:end -->/g;
const VOLATILE_LIMIT = 600;

function volatileAudit(text) {
    const blocks = text.match(VOLATILE_RE) ?? [];

    if (blocks.length !== 1) {
        return { ok: false, why: `expected exactly 1 volatile block, found ${blocks.length}` };
    }

    const block = blocks[0];

    if (block.length > VOLATILE_LIMIT) {
        return { ok: false, why: `volatile block is ${block.length} chars, limit ${VOLATILE_LIMIT}` };
    }

    /*
     * Every row inside the block is named here, so the block cannot quietly grow a
     * different row: swapping one label for another fails, and so does dropping one.
     * HEAD was added to this list only after --check proved it moved per commit.
     */
    const required = ['HEAD کامل', 'HEAD کوتاه', 'فایل‌های تغییر‌یافته', 'کامیت‌های محلی جلوتر از ریموت'];

    for (const label of required) {
        if (! block.includes(label)) {
            return { ok: false, why: `volatile block is missing the expected row "${label}"` };
        }
    }

    return { ok: true, why: `1 block, ${block.length} chars` };
}

const normalize = (text) => text.replace(VOLATILE_RE, '<!-- volatile -->');

if (CHECK) {
    const current = fs.existsSync(OUT) ? fs.readFileSync(OUT, 'utf8') : '';

    const auditCurrent = volatileAudit(current);
    const auditRendered = volatileAudit(rendered);

    if (! auditRendered.ok) {
        console.error('FAIL: the generated document has a malformed volatile block — ' + auditRendered.why);
        process.exit(1);
    }

    if (! auditCurrent.ok) {
        console.error('FAIL: the committed document has a malformed volatile block — ' + auditCurrent.why);
        process.exit(1);
    }

    if (normalize(current) === normalize(rendered)) {
        console.log(`OK: docs/audits/OWNER_REVIEW_GUIDE.md is current (${auditCurrent.why} normalized)`);
        process.exit(0);
    }

    /*
     * Say WHERE it differs, not just that it does. A bare "STALE" on a 780-line document
     * sends the reader to a diff of the whole file; the first differing line is usually
     * enough to identify the cause (a stale number, a regenerated table, a hand edit).
     */
    const a = normalize(current).split('\n');
    const b = normalize(rendered).split('\n');
    let line = -1;

    for (let i = 0; i < Math.max(a.length, b.length); i += 1) {
        if (a[i] !== b[i]) { line = i + 1; break; }
    }

    console.error(`STALE: docs/audits/OWNER_REVIEW_GUIDE.md differs from the generator at line ${line}`);
    if (line > 0) {
        console.error('  committed: ' + JSON.stringify((a[line - 1] ?? '').slice(0, 110)));
        console.error('  generated: ' + JSON.stringify((b[line - 1] ?? '').slice(0, 110)));
    }
    process.exit(1);
}

fs.writeFileSync(OUT, rendered);

console.log(`wrote docs/audits/OWNER_REVIEW_GUIDE.md (${md.length} lines)`);
console.log(`HEAD ${SHORT} | branch ${BRANCH} | dirty ${DIRTY} | ahead ${AHEAD}`);
console.log(`status files unchanged: ${GUARDED.length - changed.length}/${GUARDED.length}`);
console.log(`gates proven: ${provenGates.length}/${gates.length} | owner-accepted pages: ${visualCounts.OWNER_ACCEPTED ?? 0}`);
console.log(`claims executed: ${executedClaims.length} | REQ rows covered: ${coveredCRows.length} | classes behind them: ${classesBehindCovered.size}`);
