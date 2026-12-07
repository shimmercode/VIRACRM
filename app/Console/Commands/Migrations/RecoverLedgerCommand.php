<?php

declare(strict_types=1);

namespace App\Console\Commands\Migrations;

use App\Support\Migrations\BlockedMigrationException;
use App\Support\Migrations\LedgerExitCode;
use App\Support\Migrations\LedgerIntegrityError;
use App\Support\Migrations\MigrationAudit;
use App\Support\Migrations\MigrationGrantLedger;
use App\Support\Migrations\MigrationLock;
use Illuminate\Console\Command;

/**
 * RECOVERY FROM AN INTERRUPTED WRITE — EXPLICIT, AUDITED, ONE DIRECTION ONLY.
 *
 * WHAT PROMPTED THIS
 * ------------------
 * `consumeOnce` appends the record, then advances the anchor. A process killed
 * between those two steps leaves the ledger one record ahead. The next command
 * refused it — correctly, since it cannot distinguish that from tampering — and
 * refused every command after it. There was no supported way out. A single crash
 * during a deploy locked the host out of all future migrations, and the only
 * escape was deleting the ledger, which is precisely the tamper the design
 * detects.
 *
 * Fail-closed had become fail-stuck. This command is the way out, and it is
 * deliberately narrow:
 *
 *   - it repairs ONLY ledger-ahead-of-anchor;
 *   - every record is verified (chain + MAC) before the anchor moves, so a forged
 *     record cannot be laundered by running it;
 *   - anchor-ahead is refused outright: that means a record was deleted;
 *   - it writes an audit line naming the repair, so the record shows that the
 *     anchor moved and why;
 *   - it never runs on its own.
 *
 * `--dry-run` is the default behaviour of `--check`; `--force` is required to
 * write anything, matching every other destructive path in this subsystem.
 *
 * THE LOCK
 * --------
 * The whole command runs under `MigrationLock`, the same lock `GuardedMigrator`
 * takes. Without it the repair is two unsynchronised steps against a file that a
 * migration may be appending to at the same moment:
 *
 *   - `consumeOnce` takes `flock` on the LEDGER, not on the anchor, and
 *     `writeAnchor` takes no lock at all — so a repair running beside an append
 *     could move the anchor to a count the ledger then passes;
 *   - two recoveries at once both compute the same target, which is probably
 *     benign and is certainly unproven.
 *
 * The lock is held from before the diagnosis until after the audit line is
 * written, so the decision, the write and the record of it cannot interleave with
 * another migration.
 *
 * OWNER APPROVAL
 * --------------
 * `--force` is an argument, not an approval. There is no prompt, no
 * authentication and no privilege check: anyone who can run artisan can repair.
 * Whether that is acceptable is recorded in `docs/OPEN_DECISIONS.md`; this command
 * does not decide it.
 */
final class RecoverLedgerCommand extends Command
{
    protected $signature = 'vira:migration-ledger-recover
                            {--check : Report the divergence and change nothing}
                            {--force : Actually advance the anchor}';

    protected $description = 'Recover the grant ledger after an interrupted write (explicit, audited)';

    /**
     * Every exit code this command can return, named (F6).
     *
     * Named constants so the mapping is auditable in one place and a reader cannot
     * mistake a number for another. The values come from `diagnose()`'s per-state
     * `exit` field; only the two "consistent" states are decided here, because they
     * are the ones the old code got wrong.
     */
    /*
     * THESE ARE ALIASES, NOT VALUES (F11.b).
     *
     * The numbers used to be defined here, and `MigrationGrantLedger::diagnose()`
     * defined its own for the same states. Two tables, one state, and they disagreed
     * about `LEGACY_UNVERIFIED` — the command said 10, the engine's array said 0.
     *
     * Both now read `LedgerExitCode`. The constants stay because call sites and
     * tests refer to them by name, and a name is a better thing to refer to than a
     * number — but there is exactly one place a value may be edited.
     */
    public const EXIT_HEALTHY = LedgerExitCode::HEALTHY;

    /** Readable, NOT verified. Deliberately not 0, and outside 2..9. */
    public const EXIT_LEGACY_UNVERIFIED = LedgerExitCode::LEGACY_UNVERIFIED;

    /** The repairable state; also the answer to `--check` when `--force` is absent. */
    public const EXIT_LEDGER_AHEAD = LedgerExitCode::LEDGER_AHEAD;

    /** The lock was held by another process. */
    public const EXIT_LOCK_REFUSED = LedgerExitCode::LOCK_REFUSED;

    public function handle(): int
    {
        /*
         * The lock is taken first, before anything is read, so the state this
         * command diagnoses is the state it repairs and writes the anchor for.
         */
        try {
            MigrationLock::acquire('vira:migration-ledger-recover');
        } catch (BlockedMigrationException $e) {
            $this->error('  refused: ' . $e->getMessage());

            return 4;
        }

        try {
            return $this->runUnderLock();
        } finally {
            MigrationLock::release();
        }
    }

    /** The body, with the migration lock already held. */
    private function runUnderLock(): int
    {
        $diagnosis = MigrationGrantLedger::diagnose();

        $this->newLine();
        $this->line('  ledger : ' . MigrationGrantLedger::path());
        $this->line('  anchor : ' . MigrationGrantLedger::anchorPath());
        $this->line('  records: ' . $diagnosis['records']
            . '   anchor: ' . $diagnosis['anchor_count']
            . '   state: <options=bold>' . $diagnosis['state'] . '</>');
        $this->newLine();
        $this->line('  ' . $diagnosis['detail']);
        $this->newLine();

        /*
         * THE EXIT CODE IS THE STATE (F3).
         *
         * Before this, only three outcomes existed and a damaged chain exited 0
         * having printed "the ledger and the anchor agree" — while every migration
         * was refusing to run. Each state now carries its own status so a script (or
         * a human reading `echo $?`) can tell "nothing to do" from "the evidence is
         * damaged" without parsing prose.
         *
         *   0  HEALTHY                                chain + MAC + signed anchor verified
         *  10  LEGACY_UNVERIFIED                      readable, NOT verified (no MAC exists)
         *   2  LEDGER_AHEAD                            repairable with --force
         *   3  ANCHOR_AHEAD / ANCHOR_MISSING           not repairable: deletion
         *   4  lock refused                            another process holds it
         *   5  UNREADABLE                              mode / I/O
         *   6  MAC_INVALID                             a record was edited or forged
         *   7  MARKER_INVALID                          the witness is damaged
         *   8  CHAIN_INVALID                           sequence / chain / torn write
         *   9  ANCHOR_INVALID                          anchor forged, unsigned or foreign
         */
        if ($diagnosis['state'] === 'HEALTHY') {
            $this->info('  Nothing to repair.');

            return self::EXIT_HEALTHY;
        }

        if ($diagnosis['state'] === 'LEGACY_UNVERIFIED') {
            /*
             * IT IS NOT 0 (F6).
             *
             * `HEALTHY` and `LEGACY_UNVERIFIED` both used to exit 0. That made the two
             * indistinguishable to automation: a CI step or a deploy script that
             * checked `$?` would read "the ledger is a v1 chain with no MAC" as "the
             * ledger verified". The whole point of the v1 policy is that it is
             * readable and NOT verified, and an exit code that says otherwise is the
             * same silent downgrade this remediation exists to remove.
             *
             * 10 is used rather than 1 because this is not an error: the state is
             * consistent and there is nothing to repair. It is a DISTINCT verdict, and
             * a caller that only handles 0 will stop — which is the fail-closed
             * direction. The number was chosen away from the 2..9 range already used
             * for damage so no existing handler can confuse the two.
             */
            $this->warn('  Nothing to repair, and nothing was verified.');
            $this->line('  This chain is a pure v1 (unsigned) ledger: each record is hashed but');
            $this->line('  not key-signed, so the file proves it is internally consistent and');
            $this->line('  nothing more. There is no MAC to check, so "readable" must not be');
            $this->line('  taken as "authentic". The next append will be signed if APP_KEY is set.');
            $this->line('  exit 10 = readable but NOT verified (do not treat as healthy).');

            return self::EXIT_LEGACY_UNVERIFIED;
        }

        if ($diagnosis['state'] === 'ANCHOR_MISSING') {
            $this->error('  This is NOT repairable. The witness is gone.');
            $this->line('  An interrupted write leaves the PREVIOUS anchor in place, so an');
            $this->line('  absent anchor is not that case. Rebuilding it from the ledger would');
            $this->line('  give whoever deleted it a clean slate. Restore it from a known-good');
            $this->line('  copy, or record a new owner decision. See OPEN_DECISIONS.md.');

            return 3;
        }

        if ($diagnosis['state'] === 'ANCHOR_AHEAD') {
            $this->error('  This is NOT repairable. A record was removed.');
            $this->line('  The grant that record described may be spendable again. Restore the');
            $this->line('  ledger from the last known-good copy, or record a new owner decision');
            $this->line('  in OPEN_DECISIONS.md.');

            return 3;
        }

        if ($diagnosis['state'] === 'LEDGER_AHEAD') {
            if ($this->option('check') || ! $this->option('force')) {
                $this->warn('  Run again with --force to advance the anchor to the verified ledger.');

                return self::EXIT_LEDGER_AHEAD;
            }
        } else {
            /*
             * EVERY OTHER STATE IS DAMAGE, AND DAMAGE IS NEVER REPAIRED BY MOVING THE
             * ANCHOR. It does not matter whether --force was passed: advancing the
             * anchor over a chain that does not verify would launder the damage into
             * a signed witness. Fail closed, with the state's own exit code.
             */
            $this->error('  Refusing to repair: the ledger is not in a repairable state.');

            return LedgerExitCode::for((string) $diagnosis['state']);
        }

        /*
         * CATCH THE WHOLE REFUSAL FAMILY, NOT JUST ONE MEMBER OF IT.
         *
         * This used to be `catch (LedgerIntegrityError $e)`. `BlockedMigrationException`
         * is that class's PARENT, so a refusal thrown as the parent escaped this
         * handler entirely, reached the framework, was printed as an error — and the
         * process exited 0.
         *
         * MEASURED (v1 chain, anchor lagging — the state F11.a refuses to repair):
         *
         *     $ artisan vira:migration-ledger-recover --force ; echo $?
         *     In MigrationGrantLedger.php line 2793:
         *       refusing to repair a legacy v1 chain: …
         *     0
         *
         * A refusal reported as exit 0 is the exact failure class this command exists
         * to prevent: an automation reads `$?`, sees 0, and concludes the evidence is
         * fine. The refusal was correct; the status code contradicted it.
         *
         * `LedgerIntegrityError extends BlockedMigrationException`, so catching the
         * parent covers both and cannot be bypassed by a future refusal that picks
         * either class.
         */
        try {
            $result = MigrationGrantLedger::repairAnchorFromVerifiedLedger();
        } catch (BlockedMigrationException $e) {
            $this->error('  refused: ' . $e->getMessage());

            /* Report the state's own code, not a blanket 3: the caller asked to
             * repair and the answer is "this is not a repairable state", which is a
             * different fact from "a record was deleted". The code comes from the
             * policy, so a refusal can never be reported as 0.
             *
             * `LEDGER_AHEAD` is excluded because it is the state the repair was
             * SUPPOSED to fix: if the repair still refused, the reason is that the
             * chain cannot be repaired from where it is, which is reported as the
             * "witness disagrees with records" code rather than "retry with --force",
             * because retrying is exactly what the operator just did.
             *
             * `LEGACY_UNVERIFIED` (10) is passed through unchanged: it says "readable,
             * not verified", which is precisely what a refused v1 repair leaves. */
            $code = LedgerExitCode::for((string) $diagnosis['state']);

            if ($code === LedgerExitCode::LEDGER_AHEAD) {
                /* The repair was asked to close a gap between verified records and
                 * the anchor, and refused. The only chain shape that reaches here is
                 * v1 (F11.a) — signed records and a valid MAC cannot produce this
                 * state and a refusal at the same time. Report the trust level the
                 * operator is actually left with: readable, not verified. */
                return LedgerExitCode::LEGACY_UNVERIFIED;
            }

            return $code > 0 ? $code : LedgerExitCode::UNREADABLE;
        }

        /* Mandatory: if the repair cannot be recorded, it did not happen as far as
         * the audit trail is concerned, and an unrecorded change to the evidence is
         * worse than a stuck host. */
        MigrationAudit::record(
            'ledger_anchor_repaired',
            'migration-ledger',
            'repair',
            null,
            null,
            [
                'anchor_before' => $result['before'],
                'anchor_after' => $result['after'],
                'head' => $result['head'],
                'reason' => 'interrupted write between append and anchor update',
            ],
        );

        $this->info('  anchor advanced: ' . $result['before'] . ' → ' . $result['after']);
        $this->line('  recorded in the audit trail as ledger_anchor_repaired.');

        return 0;
    }
}
