<?php

namespace App\Console\Commands;

use App\Services\Pdf\PdfPassword;
use Illuminate\Console\Command;

/**
 * Print a new VIRA_PDF_KEY.
 *
 * The third independent secret, per docs/PDF_SECURITY_POLICY.md §3.1. Separate
 * from the credential and backup keys because the three have different exposure
 * profiles, and sharing one would mean a single leak opened all three:
 *
 *   credential key — never leaves the server
 *   backup key     — travels with the backup file to off-host storage
 *   pdf key        — derives passwords for documents that leave the server
 *
 * As with the backup key, nothing is written to .env. A command that edits
 * environment files can put a secret somewhere it was not meant to be, and the
 * operator should place this one consciously.
 */
final class GeneratePdfKey extends Command
{
    protected $signature = 'vira:pdf-key';

    protected $description = 'Generate a new VIRA_PDF_KEY (base64, 32 bytes) for confidential PDFs';

    public function handle(): int
    {
        $this->newLine();
        $this->line('Add this to .env:');
        $this->newLine();
        $this->info('VIRA_PDF_KEY=' . PdfPassword::generateKey());
        $this->newLine();

        $this->warn('Confidential PDFs cannot be opened without this key.');
        $this->warn('It is NOT stored with the documents and cannot be recovered:');
        $this->warn('a lost key means every encrypted document stays closed. The');
        $this->warn('underlying data is unaffected — only the encrypted copies.');
        $this->newLine();
        $this->warn('Do NOT reuse VIRA_CREDENTIAL_KEY or VIRA_BACKUP_KEY here.');
        $this->warn('The three are independent secrets by design.');
        $this->newLine();
        $this->line('While this key is unset, confidential exports are REFUSED');
        $this->line('rather than produced without a password (policy §3.4).');

        return self::SUCCESS;
    }
}
