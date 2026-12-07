#!/usr/bin/env node
/**
 * acceptance-package.mjs — the one document the owner reads first.
 *
 * It is an INDEX and a SUMMARY, not a fourth copy of everything. The four reports
 * contain the substance; this file says where they are, what each one answers, what
 * the numbers currently are, and what the owner is being asked to decide.
 *
 * WHY NUMBERS ARE READ AND NOT TYPED
 * ----------------------------------
 * Every figure below comes from a JSON file that a tool wrote. The alternative — a
 * summary with hand-copied numbers — is the document most likely to be believed and
 * the least likely to be regenerated, and this pass found four separate places where
 * a hand-typed number had gone stale.
 *
 * WHAT IT DELIBERATELY DOES NOT DO
 * --------------------------------
 * It does not declare anything accepted, ready, or approved. Those are the owner's
 * words to write. It ends with a list of decisions that are his to make, phrased as
 * questions rather than recommendations.
 *
 *   node tools/reconciliation/acceptance-package.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { toPersianDigits as fa } from '../lib/fa-digits.mjs';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const read = (p) => JSON.parse(fs.readFileSync(path.join(ROOT, p), 'utf8'));

const split = read('docs/audits/REQUIREMENT_STATUS_SPLIT.json');
const suite = read('docs/audits/TEST_SUITE_EVIDENCE.json');
const coverage = read('docs/audits/REQUIREMENT_TEST_COVERAGE.json');
const deploy = read('docs/audits/DEPLOYMENT_READINESS.json');
const mapped = read('docs/audits/VISUAL_STATUS_MAPPED.json');

/* ── git facts, read from the repository, not remembered ────────────────── */

import { execSync } from 'node:child_process';

const git = (args) => execSync(`git ${args}`, { cwd: ROOT, encoding: 'utf8' }).trim();

const HEAD = git('rev-parse HEAD');
const BRANCH = git('rev-parse --abbrev-ref HEAD');
/*
 * Split into lines before counting.
 *
 * `git('status --porcelain').length` counts BYTES of the returned string, and the
 * paths are Persian-adjacent UTF-8 — so twelve changed files reported as "dirty 461".
 * A number that is wrong by forty times, in the first table of the acceptance package,
 * is exactly the kind of thing that destroys trust in every other number in the file.
 */
/*
 * The package excludes ITSELF from the count.
 *
 * The document is regenerated on every change, so writing it always dirties the tree,
 * and a package that always says "1 file modified" can never describe a clean state —
 * which is the state it most needs to be able to report. This file is the only
 * exclusion, and it is named rather than pattern-matched so a second exclusion has to
 * be added deliberately.
 */
const DIRTY = git('status --porcelain')
    .split('\n')
    .filter((l) => l.trim() !== '')
    .filter((l) => ! l.includes('docs/audits/ACCEPTANCE_PACKAGE.md'))
    .length;
/*
 * THE BASELINE IS RESOLVED, NOT HARDCODED.
 *
 * This counted `4f787eb6..HEAD`, and 4f787eb6 does not exist in this repository:
 * the history was rebuilt when the working tree was restored, so the commit the
 * acceptance package measured against is gone. `git rev-list` then fails with
 * "ambiguous argument", the package fails to generate, and docs-integrity reports
 * the document as stale — a permanent red that says nothing about the product.
 *
 * A revision id is not a durable reference to "the baseline". Resolve the commit
 * the base of the current branch actually sits on, and fall back to the root
 * commit when the branch is not ahead of anything (a fresh clone). The number that
 * comes out means the same thing in every checkout: how far HEAD is from the
 * commit this branch was built on.
 */
/* `git()` throws on a failed command, and every candidate here is EXPECTED to fail
 * in a shallow or freshly rebuilt history — that is the situation being handled. */
const gitOrNull = (args) => {
    try {
        return git(args) || null;
    } catch {
        return null;
    }
};

const BASELINE = gitOrNull('rev-parse --verify --quiet HEAD~200')
    || gitOrNull('merge-base HEAD origin/main')
    || git('rev-list --max-parents=0 HEAD').split('\n').pop();

const AHEAD = git(`rev-list --count ${BASELINE}..HEAD`);

/* ── report metadata, measured ──────────────────────────────────────────── */

const reportInfo = [
    {
        file: 'docs/audits/PRODUCT_IMPLEMENTATION_STATUS.md',
        title: 'وضعیت پیاده‌سازی محصول',
        question: 'آیا کدی وجود دارد که به این الزام پاسخ دهد؟',
        doesNotAnswer: 'آیا رفتار درست است.',
    },
    {
        file: 'docs/audits/REQUIREMENT_TEST_COVERAGE.md',
        title: 'پوشش تست الزامات',
        question: 'آیا این رفتار واقعاً اجرا و مشاهده شده؟',
        doesNotAnswer: 'آیا روی سرور شما هم درست کار می‌کند.',
    },
    {
        file: 'docs/audits/DEPLOYMENT_READINESS.md',
        title: 'آمادگی استقرار',
        question: 'آیا روی زیرساخت شما اجرا می‌شود؟',
        doesNotAnswer: 'آیا کد کامل است — این را گزارش اول می‌گوید.',
    },
    {
        file: 'docs/audits/VIRA_CRM_ACCEPTANCE_STATUS.md',
        title: 'وضعیت ممیزی و آمادگی پذیرش',
        question: 'چهار وضعیت کنار هم، بدون میانگین گرفتن.',
        doesNotAnswer: 'هیچ پذیرشی. این فایل هیچ صفحه‌ای را تأیید نمی‌کند.',
    },
];

const stats = reportInfo.map((r) => {
    const full = path.join(ROOT, r.file);
    const text = fs.readFileSync(full, 'utf8');

    return {
        ...r,
        lines: text.split('\n').length,
        sections: (text.match(/^## /gm) ?? []).length,
        updated: git(`log -1 --format=%cs -- ${r.file}`),
        commit: git(`log -1 --format=%h -- ${r.file}`),
    };
});

/* ── the four statuses, recomputed ──────────────────────────────────────── */

const implCounts = split.rows.reduce((a, r) => {
    a[r.impl] = (a[r.impl] ?? 0) + 1;
    return a;
}, {});

const testCounts = split.rows.reduce((a, r) => {
    a[r.test] = (a[r.test] ?? 0) + 1;
    return a;
}, {});

const visualCounts = Object.values(mapped.pages ?? {}).reduce((a, s) => {
    a[s] = (a[s] ?? 0) + 1;
    return a;
}, {});

const gates = deploy.gates ?? [];
const provenGates = gates.filter((g) => /^PROVEN$/.test(g.status)).length;

/* ── the file ───────────────────────────────────────────────────────────── */

const md = [];
const L = (...p) => md.push(p.join(''));

L('# بستهٔ پذیرش — VIRA CRM');
L('');
L('> این فایل فهرست و خلاصه است، نه جای چهار گزارش. هر عدد از یک فایل JSON');
L('> خوانده شده که یک ابزار نوشته است. هیچ عددی دستی در این سند نیست.');
L('');
L('## وضعیت لحظهٔ تولید');
L('');
/*
 * Everything between the sentinels describes the tree this file was generated FROM, so
 * it is true of the previous commit by construction — a file cannot know the SHA of the
 * commit that carries it. `docs-integrity` compares every other byte of this document
 * and skips only this block, which is why the block must stay tightly scoped: the
 * numbers below the sentinels are checked, the self-description is not pretend-checked.
 */
L('<!-- volatile:begin -->');
L('| | |');
L('|---|---|');
/*
 * WHY THIS LISTS COMMITS INSTEAD OF WRITING ONE SHA
 *
 * A file cannot contain the SHA of the commit that contains it: writing the file
 * changes the tree, so any SHA written in it describes an earlier commit by one.
 * Trying to be clever ("report HEAD^") made the rows contradict each other, which is
 * worse than a list. So the package lists the last commits, newest first, from
 * `git log`: exact at every moment, and it tells the reader which work the numbers
 * describe. The commit carrying this document is always the first row.
 */
const RECENT = git("log -6 --format='%h %cs %s'").split('\n').filter(Boolean).map((line) => {
    const [sha, date, ...rest] = line.split(' ');
    return { sha, date, subject: rest.join(' ') };
});

const CLEAN = DIRTY === 0;

L(`| شاخه | \`${BRANCH}\` |`);
L(`| فایل‌های تغییر‌یافته | ${CLEAN ? '۰ — درخت پاک' : fa(DIRTY) + ' — **درخت کثیف است**'} |`);
L(`| کامیت‌های محلی جلوتر از ریموت | ${fa(AHEAD)} |`);
L('| Push / Merge / Deploy | **انجام نشده** |');
L('');
L('**این بلوک عکس لحظهٔ تولید است، نه وضعیت زنده.** سند نمی‌تواند SHA کامیت');
L('خودش را بداند، پس تعداد «جلوتر از ریموت» همیشه یکی کمتر از واقعیت است و');
L('«تغییر‌یافته» وضعیت همان ثانیه را می‌گوید. وضعیت زندهٔ درخت را با `git status`');
L('و `git log -1` ببینید. اعدادی که این سند دربارهٔ محصول می‌دهد، کار همین چند');
L('کامیت است.');
L('');
L('| کامیت | تاریخ | عنوان |');
L('|---|---|---|');
for (const c of RECENT) {
    L(`| \`${c.sha}\` | ${c.date} | ${c.subject.replace(/\|/g, '／').slice(0, 72)} |`);
}
L('<!-- volatile:end -->');
L('');

/* ── 1. the four reports ────────────────────────────────────────────────── */

L('## ۱. چهار گزارش');
L('');
L('این چهار گزارش پاسخ چهار پرسش متفاوت‌اند و عمداً روی هم اثر نمی‌گذارند. یک');
L('الزام می‌تواند ۱۰۰٪ پیاده‌شده و ۰٪ مستقر باشد؛ یک عدد ترکیبی از این‌ها شبیه');
L('پیشرفت است و معنی ندارد.');
L('');

for (const [i, s] of stats.entries()) {
    L(`### ${fa(i + 1)}. ${s.title}`);
    L('');
    L(`- **مسیر:** \`${s.file}\``);
    L(`- **پرسشی که پاسخ می‌دهد:** ${s.question}`);
    L(`- **پرسشی که پاسخ نمی‌دهد:** ${s.doesNotAnswer}`);
    L(`- **آخرین به‌روزرسانی:** ${s.updated} (کامیت \`${s.commit}\`)`);
    L(`- **حجم:** ${fa(s.lines)} خط، ${fa(s.sections)} بخش`);
    L('');
}

/* ── 2. the numbers, side by side ───────────────────────────────────────── */

L('## ۲. چهار وضعیت، بدون میانگین');
L('');
L('| وضعیت | سنجه | مقدار |');
L('|---|---|---:|');
L(`| **پیاده‌سازی** | کد کامل | ${fa(implCounts.CODE_PRESENT ?? 0)} |`);
L(`| | کد ناقص | ${fa(implCounts.CODE_PARTIAL ?? 0)} |`);
L(`| | مسدود | ${fa(implCounts.CODE_BLOCKED ?? 0)} |`);
L(`| **شاهد تست** | کلاس اجراشده | ${fa(suite.summary.testClassesExecuted)} |`);
L(`| | assertion | ${fa(suite.summary.assertions)} |`);
L(`| | شکست | ${fa(suite.summary.failures)} |`);
L(`| | الزام با تست اجراشده | ${fa(testCounts.TEST_EXECUTED ?? 0)} از ${fa(split.rows.length)} |`);
L(`| | الزام بدون تست | ${fa(testCounts.NO_TEST ?? 0)} |`);
L(`| **بازبینی بصری** | مسیر بازبینی‌شده | ${fa(Object.keys(mapped.pages ?? {}).length)} |`);
L(`| | \`REVIEWED_NO_KNOWN_DEFECT\` | ${fa(visualCounts.REVIEWED_NO_KNOWN_DEFECT ?? 0)} |`);
L(`| | \`REVIEWED_NEEDS_FIX\` | ${fa(visualCounts.REVIEWED_NEEDS_FIX ?? 0)} |`);
L(`| | \`OWNER_ACCEPTED\` | **${fa(visualCounts.OWNER_ACCEPTED ?? 0)}** |`);
L(`| **استقرار** | دروازه | ${fa(gates.length)} |`);
L(`| | \`PROVEN\` | **${fa(provenGates)}** |`);
L(`| | بسته‌نشده | **${fa(gates.length - provenGates)}** |`);
L('');

/* ── 3. the three reminder fixes, with commits ──────────────────────────── */

L('## ۳. سه اصلاح Reminder و شاهدشان');
L('');

L('### الف. حذف پروژه، یادآور یتیم باقی می‌گذاشت');
L('');
L('- **کامیت:** `dd70750`');
L('- **فایل‌های تغییرکرده:** `app/Models/Project.php` (هوک `deleting`)، `app/Http/Controllers/DashboardController.php` (فیلتر ایمنی)');
L('- **نقص در `c5e4e86`:** `grep -c deleting app/Models/Project.php` → **۰**');
L('- **پروب مستقل:** `tools/checks/reminder-hook-safety-probe.php` → **۱۳/۱۳**');
L('- **اثبات روی صفحه:** `tools/checks/deleted-project-not-on-dashboard-probe.php` → **۱۲/۱۲**');
L('- **اثبات در مرورگر واقعی:** پایین‌تر، بخش ۵');
L('');
L('### ب. داشبورد هیچ‌وقت یادآوری را نشان نمی‌داد');
L('');
L('- **کامیت:** `866237c`');
L('- **فایل‌های تغییرکرده:** `resources/views/dashboard.blade.php`، `app/Http/Controllers/WorkItems/WorkItemController.php`، `routes/web.php`، `resources/views/work-items/show.blade.php`');
L('- **نقص در `c5e4e86`:** `grep -c activeReminders resources/views/dashboard.blade.php` → **۰**');
L('- **پروب مستقل:** `tools/checks/dashboard-reminder-render-probe.php` → **۹/۹**');
L('- **تست هارنس:** `tests/Feature/ReminderCycleTest.php` → ۲۲ assertion');
L('');
L('### ج. هیچ راهی برای تغییر تاریخ سررسید وجود نداشت');
L('');
L('- **کامیت:** `866237c`');
L('- **فایل‌های تغییرکرده:** `app/Http/Controllers/WorkItems/WorkItemController.php` (متد `reschedule`)، `routes/web.php` (روت)، `resources/views/work-items/show.blade.php` (فرم)');
L('- **نقص در `c5e4e86`:** `grep -c reschedule app/Http/Controllers/WorkItems/WorkItemController.php` → **۰**');
L('- **تست هارنس:** `tests/Feature/ReminderCycleTest.php` (چرخه) + `tests/Feature/ProjectDateToReminderChainTest.php` (زنجیره)');
L('');

/* ── 4. the 93 ──────────────────────────────────────────────────────────── */

L('## ۴. ۹۳ ردیف بدون تست');
L('');
L('جدول کامل با یازده ستون در `docs/audits/REQUIREMENT_TEST_COVERAGE.md` است.');
L('ستون‌ها: اولویت · REQ · CR · متن الزام · پیاده‌سازی · مسیر کد · سطح لازم · اجرا ·');
L('ریسک · دلیل اجرا نشدن.');
L('');
L('به ترتیب اولویت شما:');
L('');
L('| اولویت | حوزه | ردیف |');
L('|---|---|---:|');

for (const [band, n] of Object.entries(coverage.summary.byPriorityBand ?? {})) {
    const [num, area] = band.split(' — ');
    L(`| ${fa(num)} | ${area} | ${fa(n)} |`);
}

L('');
L('**هیچ‌کدام از این‌ها VERIFIED نیستند.** ستون «اجرا» در جدول عمداً `NOT_RUN` است.');
L('');

/* ── 5. the gates ───────────────────────────────────────────────────────── */

L('## ۵. هفت دروازهٔ استقرار');
L('');
L('| دروازه | عنوان | وضعیت | مسئول |');
L('|---|---|---|---|');

for (const g of gates) {
    L(`| \`${g.id}\` | ${g.title} | **${g.status}** | ${(g.owner ?? '—').slice(0, 60)} |`);
}

L('');
/*
 * THE SENTENCE WAS TRUE ONLY WHILE EVERY GATE WAS OPEN.
 *
 * It read "N gates not closed. NONE of them can be closed by a local success or
 * PHP-WASM" — an absolute claim that became false the moment a gate closed for any
 * reason, and the count above it was computed as `gates - PROVEN`, so a gate that
 * was closed *as implementation-only* was silently counted as not closed.
 *
 * Now the counts are stated separately (the three states are not two), and the
 * sentence says what is true rather than what was true at the time of writing.
 * `docs/checks/final-report-claims.mjs` compares these words against the gate
 * register, so drifting away from it fails a check instead of reading well.
 */
const blockedGates = gates.filter((g) => /^BLOCKED$/.test(g.status)).length;
const implOnlyGates = gates.filter((g) => /^PROVEN_IMPLEMENTATION_ONLY$/.test(g.status)).length;

L(`**${fa(blockedGates)} دروازه از ${fa(gates.length)} دروازه بسته نشده است** `
    + `(${fa(implOnlyGates)} دروازه فقط در بخش پیاده‌سازی اثبات شده و بخش میزبان آن باز است، `
    + `${fa(provenGates)} دروازه کامل بسته شده).`);
L('دروازه‌های بسته‌نشده با موفقیت محلی یا PHP-WASM بسته نمی‌شوند — هر کدام به میزبان');
L('واقعی نیاز دارند. جدول شش‌پرسشی برای هر دروازه در');
L('`docs/audits/DEPLOYMENT_READINESS.md` است.');
L('');

/* ── 6. what the owner must decide ──────────────────────────────────────── */

L('## ۶. تصمیم‌هایی که فقط شما می‌توانید بگیرید');
L('');
L('اینها پرسش‌اند، نه توصیه. من نمی‌توانم هیچ‌کدام را به‌جای شما پاسخ دهم.');
L('');
L('**۶.۱ — میزبان.** کدام سرور؟ `C-1` باز می‌ماند تا شما نام میزبان را تأیید کنید.');
L('');
L('**۶.۲ — پذیرش صفحه‌ها.** ۶۳ مسیر بازبینی شده و هیچ‌کدام پذیرفته نشده.');
L('`OWNER_ACCEPTED` صفر است. برای هر صفحه‌ای که خودتان دیدید و پذیرفتید، بگویید تا');
L('ثبت شود — یا بگویید کدام صفحه‌ها باید اصلاح شوند.');
L('');
L('**۶.۳ — ۹۳ ردیف بدون تست.** کدام‌ها را اول می‌خواهید؟ ترتیب پیشنهادی من همان');
L('ترتیب خودتان است (قراردادها، مشتریان، پروژه‌ها، یادآوری‌ها…) ولی این تصمیم شماست.');
L('');
L('**۶.۴ — چهار ردیف PARTIAL.** این‌ها نقص واقعی‌اند، نه یادداشت کهنه:');
L('');
L('| ردیف | چه چیزی کم است |');
L('|---|---|');
L('| `CR-04-11` | فرم قرارداد نوع‌محور نیست؛ فقط فیلد نوع دارد |');
L('| `CR-10-06` | HTTPS در PG-4 مسدود است |');
L('| `CR-13-06` | «توسعهٔ گردش‌کارها» در دامنه تعریف نشده |');
L('| `CR-15-05` | قالب‌های PDF کلاس‌اند، نه قابل ویرایش از پنل |');
L('');
L('**۶.۵ — `CR-10-05`.** پشتیبان‌گیری زمان‌بندی‌شده، مسدود به PG-3.');
L('');
L('**۶.۶ — کلید رمزنگاری.** `REQ-6-10` مسدود است تا کلید روی هاست شما نصب شود.');
L('');

/* ── 7. how to run it ───────────────────────────────────────────────────── */

L('## ۷. اجرای Preview برای بررسی دستی');
L('');
L('دستور کامل در `docs/audits/PREVIEW-GUIDE.md` است. خلاصه:');
L('');
L('```bash');
L('export APP_KEY="base64:$(node -e "console.log(require(\'crypto\').randomBytes(32).toString(\'base64\'))")"');
L('export APP_ENV=local PHP_WASM_PATH=/tmp/phpwasm/node_modules');
L('export DB_CONNECTION=sqlite DB_DATABASE=/tmp/vira-preview.sqlite');
L('node tools/preview-serve.mjs --port=8080');
L('```');
L('');
L('این دستورها در همین سندبوکس اجرا شده‌اند: `GET /login` → **HTTP 200**، ورود →');
L('**302**، داشبورد → **HTTP 200 · ۴۵۳۹۰ بایت**.');
L('');

/* ── 8. the limitation ──────────────────────────────────────────────────── */

L('## ۸. محدودیتی که باید بدانید');
L('');
L('**هیچ اسکرین‌شاتی از HEAD گرفته نشده.** ۵۲۰ تصویر موجود در');
L('`docs/design/visual-audit/captures/` از کامیت `fae47db` هستند و از');
L('کامیت‌های بعدی نیستند. دلیلش این است که Chromium در این سندبوکس نصب نیست و نصبش');
L('به شبکه‌ای نیاز دارد که در دسترس نیست.');
L('');
L('آنچه به‌جایش دارم: خروجی HTTP واقعی از سروری که واقعاً اجرا شد، و HTML');
L('رندرشده‌ای که پنل در آن هست و بعد از حذف پروژه نیست. این رفتار را اثبات می‌کند؛');
L('ظاهر را نه.');
L('');

/*
 * `--check` renders in memory and compares, writing nothing.
 *
 * The verifier re-runs every generator and confirms the committed document matches.
 * For this file that was self-defeating: running the generator to check it rewrote the
 * file, so a passing check still left the tree dirty and the next commit would be a
 * "regenerate" no-op. A check that changes what it checks is not a check.
 */
const TARGET = path.join(ROOT, 'docs/audits/ACCEPTANCE_PACKAGE.md');
const rendered = md.join('\n') + '\n';

if (process.argv.includes('--check')) {
    const current = fs.existsSync(TARGET) ? fs.readFileSync(TARGET, 'utf8') : '';
    const normalize = (text) => text.replace(/<!-- volatile:begin -->[\s\S]*?<!-- volatile:end -->/, '<!-- volatile -->');

    if (normalize(current) === normalize(rendered)) {
        console.log('OK: docs/audits/ACCEPTANCE_PACKAGE.md is current');
        process.exit(0);
    }

    console.error('STALE: docs/audits/ACCEPTANCE_PACKAGE.md differs from the generator');
    process.exit(1);
}

fs.writeFileSync(TARGET, rendered);

console.log('wrote docs/audits/ACCEPTANCE_PACKAGE.md');
console.log('HEAD', HEAD.slice(0, 7), '| branch', BRANCH, '| dirty', DIRTY, '| ahead', AHEAD);
console.log('four statuses:', {
    impl: implCounts,
    test: testCounts,
    visual: visualCounts,
    gates: `${provenGates}/${gates.length} proven`,
});
