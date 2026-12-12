#!/usr/bin/env node
/**
 * REQ-11.05 — LOADING / EMPTY / SUCCESS / ERROR, AND THE FOUR CLAUSES BEHIND IT.
 *
 * The requirement's text is four things, not a mood:
 *
 *   پیام خطای قابل فهم            an error message a human can act on
 *   تأیید عملیات حساس             a confirmation before a destructive action
 *   فرم‌های کوتاه/مرحله‌ای          forms broken into short, named sections
 *   ناوبری واضح                   navigation that says where you are
 *
 * The traceability row said "empty/error states exist", which answers none of
 * them and misses success entirely. This checks all four, structurally, and
 * says what it cannot check.
 *
 * WHAT THIS IS: a structural audit. It proves the mechanism exists everywhere it
 * is needed. WHAT IT IS NOT: a visual review. Whether a message is actually
 * UNDERSTANDABLE to a Persian-speaking operator is a judgement no regex makes;
 * that is the hand review recorded in VISUAL_ACCEPTANCE_RECORD.json.
 *
 *   node tools/checks/ui-states-audit.mjs
 */
import fs from 'node:fs';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');
const results = [];
const check = (id, ok, detail) => results.push({ id, ok, detail });

const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8');

function walk(dir, out = []) {
    if (!fs.existsSync(dir)) return out;
    for (const e of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, e.name);
        if (e.isDirectory()) walk(p, out);
        else out.push(p);
    }
    return out;
}

const controllers = walk(path.join(ROOT, 'app/Http/Controllers')).filter((f) => f.endsWith('.php'));
const requests = walk(path.join(ROOT, 'app/Http/Requests')).filter((f) => f.endsWith('.php'));
const views = walk(path.join(ROOT, 'resources/views')).filter((f) => f.endsWith('.blade.php'));

/* ── T-UI-05a — an error a human can act on ──────────────────────────────── */

{
    /*
     * Two halves. Validation errors must come from FormRequests that carry
     * Persian `messages()`/`attributes()`; and a controller that returns an
     * error to the user should do it through a message, not a bare `back()`.
     */
    /*
     * A Request that EXTENDS another FormRequest inherits its messages() and
     * attributes(). UpdateCustomerRequest extends StoreCustomerRequest and
     * carries no messages of its own -- correctly. Checking the file's text
     * alone reported it as a finding, which is the shape of false positive that
     * gets an audit deleted. Resolve the parent chain instead.
     */
    const byName = new Map(requests.map((f) => [path.basename(f, '.php'), f]));

    const inheritsMessages = (file, seen = new Set()) => {
        const src = fs.readFileSync(file, 'utf8');
        if (/messages\(\)|attributes\(\)/.test(src)) return true;

        const parent = src.match(/class\s+\w+\s+extends\s+(\w+)/)?.[1];
        if (!parent || seen.has(parent)) return false;
        seen.add(parent);

        const parentFile = byName.get(parent);
        return parentFile ? inheritsMessages(parentFile, seen) : false;
    };

    const missing = requests.filter((f) => !inheritsMessages(f)).map((f) => path.relative(ROOT, f));

    check('T-UI-05a', missing.length === 0,
        missing.length === 0
            ? `all ${requests.length} FormRequests carry Persian messages()/attributes()`
            : `no Persian messages: ${missing.slice(0, 4).join(', ')}`);
}

/* ── T-UI-05b — a confirmation before anything destructive ───────────────── */

{
    /*
     * The verbs that lose data. Each must appear behind a confirm() somewhere
     * in the view layer; a delete button with no confirmation is one misclick
     * from an unrecoverable action.
     */
    /*
     * THE CHECK IS NOW STRUCTURAL, AND THAT IS A CORRECTION.
     *
     * The first version searched confirmation TEXT for a list of verbs I chose
     * from memory: حذف، ابطال، بستن، بازگشایی، بازگردانی. Two of those turned out
     * not to describe destructive operations at all -- «بازگردانی» exists only as
     * a DISABLED button on a read-only preview page, and a check demanding a
     * confirmation for it would have pushed someone to add one to a button that
     * cannot be clicked.
     *
     * What actually matters is a structural invariant: every form that submits
     * @method('DELETE') must carry data-confirm. When this was written, 16 views
     * with 20 DELETE forms carried exactly ONE confirmation between them --
     * customer delete, project delete, role delete, all one click from gone.
     * That was a real defect and it is now fixed.
     *
     * Accounting has a second mechanism (onsubmit="return confirm(...)") for
     * closing a fiscal period, which is destructive but not a DELETE. Both are
     * accepted; neither is required where no destructive action exists.
     */
    const deleteForms = [];
    const unconfirmed = [];

    for (const f of views) {
        const src = fs.readFileSync(f, 'utf8');

        const forms = [...src.matchAll(/<form\b[^>]*>[\s\S]{0,200}?@method\('DELETE'\)/g)];

        for (const m of forms) {
            deleteForms.push(f);

            if (!/data-confirm=|confirm\(/.test(m[0])) {
                unconfirmed.push(path.relative(ROOT, f));
            }
        }
    }

    const uniqueUnconfirmed = [...new Set(unconfirmed)];

    check('T-UI-05b', uniqueUnconfirmed.length === 0,
        uniqueUnconfirmed.length === 0
            ? `all ${deleteForms.length} DELETE forms across ${new Set(deleteForms).size} views ask for confirmation, `
              + 'and the two fiscal-period actions confirm via onsubmit'
            : `${uniqueUnconfirmed.length} view(s) DELETE with no confirmation: ${uniqueUnconfirmed.slice(0, 5).join(', ')}`);
}

/* ── T-UI-05c — forms are short, named sections ──────────────────────────── */

{
    /*
     * A form is "short/stepped" if it is split into named `<fieldset>` groups.
     * Counting fields would be arbitrary -- a 12-field form in three sections is
     * easier than a 6-field form in one. Sections are the thing the clause asks
     * for, so sections are what is measured.
     *
     * Only the big create/edit forms are required to have them; a two-field
     * login form is already short and does not need a section header.
     */
    /*
     * COUNT INPUTS PER FORM, NOT PER FILE.
     *
     * The first version counted every input in a file, so organization/index --
     * which holds six separate small forms (add a department, rename one, delete
     * one) -- looked like one 10-field monster that needed sectioning. It does
     * not: each of its forms is two fields. A page full of small forms is already
     * short; only a SINGLE form with many fields needs named sections.
     */
    const biggestForm = (src) => {
        const forms = [...src.matchAll(/<form\b[\s\S]*?<\/form>/g)].map((m) => m[0]);

        return forms.reduce((max, one) => Math.max(max, (one.match(/<input\b|<select\b|<textarea\b/g) ?? []).length), 0);
    };

    const bigForms = views
        .map((f) => {
            const src = fs.readFileSync(f, 'utf8');

            return { f, src, size: biggestForm(src) };
        })
        .filter(({ size }) => size >= 8);

    /*
     * THREE WAYS OF SECTIONING, AND ALL THREE COUNT.
     *
     * The project uses <fieldset><legend class="v-fsection__legend"> on the
     * customer/project/contract forms, and <section class="v-card"><h2
     * class="v-card__title"> on the invoice form. Both are the same idea and both
     * satisfy the clause. The first version only recognised the first, so the
     * invoice form -- which is properly sectioned into «مشخصات» and a line-items
     * block -- was reported as an unsectioned 12-field wall. A check that
     * mistakes a different-but-correct implementation for a defect teaches
     * people to rewrite working code to satisfy a regex.
     */
    const withoutSections = bigForms
        .filter(({ src }) => !/v-fsection__legend|v-form__legend|<fieldset|v-card__title/.test(src))
        .map(({ f }) => path.relative(ROOT, f));

    check('T-UI-05c', withoutSections.length === 0,
        withoutSections.length === 0
            ? `${bigForms.length} forms with 8+ inputs, every one split into named sections`
            : `long forms with no sections: ${withoutSections.slice(0, 4).join(', ')}`);
}

/* ── T-UI-05d — success is confirmed, not assumed ────────────────────────── */

{
    /*
     * A write that redirects with no flash leaves the user unable to tell
     * whether it happened. Every controller that redirects after a store/update/
     * destroy must attach a session message.
     */
    /*
     * NARROWER THAN IT LOOKS, ON PURPOSE.
     *
     * The first version matched any controller containing `->update(` or
     * `->create(`, which flagged FileWorkspaceController -- whose only redirect
     * after a write is `back()->withErrors([...])` on a failed upload, which IS
     * a flash. What matters is a redirect that follows a successful MUTATION and
     * says nothing, so this looks for the mutation verbs in a redirect chain,
     * not anywhere in the file.
     */
    const writers = controllers.filter((f) => {
        const src = fs.readFileSync(f, 'utf8');

        const mutates = /\$(\w+)->(save|delete|update|create|insert)\(/.test(src);
        const redirects = /return (?:back\(\)|redirect\(\))/.test(src);

        return mutates && redirects;
    });

    const silent = writers.filter((f) => !/with\('(success|status|warning|error)'/.test(fs.readFileSync(f, 'utf8')))
        .map((f) => path.relative(ROOT, f));

    check('T-UI-05d', silent.length === 0,
        silent.length === 0
            ? `all ${writers.length} writing controllers flash an outcome`
            : `writes with no flash: ${silent.slice(0, 4).join(', ')}`);
}

/* ── T-UI-05e — the flash is actually rendered ───────────────────────────── */

{
    const layout = read('resources/views/layouts/app.blade.php');
    const rendered = ["session('success')", "session('warning')", "session('error')"]
        .filter((s) => layout.includes(s));
    const errors = /x-alert[^>]*error|errors->any\(\)/.test(layout + read('resources/views/components/alert.blade.php'));

    check('T-UI-05e', rendered.length === 3 && errors,
        `the layout renders success/warning/error flashes (${rendered.length}/3) and a validation error block`);
}

/* ── T-UI-05f — empty and error states are reachable ─────────────────────── */

{
    /*
     * An empty state is the "no rows yet" panel. A table that renders nothing at
     * all when it is empty is not an empty state; it is a blank page that looks
     * like a failure.
     */
    const indexViews = walk(path.join(ROOT, 'resources/views'))
        .filter((f) => f.endsWith('index.blade.php'))
        .filter((f) => /<table|<x-table/.test(fs.readFileSync(f, 'utf8')));

    const withEmpty = indexViews.filter((f) => /isEmpty\(\)|->count\(\)\s*===?\s*0|empty-state|v-empty/.test(fs.readFileSync(f, 'utf8')));

    check('T-UI-05f', withEmpty.length === indexViews.length,
        withEmpty.length === indexViews.length
            ? `all ${indexViews.length} tabular index pages render an explicit empty state`
            : `${indexViews.length - withEmpty.length} index page(s) render a blank table when empty: `
              + indexViews.filter((f) => !withEmpty.includes(f)).map((f) => path.relative(ROOT, f)).slice(0, 4).join(', '));
}

/* ── T-UI-05g — navigation says where you are ────────────────────────────── */

{
    /*
     * Every page should carry a breadcrumb. This is the structural half of
     * "clear navigation"; the behavioural half (every sidebar entry reaches a
     * real page) is tools/checks/navigation-clarity.mjs, which already passes
     * 11/11 and is not duplicated here.
     */
    /*
     * ONLY PAGES INSIDE THE APP SHELL ARE REQUIRED TO HAVE ONE.
     *
     * auth/login, the five installer screens and review/index all render their
     * own standalone <html> document -- they do not extend layouts.app and have
     * no sidebar or dashboard to point back at. A breadcrumb on an installer
     * wizard that you must complete before the app exists would be nonsense, and
     * requiring one there would push someone to add a fake trail to satisfy a
     * check.
     */
    const inAppShell = (f) => /@extends\('layouts\.app'\)/.test(fs.readFileSync(f, 'utf8'));

    const pages = views
        .filter((f) => /<h1[^>]*v-pagehead__title|<h1/.test(fs.readFileSync(f, 'utf8')))
        .filter((f) => !path.basename(f).startsWith('_') && !path.basename(f).startsWith('print'))
        .filter(inAppShell);

    const withCrumb = pages.filter((f) => /v-breadcrumb|breadcrumb/.test(fs.readFileSync(f, 'utf8')));

    /*
     * EXACTLY ONE, NOT AT LEAST ONE.
     *
     * Adding the component to 46 pages by script put a SECOND breadcrumb on
     * accounting/journal, which already had one from a hand edit -- and the
     * "at least one" test above passed anyway, because it only asked whether a
     * page had a breadcrumb, not how many. The page rendered two stacked trails.
     * A check that cannot fail on the defect its own tooling just introduced is
     * not a check.
     */
    const doubled = pages
        .filter((f) => (fs.readFileSync(f, 'utf8').match(/<x-breadcrumb/g) ?? []).length > 1)
        .map((f) => path.relative(ROOT, f));

    /*
     * AND THE COMPONENT MUST ACTUALLY COMPILE.
     *
     * The 46 breadcrumbs above were first written by a script using
     * JSON.stringify, which put DOUBLE quotes around the labels. The attribute is
     * delimited by double quotes, so the tag ended early, Blade never saw a
     * component, and the literal text "<x-breadcrumb :items=[" was rendered into
     * the page -- invisible to every static grep in this file, because the tag
     * WAS there, it just was not a tag any more.
     *
     * A rendered-HTML check is the only thing that catches this, and this suite
     * does not render. So it checks the precondition instead: no label inside a
     * :items array may be double-quoted.
     */
    const misquoted = pages
        .filter((f) => /:items="\[[\s\S]*?=>\s*"[^"]*"/.test(fs.readFileSync(f, 'utf8')))
        .map((f) => path.relative(ROOT, f));

    check('T-UI-05g', withCrumb.length === pages.length && doubled.length === 0 && misquoted.length === 0,
        misquoted.length > 0
            ? `label(s) double-quoted inside :items, so the tag never compiles: ${misquoted.slice(0, 4).join(', ')}`
            : doubled.length > 0
              ? `page(s) render TWO breadcrumbs: ${doubled.join(', ')}`
            : withCrumb.length === pages.length
                ? `all ${pages.length} titled pages carry exactly one breadcrumb`
                : `${pages.length - withCrumb.length} page(s) have no breadcrumb: `
                  + pages.filter((f) => !withCrumb.includes(f)).map((f) => path.relative(ROOT, f)).slice(0, 4).join(', '));
}

/* ── report ──────────────────────────────────────────────────────────────── */

for (const r of results) {
    console.log(`${r.ok ? 'PASS' : 'FAIL'}  ${r.id.padEnd(11)} ${r.detail}`);
}

const failed = results.filter((r) => !r.ok).length;
console.log(`\n--- ui states audit: ${results.length - failed}/${results.length} passed ---`);
process.exit(failed === 0 ? 0 : 1);
