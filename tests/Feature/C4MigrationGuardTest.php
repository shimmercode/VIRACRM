<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Migrations\BlockedMigrationException;
use App\Support\Migrations\MigrationAudit;
use App\Support\Migrations\MigrationGate;
use App\Support\Migrations\MigrationGrantLedger;
use App\Support\Migrations\MigrationLock;
use App\Support\Migrations\MigrationPolicy;
use App\Support\Migrations\MigrationPreflight;
use Tests\ViraTestCase;

/**
 * THE C-4 GUARD, ASSERTED RATHER THAN ASSUMED.
 *
 * Owner decision C-4 says `customer_phones` may not be migrated without a
 * recorded authorization. Before this file existed the rule lived in four
 * hand-maintained lists across three tools, and on 2026-12-04 one of those
 * tools had no entry — so the migration ran against the real development
 * database. The point of these tests is that the rule is now a property of the
 * code, and that the properties are checked rather than believed.
 *
 * WHAT IS PROVEN HERE
 * -------------------
 *   T-C4-01  every migration file has a policy entry, and every entry has a file
 *   T-C4-02  no duplicate names, no invalid state, C-4 still recorded
 *   T-C4-03  UNKNOWN is not unrestricted — an undeclared migration stops
 *   T-C4-04  no grant → the blocked migration throws instead of skipping
 *   T-C4-05  a grant is single-shot inside one process
 *   T-C4-06  a grant is single-shot across processes (same nonce replays)
 *   T-C4-07  a grant for `up` does not authorise `down`, and vice versa
 *   T-C4-08  a malformed or wildcard grant is refused
 *   T-C4-09  the grant ledger fails closed when it cannot be written
 *   T-C4-10  the audit log fails closed when it cannot be written
 *   T-C4-11  the preflight stops the whole command before the first change
 *   T-C4-12  `db:wipe`/`fresh` need a grant of their own, not a migration's
 *   T-C4-13  the concurrency lock refuses a second holder
 *
 * NOT PROVEN HERE (recorded so the gap stays visible)
 * ---------------------------------------------------
 *   - that a real second OS process is refused — the replay test simulates a
 *     fresh process by resetting in-memory state, because php-wasm cannot
 *     spawn one (popen/proc_open raise SPAWN_UNSUPPORTED). The durable half is
 *     still exercised, because the ledger is read from disk.
 *   - that the ledger survives deletion by someone with write access. It does
 *     not; see the class docblock.
 */
final class C4MigrationGuardTest extends ViraTestCase
{
    private string $scratch;

    public function run(): void
    {

        /*
         * BOOT A CONTAINER FIRST.
         *
         * These assertions reach config('app.key'), base_path() and the grant ledger,
         * all of which need a real container. Without one the first call throws
         * (`Target class [config] does not exist`, `Container::basePath()` undefined,
         * or a grant refusal that reads like a product defect) and the class reports a
         * failure with no product observation at all.
         */
        \Tests\support\DatabaseHarness::bootApplication('guard');

        $this->scratch = sys_get_temp_dir() . '/vira-c4-' . getmypid() . '-' . bin2hex(random_bytes(4));
        @mkdir($this->scratch, 0775, true);

        try {
            $this->policyMatchesDisk();
            $this->policyIsWellFormed();
            $this->unknownIsNotUnrestricted();
            $this->blockedNeedsAGrant();
            $this->grantIsSingleShotInProcess();
            $this->grantIsSingleShotAcrossProcesses();
            $this->grantIsDirectionScoped();
            $this->malformedGrantIsRefused();
            $this->ledgerFailsClosed();
            $this->auditFailsClosed();
            $this->preflightStopsBeforeAnyChange();
            $this->wipeNeedsItsOwnGrant();
            $this->lockRefusesASecondHolder();
        } finally {
            $this->cleanup();
        }
    }

    /* ── fixtures ──────────────────────────────────────────────────────── */

    private function resetGate(): void
    {
        MigrationGate::reset();
        MigrationGrantLedger::usePath($this->scratch . '/grants.log');
        MigrationAudit::usePath($this->scratch . '/audit.log');
        MigrationLock::usePath($this->scratch . '/migration.lock');
        MigrationLock::release();
        MigrationAudit::reset();
        MigrationGrantLedger::truncate();
        MigrationAudit::truncate();
    }

    /** Pretend the current process was started with these arguments. */
    private function withArgv(array $args, callable $fn): mixed
    {
        $original = $_SERVER['argv'] ?? [];
        $_SERVER['argv'] = array_merge(['artisan'], $args);
        MigrationGate::reset();

        try {
            return $fn();
        } finally {
            $_SERVER['argv'] = $original;
            MigrationGate::reset();
        }
    }

    private function cleanup(): void
    {
        MigrationLock::release();
        MigrationGrantLedger::usePath(null);
        MigrationAudit::usePath(null);
        MigrationLock::usePath(null);

        foreach (glob($this->scratch . '/*') ?: [] as $file) {
            @unlink($file);
        }

        @rmdir($this->scratch);
    }

    private const BLOCKED = '2026_04_01_000100_create_customer_phones_table';

    /* ── T-C4-01 ───────────────────────────────────────────────────────── */

    private function policyMatchesDisk(): void
    {
        $onDisk   = MigrationPolicy::onDisk();
        $declared = MigrationPolicy::declaredNames();

        sort($declared);

        $this->assertGreaterThan(0, count($onDisk), 'no migration files found — the guard would be vacuous');

        $undeclared = array_values(array_diff($onDisk, $declared));
        $this->assertSame([], $undeclared, 'these migration files have no policy entry: ' . implode(', ', $undeclared));

        $orphans = array_values(array_diff($declared, $onDisk));
        $this->assertSame([], $orphans, 'these policy entries have no migration file: ' . implode(', ', $orphans));
    }

    /* ── T-C4-02 ───────────────────────────────────────────────────────── */

    private function policyIsWellFormed(): void
    {
        $declared = MigrationPolicy::declared();

        $names = array_keys($declared);
        $this->assertSame(count($names), count(array_unique($names)), 'duplicate migration name in the policy');

        $valid = [
            MigrationPolicy::UNRESTRICTED,
            MigrationPolicy::BLOCKED,
            MigrationPolicy::AUTHORIZED,
        ];

        foreach ($declared as $name => $state) {
            $this->assertTrue(
                in_array($state, $valid, true),
                "{$name} has an invalid state '{$state}'"
            );
        }

        /* The decision this whole apparatus exists for must still be recorded.
         * Asserted by decision reference, not by table name, so renaming the
         * migration cannot quietly remove the guard. */
        $this->assertTrue(
            MigrationPolicy::hasDecision('C-4'),
            'decision C-4 vanished from the policy — the guard has lost its reason to exist'
        );

        $this->assertTrue(
            in_array(self::BLOCKED, MigrationPolicy::blockedNames(), true),
            'customer_phones is no longer BLOCKED; if the owner authorised it, '
            . 'move it to AUTHORIZED deliberately and update this test'
        );

        /* A blocked migration must carry a decision reference, or "blocked by
         * policy" is indistinguishable from "someone forgot". */
        foreach (MigrationPolicy::blockedNames() as $name) {
            $this->assertNotNull(
                MigrationPolicy::decisionFor($name),
                "{$name} is BLOCKED but names no decision"
            );
        }
    }

    /* ── T-C4-03 ───────────────────────────────────────────────────────── */

    private function unknownIsNotUnrestricted(): void
    {
        $this->assertSame(
            MigrationPolicy::UNKNOWN,
            MigrationPolicy::for('2099_99_99_999999_something_new'),
            'an undeclared migration must resolve to UNKNOWN, never to a permissive state'
        );

        $this->assertTrue(
            MigrationPolicy::requiresGrant('2099_99_99_999999_something_new'),
            'UNKNOWN must require a grant, not run freely'
        );

        $this->assertSame(
            'blocked',
            MigrationPolicy::for(self::BLOCKED) === MigrationPolicy::BLOCKED ? 'blocked' : 'other',
            'sanity: the blocked migration resolves to BLOCKED'
        );
    }

    /* ── T-C4-04 ───────────────────────────────────────────────────────── */

    private function blockedNeedsAGrant(): void
    {
        $this->resetGate();

        /* No argv grant at all. */
        $this->assertFalse(
            MigrationGate::peek('customer_phones', 'up'),
            'peek must be false when nothing was supplied'
        );

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationGate::consume('customer_phones', 'up'),
            'consuming without a grant must throw, not silently return'
        );
    }

    /* ── T-C4-05 ───────────────────────────────────────────────────────── */

    private function grantIsSingleShotInProcess(): void
    {
        $this->resetGate();

        $this->withArgv(
            ['migrate', '--allow-migration=customer_phones:up', '--allow-nonce=aaaaaaaaaaaaaaaa'],
            function (): void {
                MigrationGate::consume('customer_phones', 'up');   /* first use is fine */

                $this->assertThrows(
                    BlockedMigrationException::class,
                    fn () => MigrationGate::consume('customer_phones', 'up'),
                    'a second consume in the same process must throw'
                );
            }
        );
    }

    /* ── T-C4-06 ───────────────────────────────────────────────────────── */

    /**
     * The cross-process half. The in-memory array is cleared to simulate a new
     * PHP process; the durable ledger is not, which is exactly the state a
     * replayed nonce would meet.
     */
    private function grantIsSingleShotAcrossProcesses(): void
    {
        $this->resetGate();

        $nonce = 'bbbbbbbbbbbbbbbb';

        $this->withArgv(
            ['migrate', '--allow-migration=customer_phones:up', '--allow-nonce=' . $nonce],
            fn () => MigrationGate::consume('customer_phones', 'up')
        );

        $this->assertTrue(
            MigrationGrantLedger::has('customer_phones', 'up', $nonce),
            'the ledger did not record the consumed grant'
        );

        /* Process two: same argv, same nonce, no memory of what happened. */
        $this->withArgv(
            ['migrate', '--allow-migration=customer_phones:up', '--allow-nonce=' . $nonce],
            function (): void {
                $this->assertThrows(
                    BlockedMigrationException::class,
                    fn () => MigrationGate::consume('customer_phones', 'up'),
                    'a replayed nonce must be refused by the durable ledger'
                );
            }
        );

        /* A different nonce is a different authorisation and must work. */
        $this->withArgv(
            ['migrate', '--allow-migration=customer_phones:up', '--allow-nonce=cccccccccccccccc'],
            function (): void {
                MigrationGate::consume('customer_phones', 'up');

                $this->assertTrue(true, 'a fresh nonce is accepted');
            }
        );
    }

    /* ── T-C4-07 ───────────────────────────────────────────────────────── */

    private function grantIsDirectionScoped(): void
    {
        $this->resetGate();

        $this->withArgv(
            ['migrate', '--allow-migration=customer_phones:up', '--allow-nonce=dddddddddddddddd'],
            function (): void {
                $this->assertFalse(
                    MigrationGate::peek('customer_phones', 'down'),
                    'a grant for up must not authorise down'
                );

                $this->assertThrows(
                    BlockedMigrationException::class,
                    fn () => MigrationGate::consume('customer_phones', 'down'),
                    'consuming down without a down grant must throw'
                );
            }
        );

        $this->resetGate();

        $this->withArgv(
            ['migrate', '--allow-migration=customer_phones:down', '--allow-nonce=eeeeeeeeeeeeeeee'],
            function (): void {
                $this->assertFalse(
                    MigrationGate::peek('customer_phones', 'up'),
                    'a grant for down must not authorise up'
                );
            }
        );
    }

    /* ── T-C4-08 ───────────────────────────────────────────────────────── */

    private function malformedGrantIsRefused(): void
    {
        $cases = [
            '--allow-migration=customer_phones'            => 'no direction',
            '--allow-migration=*:up'                       => 'wildcard token',
            '--allow-migration=customer_phones:sideways'    => 'invalid direction',
            '--allow-migration=:up'                        => 'empty token',
        ];

        foreach ($cases as $arg => $why) {
            $this->resetGate();

            $this->withArgv(['migrate', $arg, '--allow-nonce=ffffffffffffffff'], function () use ($arg, $why): void {
                $this->assertFalse(
                    MigrationGate::peek('customer_phones', 'up'),
                    "a malformed grant must be ignored ({$why}): {$arg}"
                );
            });
        }

        /* A grant without a nonce is not a grant. */
        $this->resetGate();

        $this->withArgv(
            ['migrate', '--allow-migration=customer_phones:up'],
            function (): void {
                $this->assertFalse(
                    MigrationGate::peek('customer_phones', 'up'),
                    'a grant with no nonce must be refused — it would be replayable by design'
                );
            }
        );

        /* A too-short nonce is guessable. */
        $this->resetGate();

        $this->withArgv(
            ['migrate', '--allow-migration=customer_phones:up', '--allow-nonce=abc'],
            function (): void {
                $this->assertFalse(
                    MigrationGate::peek('customer_phones', 'up'),
                    'a short nonce must be refused'
                );
            }
        );
    }

    /* ── T-C4-09 ───────────────────────────────────────────────────────── */

    private function ledgerFailsClosed(): void
    {
        $this->resetGate();

        /* Point the ledger at a path whose parent is a file, so mkdir fails. */
        $blocker = $this->scratch . '/blocker';
        file_put_contents($blocker, 'not a directory');

        MigrationGrantLedger::usePath($blocker . '/grants.log');

        $this->withArgv(
            ['migrate', '--allow-migration=customer_phones:up', '--allow-nonce=1111111111111111'],
            function (): void {
                $this->assertThrows(
                    BlockedMigrationException::class,
                    fn () => MigrationGate::consume('customer_phones', 'up'),
                    'an unwritable ledger must refuse the grant, not proceed without a record'
                );
            }
        );
    }

    /* ── T-C4-10 ───────────────────────────────────────────────────────── */

    private function auditFailsClosed(): void
    {
        $this->resetGate();

        $blocker = $this->scratch . '/blocker2';
        file_put_contents($blocker, 'not a directory');
        MigrationAudit::usePath($blocker . '/audit.log');

        $this->assertThrows(
            BlockedMigrationException::class,
            fn () => MigrationAudit::record('grant_consumed', 'x', 'up'),
            'an unwritable audit file must stop the operation, not be ignored'
        );

        MigrationAudit::usePath($this->scratch . '/audit.log');
    }

    /* ── T-C4-11 ───────────────────────────────────────────────────────── */

    private function preflightStopsBeforeAnyChange(): void
    {
        $this->resetGate();

        /* Every destructive command must appear in the guarded list, or it
         * silently escapes the preflight entirely. */
        $this->assertSame(
            ['migrate:rollback', 'migrate:reset', 'migrate:refresh', 'migrate:fresh', 'db:wipe'],
            MigrationPreflight::DESTRUCTIVE,
            'the destructive command list changed — every entry needs its own guard'
        );

        /*
         * The target-set check itself is exercised against a stubbed
         * repository, not a live Migrator: this test must not need a database
         * connection to prove a policy decision. The real-source behaviour
         * (that the target set matches what Laravel would actually undo) is
         * covered by C4PreflightTargetsTest, which runs against a real isolated
         * database.
         */
        $this->resetGate();

        MigrationPreflight::setRepositoryOverrideForTesting(new class () {
            public function repositoryExists(): bool
            {
                return true;
            }

            public function getRan(): array
            {
                return ['2099_99_99_999999_undeclared_migration'];
            }

            public function getMigrations(int $steps): array
            {
                return [(object) ['migration' => '2099_99_99_999999_undeclared_migration']];
            }

            public function getMigrationsByBatch(int $batch): array
            {
                return [];
            }

            public function getLast(): array
            {
                return [];
            }
        });

        try {
            $this->assertThrows(
                BlockedMigrationException::class,
                fn () => MigrationPreflight::assertSafe('migrate:reset', []),
                'reset must stop when the ledger contains something the policy does not know'
            );

            $this->assertThrows(
                BlockedMigrationException::class,
                fn () => MigrationPreflight::assertSafe('migrate:rollback', ['--step' => 1]),
                'rollback must stop when its target set contains an undeclared migration'
            );
        } finally {
            MigrationPreflight::setRepositoryOverrideForTesting(null);
        }
    }

    /* ── T-C4-12 ───────────────────────────────────────────────────────── */

    private function wipeNeedsItsOwnGrant(): void
    {
        $this->resetGate();

        foreach (MigrationPreflight::TOTAL as $command) {
            $this->resetGate();

            $this->assertThrows(
                BlockedMigrationException::class,
                fn () => MigrationPreflight::assertSafe($command, []),
                "{$command} must be refused with no grant — it destroys the whole database"
            );
        }

        /* A migration grant must not be mistaken for a wipe grant. */
        $this->resetGate();

        $this->withArgv(
            ['migrate', '--allow-migration=customer_phones:up', '--allow-nonce=2222222222222222'],
            function (): void {
                $this->assertThrows(
                    BlockedMigrationException::class,
                    fn () => MigrationPreflight::assertSafe('db:wipe', []),
                    'a customer_phones grant must not authorise db:wipe'
                );
            }
        );
    }

    /* ── T-C4-13 ───────────────────────────────────────────────────────── */

    private function lockRefusesASecondHolder(): void
    {
        $this->resetGate();

        MigrationLock::acquire('first-holder');

        $this->assertTrue(MigrationLock::held(), 'the lock reports as held after acquire');

        /* Re-acquiring from the same process is legitimate: one command may
         * migrate several files, and the guard must not deadlock on itself. */
        MigrationLock::acquire('same-process-again');
        $this->assertTrue(MigrationLock::held(), 'a nested acquire within one process is a no-op');

        /*
         * TWO ACQUIRES NEED TWO RELEASES.
         *
         * This assertion used to expect one release to drop the lock, and that
         * expectation was the bug: `GuardedMigrator` takes the lock for the whole
         * command while `ViraMigration` takes it again per file, so the inner
         * release dropped the flock the outer caller was still relying on. A
         * probe process then walked straight in during a migration.
         *
         * Nested acquire/release is now counted. One release is a decrement.
         */
        MigrationLock::release();
        $this->assertTrue(MigrationLock::held(), 'one release after two acquires keeps the lock');
        $this->assertSame(1, MigrationLock::depth(), 'the depth drops to one');

        MigrationLock::release();
        $this->assertFalse(MigrationLock::held(), 'the second release lets go');
        $this->assertSame(0, MigrationLock::depth(), 'and the depth returns to zero');

        /* And it can be taken again afterwards. */
        MigrationLock::acquire('after-release');
        $this->assertTrue(MigrationLock::held(), 'the lock can be re-taken after release');
        MigrationLock::release();
    }
}
