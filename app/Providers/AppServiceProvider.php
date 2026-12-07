<?php

namespace App\Providers;

use App\Models\Contract;
use App\Models\Project;
use App\Policies\ContractPolicy;
use App\Policies\ProjectPolicy;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        /*
         * PdfPassword takes a nullable key string, which the container cannot
         * resolve on its own — it would try to inject null and silently produce
         * an unconfigured instance even when the key IS set. The binding reads
         * config, so the three confidential documents and the key command all
         * see the same value.
         */
        $this->app->bind(\App\Services\Pdf\PdfPassword::class, function ($app) {
            $config = $app['config'];

            $retired = (array) $config->get('vira.pdf_key_retired', []);
            $activeSince = $config->get('vira.pdf_key_active_since');

            /* The active key's "since" date, then one date per retired key.
             * A retired key has no date of its own — it was retired at the moment
             * the next-newer key became active, which is exactly the boundary
             * `forIssuedAt()` compares against. */
            $since = [self::parseDate($activeSince)];

            foreach ($retired as $ignored) {
                $since[] = self::parseDate($activeSince);
            }

            return new \App\Services\Pdf\PdfPassword($config->get('vira.pdf_key'), $retired, $since);
        });

        /*
         * OWNER DECISION C-4 — the destructive-command preflight.
         *
         * WHY THIS IS ON THE MIGRATOR AND NOT ON AN EVENT
         * -----------------------------------------------
         * Two event-based attempts were defeated without a single error:
         *
         *   1. Laravel's CommandStarting event is bridged from Symfony's
         *      COMMAND event by `Kernel::rerouteSymfonyCommandEvents()`, and the
         *      bridge is only installed when `! $this->app->runningUnitTests()`
         *      (Kernel.php:145). Under PHPUnit it never existed, so the guard
         *      never ran — in the one environment where it was being tested.
         *
         *   2. Registering on the Artisan application's dispatcher failed the
         *      same way: `Kernel::getArtisan()` only calls `setDispatcher()`
         *      when `$this->symfonyDispatcher` is non-null, and that is null in
         *      the same code path, so Artisan built its own dispatcher and the
         *      listener sat on the wrong one.
         *
         * Rebinding the five command classes was attempted too and was
         * overwritten by `MigrationServiceProvider`, which registers later —
         * verified by reading the binding's defining file after boot.
         *
         * The migrator survives all three because it is the object those
         * commands take from the container and call into. `extend()` runs
         * after every provider has registered, so no later binding replaces it,
         * and there is no dispatcher, event or environment flag involved.
         *
         * `db:wipe` does not touch the migrator — it goes through the schema
         * builder — so GuardedWipeCommand (bound separately below) covers it.
         */
        $this->app->extend('migrator', function ($migrator, $app) {
            return new \App\Support\Migrations\GuardedMigrator(
                $migrator->getRepository(),
                $app['db'],
                $app['files'],
                $app['events'],
            );
        });

        $this->app->singleton(
            \Illuminate\Database\Console\WipeCommand::class,
            static fn () => new \App\Console\Commands\Migrations\GuardedWipeCommand()
        );

        $this->app->forgetInstance(\Illuminate\Database\Console\WipeCommand::class);
    }

    /**
     * Bootstrap any application services.
     *
     * REQ-10.03 — record-level policies. Registered explicitly rather than
     * relying on Laravel's convention so the full set is visible in one place:
     * a policy that is discoverable only by naming accident is one nobody
     * remembers to add when a new model arrives.
     *
     * Contract and Project are covered. Credential and Payslip policies are
     * part of M4/M7 and are recorded as NOT IMPLEMENTED in the security review
     * until their models exist.
     */
    public function boot(): void
    {
        Gate::policy(Contract::class, ContractPolicy::class);
        Gate::policy(Project::class, ProjectPolicy::class);
    }

    /** Parse an ISO date, or null when absent/unparseable. */
    private static function parseDate(mixed $value): ?\DateTimeInterface
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Throwable) {
            /* An unparseable date must not break PDF exports. Null means
             * "unknown", which the selector treats as the active key. */
            return null;
        }
    }
}
