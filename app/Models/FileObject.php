<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * REQ-16.01 / 16.04 / 16.09 — the logical file, distinct from its content.
 *
 * WHY THIS IS NOT `attachments`
 * -----------------------------
 * `attachments` models one uploaded blob with a category. That is enough for
 * "scan of a signed contract" and is not enough for a workspace: a file whose
 * versions accumulate cannot be the same row as its content, because version 2
 * would overwrite version 1's storage path and the requirement says the previous
 * version is never destroyed without a trace.
 *
 * So FileObject is identity (name, folder, owner entity, current pointer) and
 * FileVersion is content. Restoring v2 writes v4 pointing at v2's bytes; nothing
 * is copied or deleted.
 *
 * POLYMORPHIC LINK AND ACCESS ARE SEPARATE
 * ---------------------------------------
 * `attachable_type/id` says which CRM record a file belongs to. It does NOT
 * grant access. REQ-16.09 is explicit that file access must never bypass the CRM
 * module's own permission, and the converse also holds: belonging to a contract
 * does not by itself let a reader open the file. Access comes from
 * FilePermissionService only.
 */
class FileObject extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uuid', 'workspace_id', 'folder_id', 'name', 'current_version_no',
        'attachable_type', 'attachable_id', 'mime', 'size', 'sha256',
        'is_confidential', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'current_version_no' => 'integer',
            'size' => 'integer',
            'is_confidential' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(FileWorkspace::class, 'workspace_id');
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(FileFolder::class, 'folder_id');
    }

    /** The CRM record this file belongs to. Never an access-control input. */
    public function attachable(): MorphTo
    {
        return $this->morphTo();
    }

    public function versions(): HasMany
    {
        return $this->hasMany(FileVersion::class, 'file_id')->orderByDesc('version_no');
    }

    public function currentVersion(): BelongsTo
    {
        return $this->belongsTo(FileVersion::class, 'current_version_no', 'version_no')
            ->where('file_id', $this->id);
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(FilePermission::class, 'file_id');
    }

    public function lock(): BelongsTo
    {
        return $this->belongsTo(FileLock::class, 'id', 'file_id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(FileActivity::class, 'file_id');
    }

    /**
     * The version row the `current_version_no` pointer names.
     *
     * Resolved by query rather than through a relation because a composite key
     * (file_id, version_no) is not what Eloquent's belongsTo expects, and a
     * silently wrong relation here would serve the wrong bytes.
     */
    public function resolveCurrentVersion(): ?FileVersion
    {
        return FileVersion::query()
            ->where('file_id', $this->id)
            ->where('version_no', $this->current_version_no)
            ->first();
    }
}
