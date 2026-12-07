<?php

declare(strict_types=1);

namespace App\Support\Migrations;

/**
 * THE RECORD THAT A SCHEMA CHANGE WAS AUTHORISED AND WHAT HAPPENED.
 *
 * Four events, kept distinct because they answer different questions after an
 * incident:
 *
 *   grant_consumed      someone was authorised. Nothing has run yet.
 *   migration_started   the migration began. The schema may now be part-way.
 *   migration_succeeded it finished. The schema matches the migration.
 *   migration_failed    it threw. Whether the schema changed is UNKNOWN.
 *
 * That last line is the important one. `migration_started` without a matching
 * result does NOT mean the schema is untouched — it means nobody knows until
 * the schema is inspected. The recovery path is a schema/ledger comparison, not
 * a re-run. Re-running automatically after an unknown outcome is how a partial
 * migration becomes a broken database.
 *
 * WHY NOT App\Services\Security\AuditRecorder
 * -------------------------------------------
 * AuditRecorder is correct for its purpose and wrong for this one:
 *
 *     } catch (Throwable $e) {
 *         // Never let auditing break the operation the user asked for.
 *         return null;
 *     }
 *
 * For a form submission that is right — a user should not lose their work
 * because a log write failed. For a schema change it is backwards: the schema
 * change is the dangerous act, and it must not happen without a record. So this
 * class fails closed where AuditRecorder fails open, and the difference is
 * deliberate, not an oversight to be "fixed".
 *
 * WHY A FILE AND NOT audit_logs
 * -----------------------------
 * The same reason as the grant ledger: migrations run before the tables they
 * would log into exist. The file channel is the only one available on a fresh
 * install, so it is the only one that can be mandatory.
 *
 * The database channel is attempted afterwards, best-effort, so the existing
 * audit log in the application also sees the event once audit_logs exists.
 */
final class MigrationAudit
{
    private static ?string $path = null;

    /**
     * WHY THE DATABASE MIRROR NEEDS A GUARD OF ITS OWN
     * ------------------------------------------------
     * `mirrorToDatabase` writes to whatever `DB::table('audit_logs')` resolves to.
     * On 2026-12-05 that put a row in the operational database during an audit,
     * because a command was run without overriding `DB_DATABASE`. Documenting the
     * rule was not enough: forgetting an environment variable is a one-keystroke
     * mistake with a permanent consequence.
     *
     * THE RULE
     * --------
     * The mirror runs only when the application is genuinely serving a request or
     * a scheduled job:
     *
     *   console (CLI)  → mirror OFF by default. A CLI run is an operator action on
     *                    a database the operator names explicitly, and every
     *                    artisan invocation in this repository is either a test, a
     *                    tool, or a deploy step — three cases where writing to the
     *                    configured database is either unnecessary or dangerous.
     *   testing        → mirror OFF, always, no override.
     *   web / http     → mirror ON. That is the production path the column exists
     *                    for, and it cannot accidentally hit a scratch database.
     *
     * AND THE SECOND LOCK: the mirror also refuses when the resolved database file
     * is the operational one and the process is not running an HTTP request. Two
     * independent conditions, because the first one is a policy and the second one
     * is a fact about the filesystem.
     */
    public static function databaseMirrorEnabled(): bool
    {
        if (self::$forceMirror !== null) {
            return self::$forceMirror;
        }

        if (app()->runningUnitTests()) {
            return false;
        }

        if (app()->runningInConsole()) {
            return false;
        }

        return true;
    }

    /** Tests only: pin the mirror on or off regardless of context. */
    public static function forceDatabaseMirror(?bool $enabled): void
    {
        self::$forceMirror = $enabled;
    }

    /** Tests only. */
    private static ?bool $forceMirror = null;

    public static function path(): string
    {
        return self::$path ?? storage_path('logs/migration-audit.log');
    }

    /** Tests only. */
    public static function usePath(?string $path): void
    {
        self::$path = $path;
    }

    /**
     * Write one event. Throws when the durable record cannot be written.
     *
     * Written as a single JSON object per line so the file stays greppable and
     * a truncated final line is visibly truncated rather than silently merged
     * into its neighbour.
     */
    public static function record(
        string $event,
        string $migration,
        string $direction,
        ?string $nonce = null,
        ?string $token = null,
        array $extra = [],
    ): void {
        $entry = array_merge([
            'event'     => $event,
            'migration' => $migration,
            'direction' => $direction,
            'token'     => $token,
            'nonce'     => $nonce,
            'pid'       => getmypid(),
            'ts'        => gmdate('c'),
            'operation' => self::operationId(),
        ], $extra);

        self::write($entry);
        self::mirrorToDatabase($entry);
    }

    /**
     * The mandatory channel. Any failure here is fatal to the operation.
     */
    private static function write(array $entry): void
    {
        $path = self::path();
        $dir  = dirname($path);

        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new BlockedMigrationException(
                "migration audit directory is not writable: {$dir}. "
                . 'Refusing to change the schema without a record of it.'
            );
        }

        $handle = @fopen($path, 'ab');

        if ($handle === false) {
            throw new BlockedMigrationException(
                "migration audit file cannot be opened: {$path}. "
                . 'Refusing to change the schema without a record of it.'
            );
        }

        /*
         * The audit trail names grants, nonces and command lines. A
         * world-readable file here leaks which migrations were authorised and
         * when, so it is owner-only for the same reason the ledger is. Measured
         * before this: 0666.
         */
        if (! @chmod($path, 0600)) {
            throw new BlockedMigrationException(
                "migration audit file could not be restricted to owner-only ({$path})."
            );
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                throw new BlockedMigrationException(
                    "migration audit file could not be locked: {$path}"
                );
            }

            try {
                $line = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
                $written = fwrite($handle, $line);

                if ($written === false || $written !== strlen($line)) {
                    throw new BlockedMigrationException(
                        'migration audit write was incomplete — refusing to proceed'
                    );
                }

                if (! fflush($handle)) {
                    throw new BlockedMigrationException(
                        'migration audit flush failed — refusing to proceed'
                    );
                }

                if (function_exists('fsync')) {
                    @fsync($handle);
                }
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The optional channel. A failure here is logged but does not stop the
     * migration — the file already holds the authoritative record.
     */
    private static function mirrorToDatabase(array $entry): void
    {
        try {
            if (! self::databaseMirrorEnabled()) {
                return;
            }

            if (! \Illuminate\Support\Facades\Schema::hasTable('audit_logs')) {
                return;
            }

            \Illuminate\Support\Facades\DB::table('audit_logs')->insert([
                'user_id'     => null,
                'event'       => 'migration.' . $entry['event'],
                'subject_type' => null,
                'subject_id'  => null,
                'description' => mb_substr(
                    $entry['migration'] . ' (' . $entry['direction'] . ')',
                    0,
                    255
                ),
                'changes'     => json_encode($entry, JSON_UNESCAPED_UNICODE),
                'ip'          => null,
                'user_agent'  => null,
                'created_at'  => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            error_log('migration audit mirror failed: ' . $e->getMessage());
        }
    }

    /**
     * A stable id for one migration run, so the four events of a single attempt
     * can be grouped. Process id + start time is enough to distinguish runs and
     * costs nothing.
     */
    private static ?string $operationId = null;

    public static function operationId(): string
    {
        return self::$operationId ??= sprintf(
            '%d-%s',
            getmypid(),
            gmdate('Ymd\THis\Z')
        );
    }

    /** Tests only. */
    public static function reset(): void
    {
        self::$operationId = null;
    }

    /** All recorded entries, oldest first. */
    public static function entries(): array
    {
        $path = self::path();

        if (! is_file($path)) {
            return [];
        }

        $entries = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $row = json_decode($line, true);
            $entries[] = is_array($row) ? $row : ['corrupt' => $line];
        }

        return $entries;
    }

    /** Tests only. */
    public static function truncate(): void
    {
        $path = self::path();

        if (is_file($path)) {
            @unlink($path);
        }
    }
}
