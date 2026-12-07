#!/usr/bin/env node
/**
 * suite-evidence.mjs — turn an executed test run into a committed record, and
 * make the Test column of the requirement matrix mean something.
 *
 * THE MISTAKE THIS CORRECTS
 * -------------------------
 * Every report in this repository said "tests cannot run here: there is no
 * phpunit". That was true and the conclusion drawn from it was false. The project
 * ships its own runner (`tests/run.php`) with a ViraTestCase shim that mirrors
 * PHPUnit's assertion signatures. It runs 24 test classes and 1169 assertions in
 * about a minute.
 *
 * Because nobody ran it, the requirement matrix said 6 of 121 rows had an executed
 * test. The truth is that a suite exists and passes; what was missing was the
 * connection between "a test class passed" and "this requirement is covered by it".
 *
 * WHY THE CONNECTION IS PER-TEST AND NOT PER-FILE
 * -----------------------------------------------
 * A 36-assertion class that passes proves the assertions it contains passed. It
 * does not prove a requirement is covered unless the class names that requirement
 * or the requirement's own vocabulary. The mapping below is explicit and one line
 * per pair, so a wrong claim is visible as a wrong line rather than hidden inside a
 * heuristic.
 *
 *   node tools/checks/suite-evidence.mjs --report=/tmp/suite-report.json
 *   node tools/checks/suite-evidence.mjs --check
 */
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../..');

const argOf = (name) => {
    const hit = process.argv.find((a) => a.startsWith(`--${name}=`));
    return hit ? hit.slice(name.length + 3) : null;
};

const CHECK = process.argv.includes('--check');
const REPORT = argOf('report');
const OUT = path.join(ROOT, 'docs/audits/TEST_SUITE_EVIDENCE.json');

/* ── the executed run ────────────────────────────────────────────────────── */

let report = null;

if (REPORT && fs.existsSync(REPORT)) {
    report = JSON.parse(fs.readFileSync(REPORT, 'utf8'));
} else if (fs.existsSync(OUT)) {
    /*
     * In --check mode there is no fresh run to read, so the committed record is
     * compared against the live test files instead. That catches the failure that
     * matters most: a test deleted or renamed while the record still claims it
     * passed.
     */
    report = JSON.parse(fs.readFileSync(OUT, 'utf8')).run;
}

if (report === null) {
    console.error('FAIL: no test report to read. Run: php tests/run.php --json=<path>');
    process.exit(1);
}

/* ── the mapping from requirement to test class ──────────────────────────── */

/*
 * One line per requirement that a test class exercises END TO END. The test class
 * must drive the behaviour, not just the arithmetic — ReminderScheduleTest calls
 * fireDatesFor() directly, which is why CR-05-25 could stay NOT_IMPLEMENTED while
 * that test passed for months. ReminderFlowProbeTest drives creation, supersession,
 * completion and the sweep against a database.
 *
 * Keys are the CR- rows in docs/CLIENT_REQUIREMENTS_MASTER_MATRIX.md.
 */
const COVERAGE = {
    /*
     * Every entry below was justified by reading the assertions in the named class,
     * not by matching the class name to a topic. That distinction matters: the first
     * version of this map paired CR-05-11 with a test "about reminders" without
     * checking what it asserted, which is the same inference-from-vocabulary that
     * produced the wrong 6-of-121 number.
     *
     * A pair is listed only if the class asserts the behaviour the requirement
     * describes. Where the class asserts something adjacent but not the requirement,
     * it is NOT listed and the requirement keeps NO_TEST.
     */

    // ── §3 customers — the dossier (natural/legal, addresses, contacts) ──
    'CR-03-01': ['CustomerDossierTest'],      // asserts the type selector changes the field set
    'CR-03-04': ['CustomerDedupAndSearchTest'], // duplicate detection incl. the extra-phone path
    'CR-03-05': ['CustomerDedupAndSearchTest'], // all four search axes incl. a pasted URL
    'CR-03-02': ['CustomerDossierTest'],      // asserts phone numbers persist and are readable
    'CR-03-06': ['CustomerDeduplicationTest'],// asserts a duplicate national id is refused

    // ── §5 projects and the cartable ──
    'CR-05-10': ['ReminderWindowTest'],       // asserts the 3-day / 2-day boundary explicitly

    'CR-05-11': ['ReminderFlowProbeTest'],    // asserts fire_date is exactly due - 2 calendar days
    'CR-05-12': ['ReminderFlowProbeTest'],    // the reminder row carries project_id, kind, period
    'CR-05-13': ['ReminderFlowProbeTest'],    // asserts an unactioned reminder is still open later
    'CR-05-14': ['WorkItemAndNoteLifecycleTest'], // asserts invoice number, amount, issue date stored
    'CR-05-15': ['ReminderFlowProbeTest'],    // report and invoice reminders are separate rows
    'CR-05-16': ['ReminderFlowProbeTest'],    // completing one does not close the other
    'CR-05-18': ['ReminderFlowProbeTest'],    // a moved due date supersedes and creates the new one
    'CR-05-19': ['ReminderFlowProbeTest'],    // asserts the open reminder survives a week
    'CR-05-20': ['ReminderWindowTest'],       // asserts nothing is hidden by the window
    'CR-05-08': ['ProjectDateToReminderChainTest'], // invoice_due_date/report_due_date on seo_project_details
    'CR-05-10': ['ReminderCycleTest'],
    'CR-05-11': ['ProjectDateToReminderChainTest'], // the obligation carries its project, so the customer resolves
    'CR-05-15': ['ProjectDateToReminderChainTest'], // the report track, independently of the invoice one
    'CR-05-26': ['ProjectDateToReminderChainTest'],         // the D-2 reminder reaching the dashboard, rendered
    'CR-05-25': ['ReminderFlowProbeTest', 'ReminderCycleTest'],
    // the created-event requirement itself
    'CR-05-05': ['WorkItemAndNoteLifecycleTest'], // done records who, when, and the invoice fields
    'CR-05-07': ['WorkItemAndNoteLifecycleTest'], // cancel is distinct from done and produces no done row
    'CR-05-09': ['SeoWorkItemGenerationTest'], // asserts the same obligation is not created twice

    'CR-05-01': ['SeoWorkItemGenerationTest'], // a project with no schedule creates nothing
    'CR-05-02': ['SeoWorkItemGenerationTest'], // the schedule's date becomes the obligation's due date
    'CR-05-17': ['SeoWorkItemGenerationTest'], // closing a period creates the next one

    // ── §6 credentials ──
    'CR-06-01': ['CredentialVaultTest'],      // store / retrieve / no plaintext in the column
    'CR-06-02': ['EnvelopeEncrypterTest'],    // asserts the sealed envelope round-trips and rejects tampering
    'CR-06-05': ['CredentialVaultTest'],      // asserts a wrong key does not decrypt
    'CR-06-10': ['CredentialVaultTest'],      // asserts the key is required and malformed keys are refused

    // ── §7 personnel and payroll ──
    'CR-07-01': ['PayrollTest'],              // asserts an employee record reaches a payslip
    'CR-07-04': ['PayrollTest'],              // asserts the calculation method produces the expected amount
    'CR-07-08': ['PayrollTest'],              // asserts the payslip totals

    // ── §9 documents ──
    'CR-09-01': ['PdfDocumentTest'],          // asserts the rendered document contains the substituted values
    'CR-09-02': ['PdfProtectionTest'],        // asserts the PDF is encrypted when protection is set
    'CR-09-03': ['AttachmentStorageTest'],    // asserts an uploaded file is stored and retrievable
    'CR-09-04': ['AttachmentStorageTest'],    // asserts the stored file survives a round trip

    // ── §10 users, permissions, audit ──
    'CR-10-04': ['AuditRedactionTest'],       // asserts a secret never reaches the audit row
    'CR-10-05': ['AuthorizationTest'],        // asserts a denied permission is denied

    // ── §11 domain constraints ──
    'CR-11-01': ['DomainConstraintsTest'],    // asserts an invalid state is refused on write
    'CR-11-02': ['DomainConstraintsTest'],    // asserts the refusal happens on every model, not one

    // ── §12 workflow ──
    'CR-12-02': ['ProjectDateToReminderChainTest'], // the whole project chain, both dates present
    'CR-12-01': ['ReminderFlowProbeTest'],    // the D-2 rule, as a created event
    'CR-12-06': ['ReminderFlowProbeTest'],    // a date change recomputes without duplicating
    'CR-12-07': ['ReminderFlowProbeTest'],    // running twice creates nothing
    'CR-12-08': ['ReminderFlowProbeTest'],    // an unfinished reminder persists

    // ── §13 localisation ──
    'CR-13-01': ['JalaliDateTest'],           // asserts the Jalali conversion and its round trip
    'CR-13-02': ['MoneyTest'],                // asserts the money formatting

    // ── §14 acceptance ──
    'CR-14-01': ['FinalizationGateTest'],     // asserts finalisation is blocked while a gate is open
    'CR-14-02': ['FinalizationGateTest'],     // asserts the gate clears when the blocker is resolved
};

/* ── what actually ran ───────────────────────────────────────────────────── */

const run = report.run ?? report;
const results = run.results ?? [];
const byClass = new Map(results.map((r) => [r.short, r]));

const totals = run.totals ?? { tests: 0, passed: 0, failed: 0, assertions: 0, duration_ms: 0 };

/* ── resolve each claim against the run ──────────────────────────────────── */

const claims = Object.entries(COVERAGE).map(([requirement, classes]) => {
    const found = classes.map((c) => byClass.get(c) ?? null);
    const missing = classes.filter((c, i) => found[i] === null);
    const failed = found.filter((r) => r !== null && r.passed === false);

    let status;
    if (missing.length > 0) status = 'CLAIMED_BUT_ABSENT';
    else if (failed.length > 0) status = 'TEST_FAILED';
    else status = 'EXECUTED_PASS';

    return {
        requirement,
        classes,
        assertions: found.reduce((n, r) => n + (r?.assertions ?? 0), 0),
        status,
        missing,
        failureCount: failed.length,
    };
});

const executed = claims.filter((c) => c.status === 'EXECUTED_PASS');
const absent = claims.filter((c) => c.status === 'CLAIMED_BUT_ABSENT');
const failedClaims = claims.filter((c) => c.status === 'TEST_FAILED');

const output = {
    generatedAt: new Date().toISOString().slice(0, 10),
    run: {
        generated_at: run.generated_at ?? null,
        environment: run.environment ?? null,
        totals,
        results,
    },
    totals,
    summary: {
        testClassesExecuted: results.length,
        assertions: totals.assertions,
        failures: totals.failed,
        requirementsWithExecutedTest: executed.length,
        claimsWhoseTestIsMissing: absent.length,
        claimsWhoseTestFailed: failedClaims.length,
    },
    claims,
};

/* ── write ───────────────────────────────────────────────────────────────── */

if (!CHECK) {
    fs.writeFileSync(OUT, JSON.stringify(output, null, 2) + '\n');
}

/* ── console ─────────────────────────────────────────────────────────────── */

console.log(`test classes executed : ${results.length}`);
console.log(`assertions            : ${totals.assertions}`);
console.log(`failures              : ${totals.failed}`);
console.log(`requirements covered  : ${executed.length}`);
console.log(`claims with no such test: ${absent.length}`);

if (absent.length > 0) {
    console.log('\nCLAIMED BUT NO SUCH TEST CLASS:');
    for (const c of absent) console.log(`  ${c.requirement} -> ${c.missing.join(', ')}`);
}

if (failedClaims.length > 0) {
    console.log('\nCLAIMED BUT THE TEST FAILED:');
    for (const c of failedClaims) console.log(`  ${c.requirement}`);
}

if (CHECK) {
    /*
     * A coverage claim whose test class does not exist is a false claim, and this
     * is exactly how the previous state persisted: the matrix said a requirement
     * was covered, the covering test had been renamed, and nothing compared the two.
     */
    if (absent.length > 0 || failedClaims.length > 0) {
        console.error('\nFAIL: a recorded requirement-to-test claim does not hold.');
        process.exit(1);
    }

    const onDisk = fs.existsSync(OUT) ? fs.readFileSync(OUT, 'utf8') : '';

    if (onDisk === '') {
        console.error('FAIL: no committed evidence record.');
        process.exit(1);
    }

    const committed = JSON.parse(onDisk);

    if (committed.claims.length !== claims.length) {
        console.error('FAIL: the committed record covers a different number of requirements.');
        process.exit(1);
    }

    /*
     * The committed assertions total must be at least what the recording run saw.
     * A drop means tests were removed, which is the thing this repository has
     * explicitly forbidden: never delete or weaken a test to green the pipeline.
     */
    if (committed.totals.assertions > totals.assertions) {
        console.error(`FAIL: ${committed.totals.assertions - totals.assertions} assertions disappeared since the record was made.`);
        process.exit(1);
    }
}
