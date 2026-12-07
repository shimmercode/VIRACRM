<?php

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Models\FileFolder;
use App\Models\FileObject;
use App\Models\FileVersion;
use App\Models\FileWorkspace;
use App\Services\Files\FileCapability;
use App\Services\Files\FileFolderService;
use App\Services\Files\FileLockService;
use App\Services\Files\FilePermissionService;
use App\Services\Files\FileRejected;
use App\Services\Files\FileVersionService;
use App\Services\Security\AuditRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * REQ-16.02 / 16.04 / 16.05 / 16.09 — the file workspace endpoints.
 *
 * WHY JSON FOR THE EXPLORER
 * -------------------------
 * Drag-and-drop, rename and move are partial updates from a browser, not form
 * posts. Returning a redirect for them would make the client re-fetch the whole
 * tree on every drag, and it would also make the endpoints awkward to test with
 * a plain HTTP client. The mutating actions return JSON; the initial page is a
 * normal route.
 *
 * AUTHORISATION IS PER-REQUEST, NOT PER-PAGE
 * ------------------------------------------
 * Every method calls FilePermissionService for the specific capability it needs.
 * The explorer page hides buttons a user cannot use, but hiding is cosmetic: the
 * tests drive these routes directly with an authenticated session and assert
 * that the server refuses. REQ-16.10 lists "Broken Access Control" first for a
 * reason.
 *
 * ROUTE PARAMETERS ARE BOUND POSITIONALLY.
 * ----------------------------------------
 * The routes are nested under `workspace/{workspace}`, so every method below
 * must accept `$workspace` BEFORE `$file`. Omitting it does not "ignore" the
 * segment — Laravel fills arguments in route order, so the uuid string lands in
 * the `FileObject $file` slot and the request dies with a TypeError that reads
 * like a type bug rather than a missing parameter. That exact failure produced
 * the 500 on download for twenty minutes.
 *
 * NOTHING IS SERVED FROM A PUBLIC PATH. Downloads stream through this controller
 * after an authorisation check, from a disk whose root is outside the document
 * root. A guessed URL returns 403 or 404, never bytes.
 */
final class FileWorkspaceController extends Controller
{
    public function __construct(
        private readonly FilePermissionService $permissions,
        private readonly FileVersionService $versions,
        private readonly FileLockService $locks,
        private readonly FileFolderService $folders,
    ) {
    }

    /**
     * The sidebar's entry point: send the user to a workspace they can open.
     *
     * WHY THIS EXISTS
     * ---------------
     * The explorer lives at `/workspace/{workspace}`, and that URL needs an id
     * the sidebar cannot know. A link hard-coded to one id would work on the
     * machine it was written on and 404 everywhere else — and would follow the
     * first workspace forever even after an administrator created a second.
     *
     * Resolving here instead means the navigation target stays constant, and a
     * user who can reach no workspace gets a real explanation rather than a 404
     * that looks like a broken link.
     *
     * WHICH ONE: the lowest id the user may view. New workspaces therefore do not
     * silently become everyone's landing page, and the choice is stable across
     * requests — a landing page that moved between visits would be worse than no
     * landing page.
     */
    public function landing(Request $request)
    {
        $user = $request->user();

        $workspaces = FileWorkspace::query()
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        foreach ($workspaces as $candidate) {
            $root = FileFolder::query()
                ->where('workspace_id', $candidate->id)
                ->whereNull('parent_id')
                ->where('name', FileFolderService::ROOT_NAME)
                ->first();

            /* No root means the workspace was created outside the service and has
             * nowhere to put a file; skip it rather than opening an empty page
             * that cannot accept an upload. */
            if ($root === null) {
                continue;
            }

            if ($this->permissions->canOnFolder($user, $root, FileCapability::VIEW)) {
                return redirect()->route('workspace.index', ['workspace' => $candidate->id]);
            }
        }

        abort(403, 'به هیچ فضای کاری فایلی دسترسی ندارید.');
    }

    /** The explorer itself: tree + current folder contents. */
    public function index(Request $request, FileWorkspace $workspace)
    {
        $user = $request->user();
        $folderId = $request->integer('folder') ?: null;
        $folder = $folderId === null ? null : FileFolder::query()->findOrFail($folderId);

        /* Opening a folder requires view on it. Without this a user could read
         * the listing of any folder by guessing its id. */
        if ($folder !== null) {
            $this->permissions->authorizeFolder($user, $folder, FileCapability::VIEW);
        }

        $folders = FileFolder::query()
            ->where('workspace_id', $workspace->id)
            ->when($folder === null, fn ($q) => $q->whereNull('parent_id'))
            ->when($folder !== null, fn ($q) => $q->where('parent_id', $folder->id))
            ->orderBy('name')
            ->get()
            ->filter(fn (FileFolder $f) => $this->permissions->canOnFolder($user, $f, FileCapability::VIEW))
            ->values();

        $files = FileObject::query()
            ->where('workspace_id', $workspace->id)
            ->where('folder_id', $folder?->id)
            ->orderBy('name')
            ->get()
            ->filter(fn (FileObject $f) => $this->permissions->can($user, $f, FileCapability::VIEW))
            ->values();

        $breadcrumb = $folder === null ? [] : $this->folders->breadcrumb($folder);

        /*
         * TWO CLIENTS, ONE ROUTE.
         *
         * The explorer page and the drag-and-drop client both need this listing.
         * A browser navigating to /workspace/1 wants HTML; the drop handler wants
         * JSON and says so with `X-Requested-With`/`Accept: application/json`.
         * Splitting the URL would mean two places to keep in step about the same
         * permission filtering, so the shape is chosen at the end instead.
         *
         * `expectsJson()` is the framework's own answer to that question and it
         * was already load-bearing in `store()` — a POST that lacks the header
         * gets a redirect, which is what hid a 422 from the flow suite for an
         * hour. Do not "simplify" this into always-JSON: the page has to exist.
         */
        if (! $request->expectsJson()) {
            return view('workspace.index', [
                'workspace' => $workspace,
                'folder' => $folder,
                'breadcrumb' => $breadcrumb,
                'tree' => $this->folders->visibleTree(
                    $workspace,
                    fn (FileFolder $f) => $this->permissions->canOnFolder($user, $f, FileCapability::VIEW),
                ),
                'folders' => $folders,
                'files' => $files,
                'folderCapabilities' => $folders
                    ->mapWithKeys(fn (FileFolder $f) => [$f->id => $this->folderCapabilities($user, $f)]),
                'canUploadHere' => $folder === null
                    ? $this->canUploadAtWorkspaceRoot($user, $workspace)
                    : $this->permissions->canOnFolder($user, $folder, FileCapability::UPLOAD),
            ]);
        }

        return response()->json([
            'workspace' => ['id' => $workspace->id, 'name' => $workspace->name],
            'folder' => $folder === null ? null : ['id' => $folder->id, 'name' => $folder->name],
            'breadcrumb' => $breadcrumb,
            'folders' => $folders->map(fn (FileFolder $f) => [
                'id' => $f->id,
                'name' => $f->name,
                'capabilities' => $this->folderCapabilities($user, $f),
            ]),
            'files' => $files->map(fn (FileObject $f) => [
                'uuid' => $f->uuid,
                'name' => $f->name,
                'size' => $f->size,
                'mime' => $f->mime,
                'version' => $f->current_version_no,
                'sha256' => $f->sha256,
                'is_confidential' => $f->is_confidential,
                'capabilities' => $this->permissions->capabilitiesFor($user, $f),
            ]),
        ]);
    }

    /** Upload a new file into the current folder. */
    public function store(Request $request, FileWorkspace $workspace): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $folderId = $request->integer('folder_id') ?: null;

        if ($folderId !== null) {
            $folder = FileFolder::query()->findOrFail($folderId);
            $this->permissions->authorizeFolder($user, $folder, FileCapability::UPLOAD);
        } elseif (! $this->canUploadAtWorkspaceRoot($user, $workspace)) {
            abort(403, 'missing file capability: upload');
        }

        $request->validate([
            'file' => ['required', 'file', 'max:' . (int) (\App\Services\Files\AttachmentService::MAX_BYTES / 1024)],
        ]);

        if (! $workspace->hasRoomFor((int) $request->file('file')->getSize())) {
            abort(413, 'workspace quota exceeded');
        }

        try {
            $file = $this->versions->create($user, $workspace->id, $request->file('file'), [
                'folder_id' => $folderId,
                'name' => $request->input('name') ?: $request->file('file')->getClientOriginalName(),
                'attachable_type' => $request->input('attachable_type'),
                'attachable_id' => $request->integer('attachable_id') ?: null,
                'is_confidential' => $request->boolean('is_confidential'),
            ]);
        } catch (FileRejected $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], 422);
            }

            return back()->withInput()->withErrors(['file' => $e->getMessage()]);
        }

        AuditRecorder::record('file_uploaded', $file, "بارگذاری «{$file->name}» در فضای کاری #{$workspace->id}");

        return response()->json(['uuid' => $file->uuid, 'version' => $file->current_version_no], 201);
    }

    /** Replace content: appends a version, never overwrites. */
    public function addVersion(Request $request, FileWorkspace $workspace, FileObject $file): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $this->permissions->authorize($user, $file, FileCapability::UPLOAD);

        $request->validate(['file' => ['required', 'file']]);

        try {
            $version = $this->versions->addVersion($user, $file, $request->file('file'), $request->input('note'));
        } catch (FileRejected $e) {
            return $request->expectsJson()
                ? response()->json(['message' => $e->getMessage()], 422)
                : back()->withErrors(['file' => $e->getMessage()]);
        } catch (\App\Services\Files\FileLocked $e) {
            return response()->json(['message' => $e->getMessage()], 423);
        }

        return response()->json(['version' => $version->version_no, 'sha256' => $version->sha256], 201);
    }

    /** Stream the current version after an authorisation check. */
    public function download(Request $request, FileWorkspace $workspace, FileObject $file): StreamedResponse
    {
        $this->permissions->authorize($request->user(), $file, FileCapability::DOWNLOAD);

        return $this->streamVersion($file, $file->resolveCurrentVersion());
    }

    /** Stream a specific historical version. */
    public function downloadVersion(Request $request, FileWorkspace $workspace, FileObject $file, int $versionNo): StreamedResponse
    {
        $this->permissions->authorize($request->user(), $file, FileCapability::VERSION_VIEW);

        $version = FileVersion::query()->where('file_id', $file->id)->where('version_no', $versionNo)->firstOrFail();

        return $this->streamVersion($file, $version);
    }

    /** Restore an old version by creating a new one. */
    public function restoreVersion(Request $request, FileWorkspace $workspace, FileObject $file, int $versionNo): JsonResponse
    {
        $user = $request->user();
        $this->permissions->authorize($user, $file, FileCapability::VERSION_RESTORE);

        try {
            $version = $this->versions->restore($user, $file, $versionNo);
        } catch (\App\Services\Files\FileLocked $e) {
            return response()->json(['message' => $e->getMessage()], 423);
        }

        return response()->json(['version' => $version->version_no]);
    }

    /**
     * REQ-16.02 drag-and-drop: move a file into another folder.
     */
    public function move(Request $request, FileWorkspace $workspace, FileObject $file): JsonResponse
    {
        $user = $request->user();
        $this->permissions->authorize($user, $file, FileCapability::MOVE);

        $targetId = $request->integer('folder_id') ?: null;

        if ($targetId !== null) {
            $target = FileFolder::query()->findOrFail($targetId);

            /* Moving INTO a folder is a write there too. Without this check a
             * user with move rights could drop a file into a folder they cannot
             * read, which is an upload to a forbidden place. */
            $this->permissions->authorizeFolder($user, $target, FileCapability::UPLOAD);
        }

        $this->locks->assertWritable($user, $file);

        $this->folders->moveFile($file, $targetId, $user);

        return response()->json(['folder_id' => $targetId]);
    }

    /** Rename a file. */
    /**
     * Drag-and-drop for FOLDERS, which is the half the file route does not cover.
     *
     * `FileFolderService::moveFolder()` has refused cycles since it was written —
     * `wouldCycleInto()` walks the target's ancestors — but no route ever called
     * it, so the guarantee was only reachable from a PHP test. A client dragging
     * "destination" onto "root" would have found a tree that quietly accepted it.
     *
     * Both the folder that moves and the folder it lands in need a write grant:
     * the first because it changes, the second because the subtree arrives there.
     */
    public function moveFolder(Request $request, FileWorkspace $workspace, FileFolder $folder): JsonResponse
    {
        $user = $request->user();
        $this->permissions->authorizeFolder($user, $folder, FileCapability::MOVE);

        $targetId = $request->integer('folder_id') ?: null;

        if ($targetId === $folder->id) {
            /* Cheap and explicit: the service refuses this too, but "you cannot
             * drop a folder on itself" deserves its own sentence. */
            abort(422, 'cannot move a folder into itself');
        }

        if ($targetId !== null) {
            $target = FileFolder::query()->findOrFail($targetId);
            $this->permissions->authorizeFolder($user, $target, FileCapability::UPLOAD);
        }

        $this->folders->moveFolder($folder, $targetId, $user);

        return response()->json(['folder_id' => $targetId]);
    }

    public function rename(Request $request, FileWorkspace $workspace, FileObject $file): JsonResponse
    {
        $this->permissions->authorize($request->user(), $file, FileCapability::RENAME);
        $this->locks->assertWritable($request->user(), $file);

        $data = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $this->folders->renameFile($file, $data['name'], $request->user());

        return response()->json(['name' => $data['name']]);
    }

    /** Move a file to the recycle bin. */
    public function destroy(Request $request, FileWorkspace $workspace, FileObject $file): JsonResponse
    {
        $user = $request->user();
        $this->permissions->authorize($user, $file, FileCapability::DELETE);
        $this->locks->assertWritable($user, $file);

        $this->versions->moveToBin($user, $file);

        return response()->json(['deleted' => true]);
    }

    /** Restore from the recycle bin. */
    public function undelete(Request $request, string $uuid): JsonResponse
    {
        $file = FileObject::withTrashed()->where('uuid', $uuid)->firstOrFail();
        $user = $request->user();
        $this->permissions->authorize($user, $file, FileCapability::RESTORE);

        $this->versions->restoreFromBin($user, $file);

        return response()->json(['restored' => true]);
    }

    /** Take or release a lock. */
    public function lock(Request $request, FileWorkspace $workspace, FileObject $file): JsonResponse
    {
        $user = $request->user();
        $this->permissions->authorize($user, $file, FileCapability::LOCK);

        try {
            $token = $this->locks->acquire($user, $file, null, $request->input('reason'));
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['token' => $token]);
    }

    public function unlock(Request $request, FileWorkspace $workspace, FileObject $file): JsonResponse
    {
        $user = $request->user();
        $this->permissions->authorize($user, $file, FileCapability::LOCK);

        $released = $this->locks->release($user, $file, (string) $request->input('token'));

        return response()->json(['released' => $released], $released ? 200 : 409);
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * @return list<string>
     */
    private function folderCapabilities(\App\Models\User $user, FileFolder $folder): array
    {
        return array_values(array_filter(
            FileCapability::ALL,
            fn (string $c) => $this->permissions->canOnFolder($user, $folder, $c)
        ));
    }

    /**
     * Upload at the workspace root needs a grant on the root node.
     */
    private function canUploadAtWorkspaceRoot(\App\Models\User $user, FileWorkspace $workspace): bool
    {
        $root = FileFolder::query()
            ->where('workspace_id', $workspace->id)
            ->whereNull('parent_id')
            ->where('name', FileFolderService::ROOT_NAME)
            ->first();

        return $root !== null
            && $this->permissions->canOnFolder($user, $root, FileCapability::UPLOAD);
    }

    private function streamVersion(FileObject $file, ?FileVersion $version): StreamedResponse
    {
        abort_if($version === null, 404);

        $disk = Storage::disk($version->storage_disk);

        /* The row and the bytes can disagree after a restore of a partial backup.
         * A 404 says so; a stream of zero bytes would look like an empty file. */
        abort_unless($disk->exists($version->storage_path), 404);

        return $disk->response($version->storage_path, $version->original_name, [
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
