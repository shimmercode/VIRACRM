<?php

namespace App\Models;

use App\Services\Files\FileCapability;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * REQ-16.03 — one grant of one capability to one subject on one node.
 *
 * A ROW PER CAPABILITY, NOT A BITMASK
 * -----------------------------------
 * A bitmask column would be faster to read, but it cannot answer "who granted
 * this, and when" — which the audit requirement needs — and it makes an explicit
 * Deny impossible to distinguish from an absent bit. Deny-beats-allow is the
 * requirement's central rule and it needs its own addressable row.
 *
 * EXACTLY ONE NODE
 * ---------------
 * A grant points at a folder OR a file, never both and never neither. The
 * database cannot express that with a simple constraint across nullable foreign
 * keys, so it is validated on save; a grant that points nowhere would be a
 * permission that can never be checked, which reads as "granted" in a UI listing
 * and grants nothing in practice.
 */
class FilePermission extends Model
{
    protected $fillable = [
        'folder_id', 'file_id', 'subject_type', 'subject_id',
        'capability', 'allow', 'is_inherited', 'granted_by',
    ];

    protected function casts(): array
    {
        return [
            'allow' => 'boolean',
            'is_inherited' => 'boolean',
            'subject_id' => 'integer',
        ];
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(FileFolder::class, 'folder_id');
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(FileObject::class, 'file_id');
    }

    public function grantor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    protected static function booted(): void
    {
        static::saving(function (self $grant): void {
            FileCapability::assertKnown((string) $grant->capability);
            FileCapability::assertKnownSubjectType((string) $grant->subject_type);

            $hasFolder = $grant->folder_id !== null;
            $hasFile = $grant->file_id !== null;

            if ($hasFolder === $hasFile) {
                throw new \InvalidArgumentException(
                    'a file permission must point at exactly one of folder_id or file_id'
                );
            }

            /* The organisation scope is the only one that may leave subject_id
             * null, because it names the tenant itself. */
            if ($grant->subject_type !== 'organization' && $grant->subject_id === null) {
                throw new \InvalidArgumentException(
                    "a '{$grant->subject_type}' grant must name a subject id"
                );
            }
        });
    }
}
