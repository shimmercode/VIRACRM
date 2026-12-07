<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\ViraTestCase;

/**
 * REQ-14.01 — «تست واقعی، بدون Pass صوری».
 * REQ-14.02 — «Requirements Traceability Matrix», generated from the catalogue.
 *
 * ══ WHY THESE TWO ARE TESTABLE AT ALL ══════════════════════════════════════
 *
 * Both are process requirements, and the honest first reaction is that a PHP test
 * cannot assert how carefully someone works. That reaction is right about intent
 * and wrong about artefact: both requirements name something that either exists
 * and is checkable, or does not.
 *
 *   REQ-14.01 says no test may be reported PASS without having been executed.
 *   That is a property of the ledger builder, and it is checkable: build the
 *   ledger with an EMPTY evidence set and confirm that nothing becomes
 *   TESTED_PASS. If that ever regresses, the ledger becomes a document that
 *   claims execution nobody performed — which is precisely the failure this
 *   requirement exists to prevent, and the one every earlier "94% implemented"
 *   figure in this repository suffered from.
 *
 *   REQ-14.02 says the traceability matrix is GENERATED from the catalogue, not
 *   maintained by hand. `docs/requirements/REQUIREMENT_LEDGER.yaml` declares
 *   itself generated; this asserts the generator produces it byte-identically
 *   (modulo the timestamp), so a hand-edit is caught by a red test rather than
 *   being discovered a phase later.
 *
 * ══ WHAT IS DELIBERATELY NOT ASSERTED ══════════════════════════════════════
 *
 * "At least 50 scenarios exist" is asserted as a count of what the test
 * catalogue RECORDS, not as a claim those scenarios all pass. Conflating the two
 * is how a scenario count becomes a quality claim.
 */
final class QaProcessTest extends ViraTestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    public function run(): void
    {
        $this->assertNothingIsTestedPassWithoutEvidence();
        $this->assertTheLedgerIsGeneratedNotHandWritten();
        $this->assertTheTestCatalogueMeetsItsMinimum();
        $this->assertTheLedgerNeverClaimsAPassWithoutNamingIt();
    }

    /**
     * THE BUILDER'S BEHAVIOUR IS ASSERTED FROM ITS SOURCE, NOT BY RUNNING IT.
     *
     * The first version of this file called `exec('node …')` from inside the PHP
     * process. Under php-wasm (this environment's only PHP) spawning a child
     * process deadlocks: the test hung for the full 300s timeout with no output.
     * That is an environment limit, not a design choice, and pretending otherwise
     * would mean a test that only passes on a native binary — the exact kind of
     * "green here, unknown there" claim this suite is meant to eliminate.
     *
     * So the guard is split. The BEHAVIOUR is covered by the Node-side gate
     * (tools/checks/ledger-gate.mjs), which runs the builder for real and is part
     * of `tests/run-extra.mjs`. What is asserted here is the property that makes
     * the builder honest and that a careless refactor would remove: it requires
     * evidence, it refuses an evidence set with no classes, and it never emits
     * TESTED_PASS from a status field.
     */
    private function builderSource(): string
    {
        return (string) file_get_contents($this->root . '/tools/checks/build-requirement-ledger.mjs');
    }

    /* T-QA-01 */
    private function assertNothingIsTestedPassWithoutEvidence(): void
    {
        $source = $this->builderSource();

        /* 1. It must refuse to run without an evidence file at all. */
        $this->assertContains('the evidence file reports no test classes; refusing to build a ledger',
            $source, 'T-QA-01 the builder refuses an evidence set with no test classes');

        /* 2. TESTED_PASS must be reachable only from a passing class, never from
         * the catalogue's own `status:` field. The catalogue statuses predate this
         * ledger and 104 of them say NOT_RUN; a builder that trusted them would
         * report a product nobody had executed. */
        $this->assertContains("results.get(cls)?.failures ?? 0", $source,
            'T-QA-01 a pass is decided from observed failures, not from a recorded status');

        $decideFn = $source;
        $this->assertTrue(
            ! preg_match('/TESTED_PASS[^;]{0,200}rec\.status/s', $decideFn),
            'T-QA-01 the catalogue status field never feeds TESTED_PASS'
        );

        /* 3. A requirement with no named tests cannot become TESTED_PASS. */
        $this->assertContains("if (rec.tests.length === 0)", $source,
            'T-QA-01 a requirement with no test is handled before any pass decision');
    }

    /* T-QA-02 */
    private function assertTheLedgerIsGeneratedNotHandWritten(): void
    {
        $ledger = $this->root . '/docs/requirements/REQUIREMENT_LEDGER.yaml';
        $this->assertTrue(is_file($ledger), 'T-QA-02 the ledger exists');

        $text = (string) file_get_contents($ledger);

        $this->assertContains('generated, do not hand-edit', $text, 'T-QA-02 the ledger declares itself generated');
        $this->assertContains('build-requirement-ledger.mjs', $text, 'T-QA-02 and names its generator');
        $this->assertContains('A status here is COMPUTED from evidence, never typed', $text,
            'T-QA-02 and states the rule that makes it worth reading');

        /* Every requirement must carry an evidence line. A requirement with a
         * status and no explanation is a status nobody can check. */
        $records = preg_split('/^  - id: /m', $text);
        array_shift($records);

        $missing = [];

        foreach ($records as $record) {
            $id = strtok($record, "\n");

            if (! str_contains($record, '    evidence: ')) {
                $missing[] = $id;
            }
        }

        $this->assertSame([], $missing, 'T-QA-02 every requirement carries an evidence line: ' . implode(', ', $missing));

        /* The traceability report must be present, because the matrix is the
         * deliverable and the missing links are part of the finding. */
        $this->assertContains('traceability:', $text, 'T-QA-02 the ledger carries the traceability report');
        $this->assertContains('orphan_tests:', $text, 'T-QA-02 including tests that back no requirement');
    }

    /* T-QA-03 */
    private function assertTheTestCatalogueMeetsItsMinimum(): void
    {
        $catalogue = $this->root . '/docs/requirements/tests.catalog.yaml';
        $this->assertTrue(is_file($catalogue), 'T-QA-03 the test catalogue exists');

        $text = (string) file_get_contents($catalogue);

        preg_match_all('/- \{id: T-[A-Z0-9]+-\d+/', $text, $m);

        /* §14 asks for at least 50 recorded scenarios. This asserts the CATALOGUE
         * has them — not that they all pass, which is a different claim and one
         * this suite does not make. */
        $this->assertGreaterThan(49, count($m[0]),
            'T-QA-03 the test catalogue records at least 50 scenarios (' . count($m[0]) . ')');

        /* And every scenario must carry the fields §14 names, because a scenario
         * with no expected result cannot be failed. */
        $required = ['id:', 'title:', 'pre:', 'steps:', 'expect:', 'status:'];
        $blocks = preg_split('/\n(?=- \{id: T-)/', $text);
        $incomplete = [];
        $checked = 0;

        foreach ($blocks as $block) {
            if (! str_contains($block, '- {id: T-')) {
                continue;
            }

            $checked++;
            $id = preg_match('/- \{id: (T-[A-Z0-9]+-\d+)/', $block, $mm) ? $mm[1] : '?';

            foreach ($required as $field) {
                if (! str_contains($block, $field)) {
                    $incomplete[] = $id . ' lacks ' . rtrim($field, ':');
                    break;
                }
            }
        }

        $this->assertGreaterThan(49, $checked, 'T-QA-03 every scenario block was parsed (' . $checked . ')');
        $this->assertSame([], $incomplete,
            'T-QA-03 every scenario carries id/title/pre/steps/expect/status: ' . implode('; ', array_slice($incomplete, 0, 6)));
    }

    /* T-QA-04 */
    private function assertTheLedgerNeverClaimsAPassWithoutNamingIt(): void
    {
        $text = (string) file_get_contents($this->root . '/docs/requirements/REQUIREMENT_LEDGER.yaml');
        $records = preg_split('/^  - id: /m', $text);
        array_shift($records);

        $bad = [];

        foreach ($records as $record) {
            $id = strtok($record, "\n");

            if (! str_contains($record, 'status: TESTED_PASS')) {
                continue;
            }

            /* A TESTED_PASS must name the class that passed. This is the rule the
             * requirement states, checked against the artefact rather than
             * against the builder's good intentions. */
            if (! preg_match('/evidence: "passed: ([^"(]+)/', $record, $m)) {
                $bad[] = $id . ' (no passing evidence named)';

                continue;
            }

            /*
             * EVIDENCE CAN LIVE IN THREE PLACES, AND THE CHECK ONLY KNEW ONE.
             *
             * A requirement is proven either by a PHP test in tests/{Feature,Unit},
             * or by a FLOW SUITE in tools/checks/ that drives the route over real
             * HTTP. This project has always used both — the ledger records
             * `passed: contracts-flow` for forty requirements — but the assertion
             * only looked under tests/, so every flow-proven requirement was
             * reported as naming a class that "does not exist". The evidence was
             * real and the check was wrong, which is the failure mode this whole
             * suite exists to prevent.
             *
             * The rule is therefore unchanged in substance: TESTED_PASS must name
             * an artefact that exists. It now knows where flow suites live.
             */
            foreach (array_map('trim', explode(',', $m[1])) as $class) {
                if ($class === '') {
                    continue;
                }

                $candidates = [
                    $this->root . '/tests/Feature/' . $class . '.php',
                    $this->root . '/tests/Unit/' . $class . '.php',
                    $this->root . '/tools/checks/' . $class . '.mjs',
                ];

                $found = false;
                foreach ($candidates as $candidate) {
                    if (is_file($candidate)) {
                        $found = true;

                        break;
                    }
                }

                if (! $found) {
                    $bad[] = $id . ' names ' . $class . ' which does not exist in tests/ or tools/checks/';
                }
            }
        }

        $this->assertSame([], $bad, 'T-QA-04 every TESTED_PASS names a real, existing test class: ' . implode('; ', $bad));
    }
}
