<?php

declare(strict_types=1);

namespace App\Support\Migrations;

/**
 * LEDGER STATE EXIT CODES — THE ONE PLACE THE STATE → EXIT CODE MAPPING LIVES (F11.b).
 *
 * ══ THE DEFECT THIS CLASS REMOVES ══════════════════════════════════════════════
 *
 * Before this class, the mapping existed **twice** and the two disagreed:
 *
 *     MigrationGrantLedger::diagnose()['exit']   LEGACY_UNVERIFIED -> 0
 *     RecoverLedgerCommand::handle()             LEGACY_UNVERIFIED -> 10
 *
 * Measured, on the same ledger, in the same process:
 *
 *     diagnose state = LEGACY_UNVERIFIED
 *     diagnose exit  = 0     <-- what the ARRAY says
 *     command exit   = 10    <-- what the CLI actually returns
 *
 * `diagnose()`'s field is named `exit`, and it is documented as the exit code for
 * the state, so any caller that reads it — and the class's own `repairAnchor…`
 * reads `state`, not `exit`, which is why the drift went unnoticed — is told that a
 * chain which proves nothing is HEALTHY. That is the same class of bug F6 was
 * written to eliminate ("automation reads 0 as verified"), reintroduced one layer
 * down. Fixing the number in one of the two places would have left the shape that
 * produced it.
 *
 * ══ THE INVARIANT ══════════════════════════════════════════════════════════════
 *
 *   exit 0 is returned by EXACTLY TWO states, and both mean "no action, and the
 *   evidence is intact" — HEALTHY (verified) and, historically, LEGACY_UNVERIFIED
 *   (readable, NOT verified).
 *
 * LEGACY_UNVERIFIED must NOT be one of them. A v1 chain is self-hashed, so its
 * records can be rewritten consistently by anyone who can write the file. An exit
 * code of 0 says "the automation may proceed"; for that chain the honest answer is
 * "readable, and nothing was verified". It keeps its own code, 10, outside the 2..9
 * damage range so no handler for a damage state can collide with it.
 *
 * ══ WHY A CLASS AND NOT A CONSTANT ON THE LEDGER ═══════════════════════════════
 *
 * `MigrationGrantLedger` is the verification engine; `RecoverLedgerCommand` is the
 * operator interface. Neither owns the *contract* between them, and putting the
 * table on either one lets the other drift again — which is exactly what happened
 * when the constants were defined on the command and the engine simultaneously
 * hard-coded `0` in its own return array. A third, dependency-free class is the
 * only arrangement where "there is one mapping" is true by construction rather than
 * by discipline.
 *
 * It has no dependencies and no state, so it can be used from the ledger, from the
 * command, from an HTTP health endpoint, or from a test harness without pulling in
 * the application container.
 */
final class LedgerExitCode
{
    /*
     * ── the two non-damage codes ───────────────────────────────────────────
     */

    /** Every record verified: chain, sequence, MAC, anchor, marker. */
    public const HEALTHY = 0;

    /**
     * Readable and internally consistent, but NO MAC EXISTS, so nothing about
     * authenticity was proven. Deliberately NOT 0.
     *
     * 10 rather than 1: this is not an error. The state is consistent and there is
     * nothing to repair, so a caller that treats "non-zero" as "broken" will take a
     * safe action (stop and look). It is outside 2..9 so no damage handler can
     * mistake it for a state it knows.
     */
    public const LEGACY_UNVERIFIED = 10;

    /*
     * ── repairable / blocked-by-another-process ────────────────────────────
     */

    /** The ledger holds verified records the anchor has not seen; `--force` repairs it. */
    public const LEDGER_AHEAD = 2;

    /** Another process holds the migration lock. Retry later; nothing is wrong. */
    public const LOCK_REFUSED = 4;

    /*
     * ── damage: never repaired by moving the anchor ────────────────────────
     */

    /** Mode, ownership or I/O — the file cannot be trusted to be read. */
    public const UNREADABLE = 5;

    /** A record's MAC does not verify: it was edited, forged, or the key changed. */
    public const MAC_INVALID = 6;

    /** The v2 marker is present but does not agree with the chain, or the anchor claims a different one. */
    public const MARKER_INVALID = 7;

    /** Sequence, chain link, trailing newline (torn write), or a version regression. */
    public const CHAIN_INVALID = 8;

    /** The anchor does not authenticate: wrong MAC, foreign install, forged, or unsigned on a signed host. */
    public const ANCHOR_INVALID = 9;

    /** The anchor is absent while records exist. Not repairable: a deleted witness. */
    public const ANCHOR_MISSING = 3;

    /** The anchor claims more grants than the ledger holds: a record was removed. */
    public const ANCHOR_AHEAD = 3;

    /**
     * THE TABLE. Every state `MigrationGrantLedger::diagnose()` can return maps to
     * exactly one code here, and nowhere else.
     *
     * `ANCHOR_MISSING` and `ANCHOR_AHEAD` share 3 on purpose: both mean "the witness
     * says more happened than the file records", and the operator action is the same
     * (restore from a known-good copy; never rebuild). The distinction is preserved
     * in the state name and in the message, which is where an operator needs it.
     *
     * @var array<string,int>
     */
    private const MAP = [
        'HEALTHY'           => self::HEALTHY,
        'LEGACY_UNVERIFIED' => self::LEGACY_UNVERIFIED,
        'LEDGER_AHEAD'      => self::LEDGER_AHEAD,
        'ANCHOR_AHEAD'      => self::ANCHOR_AHEAD,
        'ANCHOR_MISSING'    => self::ANCHOR_MISSING,
        'UNREADABLE'        => self::UNREADABLE,
        'MAC_INVALID'       => self::MAC_INVALID,
        'MARKER_INVALID'    => self::MARKER_INVALID,
        'CHAIN_INVALID'     => self::CHAIN_INVALID,
        'ANCHOR_INVALID'    => self::ANCHOR_INVALID,
    ];

    /**
     * The exit code for a diagnosis state.
     *
     * An UNKNOWN state returns `UNREADABLE` rather than 0. A state this table does
     * not know about is a state this code cannot reason about, and the only safe
     * verdict for "I do not understand what I am looking at" is a non-zero one.
     * Returning 0 here would make a future state — added to `diagnose()` but not to
     * this table — silently report "healthy" to every automation on the host, which
     * is the failure this class exists to prevent.
     */
    public static function for(string $state): int
    {
        return self::MAP[$state] ?? self::UNREADABLE;
    }

    /**
     * Is this state one in which the evidence is intact AND verified?
     *
     * Used to write assertions and guards that cannot drift from the table. Note
     * that `LEGACY_UNVERIFIED` is deliberately excluded: it is consistent, not
     * verified, and the two are different questions.
     */
    public static function isVerified(string $state): bool
    {
        return $state === 'HEALTHY';
    }

    /**
     * Is this state one where nothing needs an operator?
     *
     * `HEALTHY` and `LEGACY_UNVERIFIED` both need no repair. This is a *repair*
     * question, not a *trust* question — `LEGACY_UNVERIFIED` returns true here and
     * false from `isVerified()`, and that difference is the whole point of the two
     * states existing.
     */
    public static function isConsistent(string $state): bool
    {
        return $state === 'HEALTHY' || $state === 'LEGACY_UNVERIFIED';
    }

    /**
     * Every state this policy knows, for tests that assert the table is complete
     * against `diagnose()`'s reachable states.
     *
     * @return list<string>
     */
    public static function states(): array
    {
        return array_keys(self::MAP);
    }

    /**
     * The documented codes, for `--help` and for the operator guide, so the prose
     * cannot drift from the table either.
     *
     * @return array<int,string>
     */
    public static function describe(): array
    {
        return [
            self::HEALTHY           => 'HEALTHY — every record verified',
            self::LEDGER_AHEAD      => 'LEDGER_AHEAD — repairable with --force',
            self::ANCHOR_MISSING    => 'ANCHOR_MISSING / ANCHOR_AHEAD — not repairable (deletion)',
            self::LOCK_REFUSED      => 'lock refused — another process holds it',
            self::UNREADABLE        => 'UNREADABLE — mode, ownership or I/O',
            self::MAC_INVALID       => 'MAC_INVALID — a record was edited or forged',
            self::MARKER_INVALID    => 'MARKER_INVALID — the witness is damaged',
            self::CHAIN_INVALID     => 'CHAIN_INVALID — sequence, chain or torn write',
            self::ANCHOR_INVALID    => 'ANCHOR_INVALID — anchor forged, foreign or unsigned',
            self::LEGACY_UNVERIFIED => 'LEGACY_UNVERIFIED — readable, NOT verified (do not treat as healthy)',
        ];
    }

    /**
     * Guard for the invariant itself.
     *
     * Called from `diagnose()` so that a future edit which makes a damage state
     * return 0 fails at the point of the edit, not months later in a deploy script.
     * The rule: only `HEALTHY` may map to 0.
     *
     * @throws LedgerIntegrityError
     */
    public static function assertPolicyIntact(): void
    {
        foreach (self::MAP as $state => $code) {
            $shouldBeZero = $state === 'HEALTHY';

            if ($shouldBeZero !== ($code === self::HEALTHY)) {
                throw new LedgerIntegrityError(
                    "ledger exit-code policy is broken: state {$state} maps to {$code}. "
                    . 'Only HEALTHY may exit 0 — every other state would be read as "healthy" '
                    . 'by an automation that checks `$?`.'
                );
            }
        }
    }
}
