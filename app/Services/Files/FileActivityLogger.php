<?php

namespace App\Services\Files;

use App\Models\FileActivity;
use App\Models\FileFolder;
use App\Models\FileObject;
use App\Models\User;

/**
 * REQ-16.02 / 16.05 / 16.09 — one place that writes file history.
 *
 * A logger rather than Activity::create sprinkled through the services: the
 * history is only useful if every mutating path writes it, and a caller that
 * forgets is invisible. Keeping it behind one method makes that a one-line
 * review question instead of a search across the codebase.
 *
 * Never throws. History is important but it must not be the reason a restore
 * fails halfway, so a logging failure is swallowed — but the file and the action
 * are already committed by then.
 */
final class FileActivityLogger
{
    public function log(
        FileObject|FileFolder $node,
        string $action,
        ?User $actor,
        ?string $detail = null
    ): void {
        $isFile = $node instanceof FileObject;

        try {
            FileActivity::query()->create([
                'workspace_id' => $node->workspace_id,
                'file_id' => $isFile ? $node->id : null,
                'folder_id' => $isFile ? ($node->folder_id ?? null) : $node->id,
                'action' => $action,
                'actor_id' => $actor?->id,
                'detail' => $detail,
            ]);
        } catch (\Throwable) {
            /* Deliberately silent: see the class note. */
        }
    }
}
