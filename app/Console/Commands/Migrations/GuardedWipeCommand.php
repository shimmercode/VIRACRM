<?php

declare(strict_types=1);

namespace App\Console\Commands\Migrations;

use App\Support\Migrations\MigrationPreflight;
use Illuminate\Database\Console\WipeCommand;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `db:wipe` is the one destructive command that never touches the migrator —
 * it goes straight to the schema builder — so it needs a guard of its own.
 *
 * See App\Support\Migrations\GuardedMigrator for why the other four are covered
 * there and why neither events nor command rebinding worked.
 *
 * `execute()` rather than `handle()` puts the check before any framework work,
 * including `confirmToProceed()` and the schema calls in handle().
 */
final class GuardedWipeCommand extends WipeCommand
{
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        MigrationPreflight::assertSafe('db:wipe', $input);

        return parent::execute($input, $output);
    }
}
