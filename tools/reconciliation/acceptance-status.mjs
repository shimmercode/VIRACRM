#!/usr/bin/env node
/**
 * acceptance-status.mjs — the aggregate status file, with four statuses that are not
 * allowed to influence each other.
 *
 * WHY FOUR AND NOT ONE
 * --------------------
 * A single "ready" line is how a project gets accepted by accident: the tests pass, so
 * the deployment looks ready, and nobody notices that the PHP was never run on the
 * target host. These four answer different questions and move independently:
 *
 *   Implementation       does the code that satisfies the requirement exist?
 *   Test Evidence        has that behaviour actually been executed and observed?
 *   Visual Review        has a human looked at the page and judged it?
 *   Deployment Readiness is it running, on the client's infrastructure?
 *
 * A requirement can be 100% implemented, 0% tested, 0% reviewed and 0% deployed. Every
 * number below is read from a file this script did not write by hand; nothing here is
 * typed in.
 *
 * WHAT THIS REFUSES TO DO
 * -----------------------
 * It will not compute a combined percentage. An average of four unrelated statuses is
 * a number that looks like progress and means nothing — 100% implementation and 0%
 * deployment is not "50% ready", it is "written and not deployed".
 *
 *   node tools/reconciliation/acceptance-status.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (p) => JSON.parse(fs.readFileSync(path.join(ROOT, p), 'utf8'));

const split = read('docs/audits/REQUIREMENT_STATUS_SPLIT.json');
const suite = read('docs/audits/TEST_SUITE_EVIDENCE.json');
const visual = read('docs/audits/VISUAL_ACCEPTANCE_RECORD.json');
/*
 * The four allowed statuses, derived from the review files by
 * `docs/design/visual-audit/STATUS-MAPPING.md`. The record above uses the review
 * tool's own vocabulary (REVIEWED / ACCEPTED), which is not the status set the
 * report must use — so this file is the authority for the visual counts.
 */
const mapped = read('docs/audits/VISUAL_STATUS_MAPPED.json');
const deploy = read('docs/audits/DEPLOYMENT_READINESS.json');
const coverage = read('docs/audits/REQUIREMENT_TEST_COVERAGE.json');

/* ── 1. implementation ───────────────────────────────────────────────────── */

const implCounts = split.rows.reduce((a, r) => {
    a[r.impl] = (a[r.impl] ?? 0) + 1;
    return a;
}, {});

const impl = {
    total: split.rows.length,
    present: implCounts.CODE_PRESENT ?? 0,
    partial: implCounts.CODE_PARTIAL ?? 0,
    blocked: implCounts.CODE_BLOCKED ?? 0,
};

/* ── 2. test evidence ────────────────────────────────────────────────────── */

const testCounts = split.rows.reduce((a, r) => {
    a[r.test] = (a[r.test] ?? 0) + 1;
    return a;
}, {});

const evidence = {
    classes: suite.summary.testClassesExecuted,
    assertions: suite.summary.assertions,
    failures: suite.summary.failures,
    requirementsCovered: suite.summary.requirementsWithExecutedTest,
    claimsWithNoTest: suite.summary.claimsWhoseTestIsMissing,
    executed: testCounts.TEST_EXECUTED ?? 0,
    noTest: testCounts.NO_TEST ?? 0,
    total: split.rows.length,
};

/* ── 3. visual review ────────────────────────────────────────────────────── */

const pageStatuses = Object.values(mapped.pages ?? {});

const visualCounts = pageStatuses.reduce((a, s) => {
    a[s] = (a[s] ?? 0) + 1;
    return a;
}, {});

const visualStatus = {
    routes: pageStatuses.length,
    captures: visual.summary?.totalCaptures ?? null,
    notReviewed: visualCounts.NOT_REVIEWED ?? 0,
    needsFix: visualCounts.REVIEWED_NEEDS_FIX ?? 0,
    noKnownDefect: visualCounts.REVIEWED_NO_KNOWN_DEFECT ?? 0,
    ownerAccepted: visualCounts.OWNER_ACCEPTED ?? 0,
};

/* ── 4. deployment readiness ─────────────────────────────────────────────── */

const gates = (deploy.gates ?? deploy.items ?? []).map((g) => ({
    id: g.id ?? g.key,
    title: g.title,
    status: g.status,
}));

/*
 * A gate is closed only when its status says CLOSED or PROVEN outright.
 * `PROVEN_IMPLEMENTATION_ONLY` is NOT closed: it means the code was proved here and
 * never ran on the client's host. Counting it as closed is exactly the mistake the
 * owner said must not happen — «هیچ‌کدام از PG-1…PG-5 با موفقیت محلی بسته نمی‌شود».
 */
const isClosed = (s) => /^PROVEN$/i.test((s ?? '').trim()) || /^CLOSED$/i.test((s ?? '').trim());

const deployStatus = {
    gates: gates.length,
    closed: gates.filter((g) => isClosed(g.status)).length,
    blocked: gates.filter((g) => !isClosed(g.status)).length,
    implementationOnly: gates.filter((g) => /PROVEN_IMPLEMENTATION_ONLY/i.test(g.status ?? '')).length,
    open: gates.filter((g) => /OPEN/i.test(g.status ?? '')).length,
};

/* ── the file ────────────────────────────────────────────────────────────── */

const md = [];
const L = (...p) => md.push(p.join(''));

L('# وضعیت ممیزی و آمادگی پذیرش — VIRA CRM');
L('');
L('> این فایل با `tools/reconciliation/acceptance-status.mjs` از فایل‌های JSON');
L('> تولید می‌شود. هیچ عددی دستی نوشته نشده. اگر عددی با گزارش دیگری نمی‌خواند،');
L('> این فایل باید دوباره تولید شود، نه اینکه دستی اصلاح شود.');
L('');
L('## چهار وضعیت مستقل');
L('');
L('این چهار وضعیت عمداً جدا هستند و روی هم اثر نمی‌گذارند. یک الزام می‌تواند');
L('۱۰۰٪ پیاده‌شده و ۰٪ تست‌شده باشد؛ گزارش یک عدد ترکیبی می‌سازد که شبیه پیشرفت');
L('است و معنی ندارد.');
L('');
L('| وضعیت | سنجه | مقدار |');
L('|---|---|---:|');
L(`| **پیاده‌سازی** | از ${impl.total} الزام، کد کامل دارد | ${impl.present} |`);
L(`| | کد ناقص | ${impl.partial} |`);
L(`| | مسدود | ${impl.blocked} |`);
L(`| **شاهد تست** | کلاس اجراشده | ${evidence.classes} |`);
L(`| | assertion اجراشده | ${evidence.assertions} |`);
L(`| | شکست | ${evidence.failures} |`);
L(`| | الزام با تست اجراشده | ${evidence.executed} از ${evidence.total} |`);
L(`| | الزام بدون تست | ${evidence.noTest} |`);
L(`| **بازبینی بصری** | مسیر | ${visualStatus.routes} |`);
L(`| | تصویر | ${visualStatus.captures ?? '—'} |`);
L(`| | بازبینی‌نشده | ${visualStatus.notReviewed} |`);
L(`| | نیازمند اصلاح | ${visualStatus.needsFix} |`);
L(`| | بدون نقص شناخته‌شده | ${visualStatus.noKnownDefect} |`);
L(`| | پذیرفته‌شده توسط کارفرما | ${visualStatus.ownerAccepted} |`);
L(`| **آمادگی استقرار** | دروازهٔ بررسی‌شده | ${deployStatus.gates} |`);
L(`| | بسته‌شده | ${deployStatus.closed} |`);
L(`| | بسته‌نشده | ${deployStatus.blocked} |`);
L(`| | از آن: کد اثبات‌شده ولی روی هاست اجرا نشده | ${deployStatus.implementationOnly} |`);
L('');

/* ── the headline that must not be softened ──────────────────────────────── */

L('## آنچه این چهار وضعیت با هم می‌گویند');
L('');

if (visualStatus.ownerAccepted === 0) {
    L('**هیچ صفحه‌ای پذیرفته نشده است.** `OWNER_ACCEPTED` تنها وضعیتی است که فقط');
    L('شما می‌توانید بدهید، و تا امروز هیچ صفحه‌ای آن را ندارد. تصاویر و گزارش‌ها');
    L('آماده‌اند تا خودتان ببینید؛ دیدن با پذیرفتن یکی نیست.');
    L('');
}

if (evidence.noTest > 0) {
    L(`**${evidence.noTest} الزام هنوز تست اجراشده ندارد.** جدول ردیف‌به‌ردیف در`);
    L('`REQUIREMENT_TEST_COVERAGE.md` است، با اولویت، مسیر کد و سطح تست لازم.');
    L('');
}

if (deployStatus.blocked > 0) {
    L(`**هیچ‌کدام از ${deployStatus.gates} دروازهٔ استقرار بسته نشده است.** هیچ‌کدام با موفقیت`);
    L('محلی یا PHP-WASM بسته نمی‌شوند: کد در این ماشین اجرا شده، روی سرور شما نه.');
    L('');
}

L('## محدودیت‌های این گزارش');
L('');
L('- اعداد از فایل‌های JSON خوانده شده‌اند، ولی آن فایل‌ها از اجرای ابزارها');
L('  آمده‌اند؛ اگر ابزاری اجرا نشده باشد عددش قدیمی است. تاریخ اجرا در هر فایل');
L('  ثبت می‌شود و باید تازه باشد.');
L('- «تست اجراشده» یعنی رفتار در این ماشین، با داده‌های ساختگی، مشاهده شده.');
L('  یعنی روی سرور شما و با داده‌های واقعی شما هم درست کار می‌کند — **نه**. این');
L('  را هیچ تست محلی ثابت نمی‌کند، و ادعای خلافش رایج‌ترین شکل گزارش نادرست است.');
L('- «بازبینی‌نشده» یعنی هیچ‌کس صفحه را ندیده، نه اینکه صفحه اشکالی ندارد.');
L('');

fs.writeFileSync(path.join(ROOT, 'docs/audits/VIRA_CRM_ACCEPTANCE_STATUS.md'), md.join('\n') + '\n');

console.log('implementation :', impl);
console.log('test evidence  :', { classes: evidence.classes, assertions: evidence.assertions, failures: evidence.failures, executed: evidence.executed, noTest: evidence.noTest });
console.log('visual         :', visualStatus);
console.log('deployment     :', deployStatus);
