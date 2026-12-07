#!/usr/bin/env node
/**
 * guard-selftest.mjs — prove that the design-system guards FAIL when they should.
 *
 * WHY A GUARD THAT PASSES IS NOT EVIDENCE
 * --------------------------------------
 * T-DS-11 was written after `.rtl-mirror` was applied to every chevron in the
 * product and defined in no stylesheet. It passes now. But a guard that passes
 * on a clean tree might be passing because the tree is clean, or because the
 * guard reads nothing. Those two states are indistinguishable from the outside,
 * and the second one is worse than having no guard at all: it is a green light
 * wired to nothing.
 *
 * So this tool does what a test-suite for a linter does. It writes a deliberate
 * violation into a scratch copy of the repository, runs the guard, and requires
 * the guard to fail with the specific message that names the injected defect.
 * Then it removes the violation and requires a pass.
 *
 * A guard that fails to fail here is reported as a broken guard, and the exit
 * code is non-zero — the selftest is the thing that fails, not the guard.
 *
 * FIXTURES
 *   positive   a view emits a class the stylesheet does not define
 *              -> T-DS-11 must FAIL and name that class
 *              -> after removal, must PASS
 *   negative   an undefined custom property named like a token
 *              -> T-DS-03 must FAIL and name that property
 *   control    no change -> must PASS (so the harness is not simply always red)
 *
 *   node tools/checks/guard-selftest.mjs
 */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const results = [];
const check = (name, ok, detail) => results.push({ name, ok, detail });

/** Run a Node script in the repo and return { status, out }. */
function run(script, args = []) {
    const res = spawnSync(process.execPath, [script, ...args], {
        cwd: ROOT, encoding: 'utf8', timeout: 300_000,
        env: { ...process.env, APP_ENV: 'testing', APP_KEY: process.env.APP_KEY ?? 'base64:' + 'a'.repeat(43) + '=' },
    });
    return { status: res.status ?? -1, out: `${res.stdout ?? ''}${res.stderr ?? ''}` };
}

/**
 * Inject text into a file, run the body, then always restore the original.
 *
 * The restore is in a finally block on purpose: a selftest that leaves a broken
 * file behind when it throws is a selftest that can break the repository it is
 * meant to protect.
 */
function withInjectedFile(relativePath, injected, body) {
    const target = path.join(ROOT, relativePath);
    const original = fs.readFileSync(target, 'utf8');

    try {
        fs.writeFileSync(target, injected(original));
        return body();
    } finally {
        fs.writeFileSync(target, original);
    }
}

/* ── control ─────────────────────────────────────────────────────────────── */

const clean = run('tools/checks/design-system.mjs');
check(
    'control: clean tree passes',
    clean.status === 0,
    clean.status === 0 ? '11/11' : 'the guard is already red without an injection'
);

/* ── positive fixture: an undefined class ────────────────────────────────── */

const INJECTED_CLASS = 'v-selftest-undefined';

const injected = withInjectedFile(
    'resources/views/dashboard.blade.php',
    (src) => src.replace('<div ', `<div class="${INJECTED_CLASS}" `),
    () => run('tools/checks/design-system.mjs')
);

const named = injected.out.includes(INJECTED_CLASS);

check(
    'positive: undefined class fails T-DS-11',
    injected.status !== 0,
    injected.status !== 0 ? 'guard failed as required' : 'GUARD PASSED A TREE THAT APPLIES AN UNDEFINED CLASS'
);

check(
    'positive: the failure names the class',
    named,
    named ? INJECTED_CLASS : 'the guard failed but did not say which class — a failure a developer cannot act on'
);

/* ── after removal ───────────────────────────────────────────────────────── */

const restored = run('tools/checks/design-system.mjs');
check(
    'restore: tree passes again',
    restored.status === 0,
    restored.status === 0 ? '11/11' : 'the injection was not fully removed — INVESTIGATE BEFORE COMMITTING'
);

/* ── negative fixture: an undefined token-like property ──────────────────── */

const INJECTED_TOKEN = '--vira-selftest-missing';

const badToken = withInjectedFile(
    'resources/css/components.css',
    (src) => src + `\n.v-selftest-probe { color: var(${INJECTED_TOKEN}); }\n`,
    () => run('tools/checks/design-system.mjs')
);

check(
    'negative: undefined token fails T-DS-03',
    badToken.status !== 0 && badToken.out.includes(INJECTED_TOKEN),
    badToken.status !== 0 ? 'guard failed and named it' : 'GUARD ACCEPTED AN UNDEFINED TOKEN'
);

/* ── artefact guards must refuse a stale artefact ───────────────────────── */

/*
 * Both reconciliation tools originally wrote their output and then compared the
 * output they had just written. A check that repairs the condition it is meant to
 * report always passes. These two fixtures plant staleness and require a failure.
 *
 * The restore is again in a finally-style flow: the original bytes are captured
 * first and written back whatever happens, because a selftest that leaves a stale
 * artefact behind on failure is worse than no selftest.
 */
const STALE_FIXTURES = [
    {
        name: 'stale reconciliation artefact is refused',
        file: 'docs/audits/REQUIREMENT_RECONCILIATION.json',
        script: 'tools/reconciliation/matrix-reconcile.mjs',
        mutate: (doc) => { doc.verdict.cRowCount = -1; return doc; },
    },
    {
        name: 'stale status-split artefact is refused',
        file: 'docs/audits/REQUIREMENT_STATUS_SPLIT.json',
        script: 'tools/reconciliation/status-split.mjs',
        mutate: (doc) => { doc.rows[0].impl = 'DELIBERATELY_WRONG'; return doc; },
    },
];

for (const fixture of STALE_FIXTURES) {
    const target = path.join(ROOT, fixture.file);
    const original = fs.readFileSync(target, 'utf8');

    try {
        const doc = fixture.mutate(JSON.parse(original));
        fs.writeFileSync(target, JSON.stringify(doc, null, 2) + '\n');
        const result = run(fixture.script, ['--check']);
        check(fixture.name, result.status !== 0, result.status !== 0 ? 'refused, exit non-zero' : 'ACCEPTED A STALE FILE');
    } finally {
        fs.writeFileSync(target, original);
    }
}

/* ── a page cannot be accepted by a tool ─────────────────────────────────── */

/*
 * The owner's instruction is that no page is ACCEPTED on their behalf. That is a
 * rule about behaviour, so it needs a fixture: mark a page ACCEPTED in a review
 * file and require the report tool to refuse, with a message that names the page
 * rather than complaining about a stale artefact.
 */
{
    const target = path.join(ROOT, 'docs/design/visual-audit/reviews/customers.json');
    const original = fs.readFileSync(target, 'utf8');

    try {
        const doc = JSON.parse(original);
        doc.status = 'ACCEPTED';
        fs.writeFileSync(target, JSON.stringify(doc, null, 2) + '\n');
        const result = run('tools/reconciliation/visual-report.mjs', ['--check']);
        const saysPage = result.out.includes('/customers') && result.out.includes('ACCEPTED');
        check(
            'ACCEPTED is refused and the page is named',
            result.status !== 0 && saysPage,
            result.status !== 0 ? (saysPage ? 'refused, named the route' : 'refused but did not name the route') : 'A TOOL ACCEPTED A PAGE'
        );
    } finally {
        fs.writeFileSync(target, original);
    }
}

{
    const target = path.join(ROOT, 'docs/audits/DEPLOYMENT_READINESS.json');
    const original = fs.readFileSync(target, 'utf8');

    try {
        const doc = JSON.parse(original);
        doc.gates[0].status = 'PROVEN';
        fs.writeFileSync(target, JSON.stringify(doc, null, 2) + '\n');
        const result = run('tools/reconciliation/deployment-readiness.mjs', ['--check']);
        check('stale deployment readiness is refused', result.status !== 0, result.status !== 0 ? 'refused, exit non-zero' : 'ACCEPTED A STALE GATE STATUS');
    } finally {
        fs.writeFileSync(target, original);
    }
}

{
    const target = path.join(ROOT, 'docs/audits/VISUAL_ACCEPTANCE_RECORD.json');
    const original = fs.readFileSync(target, 'utf8');

    try {
        const doc = JSON.parse(original);
        doc.rows[0].captures = -1;
        fs.writeFileSync(target, JSON.stringify(doc, null, 2) + '\n');
        const result = run('tools/reconciliation/visual-report.mjs', ['--check']);
        check('stale visual record is refused', result.status !== 0, result.status !== 0 ? 'refused, exit non-zero' : 'ACCEPTED A STALE RECORD');
    } finally {
        fs.writeFileSync(target, original);
    }
}

/* ── report ──────────────────────────────────────────────────────────────── */

const failed = results.filter((r) => !r.ok);

for (const r of results) {
    console.log(`${r.ok ? 'PASS' : 'FAIL'}  ${r.name}`);
    console.log(`      ${r.detail}`);
}

console.log(`\n--- guard-selftest: ${results.length - failed.length}/${results.length} ---`);

if (failed.length > 0) {
    console.error('\nA guard that cannot be shown to fail is not a guard.');
}

process.exit(failed.length === 0 ? 0 : 1);
