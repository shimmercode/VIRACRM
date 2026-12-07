<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * REQ-16.02 / REQ-16.09 — append-only activity history.
 *
 * "Activity History" is a listed explorer capability, and REQ-16.10 names "Log
 * Leakage" as a threat. Both point the same way: the log must exist and must not
 * contain the content it describes. `detail` carries counts, names and ids —
 * never file bytes, never a token, never a password.
 *
 * Rows are never updated. Deleting a file sets file_id to null rather than
 * cascading, so the record that the file existed survives the file.
 */
class FileActivity extends Model
{
    protected $fillable = [
        'workspace_id', 'file_id', 'folder_id', 'action', 'actor_id', 'detail',
    ];

    public function file(): BelongsTo
    {
        return $this->belongsTo(FileObject::class, 'file_id');
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(FileFolder::class, 'folder_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new \LogicException('file activity is append-only');
        });
    }
}
