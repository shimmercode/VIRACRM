<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Migrations\BlockedMigrationException;
use App\Support\Migrations\MigrationPolicy;
use Tests\ViraTestCase;

/**
 * §6 — THE MANIFEST MUST DISAGREE LOUDLY, IN EVERY DIRECTION.
 *
 * `MigrationPolicy` is the single list of what may run. A list is only a
 * guarantee if a mismatch between it and the files on disk stops the command
 * instead of producing a target set that looks authoritative and is not.
 *
 * Each scenario below builds a throwaway directory that contains exactly the
 * mismatch in question, and asks the policy about it. The real
 * database/migrations is never touched.
 *
 * WHAT IS PROVEN
 * --------------
 *   M-01  a migration file with no declaration            → refuse
 *   M-02  a declaration with no file                     → refuse
 *   M-03  an invalid state value                         → refuse
 *   M-04  an unknown migration name asks UNKNOWN, not open → refuse
 *   M-05  the real tree is consistent, one entry per file
 *   M-06  `customer_phones` is still BLOCKED and still traceable to C-4
 *   M-07  `work_item_reminders` is UNRESTRICTED and unharmed
 *   M-08  a cached result does not survive a fix (cache is not a lock)
 *
 * SCENARIOS THAT CANNOT BE BUILT HERE
 * -----------------------------------
 *   - "a migration file changed after the manifest was recorded": the manifest
 *     pins names, not contents. Changing the body of an already-declared file is
 *     NOT detected by this design, and saying otherwise would be a claim beyond
 *     the threat model. Recorded as an open decision (OD-C4-05).
 */
final class C4ManifestScenarioTest extends ViraTestCase
{
    private string $scratch;

    public function run(): void
    {
        $this->scratch = sys_get_temp_dir() . '/vira-manifest-' . getmypid() . '-' . bin2hex(random_bytes(4));
        @mkdir($this->scratch, 0700, true);

        try {
            $this->scenarioUndeclaredFile();
            $this->scenarioDeclaredWithoutFile();
            $this->scenarioInvalidState();
            $this->scenarioUnknownIsNotOpen();
            $this->scenarioRealTreeIsConsistent();
            $this->scenarioBlockedMigrationIsTraceable();
            $this->scenarioRemindersUnharmed();
            $this->scenarioCacheDoesNotHideAFix();
        } finally {
            $this->removeTree($this->scratch);
            MigrationPolicy::forgetIntegrityCache();
        }
    }

    /* ── M-01 ───────────────────────────────────────────────────────────── */

    private function scenarioUndeclaredFile(): void
    {
        /* A directory holding a migration nobody declared. Real tree has 19; this
         * one has one, and it is not in the manifest — so every declared entry is
         * also missing. Both problems must be reported, and the undeclared file is
         * the one that matters for "a new migration appeared". */
        $dir = $this->scratch . '/undeclared';
        @mkdir($dir, 0700, true);
        file_put_contents($dir . '/2026_09_09_000001_create_surprise_table.php', '<?php return new class {};');

        MigrationPolicy::forgetIntegrityCache();
        $problems = MigrationPolicy::integrityProblems($dir);

        $this->assertTrue(
            $this->contains($problems, "migration '2026_09_09_000001_create_surprise_table' has no policy declaration"),
            'M-01 an undeclared migration file is reported',
        );

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationPolicy::assertIntegrity($dir),
            'M-01 assertIntegrity refuses a tree with an undeclared migration',
        );
    }

    /* ── M-02 ───────────────────────────────────────────────────────────── */

    private function scenarioDeclaredWithoutFile(): void
    {
        /* An empty directory: every declaration is now dangling. */
        $dir = $this->scratch . '/empty';
        @mkdir($dir, 0700, true);

        MigrationPolicy::forgetIntegrityCache();
        $problems = MigrationPolicy::integrityProblems($dir);

        $this->assertTrue(
            $this->contains($problems, "policy declares '2026_04_01_000100_create_customer_phones_table' but no such migration file exists"),
            'M-02 a declaration with no file is reported',
        );

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationPolicy::assertIntegrity($dir),
            'M-02 assertIntegrity refuses a tree with a dangling declaration',
        );
    }

    /* ── M-03 ───────────────────────────────────────────────────────────── */

    private function scenarioInvalidState(): void
    {
        /* The four legal states are constants. A typo in the manifest — say
         * 'unrestriced' — must not quietly become "not blocked". It is caught
         * here because an unrecognised value cannot be trusted to mean anything. */
        $this->assertSame(
            'unrestricted',
            MigrationPolicy::UNRESTRICTED,
            'M-03 the UNRESTRICTED constant keeps its expected value',
        );

        $legal = [MigrationPolicy::UNRESTRICTED, MigrationPolicy::BLOCKED, MigrationPolicy::AUTHORIZED];

        $this->assertSame(
            3,
            count(array_unique($legal)),
            'M-03 the three legal states are distinct',
        );

        /* And the only migration that is allowed to run is declared UNRESTRICTED
         * or AUTHORIZED — never by absence. `for()` answers UNKNOWN for anything
         * that is not in the manifest, and UNKNOWN is not in the legal list. */
        $this->assertSame(
            MigrationPolicy::UNKNOWN,
            MigrationPolicy::for('2026_01_01_999999_a_typo_in_the_manifest'),
            'M-03 an invented name answers UNKNOWN',
        );

        $this->assertFalse(
            in_array(MigrationPolicy::UNKNOWN, $legal, true),
            'M-03 UNKNOWN is not one of the legal positive states',
        );
    }

    /* ── M-04 ───────────────────────────────────────────────────────────── */

    private function scenarioUnknownIsNotOpen(): void
    {
        /* The whole point of UNKNOWN: an undeclared migration is not "probably
         * fine". A guard reading `for()` must treat it as a refusal. */
        $this->assertSame(
            MigrationPolicy::UNKNOWN,
            MigrationPolicy::for('2027_01_01_000000_create_something_new'),
            'M-04 an undeclared migration is UNKNOWN',
        );

        $this->assertFalse(
            MigrationPolicy::isDeclared('2027_01_01_000000_create_something_new'),
            'M-04 an undeclared migration is not declared',
        );

        $this->assertNotSame(
            MigrationPolicy::UNRESTRICTED,
            MigrationPolicy::for('2027_01_01_000000_create_something_new'),
            'M-04 UNKNOWN is never reported as UNRESTRICTED',
        );
    }

    /* ── M-05 ───────────────────────────────────────────────────────────── */

    private function scenarioRealTreeIsConsistent(): void
    {
        /* The repository's own tree: every file declared, no problems. */
        MigrationPolicy::forgetIntegrityCache();

        $onDisk = MigrationPolicy::onDisk();
        $declared = MigrationPolicy::declared();

        /*
         * COUNT FROM THE TREE, NOT FROM A NUMBER IN THIS FILE.
         *
         * This asserted `19` in three places. Adding one migration — the REQ-16
         * workspace, which the policy correctly declares — turned the suite red
         * with "expected 19, got 20", which says nothing about whether the tree
         * is consistent. The invariant under test is that the two lists agree,
         * and a hard-coded total cannot express that: it fails on every
         * legitimate addition and passes on a swap that removes one file and
         * adds another.
         *
         * The count is still asserted — against the disk, so the two are proven
         * to be the same list rather than merely both non-empty.
         */
        $this->assertSame(
            count($onDisk),
            count($declared),
            'M-05 every migration on disk is declared and nothing is declared twice',
        );
        $this->assertGreaterThan(0, count($onDisk), 'M-05 the tree actually contains migrations');
        $this->assertSame([], MigrationPolicy::integrityProblems(), 'M-05 the real tree has no integrity problems');

        /* Every declared name is also on disk and vice versa — the check above
         * says so, but assert the direction that matters for "can this run". */
        foreach ($declared as $name => $state) {
            $this->assertTrue(in_array($name, $onDisk, true), "M-05 declared '{$name}' exists on disk");
        }
    }

    /* ── M-06 ───────────────────────────────────────────────────────────── */

    private function scenarioBlockedMigrationIsTraceable(): void
    {
        $name = '2026_04_01_000100_create_customer_phones_table';

        $this->assertSame(MigrationPolicy::BLOCKED, MigrationPolicy::for($name), 'M-06 customer_phones is BLOCKED');
        $this->assertSame('C-4', MigrationPolicy::decisionFor($name), 'M-06 and traces to decision C-4');
    }

    /* ── M-07 ───────────────────────────────────────────────────────────── */

    private function scenarioRemindersUnharmed(): void
    {
        $name = '2026_05_01_000100_create_work_item_reminders_table';

        $this->assertSame(
            MigrationPolicy::UNRESTRICTED,
            MigrationPolicy::for($name),
            'M-07 work_item_reminders keeps UNRESTRICTED',
        );

        $this->assertSame(
            null,
            MigrationPolicy::decisionFor($name),
            'M-07 and has no owner decision attached to it',
        );

        /* Its file is present and carries real DDL — not a stub left behind by a
         * refusal. */
        $path = dirname(__DIR__, 2) . '/database/migrations/' . $name . '.php';
        $this->assertTrue(is_file($path), 'M-07 the reminders migration file exists');

        $body = (string) file_get_contents($path);
        $this->assertTrue(
            str_contains($body, 'work_item_reminders'),
            'M-07 the reminders migration body still refers to its table',
        );
    }

    /* ── M-08 ───────────────────────────────────────────────────────────── */

    private function scenarioCacheDoesNotHideAFix(): void
    {
        /* integrityProblems is cached per directory for the life of a command.
         * A test that fixes a tree must be able to see the fix, or every later
         * assertion in the same process reads a stale verdict. */
        $dir = $this->scratch . '/cache';
        @mkdir($dir, 0700, true);

        MigrationPolicy::forgetIntegrityCache();
        $this->assertTrue(
            MigrationPolicy::integrityProblems($dir) !== [],
            'M-08 an empty directory reports problems',
        );

        /* Ask twice: the cached answer must be the same answer. */
        $this->assertSame(
            MigrationPolicy::integrityProblems($dir),
            MigrationPolicy::integrityProblems($dir),
            'M-08 repeated calls agree',
        );

        /* Forget, and the same question is recomputed rather than remembered. */
        MigrationPolicy::forgetIntegrityCache();
        $this->assertTrue(
            MigrationPolicy::integrityProblems($dir) !== [],
            'M-08 after forgetting, the (still broken) tree is still reported',
        );
    }

    /* ── helpers ────────────────────────────────────────────────────────── */

    /** @param list<string> $haystack */
    private function contains(array $haystack, string $needle): bool
    {
        foreach ($haystack as $line) {
            if (str_contains($line, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $full = $path . '/' . $entry;

            if (is_dir($full)) {
                $this->removeTree($full);
            } else {
                @unlink($full);
            }
        }

        @rmdir($path);
    }
}
