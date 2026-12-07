<?php

namespace App\Console\Commands;

use App\Services\Files\FileRetentionService;
use App\Support\Money;
use Illuminate\Console\Command;

/**
 * REQ-16.04 — version retention, reporting by default.
 *
 * SHAPED AFTER vira:prune-attachments, DELIBERATELY
 * -------------------------------------------------
 * The project already has one sweep whose default is to REPORT and whose only
 * destructive behaviour is behind a flag. Two commands with the same job and
 * different defaults is how somebody deletes a version history during a routine
 * cron install, so this follows the existing convention rather than inventing a
 * second one: no flag, no deletion.
 *
 * The dry run is not a summary beside the real run — it is the same plan object
 * printed instead of executed, so what it lists is exactly what --apply would
 * remove.
 */
final class PruneFileVersions extends Command
{
    protected $signature = 'vira:prune-file-versions
                            {--keep= : number of versions to keep per file (default 10)}
                            {--apply : actually delete the versions, not just report them}';

    protected $description = 'Report prunable file versions (old versions beyond the retention policy); deletes only with --apply';

    public function handle(FileRetentionService $retention): int
    {
        $keep = $this->option('keep');

        if ($keep !== null && ! preg_match('/^[0-9]+$/', (string) $keep)) {
            $this->error('--keep must be a positive integer');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');

        $result = $retention->run(
            null,
            $keep === null ? FileRetentionService::DEFAULT_KEEP : (int) $keep,
            $apply,
        );

        $this->line(sprintf('فایل‌های بررسی‌شده: %d', $result['files_examined']));
        $this->line(sprintf('نسخه‌های قابل حذف: %d', count($result['versions_pruned'])));
        $this->line(sprintf(
            'حجم آزادشدنی: %s بایت',
            Money::toPersianDigits((string) $result['bytes_reclaimed']),
        ));

        foreach (array_slice($result['versions_pruned'], 0, 50) as $row) {
            $this->line(sprintf('  %s v%d  (%d bytes)', $row['file_uuid'], $row['version_no'], $row['size']));
        }

        if (count($result['versions_pruned']) > 50) {
            $this->line(sprintf('  … و %d مورد دیگر', count($result['versions_pruned']) - 50));
        }

        if (! $apply) {
            /* Said in the output, not only in --help. An operator reading a cron
             * log must be able to tell from the log itself that nothing was
             * deleted. */
            $this->comment('حالت گزارش است؛ هیچ نسخه‌ای حذف نشد. برای اجرای واقعی از --apply استفاده کنید.');

            return self::SUCCESS;
        }

        $this->info(sprintf('%d نسخه حذف شد.', count($result['versions_pruned'])));

        return self::SUCCESS;
    }
}
