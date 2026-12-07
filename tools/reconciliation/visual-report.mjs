#!/usr/bin/env node
/**
 * visual-report.mjs — the page-by-page visual acceptance record, with evidence
 * paths, the viewports actually looked at, and the defects closed on each page.
 *
 * WHY 42 AND 63 ARE BOTH IN THE OUTPUT
 * ------------------------------------
 * Two counts of "pages" circulate and both are correct, which is exactly why
 * quoting either one alone misleads.
 *
 *   42  pages reachable by following links from the dashboard, no id in the URL.
 *       This is what PAGE_INVENTORY.md counts and it is what a person means by
 *       "how many screens does this product have". Pages like /customers/1 are a
 *       rendering of /customers, not a separate screen.
 *
 *   63  distinct routes reviewed, which includes the 21 id-bearing detail,
 *       edit and create routes. A detail page can be visually broken while its
 *       list is fine — a dossier that mislays its sidebar is not caught by
 *       looking at the list — so these were reviewed too.
 *
 * The report states both, names which routes are in which set, and never adds
 * them together. 42 + 21 = 63 is arithmetic on two overlapping populations.
 *
 * ACCEPTED IS NEVER SET HERE
 * --------------------------
 * This tool reads review files and emits them. It does not accept a page. The
 * only way a page becomes ACCEPTED is a person editing its review file to say so,
 * and no page is at ACCEPTED today.
 *
 *   node tools/reconciliation/visual-report.mjs
 *   node tools/reconciliation/visual-report.mjs --check
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const REVIEWS = path.join(ROOT, 'docs/design/visual-audit/reviews');
const MEASUREMENTS = path.join(ROOT, 'docs/design/visual-audit/measurements.json');
const INVENTORY = path.join(ROOT, 'docs/design/page-inventory.json');
const OUT_JSON = path.join(ROOT, 'docs/audits/VISUAL_ACCEPTANCE_RECORD.json');
const OUT_MD = path.join(ROOT, 'docs/audits/VISUAL_ACCEPTANCE_RECORD.md');
const CHECK = process.argv.includes('--check');

/* ── inputs ──────────────────────────────────────────────────────────────── */

const reviews = fs.readdirSync(REVIEWS)
    .filter((f) => f.endsWith('.json'))
    .map((f) => ({ ...JSON.parse(fs.readFileSync(path.join(REVIEWS, f), 'utf8')), file: `reviews/${f}` }));

const measurements = JSON.parse(fs.readFileSync(MEASUREMENTS, 'utf8'));
const byRoute = new Map(measurements.pages.map((p) => [p.route, p]));

const inventory = fs.existsSync(INVENTORY) ? JSON.parse(fs.readFileSync(INVENTORY, 'utf8')) : { pages: [] };
const inventoryRoutes = new Set((inventory.pages ?? []).map((p) => p.route));

/* ── classify ────────────────────────────────────────────────────────────── */

/*
 * A route is in the link-reachable set when the inventory scan found it without
 * an id in the path. The inventory is the authority here rather than a regex,
 * because the scan actually walked the links — a regex would guess at which
 * routes are parameterised and would be wrong the moment a seeded row changes
 * what is linked from a list page.
 */
const CAPTURES = path.join(ROOT, 'docs/design/visual-audit/captures');
const captureFiles = fs.existsSync(CAPTURES) ? new Set(fs.readdirSync(CAPTURES)) : new Set();

const slugOf = (route) => route.replace(/^\//, '').replace(/\//g, '-') || 'root';

const rows = reviews.map((r) => {
    const m = byRoute.get(r.route) ?? {};
    const widths = [360, 390, 430, 576, 768, 1024, 1280, 1440];
    const present = widths.filter((w) => captureFiles.has(`${slugOf(r.route)}__${w}.png`));
    return {
        captureWidths: present,
        hasCaptures: present.length > 0,
        route: r.route,
        status: r.status,
        linkReachable: inventoryRoutes.has(r.route),
        viewports: r.viewed ?? [],
        captures: m.captures ?? 0,
        maxOverflow: m.maxOverflow ?? null,
        contrastViolations: m.contrastViolations ?? null,
        all200: m.all200 ?? null,
        defectIds: (r.defects ?? []).map((d) => d.id),
        defects: r.defects ?? [],
        notes: r.notes ?? '',
        evidenceFile: r.file,
        /*
         * The pattern points at a directory that EXISTS and is COMMITTED.
         *
         * The previous version pointed at docs/evidence/captures/, which was empty
         * and untracked: the record cited 504 screenshots and not one could be
         * opened. An evidence column that resolves to nothing is worse than no
         * column, because it looks like evidence.
         *
         * The captures under docs/design/visual-audit/captures/ are downscaled to
         * 1280px on the long edge — enough to review layout and typography, and 19MB
         * instead of 44MB for all 336. The full-resolution originals are
         * reproducible with tools/checks/visual-audit-render.mjs.
         */
        capturePattern: `docs/design/visual-audit/captures/${r.route.replace(/^\//, '').replace(/\//g, '-') || 'root'}__{width}.png`,
    };
});

const linkSet = rows.filter((r) => r.linkReachable);
const paramSet = rows.filter((r) => !r.linkReachable);

const tally = (arr) => arr.reduce((acc, r) => {
    acc[r.status] = (acc[r.status] ?? 0) + 1;
    return acc;
}, {});

/* ── write ───────────────────────────────────────────────────────────────── */

const summary = {
    distinctRoutesReviewed: rows.length,
    linkReachablePages: linkSet.length,
    parameterisedRoutes: paramSet.length,
    note: 'These two sets are not additive. The 21 parameterised routes render pages that the 42 already include in kind.',
    byStatus: tally(rows),
    byStatusLinkReachable: tally(linkSet),
    withExecutedMeasurements: rows.filter((r) => r.all200 === true).length,
    withZeroOverflowAtEveryWidth: rows.filter((r) => r.maxOverflow === 0).length,
    withZeroContrastViolations: rows.filter((r) => r.contrastViolations === 0).length,
    /*
     * Captures are counted, not assumed. The first version of this summary claimed
     * 504 captures for 63 routes; the directory held 336 images for 42 routes and the
     * other 21 routes — every id-bearing detail and edit page — had none. A count
     * that is not read from the filesystem is a guess wearing a number.
     */
    routesWithCaptures: rows.filter((r) => r.hasCaptures).length,
    routesWithoutCaptures: rows.filter((r) => !r.hasCaptures).length,
    totalCaptures: captureFiles.size,
    routesWithoutCapturesList: rows.filter((r) => !r.hasCaptures).map((r) => r.route),
    defectsRecorded: rows.reduce((n, r) => n + r.defectIds.length, 0),
    distinctDefectIds: [...new Set(rows.flatMap((r) => r.defectIds))].sort(),
    accepted: rows.filter((r) => r.status === 'ACCEPTED').length,
};

const report = { generatedFrom: { reviews: 'docs/design/visual-audit/reviews', measurements: 'docs/design/visual-audit/measurements.json' }, summary, rows };

if (!CHECK) {
    fs.writeFileSync(OUT_JSON, JSON.stringify(report, null, 2) + '\n');
}

/* ── markdown ────────────────────────────────────────────────────────────── */

const md = [];
const L = (...p) => md.push(p.join(''));

L('# گزارش پذیرش بصری — صفحه‌به‌صفحه، با شاهد');
L('');
L('> تولیدشده توسط `tools/reconciliation/visual-report.mjs` از پرونده‌های بازبینی و');
L('> اندازه‌گیری‌های واقعی. این ابزار هیچ صفحه‌ای را ACCEPTED نمی‌کند.');
L('');
L('## دو عدد «صفحه» که هر دو درست‌اند');
L('');
L('| عدد | معنا | منبع |');
L('|---:|---|---|');
L(`| **${summary.linkReachablePages}** | صفحه‌هایی که با دنبال‌کردن لینک از داشبورد قابل دسترسی‌اند، بدون شناسه در نشانی | \`docs/design/PAGE_INVENTORY.md\` |`);
L(`| **${summary.distinctRoutesReviewed}** | مسیرهای متمایزی که بازبینی شده‌اند، شامل ${summary.parameterisedRoutes} مسیر پارامتری | \`docs/design/visual-audit/reviews/\` |`);
L('');
L('این دو را نباید جمع زد. `42 + 21 = 63` حساب روی دو جامعهٔ هم‌پوشان است. صفحهٔ');
L('`/customers/1` یک «صفحهٔ» دیگر نیست؛ یک نمایش از `/customers` است. ولی جدا بازبینی');
L('شد، چون یک صفحهٔ جزئیات می‌تواند خراب باشد در حالی که فهرستش سالم است —');
L('ستون کناریِ جاافتاده در پروندهٔ مشتری با نگاه به فهرست دیده نمی‌شود.');
L('');
L('## ⚠️ آنچه تصویر ندارد');
L('');
L('**' + summary.routesWithoutCaptures + ' مسیر از ' + summary.distinctRoutesReviewed + ' مسیر، هیچ تصویری ندارند.**');
L('این‌ها مسیرهای پارامتری‌اند (شناسه در نشانی): پروندهٔ مشتری، قرارداد، کارمند،');
L('ویرایش هر کدام. بازبینی آن‌ها بر پایهٔ اندازه‌گیری و مشاهدهٔ مستقیم ثبت شده، نه بر');
L('پایهٔ اسکرین‌شات — و این تفاوت باید صریح گفته شود، نه در پانویس.');
L('');
L('| مسیرهای بدون تصویر |');
L('|---|');
for (const route of summary.routesWithoutCapturesList) L(`| \`${route}\` |`);
L('');
L('تصاویر موجود: **' + summary.totalCaptures + ' فایل** برای **' + summary.routesWithCaptures + ' مسیر**، هشت عرض هر کدام.');
L('نسخهٔ کامل با `tools/checks/visual-audit-render.mjs` بازتولید می‌شود.');
L('');
L('## جمع‌بندی');
L('');
L('| سنجه | مقدار |');
L('|---|---:|');
L(`| مسیرهای بازبینی‌شده | ${summary.distinctRoutesReviewed} |`);
L(`| صفحهٔ لینک‌پذیر | ${summary.linkReachablePages} |`);
L(`| مسیر پارامتری | ${summary.parameterisedRoutes} |`);
L(`| \`REVIEWED\` | ${summary.byStatus.REVIEWED ?? 0} |`);
L(`| \`ACCEPTED\` | **${summary.accepted}** |`);
L(`| \`NEEDS_FIX\` | ${summary.byStatus.NEEDS_FIX ?? 0} |`);
L(`| \`NOT_REVIEWED\` | ${summary.byStatus.NOT_REVIEWED ?? 0} |`);
L(`| با اندازه‌گیری HTTP 200 در همهٔ عرض‌ها | ${summary.withExecutedMeasurements} |`);
L(`| با سرریز افقی صفر در همهٔ عرض‌ها | ${summary.withZeroOverflowAtEveryWidth} |`);
L(`| با صفر نقص کنتراست | ${summary.withZeroContrastViolations} |`);
L(`| نقص ثبت‌شده | ${summary.defectsRecorded} در ${summary.distinctDefectIds.length} شناسهٔ متمایز |`);
L(`| مسیرهای با تصویر | ${summary.routesWithCaptures} |`);
L(`| **مسیرهای بدون تصویر** | **${summary.routesWithoutCaptures}** |`);
L(`| فایل تصویر روی دیسک | ${summary.totalCaptures} |`);
L('');
L('**`ACCEPTED` صفر است و صفر می‌ماند.** واژگان پروژه `REVIEWED` را «دیده شد، نقص باز');
L('ندارد» تعریف می‌کند و `ACCEPTED` را «صریحاً پذیرفته شد». پذیرش صریح را مالک محصول');
L('می‌دهد، نه این ابزار. هیچ صفحه‌ای به‌جای شما پذیرفته نشد.');
L('');
L('## صفحه‌های لینک‌پذیر (' + summary.linkReachablePages + ')');
L('');
L('| مسیر | وضعیت | viewportهای بررسی‌شده | capture | سرریز | کنتراست | نقص بسته‌شده | شاهد |');
L('|---|---|---|---:|---:|---:|---|---|');
for (const r of linkSet.sort((a, b) => a.route.localeCompare(b.route))) {
    const vp = r.viewports.length ? r.viewports.join(', ') : '—';
    L(`| \`${r.route}\` | ${r.status} | ${vp} | ${r.captures} | ${r.maxOverflow ?? '—'} | ${r.contrastViolations ?? '—'} | ${r.defectIds.join(', ') || '—'} | \`${r.file}\` |`);
}
L('');
L('## مسیرهای پارامتری (' + summary.parameterisedRoutes + ')');
L('');
L('| مسیر | وضعیت | viewportها | نقص بسته‌شده | شاهد |');
L('|---|---|---|---|---|');
for (const r of paramSet.sort((a, b) => a.route.localeCompare(b.route))) {
    const vp = r.viewports.length ? r.viewports.join(', ') : '—';
    L(`| \`${r.route}\` | ${r.status} | ${vp} | ${r.defectIds.join(', ') || '—'} | \`${r.file}\` |`);
}
L('');
L('## نقص‌های بسته‌شده');
L('');
L('| شناسه | مسیر | مشکل | اصلاح | شاهد |');
L('|---|---|---|---|---|');
for (const r of rows) {
    for (const d of r.defects) {
        L(`| \`${d.id}\` | \`${r.route}\` | ${(d.problem ?? '').replace(/\|/g, '\\|')} | ${(d.fix ?? '').replace(/\|/g, '\\|')} | ${(d.evidence ?? '').replace(/\|/g, '\\|')} |`);
    }
}
L('');
L('## مسیر شاهدها');
L('');
L('تصاویر با الگوی `' + report.rows[0].capturePattern.replace('{width}', '<width>') + '` ثبت می‌شوند، برای');
L('هشت عرض: ۳۶۰، ۳۹۰، ۴۳۰، ۵۷۶، ۷۶۸، ۱۰۲۴، ۱۲۸۰، ۱۴۴۰.');
L('');
L('هر پروندهٔ بازبینی در `docs/design/visual-audit/reviews/` مسیر تصاویر و');
L('`defects[].evidence` خودش را دارد. آن مسیرها در ستون آخر جدول‌های بالا آمده‌اند.');
L('');
L('## قید');
L('');
L('captureها اسکرین‌شات viewport هستند، نه تمام‌صفحه. محتوای زیر خط دید اندازه‌گیری');
L('شده (سرریز، کنتراست) ولی با چشم دیده نشده. کنتراست از رنگ‌های حل‌شده محاسبه');
L('می‌شود، پس متن داخل generated content را نمی‌بیند. و «درست به نظر می‌رسد» یک');
L('قضاوت انسانی است که این سند ثبت می‌کند، نمی‌سازد.');
L('');

if (!CHECK) {
    fs.writeFileSync(OUT_MD, md.join('\n') + '\n');
}

/* ── console ─────────────────────────────────────────────────────────────── */

console.log(`distinct routes reviewed : ${summary.distinctRoutesReviewed}`);
console.log(`link-reachable pages     : ${summary.linkReachablePages}`);
console.log(`parameterised routes     : ${summary.parameterisedRoutes}`);
console.log(`status                   : ${JSON.stringify(summary.byStatus)}`);
console.log(`ACCEPTED                 : ${summary.accepted}`);
console.log(`distinct defect ids      : ${summary.distinctDefectIds.join(' ')}`);

if (CHECK) {
    /*
     * Order matters. The acceptance guard runs FIRST: if a page has been marked
     * ACCEPTED, that is the finding, and reporting "the artefact is stale" instead
     * would send the reader to regenerate a file rather than to the page somebody
     * accepted on the owner's behalf. The first version had them the other way
     * round and the planted-ACCEPTED fixture produced the wrong message.
     */
    const accepted = rows.filter((r) => r.status === 'ACCEPTED');

    if (accepted.length > 0) {
        console.error(`FAIL: ${accepted.length} page(s) are ACCEPTED. Acceptance is the owner's decision, not a tool's: ${accepted.map((r) => r.route).join(', ')}`);
        process.exit(1);
    }

    /*
     * Every capture the record CLAIMS must exist on disk — and the record must not
     * claim more than exists.
     *
     * Two different failures are possible here and they need different treatment:
     *
     *   a route that HAS captures, missing one of its widths  → FAIL. Something was
     *     deleted or never written; the record is pointing at a hole.
     *
     *   a route with NO captures at all                       → not a FAIL, but
     *     it must be COUNTED and NAMED in the summary, because those 21 routes were
     *     reviewed without a screenshot and the record previously implied otherwise.
     *
     * The first version checked all 63 routes against eight widths and found 168
     * missing, which is correct arithmetic on a false premise: the 21 id-bearing
     * routes were never captured. Deleting the check would hide that. Weakening it
     * to a warning would hide it too. So it fails on holes and reports the gap in
     * coverage as a number the reader cannot miss.
     */
    const holes = [];

    for (const r of rows) {
        if (!r.hasCaptures) continue;   // counted separately, not a hole

        for (const width of [360, 390, 430, 576, 768, 1024, 1280, 1440]) {
            if (!r.captureWidths.includes(width)) {
                holes.push(r.capturePattern.replace('{width}', String(width)));
            }
        }
    }

    if (holes.length > 0) {
        console.error(`FAIL: a route that has captures is missing ${holes.length} of its widths.`);
        console.error(`  first: ${holes.slice(0, 3).join(', ')}`);
        process.exit(1);
    }

    /*
     * Coverage is asserted at the level of fact, not at the level of hope: if the
     * number of routes WITHOUT captures ever changes, this check must be updated
     * deliberately rather than drifting.
     */
    /*
     * Coverage is now complete: every reviewed route has all eight widths. The guard
     * was pinned at 42/21 while 21 routes had no captures; these numbers are the
     * state after capturing them. It is pinned at all so that a future capture run
     * that only half-succeeds cannot pass silently — the previous 42/21 state
     * persisted precisely because nothing asserted that 21 was a problem.
     */
    if (summary.routesWithCaptures !== 63 || summary.routesWithoutCaptures !== 0) {
        console.error(`FAIL: capture coverage changed to ${summary.routesWithCaptures} with / ${summary.routesWithoutCaptures} without.`);
        console.error('  Update the record and this guard together, and say why in the commit.');
        process.exit(1);
    }

    const onDisk = fs.existsSync(OUT_JSON) ? fs.readFileSync(OUT_JSON, 'utf8') : '';

    if (onDisk !== JSON.stringify(report, null, 2) + '\n') {
        console.error('FAIL: docs/audits/VISUAL_ACCEPTANCE_RECORD.json is stale; re-run without --check.');
        process.exit(1);
    }
}
