<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * REQ-16.01 — the organisational file workspace.
 *
 * The requirement is explicit that File Management is a workspace rather than a
 * simple upload feature, and that ownership belongs to the ORGANISATION rather
 * than to an employee's personal account. Modelling the workspace as its own
 * row makes that a boundary rather than a promise: every folder and file carries
 * a workspace_id, so "which organisation owns this byte" is answerable without
 * consulting who uploaded it.
 *
 * `personal_owner_id` exists for the optional "my drive" view. It never narrows
 * ownership — a personal workspace is still the tenant's.
 */
class FileWorkspace extends Model
{
    protected $fillable = [
        'name', 'slug', 'organization_id', 'personal_owner_id', 'quota_bytes', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'quota_bytes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function folders(): HasMany
    {
        return $this->hasMany(FileFolder::class, 'workspace_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(FileObject::class, 'workspace_id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(FileActivity::class, 'workspace_id');
    }

    /**
     * Bytes currently held, counted from live files.
     *
     * Read from file_objects rather than from a maintained counter because a
     * counter that drifts under-reports and then accepts an upload that exceeds
     * the quota. This is a single indexed SUM; it is not on a hot path.
     */
    public function usedBytes(): int
    {
        return (int) FileObject::query()
            ->where('workspace_id', $this->id)
            ->sum('size');
    }

    public function hasRoomFor(int $bytes): bool
    {
        if ($this->quota_bytes === null) {
            return true;
        }

        return $this->usedBytes() + $bytes <= $this->quota_bytes;
    }
}
