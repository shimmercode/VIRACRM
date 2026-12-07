<?php

declare(strict_types=1);

namespace App\Console\Commands\Migrations;

use App\Support\Migrations\MigrationPolicy;
use Illuminate\Console\Command;
use Illuminate\Database\Migrations\Migrator;

/**
 * `migrate:status` SHOWS THE POLICY ALONGSIDE RAN/PENDING, AND EXITS NON-ZERO
 * WHEN THE LEDGER AND THE DISK DISAGREE.
 *
 * WHY THE STOCK COMMAND IS NOT ENOUGH
 * -----------------------------------
 * Laravel's `migrate:status` answers one question: did this migration run? That
 * is the wrong question after C-4. A migration can be Ran AND blocked (it ran
 * before the guard existed — the state of the real database right now), or
 * Pending AND blocked (it will be refused if anyone tries), or Ran with no
 * declaration at all (nobody can say whether it is allowed). Printing "Ran" next
 * to a blocked migration invites exactly the wrong conclusion.
 *
 * So this prints three things per migration — Ran/Pending, the policy state, and
 * what will actually happen if a command targets it — and it exits non-zero when
 * the picture cannot be trusted:
 *
 *   2  a migration is on disk with no policy declaration (UNKNOWN)
 *   3  a migration is recorded as run but the file is gone
 *   4  the ledger and the disk disagree in either direction
 *
 * Exit codes rather than warnings because this is meant to run in CI, where a
 * warning is invisible. A green pipeline over an untrustworthy ledger is worse
 * than a red one.
 *
 * READ-ONLY. There is no code path here that writes, grants, or runs anything.
 */
final class MigrationStatusCommand extends Command
{
    protected $signature = 'vira:migration-status {--json : Emit machine-readable output}';

    protected $description = 'List migrations with their policy state, and refuse to look healthy when they disagree';

    public function handle(Migrator $migrator): int
    {
        /*
         * `$paths` is protected on the Migrator and `paths()` does not exist —
         * an earlier version of this command called a method that isn't there
         * and took the whole command down with an Error. The migration path has
         * a single source: Migrator::path() is seeded by the kernel from
         * `database/migrations`, and the same array is what `migrate` uses, so
         * the two cannot disagree about what is on disk.
         */
        $files = $migrator->getMigrationFiles([database_path('migrations')]);
        $onDisk = [];

        foreach ($files as $file) {
            $onDisk[] = $migrator->getMigrationName($file);
        }

        sort($onDisk);

        $ran = [];

        if ($migrator->repositoryExists()) {
            foreach ($migrator->getRepository()->getRan() as $name) {
                $ran[] = (string) $name;
            }
        }

        $rows = [];
        $problems = [];
        $exit = 0;

        foreach ($onDisk as $name) {
            $state = MigrationPolicy::for($name);
            $hasRun = in_array($name, $ran, true);

            $effect = match (true) {
                $state === MigrationPolicy::BLOCKED => $hasRun
                    ? 'down refused without a grant'
                    : 'up refused without a grant',
                $state === MigrationPolicy::AUTHORIZED => 'one grant, one direction',
                $state === MigrationPolicy::UNRESTRICTED => 'allowed',
                default => 'refused (undeclared)',
            };

            $rows[] = [
                'migration' => $name,
                'status' => $hasRun ? 'Ran' : 'Pending',
                'policy' => $state,
                'effect' => $effect,
            ];

            if ($state === MigrationPolicy::UNKNOWN) {
                $problems[] = "{$name}: on disk but no policy declaration";
            }
        }

        foreach ($ran as $name) {
            if (in_array($name, $onDisk, true)) {
                continue;
            }

            $rows[] = [
                'migration' => $name,
                'status' => 'Ran',
                'policy' => 'missing file',
                'effect' => 'cannot be rolled back',
            ];

            $problems[] = "{$name}: recorded as run but the file is gone";
            $exit = max($exit, 3);
        }

        if ($exit === 0 && $problems !== []) {
            $exit = 2;
        }

        /* A ledger that disagrees with the disk in either direction means the
         * "Ran" column cannot be trusted, whatever it says. */
        $ledgerOnly = array_diff($ran, $onDisk);
        $diskOnly = array_diff($onDisk, $ran);

        if ($ledgerOnly !== [] || $diskOnly !== []) {
            $exit = max($exit, 4);
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'migrations' => $rows,
                'problems' => $problems,
                'exit' => $exit,
                'database' => (string) config('database.connections.' . config('database.default') . '.database'),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return $exit;
        }

        $this->newLine();
        $this->line('  <options=bold>Migration</>'
            . str_repeat(' ', 52)
            . '<options=bold>State</>        <options=bold>Policy</>        <options=bold>Effect</>');
        $this->line(str_repeat('─', 130));

        foreach ($rows as $row) {
            $this->line(sprintf(
                '  %-56s %-12s %-14s %s',
                $row['migration'],
                $row['status'],
                $row['policy'],
                $row['effect'],
            ));
        }

        $this->newLine();
        $this->line('  database: ' . (string) config('database.connections.' . config('database.default') . '.database'));
        $this->line('  ' . count($onDisk) . ' on disk, ' . count($ran) . ' recorded, '
            . count($problems) . ' problem(s)');

        foreach ($problems as $problem) {
            $this->newLine();
            $this->error('  ' . $problem);
        }

        if ($exit !== 0) {
            $this->newLine();
            $this->error('  status is not trustworthy: exit ' . $exit);
        }

        return $exit;
    }
}
