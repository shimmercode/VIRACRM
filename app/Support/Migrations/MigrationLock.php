<?php

declare(strict_types=1);

namespace App\Support\Migrations;

/**
 * ONE MIGRATION AT A TIME, ACROSS PROCESSES.
 *
 * A grant and a grant ledger are not enough on their own. Two operators can
 * hold two different, individually valid grants for the same migration and run
 * them simultaneously: neither ledger key collides, so the ledger stays quiet,
 * and both reach `Schema::create()`. The second one fails on "table already
 * exists" at best, and on SQLite — where DDL is not wrapped in a transaction by
 * the migrator (`SQLiteGrammar` does not override `supportsSchemaTransactions()`,
 * so it stays false) — it can leave a half-applied schema.
 *
 * THE LOCK
 * --------
 * An exclusive, non-blocking `flock()` on a dedicated file. Non-blocking
 * because a migration waiting silently on a lock for an unknown time is worse
 * than a clear refusal: the operator can see who holds it and why.
 *
 * RELEASE ON EVERY PATH
 * ---------------------
 * `finally` covers success and exception. It cannot cover a hard kill — and a
 * killed process releases its flock when the kernel closes its descriptors,
 * which is precisely why flock was chosen over a lockfile whose existence had
 * to be trusted. A crash therefore does not leave the migration permanently
 * locked, and no "stale lock recovery" step is needed (such a step would
 * reintroduce the race it was meant to fix).
 *
 * WHAT IT DOES NOT DO
 * -------------------
 * `flock()` is advisory and unreliable over NFS. On a single host — which is
 * how this product is deployed — it is sound. Across hosts it is not, and the
 * documentation says so rather than implying otherwise.
 */
final class MigrationLock
{
    private static ?string $path = null;

    /** @var resource|null */
    private static $handle = null;

    /**
     * HOW MANY TIMES acquire() HAS BEEN CALLED WITHOUT A MATCHING release().
     *
     * WITHOUT THIS, A NESTED RELEASE BREAKS THE OUTER LOCK.
     *
     * `acquire()` returns immediately when the lock is already held by this
     * process (one migration command may run several files), and the caller in
     * `GuardedMigrator::guarded()` releases in a `finally`. Those two facts
     * together are a bug: an inner `release()` drops the flock that the outer
     * caller is still relying on, so a second process can slip in while the first
     * is midway through its migration.
     *
     * That was observed: a probe process acquired the lock while a `migrate` was
     * in progress, because the inner per-file release had already let go of it.
     *
     * Counting the depth makes acquire/release a proper nest: only the outermost
     * release closes the handle.
     */
    private static int $depth = 0;

    public static function path(): string
    {
        return self::$path ?? storage_path('framework/migration.lock');
    }

    /** Tests only. */
    public static function usePath(?string $path): void
    {
        self::$path = $path;
    }

    /**
     * Take the lock, or throw.
     *
     * The holder's pid and start time are written into the file so a refusal
     * names the process that owns it.
     */
    public static function acquire(string $what): void
    {
        if (self::$handle !== null) {
            /* Already held by this process — the same run, nested. That is
             * legitimate: one command may migrate several files. Count it so the
             * matching release does not drop the outer lock. */
            self::$depth++;

            return;
        }

        $path = self::path();
        $dir  = dirname($path);

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new BlockedMigrationException("migration lock directory is not writable: {$dir}");
        }

        $handle = @fopen($path, 'c+b');

        if ($handle === false) {
            throw new BlockedMigrationException("migration lock cannot be opened: {$path}");
        }

        /* Measured before this: 0666. Another local account could truncate the
         * lock file while we hold the flock — the lock itself is a separate
         * kernel object and survives, but the owner line we publish for the
         * refusal message would be attacker-controlled. */
        @chmod($path, 0600);

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            /* THE PID IN THE FILE IS A HINT, NOT THE HOLDER.
             *
             * The line below used to report the file's contents as if they named
             * the process to wait for. They do not: the file is truncated and
             * rewritten by whoever takes the lock NEXT, so during a refusal its
             * contents still describe the PREVIOUS holder — which has usually
             * exited by then. The message therefore named a dead pid, and reading
             * it sent me looking for a stale lock twice when the real holder was a
             * live process in another suite of the same run.
             *
             * The refusal is correct either way: flock is held by a live process
             * or it is not held at all, so reaching here means someone IS running.
             * Say what is known and stop implying the rest.
             */
            fclose($handle);

            $last = is_file($path) ? trim((string) file_get_contents($path)) : '';

            throw new BlockedMigrationException(
                "another migration is in progress; refusing to run '{$what}' concurrently. "
                . 'A migration is a single-writer operation. '
                . ($last !== '' ? "(last holder to write this lock file: {$last} — may already have finished)" : '')
            );
        }

        ftruncate($handle, 0);
        fwrite($handle, sprintf('pid=%d since=%s what=%s', getmypid(), gmdate('c'), $what));
        fflush($handle);

        self::$handle = $handle;
        self::$depth = 1;
    }

    /** Release. Safe to call when not held. */
    public static function release(): void
    {
        if (self::$handle === null) {
            return;
        }

        /*
         * AN INNER RELEASE MUST NOT DROP THE OUTER LOCK.
         *
         * Decrement and return while depth remains. `GuardedMigrator` wraps a
         * whole command and `ViraMigration` wraps one migration; both call
         * release, and before this the inner one released the flock the outer one
         * was still holding.
         */
        if (self::$depth > 1) {
            self::$depth--;

            return;
        }

        self::$depth = 0;

        ftruncate(self::$handle, 0);
        fflush(self::$handle);
        flock(self::$handle, LOCK_UN);
        fclose(self::$handle);

        self::$handle = null;
    }

    public static function held(): bool
    {
        return self::$handle !== null;
    }

    /** How many nested acquires are outstanding. Tests and diagnostics only. */
    public static function depth(): int
    {
        return self::$depth;
    }

    /**
     * Drop the lock completely, whatever the depth.
     *
     * For a test harness that has to start from a known state after a failure
     * left the depth non-zero. Production code never calls this: releasing a lock
     * that is still in use is exactly the bug the depth counter exists to stop.
     */
    public static function forceRelease(): void
    {
        if (self::$handle === null) {
            self::$depth = 0;

            return;
        }

        self::$depth = 0;

        ftruncate(self::$handle, 0);
        fflush(self::$handle);
        flock(self::$handle, LOCK_UN);
        fclose(self::$handle);

        self::$handle = null;
    }
}
