<?php

namespace App\Console\Commands;

use App\Models\Attachment;
use App\Services\Files\AttachmentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * REQ-10.06 — tidy up after files.
 *
 * TWO KINDS OF RESIDUE
 * --------------------
 * 1. ORPHAN FILES — bytes on disk that no attachment row points at. Produced by
 *    a crash between the disk write and the database insert, or by restoring a
 *    database over a storage directory that already had files in it. They are
 *    invisible to the application, so they are also invisible to any operator
 *    wondering why the disk is full.
 *
 * 2. DANGLING ROWS — attachment records whose bytes are gone. These are worse
 *    than orphans: the application will happily render a download link for them
 *    and 404 the user. A restore that brought the database back without the
 *    files produces exactly this, and it is the failure PG-5 exists to catch.
 *
 * The two need opposite handling, so the command reports both and only deletes
 * on an explicit flag. Deleting bytes by default would make a transient mount
 * problem look like a data-loss event the first time it is run.
 */
final class PruneAttachments extends Command
{
    protected $signature = 'vira:prune-attachments
                            {--delete-orphans : actually delete orphaned files}
                            {--hard-delete-trashed : permanently delete soft-deleted rows and their bytes}';

    protected $description = 'Report orphaned files and dangling attachment rows (deletes only with a flag)';

    public function handle(AttachmentService $files): int
    {
        $orphans = $files->orphanedFiles();
        $dangling = $files->danglingRows();

        $this->line(sprintf('فایل‌های بدون رکورد: %d', count($orphans)));

        foreach (array_slice($orphans, 0, 50) as $path) {
            $this->line('  ' . $path);
        }

        if (count($orphans) > 50) {
            $this->line(sprintf('  … و %d مورد دیگر', count($orphans) - 50));
        }

        $this->line(sprintf('رکوردهای بدون فایل: %d', count($dangling)));

        foreach (array_slice($dangling, 0, 50) as $id) {
            $this->line('  attachment #' . $id);
        }

        if ($this->option('delete-orphans') && $orphans !== []) {
            $disk = Storage::disk(AttachmentService::DISK);

            /*
             * COUNT WHAT ACTUALLY WENT, NOT WHAT WAS ATTEMPTED.
             *
             * `Storage::delete()` catches the driver's exception and returns false;
             * it does not throw. The previous version discarded the result and then
             * printed `count($orphans)`, so a sweep whose disk was full or
             * read-only reported every orphan as removed while removing none, and
             * exited 0. The operator had no way to tell.
             */
            $removed = 0;
            $failed = [];

            foreach ($orphans as $path) {
                if ($disk->delete($path) || ! $disk->exists($path)) {
                    $removed++;

                    continue;
                }

                $failed[] = $path;
            }

            $this->info(sprintf('%d فایل بدون رکورد حذف شد.', $removed));

            if ($failed !== []) {
                $this->error(sprintf(
                    '%d فایل حذف نشد (دسترسی دیسک یا قفل فایل). این‌ها باقی ماندند:',
                    count($failed),
                ));

                foreach (array_slice($failed, 0, 20) as $path) {
                    $this->line('  ' . $path);
                }
            }
        }

        if ($this->option('hard-delete-trashed')) {
            $trashed = Attachment::onlyTrashed()->get();
            $count = 0;

            foreach ($trashed as $attachment) {
                $files->delete($attachment, true);
                $count++;
            }

            $this->info(sprintf('%d رکورد حذف‌شده به‌طور کامل پاک شد.', $count));
        }

        // Exit 1 when there is something an operator should look at: dangling
        // rows mean the database and the storage disagree, and that is never
        // routine.
        return $dangling === [] ? self::SUCCESS : self::FAILURE;
    }
}
