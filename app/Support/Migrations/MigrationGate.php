<?php

declare(strict_types=1);

namespace App\Support\Migrations;

/**
 * WHETHER A GRANTED MIGRATION MAY RUN — AND ONLY ONCE.
 *
 * A grant is supplied per-run and never persisted in configuration:
 *
 *     php artisan migrate \
 *         --allow-migration=customer_phones:up \
 *         --allow-nonce=8f3c...e1
 *
 * WHY NOT config()/env()
 * ----------------------
 * `LoadConfiguration::bootstrap()` (LoadConfiguration.php:24-35) reads
 * bootstrap/cache/config.php and skips every config file when it exists. So a
 * value placed in .env is invisible once `config:cache` has run — and worse, a
 * value that was visible when the cache was built stays baked into the cache
 * for every later process. That is a permanent grant, which is exactly what C-4
 * forbids. Neither failure mode is acceptable, so neither is used.
 *
 * WHY argv AND NOT A TEMPORARY FILE
 * ---------------------------------
 * `$_SERVER['argv']` describes one process invocation. It is not written
 * anywhere, cannot survive the process, and is not read by `config:cache`.
 * A temp file would need cleanup that a crash skips, and a crash is precisely
 * when a stale grant is most dangerous.
 *
 * THE TWO LEVELS OF ONE-SHOT
 * --------------------------
 * Level 1 — same process. `self::$consumed` refuses a second read of the same
 * key. This is genuine but local: a new PHP process starts with an empty array.
 *
 * Level 2 — across processes. The grant ledger (MigrationGrantLedger) records
 * the key on disk under an exclusive lock before anything runs. A replayed
 * nonce in a later process is refused there. See that class for the limits of
 * the guarantee — it is not tamper-proof against someone who can write the file.
 *
 * Level 2 is what makes a replay after a crash impossible; level 1 alone does
 * not, and a design that claimed otherwise would be wrong.
 */
final class MigrationGate
{
    /** Keys already consumed in THIS process. */
    private static array $consumed = [];

    /** Tokens supplied on the command line, parsed once. */
    private static ?array $grants = null;

    /** Tokens refused in this process — kept for diagnostics and tests. */
    private static array $refusals = [];

    /* ── grant parsing ─────────────────────────────────────────────────── */

    /**
     * Read `--allow-migration=<token>:<direction>` and `--allow-nonce=<hex>`
     * from argv.
     *
     * Shape is strict on purpose. A lenient parser accepts `--allow-migration=*`
     * or a bare token, and either would widen the grant beyond what the owner
     * wrote down.
     *
     * @return array{grants: array<string,string>, nonce: ?string}
     */
    public static function parseArgv(): array
    {
        $grants = [];
        $nonce  = null;

        foreach ($_SERVER['argv'] ?? [] as $arg) {
            if (! is_string($arg)) {
                continue;
            }

            if (str_starts_with($arg, '--allow-migration=')) {
                $value = substr($arg, 18);

                /* token:direction — both halves mandatory, no wildcards. */
                if (preg_match('/^([a-z0-9_]+):(up|down)$/i', $value, $m) === 1) {
                    $grants[$m[1] . ':' . $m[2]] = $m[1] . ':' . $m[2];
                }

                continue;
            }

            if (str_starts_with($arg, '--allow-nonce=')) {
                $value = substr($arg, 14);

                /* 16+ hex characters. A guessable nonce makes the ledger replayable. */
                if (preg_match('/^[0-9a-f]{16,128}$/i', $value) === 1) {
                    $nonce = strtolower($value);
                }
            }
        }

        return ['grants' => $grants, 'nonce' => $nonce];
    }

    /** Both lists, resolved once per process. */
    private static function parsed(): array
    {
        return self::$grants ??= self::parseArgv();
    }

    /**
     * Is a grant present for this token and direction — without consuming it?
     *
     * Used by the preflight, which must be able to look before it leaps: a
     * rollback of five migrations needs all five checked before the first down()
     * runs, not one at a time as each is reached.
     *
     * A PEEK MUST NOT PROMISE MORE THAN A CONSUME WOULD DELIVER (F7).
     *
     * `peek` answers "a grant is present", and three callers act on that answer
     * without ever consuming it:
     *
     *   - `ViraMigration::shouldRun()` returns true, so `artisan migrate` prints
     *     the migration as one it will run;
     *   - `GuardedMigrator::pretendToRun()` lets `--pretend` report success, and
     *     its own docblock says a pretend run that succeeds "claims the real run
     *     would succeed, and it would not";
     *   - `MigrationPreflight` decides whether to proceed to the per-migration
     *     checks at all.
     *
     * Measured before this fix, with APP_KEY absent and a well-formed grant on
     * the command line:
     *
     *     peek(...)      -> TRUE
     *     consume(...)   -> refused: APP_KEY is not available
     *
     * So `--pretend` printed a green line for a migration that the real run
     * refuses. The nonce was valid, but the grant could not have been recorded,
     * which is the whole point of a grant. `peek` is a PREDICTION of `consume`,
     * and every refusal `consume` makes for reasons visible before any write must
     * already be visible to the prediction.
     *
     * The key requirement is the cheapest of those and the one that was missing.
     * It is checked here after the presence test, so the message an operator gets
     * from `peek`-driven paths stays "no grant present" when that is the real
     * problem, and names the key only when a grant exists but could not be spent.
     */
    public static function peek(string $token, string $direction): bool
    {
        $key = $token . ':' . $direction;

        if (! isset(self::parsed()['grants'][$key]) || self::parsed()['nonce'] === null) {
            return false;
        }

        /*
         * A grant is present. It is only spendable if the host can record it: an
         * unsigned record is not evidence, so `consume()` refuses without a key and
         * `peek()` must agree. Reporting the grant as usable here and refusing it
         * one step later is precisely the "pretend run claims the real run would
         * succeed" failure the guard exists to prevent.
         */
        return MigrationGrantLedger::canIssueSignedGrants();
    }

    /**
     * Consume a grant. Throws when absent, malformed, already consumed in this
     * process, or already recorded by the ledger.
     *
     * Consuming happens at most once per key per process, and the ledger makes
     * it at most once per nonce across processes.
     */
    public static function consume(string $token, string $direction): void
    {
        $key = $token . ':' . $direction;

        if (! self::peek($token, $direction)) {
            self::$refusals[$key] = 'no grant on the command line';

            throw new BlockedMigrationException(
                "migration '{$token}' cannot run {$direction}: no grant present. "
                . "Supply --allow-migration={$token}:{$direction} --allow-nonce=<hex> "
                . 'and record the decision in docs/OPEN_DECISIONS.md.'
            );
        }

        if (isset(self::$consumed[$key])) {
            self::$refusals[$key] = 'already consumed in this process';

            throw new BlockedMigrationException(
                "grant for {$key} was already consumed in this process. "
                . 'A grant authorises one migration run, not a session.'
            );
        }

        $nonce = (string) self::parsed()['nonce'];

        /* Level 2: the durable ledger. Throws when the nonce was seen before. */
        MigrationGrantLedger::consumeOnce($token, $direction, $nonce);

        self::$consumed[$key] = $nonce;
    }

    /* ── policy queries used by the guards ─────────────────────────────── */

    /**
     * May this migration run at all, and does that need a grant?
     *
     * Returns the policy state; the caller decides what to do with it. Kept
     * separate from `consume()` so preflight can ask without spending anything.
     */
    public static function stateOf(string $migration): string
    {
        return MigrationPolicy::for($migration);
    }

    /**
     * The nonce presented on this command line, or null.
     *
     * Read-only accessor for the audit trail: a record that says "a grant was
     * used" is much less useful than one that names which grant.
     */
    public static function nonce(): ?string
    {
        return self::parsed()['nonce'];
    }

    /** Cleared between tests and between long-lived processes. */
    public static function reset(): void
    {
        self::$consumed = [];
        self::$grants   = null;
        self::$refusals = [];
    }

    /** @return array<string,string> */
    public static function refusals(): array
    {
        return self::$refusals;
    }

    /** @return array<string,string> */
    public static function consumed(): array
    {
        return self::$consumed;
    }
}
