<?php

declare(strict_types=1);

namespace App\Console\Commands\Migrations;

use App\Support\Migrations\InstallationIdentity;
use Illuminate\Console\Command;

/**
 * `vira:install-identity` — see, verify, or create the F8 identity.
 *
 * Per ADR-C4-13 §3.4. There is deliberately NO `--force` and no "--replace":
 * replacing an installation identity invalidates every anchor written under the
 * old one, so it is a recovery procedure with a backup step, not a flag. A
 * command that could silently do it would be the same class of mistake as
 * generating an identity on demand when the file is missing.
 */
final class InstallIdentityCommand extends Command
{
    protected $signature = 'vira:install-identity
                            {--generate : Create the identity files. Refuses if they already exist}
                            {--show : Print the installation id (never the secret)}
                            {--verify : Check that the files exist, parse, and are private}
                            {--json : Machine-readable output}';

    protected $description = 'Manage the installation identity that the migration ledger anchor is bound to (F8)';

    public function handle(): int
    {
        if ($this->option('generate')) {
            return $this->generate();
        }

        if ($this->option('verify')) {
            return $this->verify();
        }

        /* --show is the default: the least destructive useful answer. */
        return $this->show();
    }

    private function generate(): int
    {
        $result = InstallationIdentity::generate();

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_UNICODE));

            return $result['ok'] ? 0 : 1;
        }

        if (! $result['ok']) {
            $this->error($result['message']);

            return 1;
        }

        $this->info($result['message']);
        $this->line('  id  : ' . $result['id']);
        $this->line('  files: storage/app/' . InstallationIdentity::ID_FILE . ' (0600)');
        $this->line('         storage/app/' . InstallationIdentity::SECRET_FILE . ' (0600)');
        $this->newLine();
        $this->line('The id is public; the secret never leaves that file. Back both up with the ledger.');

        return 0;
    }

    private function show(): int
    {
        $identity = InstallationIdentity::load();

        if ($identity === null) {
            $problem = InstallationIdentity::problem();

            if ($this->option('json')) {
                $this->line((string) json_encode(['ok' => false, 'state' => $problem], JSON_UNESCAPED_UNICODE));
            } else {
                $this->error('No installation identity: ' . ($problem ?? 'ABSENT'));
                $this->line('Run: php artisan vira:install-identity --generate');
            }

            return 1;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'ok' => true,
                'state' => 'OK',
                'id' => $identity->id(),
                'kid' => $identity->keyId(),
            ], JSON_UNESCAPED_UNICODE));

            return 0;
        }

        $this->line('  installation id : ' . $identity->id());
        $this->line('  key id (kid)    : ' . $identity->keyId());
        $this->line('  secret          : not shown, by design');

        return 0;
    }

    private function verify(): int
    {
        $result = InstallationIdentity::verify();

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_UNESCAPED_UNICODE));

            return $result['ok'] ? 0 : 1;
        }

        if (! $result['ok']) {
            $this->error($result['message']);
            $this->line('  state: ' . $result['state']);

            return 1;
        }

        $this->info($result['message']);
        $this->line('  id  : ' . $result['id']);
        $this->line('  kid : ' . $result['kid']);

        return 0;
    }
}
