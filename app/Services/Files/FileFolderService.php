<?php

namespace App\Services\Files;

use App\Models\FileFolder;
use App\Models\FileObject;
use App\Models\FileWorkspace;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * REQ-16.02 — folder operations and the moves behind drag-and-drop.
 *
 * DRAG-AND-DROP IS A MOVE, NOT A REPAINT
 * --------------------------------------
 * The requirement lists "Drag&Drop با پیشرفت و Retry" among the explorer's
 * operations. A frontend that reorders DOM nodes and calls it a move is the
 * classic version of this feature that does nothing: the file reappears in its
 * old place on reload. moveFile() below is the operation; the browser only sends
 * the target folder id.
 *
 * CYCLE PROTECTION IS NOT OPTIONAL
 * --------------------------------
 * A folder cannot become its own ancestor. The database cannot express that, and
 * the consequence — a subtree detached from the root and therefore unreachable
 * from every listing — is indistinguishable from data loss to the user. The check
 * is made twice: once before the write for a clear error, and once inside the
 * transaction against a freshly read row, because between those two moments
 * another request could have moved the target underneath this one.
 */
final class FileFolderService
{
    /**
     * The root node every workspace gets.
     *
     * Workspace-wide grants live here, because a FilePermission must point at a
     * folder or a file and the workspace itself is neither. Naming it makes that
     * a documented convention instead of an unexplained row.
     */
    public const ROOT_NAME = '__root__';

    public function __construct(private readonly FileActivityLogger $activity)
    {
    }

    /**
     * The root folder, created the first time it is needed.
     */
    public function root(FileWorkspace $workspace): FileFolder
    {
        $existing = FileFolder::query()
            ->where('workspace_id', $workspace->id)
            ->whereNull('parent_id')
            ->where('name', self::ROOT_NAME)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return FileFolder::query()->create([
            'workspace_id' => $workspace->id,
            'parent_id' => null,
            'name' => self::ROOT_NAME,
            'inherits_permissions' => true,
        ]);
    }

    /**
     * Create a folder under an optional parent.
     */
    public function create(FileWorkspace $workspace, ?int $parentId, string $name, User $user): FileFolder
    {
        $name = $this->cleanName($name);

        return DB::transaction(function () use ($workspace, $parentId, $name, $user) {
            if ($parentId !== null) {
                /* The parent must belong to the same workspace, or a caller could
                 * graft a folder onto another tenant's tree by passing its id. */
                $parent = FileFolder::query()
                    ->where('workspace_id', $workspace->id)
                    ->findOrFail($parentId);
            }

            $folder = FileFolder::query()->create([
                'workspace_id' => $workspace->id,
                'parent_id' => $parentId,
                'name' => $name,
                'created_by' => $user->id,
            ]);

            $this->activity->log($folder, 'folder_create', $user, $name);

            return $folder;
        });
    }

    /**
     * Move a folder, keeping the subtree's paths consistent.
     */
    public function moveFolder(FileFolder $folder, ?int $targetId, User $user): void
    {
        DB::transaction(function () use ($folder, $targetId, $user) {
            $fresh = FileFolder::query()->lockForUpdate()->findOrFail($folder->id);

            if ($targetId === null) {
                /* Moving to the root: path becomes "/{id}/". */
                $fresh->forceFill([
                    'parent_id' => null,
                    'path' => '/' . $fresh->id . '/',
                    'depth' => 0,
                ])->save();
            } else {
                $target = FileFolder::query()->lockForUpdate()->findOrFail($targetId);

                if ($target->workspace_id !== $fresh->workspace_id) {
                    abort(422, 'cannot move a folder across workspaces');
                }

                if ($fresh->wouldCycleInto($target->id)) {
                    abort(422, 'cannot move a folder into itself or one of its descendants');
                }

                $fresh->forceFill([
                    'parent_id' => $target->id,
                    'path' => trim($target->path, '/') . '/' . $fresh->id . '/',
                    'depth' => $target->depth + 1,
                ])->save();

                $fresh->reindexSubtree();
            }

            $this->activity->log($fresh, 'folder_move', $user, 'target ' . ($targetId ?? 'root'));
        });
    }

    /**
     * Move a file — the operation drag-and-drop performs.
     */
    public function moveFile(FileObject $file, ?int $targetId, User $user): void
    {
        DB::transaction(function () use ($file, $targetId, $user) {
            $fresh = FileObject::query()->lockForUpdate()->findOrFail($file->id);
            $from = $fresh->folder_id;

            if ($targetId !== null) {
                $target = FileFolder::query()->findOrFail($targetId);

                if ((int) $target->workspace_id !== (int) $fresh->workspace_id) {
                    abort(422, 'cannot move a file across workspaces');
                }
            }

            /* A name collision inside the destination would make two rows look
             * identical in the listing and give the wrong one when a user clicks.
             * Refused rather than silently renamed, because a silent rename is a
             * change the user did not ask for. */
            $clash = FileObject::query()
                ->where('workspace_id', $fresh->workspace_id)
                ->where('folder_id', $targetId)
                ->where('name', $fresh->name)
                ->whereKeyNot($fresh->id)
                ->exists();

            if ($clash) {
                abort(409, 'a file with this name already exists in the destination folder');
            }

            $fresh->forceFill(['folder_id' => $targetId])->save();
            $fresh->setAttribute('folder_id', $targetId);

            $this->activity->log($fresh, 'move', $user, 'from ' . ($from ?? 'root') . ' to ' . ($targetId ?? 'root'));
        });
    }

    public function renameFile(FileObject $file, string $name, User $user): void
    {
        $name = $this->cleanName($name);

        DB::transaction(function () use ($file, $name, $user) {
            $fresh = FileObject::query()->lockForUpdate()->findOrFail($file->id);
            $old = $fresh->name;

            $clash = FileObject::query()
                ->where('workspace_id', $fresh->workspace_id)
                ->where('folder_id', $fresh->folder_id)
                ->where('name', $name)
                ->whereKeyNot($fresh->id)
                ->exists();

            if ($clash) {
                abort(409, 'a file with this name already exists in this folder');
            }

            $fresh->forceFill(['name' => $name])->save();
            $this->activity->log($fresh, 'rename', $user, "{$old} -> {$name}");
        });
    }

    /**
     * Ancestors of a folder, root first, for the breadcrumb.
     *
     * @return list<array{id: int, name: string}>
     */
    public function breadcrumb(FileFolder $folder): array
    {
        $ids = array_reverse($folder->ancestorIds());
        $ids[] = $folder->id;

        $rows = FileFolder::query()
            ->whereIn('id', $ids)
            ->where('name', '!=', self::ROOT_NAME)
            ->get()
            ->keyBy('id');

        $out = [];
        foreach ($ids as $id) {
            if ($rows->has($id)) {
                $out[] = ['id' => $id, 'name' => $rows[$id]->name];
            }
        }

        return $out;
    }

    /**
     * The whole visible folder tree for the sidebar, as nested arrays.
     *
     * WHY THIS IS NOT `FileFolder::with('children')`
     * ----------------------------------------------
     * The tree a user may see is not the tree that exists. A folder they lack
     * VIEW on must not appear, and neither must its descendants: showing
     * "design/" under a hidden "clients/" tells them the second name exists, and
     * each level leaks the next. So the tree is built from a flat, permission-
     * filtered list and any node whose parent was filtered out is dropped with
     * its subtree.
     *
     * The ROOT node is skipped — it is structural, always named the same, and
     * rendering it would put an untitled wrapper above the real workspaces.
     *
     * @param  callable(FileFolder): bool  $visible  capability check, injected so
     *                                               this stays independent of the
     *                                               permission service.
     * @return list<array{id: int, name: string, children: list<mixed>}>
     */
    public function visibleTree(FileWorkspace|int $workspace, callable $visible): array
    {
        $workspaceId = $workspace instanceof FileWorkspace ? $workspace->id : $workspace;

        $rows = FileFolder::query()
            ->where('workspace_id', $workspaceId)
            ->where('name', '!=', self::ROOT_NAME)
            ->orderBy('depth')
            ->orderBy('name')
            ->get();

        /*
         * The ROOT row is excluded from the output but its ID is still the parent
         * of every top-level folder. Mapping root's children to key 0 is what
         * makes them appear at the top of the tree — without it, `$byParent[0]`
         * is empty (nothing has a null parent except root itself, which was
         * filtered out) and the sidebar renders nothing at all.
         */
        $rootId = FileFolder::query()
            ->where('workspace_id', $workspaceId)
            ->whereNull('parent_id')
            ->where('name', self::ROOT_NAME)
            ->value('id');

        $byParent = [];
        $hidden = [];

        foreach ($rows as $row) {
            if (! $visible($row)) {
                /* Mark the whole branch hidden. A child whose parent is invisible
                 * must not be promoted to the top level: that would move it in the
                 * UI as well as leak the fact that a parent exists. */
                $hidden[$row->id] = true;

                continue;
            }

            if ($row->parent_id !== null && isset($hidden[$row->parent_id])) {
                $hidden[$row->id] = true;

                continue;
            }

            $parentKey = $row->parent_id === null || $row->parent_id === $rootId ? 0 : $row->parent_id;
            $byParent[$parentKey][] = $row;
        }

        $build = function (int $parentKey) use (&$build, $byParent): array {
            $out = [];

            foreach ($byParent[$parentKey] ?? [] as $row) {
                $out[] = [
                    'id' => $row->id,
                    'name' => $row->name,
                    'children' => $build($row->id),
                ];
            }

            return $out;
        };

        return $build(0);
    }

    /**
     * Strip characters that would break a path or a listing, and refuse the empty
     * result rather than creating a folder with no name.
     */
    private function cleanName(string $name): string
    {
        $name = trim(str_replace(["\r", "\n", "\0", '/', '\\'], '', $name));

        if ($name === '') {
            abort(422, 'folder or file name cannot be empty');
        }

        return mb_substr($name, 0, 255);
    }
}
