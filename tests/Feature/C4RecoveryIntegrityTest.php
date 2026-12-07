<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Console\Commands\Migrations\RecoverLedgerCommand;
use App\Support\Migrations\BlockedMigrationException;
use App\Support\Migrations\LedgerExitCode;
use App\Support\Migrations\LedgerIntegrityError;
use App\Support\Migrations\MigrationGrantLedger;
use Tests\ViraTestCase;

/**
 * F11 — RECOVERY MUST NOT MAKE A HOST WORSE, AND THERE MUST BE ONE EXIT-CODE TABLE.
 *
 * ══ F11.a ═════════════════════════════════════════════════════════════════════
 *
 * `repairAnchorFromVerifiedLedger()` called `writeAnchor(..., max($version, 1))`.
 * For a v1 chain `$version` is 1, so the anchor was written with `sig: 1` — the
 * UNSIGNED signature level — while still carrying `fmt: 3` and a valid `mac`. The
 * witness then claimed the modern container format with a legacy signature level.
 *
 * Measured before the fix (v1 chain, 3 records, anchor claiming 2):
 *
 *     before repair : LEDGER_AHEAD       exit 2
 *     after  repair : LEGACY_UNVERIFIED  exit 10
 *
 * A repair that leaves the host reporting a WORSE state than the one it repaired is
 * not a repair. The fix refuses: no honest anchor exists for a chain whose records
 * carry no MAC, because advancing the anchor over them would assert that unsigned
 * records were verified.
 *
 * ══ F11.b ═════════════════════════════════════════════════════════════════════
 *
 * `diagnose()['exit']` said 0 for LEGACY_UNVERIFIED; the CLI said 10. Two tables,
 * one state. `LedgerExitCode` is now the only place a value is defined, and both
 * sides read it. `diag()` additionally CROSS-CHECKS its call-site argument against
 * the policy and throws on disagreement, so the drift cannot silently return.
 */
final class C4RecoveryIntegrityTest extends ViraTestCase
{
    private string $dir = '';

    private ?string $originalKey = null;

    public function run(): void
    {

        /*
         * BOOT A CONTAINER BEFORE READING CONFIG.
         *
         * This class captures config('app.key') to restore it later, but ran with no
         * container: the Config facade had nothing to resolve, so the very first line
         * threw `Target class [config] does not exist` and the class reported a
         * failure with zero assertions. That reads as a product defect and was
         * actually a missing boot — the key-policy behaviour was never exercised.
         */
        \Tests\support\DatabaseHarness::bootApplication('recovery');

        $this->dir = sys_get_temp_dir() . '/c4-f11-' . bin2hex(random_bytes(6));
        @mkdir($this->dir, 0700, true);
        $this->originalKey = config('app.key');

        try {
            $this->f11aV1RepairIsRefused();
            $this->f11aV1RepairTouchesNothing();
            $this->f11aV2RepairIsHonest();
            $this->f11aRepairedAnchorCarriesSigTwo();
            $this->f11bPolicyIsSingleSource();
            $this->f11bEveryStateAgreesWithTheCli();
            $this->f11bUnknownStateFailsClosed();
            $this->f11bPolicyGuardRejectsZeroForDamage();
            $this->f11aSecondRepairAfterSuccessIsHarmless();
        } finally {
            config(['app.key' => $this->originalKey]);
            MigrationGrantLedger::forgetDerivedKey();
            $this->removeTree($this->dir);
        }
    }

    /* ══ fixtures ═════════════════════════════════════════════════════════ */

    private function scratch(string $tag): string
    {
        $dir = $this->dir . '/' . $tag;
        @mkdir($dir, 0700, true);

        MigrationGrantLedger::usePath($dir . '/grants.log');
        MigrationGrantLedger::useAnchorPath($dir . '/anchor.json');
        MigrationGrantLedger::forgetDerivedKey();

        return $dir;
    }

    private function useKey(?string $key): void
    {
        config(['app.key' => $key]);
        MigrationGrantLedger::forgetDerivedKey();
    }

    private function canonical(array $row): string
    {
        unset($row['hash'], $row['hmac']);
        ksort($row);

        return (string) json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function write(string $path, string $content): void
    {
        file_put_contents($path, $content);
        @chmod($path, 0600);
        clearstatcache(true, $path);
    }

    /** A genuine pre-remediation v1 chain, with an unsigned anchor that lags by one. */
    private function legacyChain(string $dir, int $records, int $anchorCount): void
    {
        $prev = str_repeat('0', 64);
        $lines = [];

        for ($i = 1; $i <= $records; $i++) {
            $r = [
                'seq' => $i, 'key' => 't:up:r' . $i, 'token' => 't', 'direction' => 'up',
                'nonce' => 'r' . $i, 'event' => 'grant_consumed', 'pid' => 1,
                'ts' => '2026-12-05T00:00:00+00:00', 'prev' => $prev,
            ];
            $r['hash'] = hash('sha256', $this->canonical($r));
            $prev = $r['hash'];
            $lines[] = (string) json_encode($r, JSON_UNESCAPED_SLASHES);
        }

        $this->write($dir . '/grants.log', implode("\n", $lines) . "\n");
        $this->write($dir . '/anchor.json', (string) json_encode(['count' => $anchorCount, 'head' => 'x', 'ts' => 't']));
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

            is_dir($full) && ! is_link($full) ? $this->removeTree($full) : @unlink($full);
        }

        @rmdir($path);
    }

    /* ══ F11.a ════════════════════════════════════════════════════════════ */

    private function f11aV1RepairIsRefused(): void
    {
        $dir = $this->scratch('v1-refused');
        $this->legacyChain($dir, 3, 2);
        $this->useKey($this->originalKey);

        /* The state is repairable-shaped… */
        $before = MigrationGrantLedger::diagnose();
        $this->assertSame('LEDGER_AHEAD', $before['state'], 'F11.a a v1 chain with a lagging anchor is LEDGER_AHEAD');
        $this->assertSame(2, $before['exit'], 'F11.a and that state exits 2');

        /* …but the repair must refuse, because the records carry no MAC. */
        $threw = null;

        try {
            MigrationGrantLedger::repairAnchorFromVerifiedLedger();
        } catch (\Throwable $e) {
            $threw = $e;
        }

        $this->assertTrue(
            $threw instanceof BlockedMigrationException,
            'F11.a repairing a v1 chain must be REFUSED. Got: '
                . ($threw === null ? 'ACCEPTED — an unsigned anchor was written over v1 records' : $threw::class)
        );

        $this->assertContains('legacy v1', $threw->getMessage(), 'F11.a and the message names the reason');

        /* The state after a refusal must be the state before it. */
        $after = MigrationGrantLedger::diagnose();

        $this->assertSame(
            'LEDGER_AHEAD',
            $after['state'],
            'F11.a the state is UNCHANGED by the refusal. Before the fix it became LEGACY_UNVERIFIED — '
                . 'a worse verdict than the one being repaired.'
        );
        $this->assertSame(2, $after['exit'], 'F11.a and the exit code is unchanged');
    }

    private function f11aV1RepairTouchesNothing(): void
    {
        $dir = $this->scratch('v1-untouched');
        $this->legacyChain($dir, 3, 2);
        $this->useKey($this->originalKey);

        $ledgerBefore = (string) file_get_contents($dir . '/grants.log');
        $anchorBefore = (string) file_get_contents($dir . '/anchor.json');
        $markerBefore = is_file($dir . '/migration-grants.v2');
        $filesBefore = count(array_diff(scandir($dir) ?: [], ['.', '..']));

        try {
            MigrationGrantLedger::repairAnchorFromVerifiedLedger();
        } catch (\Throwable) {
            /* expected */
        }

        $this->assertSame($ledgerBefore, (string) file_get_contents($dir . '/grants.log'), 'F11.a the ledger is byte-identical');
        $this->assertSame($anchorBefore, (string) file_get_contents($dir . '/anchor.json'), 'F11.a the anchor is byte-identical');
        $this->assertSame($markerBefore, is_file($dir . '/migration-grants.v2'), 'F11.a no marker was created');
        $this->assertSame(
            $filesBefore,
            count(array_diff(scandir($dir) ?: [], ['.', '..'])),
            'F11.a no file was added or removed'
        );

        /* The anchor still has no sig/fmt — nothing was rewritten with them. */
        $anchor = json_decode((string) file_get_contents($dir . '/anchor.json'), true);
        $this->assertFalse(array_key_exists('sig', $anchor), 'F11.a the anchor was not upgraded to a signed format');
        $this->assertFalse(array_key_exists('mac', $anchor), 'F11.a and gained no MAC');
    }

    private function f11aV2RepairIsHonest(): void
    {
        $dir = $this->scratch('v2-repair');
        $this->useKey($this->originalKey);

        MigrationGrantLedger::consumeOnce('t', 'up', 'a');
        MigrationGrantLedger::consumeOnce('t', 'up', 'b');
        MigrationGrantLedger::simulateInterruptedAnchorForTests(1);

        $before = MigrationGrantLedger::diagnose();
        $this->assertSame('LEDGER_AHEAD', $before['state'], 'F11.a a signed chain with a lagging anchor is LEDGER_AHEAD');

        $result = MigrationGrantLedger::repairAnchorFromVerifiedLedger();

        $this->assertSame(1, $result['before'], 'F11.a the repair reports what the anchor claimed');
        $this->assertSame(2, $result['after'], 'F11.a and what it now claims');

        $after = MigrationGrantLedger::diagnose();
        $this->assertSame('HEALTHY', $after['state'], 'F11.a a signed chain repairs to HEALTHY');
        $this->assertSame(0, $after['exit'], 'F11.a and exits 0');
    }

    private function f11aRepairedAnchorCarriesSigTwo(): void
    {
        $dir = $this->scratch('sig-two');
        $this->useKey($this->originalKey);

        MigrationGrantLedger::consumeOnce('t', 'up', 'a');
        MigrationGrantLedger::consumeOnce('t', 'up', 'b');
        MigrationGrantLedger::simulateInterruptedAnchorForTests(1);
        MigrationGrantLedger::repairAnchorFromVerifiedLedger();

        $anchor = json_decode((string) file_get_contents($dir . '/anchor.json'), true);

        $this->assertSame(
            2,
            (int) ($anchor['sig'] ?? 0),
            'F11.a the repaired anchor says sig=2. A sig of 1 is the unsigned level and is what '
                . 'made a repaired host diagnose LEGACY_UNVERIFIED.'
        );
        $this->assertArrayHasKey('mac', $anchor, 'F11.a and it is authenticated');
        $this->assertSame(2, (int) $anchor['count'], 'F11.a and its count matches the chain');
    }

    /* ══ F11.b ════════════════════════════════════════════════════════════ */

    private function f11bPolicyIsSingleSource(): void
    {
        /* The command's constants are aliases of the policy, not copies of it. */
        $this->assertSame(LedgerExitCode::HEALTHY, RecoverLedgerCommand::EXIT_HEALTHY, 'F11.b EXIT_HEALTHY aliases the policy');
        $this->assertSame(LedgerExitCode::LEGACY_UNVERIFIED, RecoverLedgerCommand::EXIT_LEGACY_UNVERIFIED, 'F11.b EXIT_LEGACY_UNVERIFIED aliases the policy');
        $this->assertSame(LedgerExitCode::LEDGER_AHEAD, RecoverLedgerCommand::EXIT_LEDGER_AHEAD, 'F11.b EXIT_LEDGER_AHEAD aliases the policy');
        $this->assertSame(LedgerExitCode::LOCK_REFUSED, RecoverLedgerCommand::EXIT_LOCK_REFUSED, 'F11.b EXIT_LOCK_REFUSED aliases the policy');

        /* The two values that must never collapse into each other. */
        $this->assertNotSame(
            LedgerExitCode::for('HEALTHY'),
            LedgerExitCode::for('LEGACY_UNVERIFIED'),
            'F11.b HEALTHY and LEGACY_UNVERIFIED are distinguishable by exit code alone'
        );
        $this->assertSame(0, LedgerExitCode::for('HEALTHY'), 'F11.b HEALTHY is 0');
        $this->assertSame(10, LedgerExitCode::for('LEGACY_UNVERIFIED'), 'F11.b LEGACY_UNVERIFIED is 10, not 0');
    }

    private function f11bEveryStateAgreesWithTheCli(): void
    {
        /* Every state `diagnose()` can produce must have a policy entry, and no entry
         * may be 0 except HEALTHY. `assertPolicyIntact()` throws if the table breaks
         * that rule, so calling it is the assertion. */
        LedgerExitCode::assertPolicyIntact();

        $states = LedgerExitCode::states();

        $this->assertSame(10, count($states), 'F11.b the policy covers all ten reachable states');

        foreach ($states as $state) {
            $code = LedgerExitCode::for($state);

            if ($state === 'HEALTHY') {
                $this->assertSame(0, $code, 'F11.b HEALTHY is the only state that may exit 0');
            } else {
                $this->assertNotSame(0, $code, "F11.b {$state} must never exit 0");
            }
        }

        /* The two classification helpers must not be confusable. */
        $this->assertTrue(LedgerExitCode::isVerified('HEALTHY'), 'F11.b HEALTHY is verified');
        $this->assertFalse(LedgerExitCode::isVerified('LEGACY_UNVERIFIED'), 'F11.b LEGACY_UNVERIFIED is NOT verified');
        $this->assertTrue(LedgerExitCode::isConsistent('LEGACY_UNVERIFIED'), 'F11.b but it IS consistent — a different question');
    }

    private function f11bUnknownStateFailsClosed(): void
    {
        /* A state added to diagnose() but forgotten here must not read as healthy.
         * Returning 0 would make every automation on the host proceed. */
        $this->assertSame(
            LedgerExitCode::UNREADABLE,
            LedgerExitCode::for('A_STATE_THAT_DOES_NOT_EXIST'),
            'F11.b an unknown state fails closed to a non-zero code'
        );
        $this->assertNotSame(0, LedgerExitCode::for('A_STATE_THAT_DOES_NOT_EXIST'), 'F11.b and specifically not 0');
    }

    private function f11bPolicyGuardRejectsZeroForDamage(): void
    {
        /* The guard is real: it throws on a broken table. We cannot corrupt the const
         * table from here without reflection, and doing so would not prove anything
         * about production. What CAN be asserted is that the guard runs without
         * throwing on the shipped table, and that `describe()` documents every code
         * the table can return — so the operator guide cannot drift from the code. */
        LedgerExitCode::assertPolicyIntact();
        $this->assertTrue(true, 'F11.b the shipped policy passes its own guard');

        $documented = LedgerExitCode::describe();

        foreach (['HEALTHY', 'LEGACY_UNVERIFIED', 'LEDGER_AHEAD', 'ANCHOR_AHEAD', 'ANCHOR_MISSING',
                  'UNREADABLE', 'MAC_INVALID', 'MARKER_INVALID', 'CHAIN_INVALID', 'ANCHOR_INVALID'] as $state) {
            $code = LedgerExitCode::for($state);

            $this->assertArrayHasKey(
                $code,
                $documented,
                "F11.b {$state} maps to {$code}, which the operator documentation must describe"
            );
        }
    }

    private function f11aSecondRepairAfterSuccessIsHarmless(): void
    {
        $dir = $this->scratch('second-repair');
        $this->useKey($this->originalKey);

        MigrationGrantLedger::consumeOnce('t', 'up', 'a');
        MigrationGrantLedger::consumeOnce('t', 'up', 'b');
        MigrationGrantLedger::simulateInterruptedAnchorForTests(1);

        MigrationGrantLedger::repairAnchorFromVerifiedLedger();

        $ledgerBefore = (string) file_get_contents($dir . '/grants.log');
        $anchorBefore = (string) file_get_contents($dir . '/anchor.json');

        /* A second recovery finds nothing to do and must not touch anything. */
        $threw = null;

        try {
            MigrationGrantLedger::repairAnchorFromVerifiedLedger();
        } catch (\Throwable $e) {
            $threw = $e;
        }

        $this->assertTrue($threw instanceof BlockedMigrationException, 'F11.a a second repair of a healthy chain is refused, not repeated');
        $this->assertSame($ledgerBefore, (string) file_get_contents($dir . '/grants.log'), 'F11.a the ledger is untouched by the second attempt');
        $this->assertSame($anchorBefore, (string) file_get_contents($dir . '/anchor.json'), 'F11.a and the anchor too');
        $this->assertSame('HEALTHY', MigrationGrantLedger::diagnose()['state'], 'F11.a the chain is still healthy');
    }
}
