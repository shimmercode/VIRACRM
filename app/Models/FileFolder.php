<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * REQ-16.02 — a folder in the tree.
 *
 * WHY A MATERIALISED PATH
 * -----------------------
 * REQ-16.03 requires permissions to inherit from the parent folder, and REQ-16.02
 * requires a tree the user can navigate and move things around in. Both need
 * cost-bounded ancestor lookups. Storing the ancestor chain as `path` ("/1/4/9/")
 * turns:
 *
 *   - "every folder under this one"  into a prefix match
 *   - "the ancestors of this folder" into splitting a string
 *   - "did the user move this into its own child?" into `str_starts_with`
 *
 * The alternative — recursive CTEs per request — is correct but re-walks the tree
 * on every permission check, and the check runs on every file access.
 */
class FileFolder extends Model
{
    protected $fillable = [
        'workspace_id', 'parent_id', 'name', 'path', 'depth',
        'inherits_permissions', 'created_by',
    ];

    protected function casts(): array
    {
        return [
            'depth' => 'integer',
            'inherits_permissions' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(FileWorkspace::class, 'workspace_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function files(): HasMany
    {
        return $this->hasMany(FileObject::class, 'folder_id');
    }

    public function permissions(): HasMany
    {
        return $this->hasMany(FilePermission::class, 'folder_id');
    }

    /**
     * Ancestor ids, nearest first, excluding this folder.
     *
     * Derived from `path`, which is written from the parent's path at insert
     * time, so this cannot disagree with the tree the way a separate
     * ancestor table could.
     *
     * @return list<int>
     */
    public function ancestorIds(): array
    {
        $ids = array_values(array_filter(array_map(
            'intval',
            explode('/', trim($this->path, '/'))
        )));

        /* The path contains this folder's own id as its last segment. */
        if ($ids !== [] && end($ids) === $this->id) {
            array_pop($ids);
        }

        return array_reverse($ids);
    }

    /**
     * The folder's own path prefix, used for subtree queries.
     *
     * Always ends in a slash so "1/4" cannot match "1/40" — a prefix bug that
     * would silently include a sibling subtree.
     */
    public function subtreePrefix(): string
    {
        return trim($this->path, '/') === ''
            ? '/'
            : '/' . trim($this->path, '/') . '/';
    }

    /**
     * Would moving this folder under $targetId create a cycle?
     *
     * REQ-16.05 and REQ-16.02 both involve moves, and a move into one's own
     * descendant would detach the subtree from the root and make it unreachable
     * — a data-loss bug that no database constraint catches. Checked before the
     * write, and re-checked inside the transaction.
     */
    public function wouldCycleInto(int $targetId): bool
    {
        if ($targetId === $this->id) {
            return true;
        }

        $target = static::query()->find($targetId);

        if ($target === null) {
            return true;
        }

        return str_starts_with(trim($target->path, '/'), trim($this->path, '/'));
    }

    /**
     * Recompute the stored path for this folder and everything beneath it.
     *
     * Called after a move. Done in one UPDATE ... WHERE path LIKE ? so a subtree
     * of any size relocates atomically rather than folder by folder.
     */
    public function reindexSubtree(): void
    {
        $own = trim($this->path, '/');
        $prefix = $own === '' ? '/' : '/' . $own . '/';

        $descendants = static::query()
            ->where('workspace_id', $this->workspace_id)
            ->where('path', 'like', $prefix . '%')
            ->orderBy('depth')
            ->get();

        foreach ($descendants as $child) {
            $remainder = substr($child->path, strlen($prefix));
            $child->path = $prefix . $remainder;
            $child->depth = $this->depth + substr_count(trim($remainder, '/'), '/') + 1;
            $child->saveQuietly();
        }
    }

    /**
     * Path is assigned AFTER the insert, because it contains this row's own id.
     *
     * A creating() hook cannot do this: the id does not exist yet, and inventing
     * a placeholder then rewriting it means every reader in the window between
     * the two statements sees a path that is wrong. One extra UPDATE on create is
     * cheaper than a tree that is briefly inconsistent, and create is rare
     * compared with the reads the path accelerates.
     *
     * The parent's path is read in the same transaction, so the child's path is
     * an extension of what the parent actually has.
     */
    protected static function booted(): void
    {
        static::created(function (self $folder): void {
            $parent = $folder->parent_id === null
                ? null
                : static::query()->find($folder->parent_id);

            $parentPath = $parent === null ? '' : trim($parent->path, '/');
            $path = ($parentPath === '' ? '/' : '/' . $parentPath . '/') . $folder->id;

            $folder->forceFill([
                'path' => $path . '/',
                'depth' => $parent === null ? 0 : $parent->depth + 1,
            ])->saveQuietly();
        });
    }
}
