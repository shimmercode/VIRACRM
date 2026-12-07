<?php

namespace App\Services\Files;

use App\Models\Attachment;
use App\Models\FileVersion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * REQ-06.05 / REQ-04.07 / REQ-06.10 / REQ-10.06 — private file storage.
 *
 * THE GAP THIS CLOSES
 * -------------------
 * Before this class, `attachments`, `contract_files` and
 * `employee_contracts.attachment_id` all existed, were all in `$fillable`, and
 * nothing anywhere in the application ever wrote to them. The audit found zero
 * upload routes, zero controllers, zero handlers and zero rows. Four of the
 * seven NOT_IMPLEMENTED requirements were that one dead pattern: a table, a
 * model and a foreign key that nothing fed.
 *
 * DESIGN DECISIONS, AND WHY
 * -------------------------
 * 1. FILENAME IS NEVER A PATH. The stored path is
 *    `{category}/{yyyy}/{mm}/{uuid}.{ext}` where the extension comes from a
 *    vetted MIME type, not from the client. The original name is kept in a
 *    column for display and is never concatenated into a filesystem path — that
 *    is the standard path-traversal foothold in upload features, and there is no
 *    reason to keep it open.
 *
 * 2. THE REAL MIME IS SNIFFED. `$file->getMimeType()` reads the content with
 *    finfo; it does not trust the `Content-Type` header or the filename
 *    extension. A `.php` renamed to `.pdf` fails the allow-list.
 *
 * 3. EXTENSION COMES FROM THE MIME, NOT THE NAME. A file whose content is a PDF
 *    is stored as `.pdf` even if the client called it `report.exe`. The reverse
 *    is what matters: content that is NOT one of the allowed types is refused,
 *    whatever it is called.
 *
 * 4. THE DATABASE ROW AND THE FILE LAND TOGETHER OR NOT AT ALL. The file is
 *    written first, inside a transaction; if the insert fails the file is
 *    removed. An orphaned file is a leak, and a row with no file is a broken
 *    link — neither is acceptable, so neither is possible.
 *
 * 5. SHA-256 IS COMPUTED ON THE STORED BYTES. It is what backup/restore
 *    verification compares (PG-5), and it lets a duplicate upload be spotted
 *    without re-reading storage.
 */
final class AttachmentService
{
    /** Refused above this size. 10 MB covers a scanned contract or an invoice PDF. */
    public const MAX_BYTES = 10 * 1024 * 1024;

    /**
     * Allowed content types, mapped to the extension used for the stored file.
     *
     * Deliberately short. Every entry here is a type the client document asks
     * for: a scanned signed contract, an employee contract, an invoice. Anything
     * that can execute — php, phar, phtml, js, html, svg (which can carry
     * script) — is absent, and absence from this list is the refusal.
     */
    public const ALLOWED = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    /** The disk files live on. `local` is storage/app/private, not web-served. */
    public const DISK = 'local';

    /**
     * Backups share this disk and are NOT attachments.
     *
     * A constant rather than a config lookup: it keeps this service free of the
     * application container, which is what lets the storage rules be tested
     * against a bare Capsule harness. The value matches the `vira.backup_path`
     * default; a deployment that moves backups to another disk cannot collide
     * with attachments at all.
     */
    public const BACKUP_PREFIX = 'backups';

    /**
     * Store an uploaded file and return the Attachment row.
     *
     * @param  array{category?:string, is_confidential?:bool}  $meta
     *
     * @throws FileRejected when the type, size or content is unacceptable
     */
    public function store(UploadedFile $file, array $meta = [], ?User $uploader = null): Attachment
    {
        $this->assertAcceptable($file);

        $mime = (string) $file->getMimeType();
        $extension = self::ALLOWED[$mime];

        $category = $this->normalizeCategory($meta['category'] ?? 'general');
        $uuid = (string) Str::uuid();

        // Category and date in the path keep a directory listing comprehensible
        // without a database query; the filename itself is opaque so the path
        // leaks neither the client's name nor what the file is called on their
        // machine.
        $path = sprintf(
            '%s/%s/%s/%s.%s',
            $category,
            now()->format('Y'),
            now()->format('m'),
            $uuid,
            $extension,
        );

        $contents = (string) file_get_contents($file->getRealPath());

        if ($contents === '') {
            throw new FileRejected('فایل خالی است.');
        }

        $sha256 = hash('sha256', $contents);
        $size = strlen($contents);

        // Write the bytes BEFORE the row, inside the transaction below. If the
        // insert fails the catch removes the file; if the write fails the row is
        // never created.
        $written = false;

        try {
            return DB::transaction(function () use (
                $file, $meta, $uploader, $mime, $category, $uuid, $path, $contents, $sha256, $size, &$written
            ): Attachment {
                if (! Storage::disk(self::DISK)->put($path, $contents)) {
                    throw new FileRejected('ذخیرهٔ فایل روی دیسک ناموفق بود.');
                }

                $written = true;

                return Attachment::create([
                    'uuid' => $uuid,
                    'disk' => self::DISK,
                    'path' => $path,
                    'original_name' => $this->safeOriginalName($file->getClientOriginalName()),
                    'mime' => $mime,
                    'size' => $size,
                    'sha256' => $sha256,
                    'category' => $category,
                    'is_confidential' => (bool) ($meta['is_confidential'] ?? false),
                    'uploaded_by' => $uploader?->id,
                ]);
            });
        } catch (Throwable $e) {
            if ($written) {
                Storage::disk(self::DISK)->delete($path);
            }

            throw $e;
        }
    }

    /**
     * Remove an attachment and its file.
     *
     * Soft-deletes the row (the audit trail must not lose what was uploaded) and
     * deletes the bytes only when the row is force-deleted. That asymmetry is
     * deliberate: a soft delete is reversible, and a "recoverable" record whose
     * file is already gone is a lie.
     */
    /**
     * REQ-16.08 — write bytes to private storage WITHOUT an `attachments` row.
     *
     * The workspace stores content in `file_versions`, not in `attachments`, so
     * it cannot call store(): that method creates the very row the workspace is
     * replacing. But the two must not diverge on the parts that matter, so this
     * method reuses the same allow-list (assertAcceptable), the same opaque path
     * builder (category/yyyy/mm/uuid.ext) and the same "refuse empty" rule. Only
     * the row insertion differs.
     *
     * Returns the facts the caller needs to write its own row. The caller owns
     * cleanup: if its insert fails it must call forget(), which is why both are
     * public and documented as a pair.
     *
     * @return array{disk: string, path: string, mime: string, size: int, original_name: string}
     */
    public function storeRaw(UploadedFile $file, string $category = 'workspace'): array
    {
        $this->assertAcceptable($file);

        $mime = (string) $file->getMimeType();
        $extension = self::ALLOWED[$mime];
        $category = $this->normalizeCategory($category);

        $path = sprintf(
            '%s/%s/%s/%s.%s',
            $category,
            now()->format('Y'),
            now()->format('m'),
            (string) Str::uuid(),
            $extension,
        );

        $contents = (string) file_get_contents($file->getRealPath());

        if ($contents === '') {
            throw new FileRejected('فایل خالی است.');
        }

        if (! Storage::disk(self::DISK)->put($path, $contents)) {
            throw new FileRejected('ذخیرهٔ فایل روی دیسک ناموفق بود.');
        }

        return [
            'disk' => self::DISK,
            'path' => $path,
            'mime' => $mime,
            'size' => strlen($contents),
            'original_name' => $this->safeOriginalName($file->getClientOriginalName()),
        ];
    }

    /**
     * Remove bytes written by storeRaw(). Used when the caller's own row insert
     * failed, and by the retention sweep.
     */
    public function forget(string $disk, string $path): void
    {
        try {
            Storage::disk($disk)->delete($path);
        } catch (Throwable) {
            /* A failed cleanup leaves an orphan, which orphanedFiles() reports and
             * the sweep removes. Throwing here would mask the original failure
             * that caused the cleanup. */
        }
    }

    public function delete(Attachment $attachment, bool $hard = false): void
    {
        if ($hard) {
            /*
             * Do not force-delete the row unless the bytes really went.
             *
             * `Storage::delete()` returns false instead of throwing, so the
             * previous version deleted the ROW unconditionally and could leave
             * bytes with nothing pointing at them — the one state no sweep can
             * recover, because `orphanedFiles()` finds files with no row and this
             * would be a file whose row used to exist. If the delete refuses, the
             * row stays, the sweep retries, and the caller sees a failure it can
             * report rather than a silence.
             */
            $disk = Storage::disk($attachment->disk);

            if (! $disk->delete($attachment->path) && $disk->exists($attachment->path)) {
                throw new \RuntimeException(
                    "could not delete attachment bytes on disk [{$attachment->disk}]: {$attachment->path}"
                );
            }

            $attachment->forceDelete();

            return;
        }

        $attachment->delete();
    }

    /**
     * A download response with safe headers.
     *
     * `Content-Disposition` carries BOTH forms of the filename: the ASCII
     * `filename=` for clients that ignore RFC 5987, and `filename*=UTF-8''…` for
     * everything modern. The Persian original name would otherwise arrive as
     * mojibake, and a name containing a quote or a newline would break the
     * header — which is a response-splitting foothold, not a cosmetic issue.
     *
     * `X-Content-Type-Options: nosniff` matters here more than elsewhere: these
     * files are user uploads and the response must never be re-interpreted as
     * something executable by a browser.
     */
    public function download(Attachment $attachment): StreamedResponse
    {
        $disk = Storage::disk($attachment->disk);

        abort_unless($disk->exists($attachment->path), 404, 'فایل یافت نشد.');

        $name = $this->safeOriginalName($attachment->original_name);
        $ascii = preg_replace('/[^\x20-\x7E]/', '_', $name) ?: 'download';
        $encoded = rawurlencode($name);

        return $disk->download($attachment->path, $name, [
            'Content-Type' => $attachment->mime,
            'Content-Disposition' => sprintf(
                "attachment; filename=\"%s\"; filename*=UTF-8''%s",
                str_replace(['"', '\\'], '_', $ascii),
                $encoded,
            ),
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    // ── Validation ───────────────────────────────────────────────────────

    /**
     * @throws FileRejected
     */
    public function assertAcceptable(UploadedFile $file): void
    {
        if (! $file->isValid()) {
            throw new FileRejected('بارگذاری فایل ناموفق بود: ' . $file->getErrorMessage());
        }

        if ($file->getSize() > self::MAX_BYTES) {
            throw new FileRejected(sprintf(
                'حجم فایل بیشتر از حد مجاز (%s مگابایت) است.',
                (int) (self::MAX_BYTES / 1024 / 1024),
            ));
        }

        $mime = (string) $file->getMimeType();

        if (! array_key_exists($mime, self::ALLOWED)) {
            throw new FileRejected(sprintf(
                'نوع فایل مجاز نیست (%s). فقط PDF، JPEG، PNG و WebP پذیرفته می‌شود.',
                $mime === '' ? 'نامشخص' : $mime,
            ));
        }

        /*
         * A second, independent check on content: the sniffer can be fooled by
         * a file that starts with the right magic bytes. `image/pdf` types are
         * additionally checked by extension of the CONTENT — a PDF must start
         * with %PDF-, and an image must be decodable by getimagesize.
         *
         * This is not a substitute for a real virus scanner, which this
         * deployment does not have; it is what can be verified here.
         */
        $real = (string) $file->getRealPath();

        if ($mime === 'application/pdf') {
            $head = (string) file_get_contents($real, false, null, 0, 5);

            if (! str_starts_with($head, '%PDF-')) {
                throw new FileRejected('فایل PDF معتبر نیست.');
            }
        } else {
            $info = @getimagesize($real);

            if ($info === false || ! isset($info[2])) {
                throw new FileRejected('فایل تصویری معتبر نیست.');
            }
        }
    }

    /**
     * Strip anything that could break a header or a filesystem path.
     *
     * The name is only ever displayed and used inside Content-Disposition, but
     * a newline in it is a header-injection foothold and a leading dot hides
     * files on Unix. Both are removed rather than escaped.
     */
    public function safeOriginalName(string $name): string
    {
        $name = str_replace(["\r", "\n", "\0"], '', $name);
        $name = basename($name);
        $name = ltrim($name, '.');

        if ($name === '') {
            return 'file';
        }

        return mb_substr($name, 0, 180);
    }

    private function normalizeCategory(string $category): string
    {
        $clean = preg_replace('/[^a-z0-9_-]/i', '', $category);

        return $clean === '' || $clean === null ? 'general' : strtolower(mb_substr($clean, 0, 32));
    }

    // ── Orphan handling ──────────────────────────────────────────────────

    /**
     * Files on disk that no row points at — the residue of a crash between the
     * write and the insert, or of a manual restore.
     *
     * @return list<string>
     */
    public function orphanedFiles(): array
    {
        $disk = Storage::disk(self::DISK);

        /*
         * TWO TABLES OWN BYTES ON THIS DISK, NOT ONE.
         *
         * This scan compared the disk against `attachments` alone. Workspace files
         * write to the SAME disk (`local`) under a `workspace/` prefix, so every
         * document in the file workspace — each one with a `file_versions` row
         * pointing straight at it — was reported as an orphan, and
         * `vira:prune-attachments --delete-orphans` would have deleted it.
         *
         * Measured before fixing: a workspace file with a matching version row was
         * listed by this method, and the class did not mention FileVersion at all.
         * A cleanup command that destroys the module it is not responsible for is
         * the worst possible outcome of a housekeeping flag.
         */
        $known = array_flip(
            array_merge(
                Attachment::withTrashed()->pluck('path')->all(),
                FileVersion::query()->pluck('storage_path')->all(),
            )
        );

        $orphans = [];

        foreach ($disk->allFiles() as $path) {
            // Backups live on the same disk and are not attachments.
            if (str_starts_with($path, self::BACKUP_PREFIX . '/')) {
                continue;
            }

            /*
             * Dotfiles are placeholders, not orphans.
             *
             * `storage/app/private/.gitignore` is tracked in Git precisely so the
             * directory survives a clone; without it a fresh checkout has nowhere
             * to write and the first upload fails. The disk walk sees it as a file
             * no attachment row points at, which is technically true and
             * operationally wrong: `--delete-orphans` would delete the one file
             * that has to be there. Found by running the command, not by reading
             * it — the first real run reported `.gitignore` as the sole orphan.
             */
            if (str_starts_with(basename($path), '.')) {
                continue;
            }

            if (! isset($known[$path])) {
                $orphans[] = $path;
            }
        }

        return $orphans;
    }

    /**
     * Rows whose file is missing from disk.
     *
     * @return list<int>
     */
    public function danglingRows(): array
    {
        $disk = Storage::disk(self::DISK);
        $dangling = [];

        foreach (Attachment::withTrashed()->get() as $attachment) {
            if (! $disk->exists($attachment->path)) {
                $dangling[] = (int) $attachment->id;
            }
        }

        return $dangling;
    }
}

/**
 * A refusal that is safe to show the user.
 *
 * Separate from RuntimeException so the controller can distinguish "this file
 * is not acceptable" (a 422 with a Persian message) from "the disk is full"
 * (a 500 that must be logged, not blamed on the user).
 */
final class FileRejected extends RuntimeException
{
}
