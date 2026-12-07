<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * REQ-16.05 — a live lock on one file.
 *
 * `file_id` carries a UNIQUE index in the migration. That single constraint is
 * what makes the lock real: two concurrent acquirers cannot both insert, so the
 * second is rejected by the database rather than by a check-then-act window that
 * both requests could pass.
 *
 * The token is not a session id. It is issued once when the lock is taken and must
 * be presented to release, which is what stops a second tab of the same user from
 * silently releasing a lock it does not own.
 */
class FileLock extends Model
{
    protected $fillable = [
        'file_id', 'locked_by', 'token', 'reason', 'is_forced', 'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'is_forced' => 'boolean',
            'expires_at' => 'datetime',
        ];
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(FileObject::class, 'file_id');
    }

    public function holder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'locked_by');
    }

    public function isLive(): bool
    {
        return $this->expires_at->isFuture();
    }
}
