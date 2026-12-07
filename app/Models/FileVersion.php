<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * REQ-16.04 — one immutable content version of a file.
 *
 * APPEND-ONLY, AND THAT IS ENFORCED
 * ---------------------------------
 * The requirement says each version records Version ID/Number, author, date,
 * size, SHA-256, note and storage reference, and that restoring an old version
 * creates a NEW version rather than rewinding the history. A row here therefore
 * describes bytes that never change: restoring copies the pointer forward into a
 * new row and leaves this one alone.
 *
 * `sha256` lives on the version rather than on the file because the hash is a
 * property of the CONTENT. Storing it once on the file would lose the ability to
 * prove that v1 and v4 are byte-identical, which is exactly what a restore
 * without re-upload is.
 *
 * The (file_id, version_no) unique index is the concurrency guarantee: two
 * uploads racing for "next version" cannot both win.
 */
class FileVersion extends Model
{
    protected $fillable = [
        'file_id', 'version_no', 'storage_disk', 'storage_path', 'original_name',
        'mime', 'size', 'sha256', 'note', 'restored_from_version_id', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'version_no' => 'integer',
            'size' => 'integer',
        ];
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(FileObject::class, 'file_id');
    }

    public function restoredFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'restored_from_version_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Refuse to modify an existing version.
     *
     * The ledger is only trustworthy if history cannot be edited after the fact.
     * A silent UPDATE here would let a restore "rewrite" v2 instead of creating
     * v4, which is the failure mode REQ-16.04 names.
     */
    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            throw new \LogicException(
                "file version {$version->id} is immutable — restores must create a new version"
            );
        });
    }
}
