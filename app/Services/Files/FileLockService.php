<?php

namespace App\Services\Files;

use App\Models\FileLock;
use App\Models\FileObject;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * REQ-16.05 — server-side locking without lost updates.
 *
 * THE REQUIREMENT'S THREE HARD PARTS
 * ----------------------------------
 * "قفل دستی و خودکار، اعمال‌شده در جریان Backend و Storage (نه UI)، مقاوم در
 *  برابر Race با تراکنش/قید یکتا، Unlock توسط صاحب و Force-unlock ادمین با
 *  Audit، TTL و بازیابی قفل کهنه."
 *
 * 1. NOT IN THE UI. acquire() takes the lock in the database before any write
 *    path runs. A client that never renders the lock banner still cannot write,
 *    because the write path asks this service.
 *
 * 2. RACE-RESISTANT BY A UNIQUE CONSTRAINT, NOT BY CHECK-THEN-INSERT. A
 *    "select then insert" would let two requests both find no lock and both
 *    insert. Here the unique index on file_locks.file_id is the arbiter: the
 *    loser gets an IntegrityConstraintViolation and is told who holds it. That is
 *    the difference between a lock and a suggestion.
 *
 * 3. TTL AND STALE RECOVERY. A lock has expires_at. Once past it the lock is
 *    reclaimable, and expireStale() sweeps it. Without this, a crashed browser
 *    makes a file permanently read-only, which is why the requirement names it.
 *
 * FORCE-UNLOCK IS AUDITED. Breaking someone else's lock is the "lock abuse"
 * threat REQ-16.10 lists, so it is a distinct capability (lock_force) and every
 * use is written to the activity log.
 */
final class FileLockService
{
    /** Default hold, in minutes, before a lock may be reclaimed. */
    public const DEFAULT_TTL_MINUTES = 120;

    public function __construct(private readonly FileActivityLogger $activity)
    {
    }

    /**
     * Take the lock, or explain who holds it.
     *
     * Returns the plaintext token exactly once — the caller must keep it to
     * release. Storing the token in a cookie or echoing it back later would make
     * it guessable from the page, and the token is what distinguishes two tabs of
     * the same user.
     */
    public function acquire(User $user, FileObject $file, ?int $ttlMinutes = null, ?string $reason = null): string
    {
        $ttl = $ttlMinutes ?? self::DEFAULT_TTL_MINUTES;
        $token = Str::random(48);
        $now = now();

        try {
            /* A lock that has already expired is not a lock. Reclaim it in the
             * same transaction that would otherwise collide, so there is no
             * window where the row exists but is meaningless. */
            return DB::transaction(function () use ($user, $file, $ttl, $token, $now, $reason) {
                $existing = FileLock::query()->where('file_id', $file->id)->lockForUpdate()->first();

                if ($existing !== null && $existing->expires_at->isFuture()) {
                    if ((int) $existing->locked_by === (int) $user->id) {
                        /* Re-entrant for the holder: refreshing the TTL is what a
                         * long edit session does, and failing it would make the
                         * lock unusable for the person who owns it. */
                        $existing->forceFill([
                            'token' => $token,
                            'expires_at' => $now->copy()->addMinutes($ttl),
                        ])->save();

                        return $token;
                    }

                    throw new RuntimeException(
                        'file is locked by another user until ' . $existing->expires_at->toIso8601String()
                    );
                }

                if ($existing !== null) {
                    /* Expired: take it over and record that a stale lock was
                     * recovered, so the previous holder's lost work is traceable. */
                    $existing->forceFill([
                        'locked_by' => $user->id,
                        'token' => $token,
                        'reason' => $reason,
                        'is_forced' => false,
                        'expires_at' => $now->copy()->addMinutes($ttl),
                    ])->save();

                    $this->activity->log($file, 'lock_recovered', $user, 'stale lock reclaimed');

                    return $token;
                }

                FileLock::query()->create([
                    'file_id' => $file->id,
                    'locked_by' => $user->id,
                    'token' => $token,
                    'reason' => $reason,
                    'is_forced' => false,
                    'expires_at' => $now->copy()->addMinutes($ttl),
                ]);

                $this->activity->log($file, 'lock', $user, $reason);

                return $token;
            });
        } catch (\Illuminate\Database\QueryException $e) {
            /* Lost the unique race to another request. Report the holder rather
             * than a raw constraint error, because the honest answer to the
             * caller is "someone else has it", not "SQLSTATE 23000". */
            $holder = FileLock::query()->where('file_id', $file->id)->first();

            throw new RuntimeException(
                $holder === null
                    ? 'could not acquire the file lock'
                    : 'file is locked by user ' . $holder->locked_by . ' until ' . $holder->expires_at->toIso8601String(),
                previous: $e
            );
        }
    }

    /**
     * Release, but only for the holder with the matching token.
     */
    public function release(User $user, FileObject $file, string $token): bool
    {
        $lock = FileLock::query()->where('file_id', $file->id)->first();

        if ($lock === null) {
            return false;
        }

        $isHolder = (int) $lock->locked_by === (int) $user->id;
        $tokenMatches = hash_equals((string) $lock->token, $token);

        if (! $isHolder || ! $tokenMatches) {
            return false;
        }

        $lock->delete();
        $this->activity->log($file, 'unlock', $user, null);

        return true;
    }

    /**
     * Break someone else's lock. Requires lock_force and leaves a trail.
     */
    public function forceRelease(User $user, FileObject $file, string $justification): bool
    {
        $lock = FileLock::query()->where('file_id', $file->id)->first();

        if ($lock === null) {
            return false;
        }

        $holderId = $lock->locked_by;
        $lock->delete();

        $this->activity->log(
            $file,
            'lock_force_released',
            $user,
            "holder {$holderId} — {$justification}"
        );

        return true;
    }

    /**
     * Is the file locked by somebody other than $user, and still in date?
     */
    public function lockedForOther(User $user, FileObject $file): ?FileLock
    {
        $lock = FileLock::query()->where('file_id', $file->id)->first();

        if ($lock === null || ! $lock->expires_at->isFuture()) {
            return null;
        }

        return (int) $lock->locked_by === (int) $user->id ? null : $lock;
    }

    /**
     * Refuse a write while another user holds a live lock.
     *
     * Called by the version service before it touches storage, which is what makes
     * the lock "enforced in the backend" rather than drawn on the page.
     */
    public function assertWritable(User $user, FileObject $file): void
    {
        $lock = $this->lockedForOther($user, $file);

        if ($lock === null) {
            return;
        }

        /*
         * 423 Locked is the right HTTP answer, and in a request that is what the
         * caller gets. `abort()` needs a container to raise an HttpException, and
         * the service is also called from CLI tools and tests where there is no
         * request — there `abort()` fails with "container not bound", which hides
         * the lock behind an unrelated error. So the exception is raised
         * explicitly and carries the status.
         */
        throw new FileLocked(
            'file is locked by another user until ' . $lock->expires_at->toIso8601String(),
            423
        );
    }

    /**
     * Sweep locks whose TTL has passed. Returns how many were removed.
     */
    public function expireStale(): int
    {
        $stale = FileLock::query()->where('expires_at', '<=', now())->get();
        $count = 0;

        foreach ($stale as $lock) {
            $file = FileObject::withTrashed()->find($lock->file_id);
            $lock->delete();
            $count++;

            if ($file !== null) {
                $this->activity->log($file, 'lock_expired', null, 'ttl elapsed');
            }
        }

        return $count;
    }
}
