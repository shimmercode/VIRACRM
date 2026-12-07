<?php

namespace Tests\Support;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Hashing\HashManager;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\Schema;

/**
 * Boots a real database + Eloquent stack for tests.
 *
 * WHY A HARNESS AND NOT `DatabaseTestCase`: PHPUnit and Laravel's own testing
 * helpers are unavailable here (Packagist unreachable), so each test class
 * would otherwise repeat this wiring — and repeat it slightly wrong.
 *
 * A REAL BUG THIS FIXES: `Capsule::bootEloquent()` only installs an Eloquent
 * event dispatcher *if one was set first*:
 *
 *     if ($dispatcher = $this->getEventDispatcher()) {
 *         Eloquent::setEventDispatcher($dispatcher);
 *     }
 *
 * Without a dispatcher, `static::saving(...)` inside a model's `booted()`
 * silently registers nothing. Model hooks then never run — the code looks
 * correct, the rows are written, and derived columns stay null. That is exactly
 * the kind of defect that reaches production. The harness always installs a
 * dispatcher so model events behave the way they do in a real Laravel app.
 */
final class DatabaseHarness
{
    public Capsule $capsule;
    public Connection $connection;
    public string $path;

    public string $storageRoot = '';

    /**
     * Boot the FULL application, not just Eloquent.
     *
     * WHY THIS BELONGS HERE
     * ---------------------
     * Some code paths read config rather than the database — `MigrationGrantLedger`
     * derives an HMAC subkey from `config('app.key')` and refuses to issue any grant
     * without one. A harness that boots only Capsule leaves no container, so the
     * Config facade throws, the ledger correctly refuses, and the test reports a
     * failure about APP_KEY that has nothing to do with what it was testing.
     *
     * The environment matters as much as the container:
     *   - APP_KEY must be present, or every signed-grant path refuses.
     *   - APP_ENV must NOT be `production`.
     *   - the database must be a private temp file, or a test writes into the shared one.
     *
     * Idempotent: if the application is already booted (its `router` is bound), this
     * returns immediately, so a class may call it from both entry points.
     *
     * @return array{0: \Illuminate\Foundation\Application, 1: string} application and db path
     */
    public static function bootApplication(string $name = 'test'): array
    {
        $root = dirname(__DIR__, 2);

        if (function_exists('app') && app()->bound('router')) {
            return [app(), (string) config('database.connections.sqlite.database')];
        }

        $db = sys_get_temp_dir() . "/vira-app-{$name}-" . getmypid() . '-'
            . bin2hex(random_bytes(4)) . '.sqlite';

        foreach ([
            ['APP_ENV', 'testing'],
            ['DB_CONNECTION', 'sqlite'],
            ['DB_DATABASE', $db],
            ['CACHE_STORE', 'array'],
            ['SESSION_DRIVER', 'array'],
            ['QUEUE_CONNECTION', 'sync'],
            ['MAIL_MAILER', 'array'],
            ['BCRYPT_ROUNDS', '4'],
            // A real, well-formed key: 32 bytes, base64. Not a placeholder — the
            // grant ledger derives an HMAC from it and a malformed key fails later
            // with a confusing message instead of here.
            ['APP_KEY', 'base64:' . base64_encode(hash('sha256', "vira-test-{$name}", true))],
        ] as [$k, $v]) {
            putenv("{$k}={$v}");
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
        }

        touch($db);

        $app = require $root . '/bootstrap/app.php';
        $app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

        return [$app, $db];
    }

    public static function boot(string $name = 'test'): self
    {
        $harness = new self();
        $harness->path = sys_get_temp_dir() . "/vira-{$name}-" . getmypid() . '-' . bin2hex(random_bytes(4)) . '.sqlite';

        touch($harness->path);

        $capsule = new Capsule();
        $capsule->addConnection([
            'driver' => 'sqlite',
            'database' => $harness->path,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);

        // Install the dispatcher BEFORE bootEloquent(), otherwise model events
        // never fire (see class docblock).
        $capsule->setEventDispatcher(new Dispatcher(new Container()));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();

        // Eloquent remembers which models it has already booted, and a model's
        // `booted()` registers its observers on the dispatcher that was active
        // *at that moment*. Booting a second harness would therefore leave every
        // previously-booted model wired to the previous (now stale) dispatcher,
        // so its saving/creating hooks silently stop firing. Clearing the booted
        // registry forces each model to re-register against the current one.
        Model::clearBootedModels();

        $connection = $capsule->getConnection();
        $connection->getPdo()->exec('PRAGMA foreign_keys = ON');

        $container = new Container();
        $container->instance('config', new Repository([
            'database' => [
                'default' => 'sqlite',
                'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => $harness->path]],
            ],
            /*
             * app.key IS PART OF THE HARNESS CONTRACT, NOT A TEST DETAIL.
             *
             * MigrationGrantLedger::canIssueSignedGrants() keys its HMAC from
             * config('app.key') and refuses to issue a grant when it is absent
             * — correct behaviour, because an unsigned grant is forgeable. The
             * harness previously provided only `timezone`, so every test that
             * exercised the ledger under the harness hit "APP_KEY is not
             * available" and could only ever assert the refusal path.
             *
             * A booted application always has this key (Laravel refuses to
             * start without one), so supplying it makes the harness match
             * production rather than paper over a failure. It is a fixed test
             * value and is never used outside the suite.
             */
            'app' => [
                'timezone' => 'Asia/Tehran',
                'key' => 'base64:'.base64_encode(str_repeat('vira-harness-key-', 2)),
            ],
        ]));
        /*
         * The `db` binding must resolve to THIS harness's manager.
         *
         * When the suite runs inside a booted Laravel application, `app('db')`
         * succeeds and returns the APPLICATION's manager — pointing at the real
         * database — so any service that resolves its connection through the
         * container silently reads the wrong file. BackupDriverMatrixTest caught
         * exactly that: SnapshotSourceFactory::fromContainer() described
         * `/tmp/vira-suite-<pid>.sqlite` while the harness had built a database
         * at its own path.
         *
         * Binding the manager here makes the container agree with the capsule.
         */
        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.manager', $capsule->getDatabaseManager());
        $container->instance('db.connection', $connection);
        $container->bind('db.schema', fn () => $connection->getSchemaBuilder());
        $container->bind('db.transactions', fn () => new DatabaseTransactionsManager());
        $container->instance(ConnectionInterface::class, $connection);
        $container->instance(Connection::class, $connection);
        $container->instance('events', new Dispatcher($container));

        /*
         * Filesystem — WP-3 stores attachments on a private disk.
         *
         * The root is a temp directory per harness, never storage/app: a test
         * that writes into the real private disk would leave files behind and
         * would be racing the application. Without this binding the Storage
         * facade throws "Target class [filesystem] does not exist", which looks
         * like an application failure and is not one.
         */
        $harness->storageRoot = sys_get_temp_dir() . '/vira-storage-' . getmypid() . '-' . bin2hex(random_bytes(4));
        @mkdir($harness->storageRoot, 0777, true);

        $container->bind('filesystem', fn () => new FilesystemManager($container));
        $container['config']->set('filesystems', [
            'default' => 'local',
            'disks' => [
                'local' => [
                    'driver' => 'local',
                    'root' => $harness->storageRoot,
                    'throw' => false,
                ],
            ],
        ]);

        /*
         * `storage_path()`, `base_path()` and friends are methods on the
         * Application, not on a bare Container, so the helper functions throw
         * "Call to undefined method Illuminate\\Container\\Container::storagePath()"
         * here.
         *
         * This went unnoticed because no test ever rendered a PDF: PdfDocumentTest
         * exercises the escaping and digit helpers but never calls render().
         * PdfEngine needs a writable temp dir under storage_path, so any test that
         * actually builds a document hit the gap immediately. Bound explicitly to
         * the harness's own storage root so a PDF test can never write into the
         * application's real storage directory.
         */
        $container->instance('path.storage', $harness->storageRoot);
        $container->bind('path.base', fn () => dirname(__DIR__, 2));
        $container->bind('path.public', fn () => dirname(__DIR__, 2) . '/public');

        // The `hashed` model cast and Hash::make() resolve the `hash` binding.
        // Without it, any test that creates a user dies with "Target class
        // [hash] does not exist" — a harness gap, not an application bug.
        $container->instance('hash', new HashManager($container));

        /*
         * The global container must be the harness container too.
         *
         * `Facade::setFacadeApplication()` only redirects the facades. The
         * `app()` helper reads Container::getInstance(), which — inside the
         * suite, where a full Laravel kernel has been booted — is still the
         * APPLICATION container. So `app('db')` returned the application's
         * manager and a service that resolved its connection that way read the
         * real database instead of the one under test.
         *
         * SnapshotSourceFactory does exactly that, which is how this surfaced:
         * BackupDriverMatrixTest saw the application's database path in a value
         * derived from the harness connection.
         */
        Container::setInstance($container);
        Facade::setFacadeApplication($container);
        Schema::clearResolvedInstances();

        $harness->capsule = $capsule;
        $harness->connection = $connection;

        return $harness;
    }

    /**
     * Migrations that may not run, whatever the code says.
     *
     * Owner decision C-4 authorises the DESIGN of `customer_phones` and forbids
     * running its migration until a separate WP authorisation. The migration
     * file is committed, so a harness that runs "every migration in filename
     * order" runs it — silently, on every test that boots a database. This
     * harness did exactly that, which means every CustomerDossierTest run
     * created the table the decision forbids creating.
     *
     * The guard is here rather than in the migration because the migration must
     * stay runnable for the day the authorisation arrives.
     */
    /*
     * NOT DEFINED HERE.
     *
     * This class used to carry FORBIDDEN_MIGRATIONS. That was a fifth copy of a
     * rule that already lived in four other tools, and a fifth copy is a fifth
     * chance to be wrong. The verdict comes from MigrationPolicy — see
     * migrate() below.
     */

    /**
     * Run every migration in filename order that the policy declares
     * UNRESTRICTED.
     *
     * A BLOCKED migration is skipped here because this harness prepares a
     * throwaway database for tests that are not about C-4. A test that IS about
     * C-4 uses C4PreflightTargetsTest, which grants the migration deliberately
     * and asserts the guard on a real kernel.
     */
    public function migrate(): self
    {
        $root = dirname(__DIR__, 2);
        $files = glob($root . '/database/migrations/*.php');
        sort($files);

        foreach ($files as $file) {
            if (\App\Support\Migrations\MigrationPolicy::for(basename($file, '.php'))
                !== \App\Support\Migrations\MigrationPolicy::UNRESTRICTED) {
                continue;
            }
            (require $file)->up();
        }

        return $this;
    }

    /**
     * Opt in to the forbidden migration for the tests that require it.
     *
     * CustomerDossierTest has two tests that insert CustomerPhone rows. Under
     * C-4 those cannot pass, and that is the correct outcome — the feature is
     * designed but not authorised. They are recorded as blocked rather than
     * being quietly skipped, so the gap stays visible.
     */
    public function migrateIncludingForbidden(): self
    {
        $root = dirname(__DIR__, 2);
        $files = glob($root . '/database/migrations/*.php');
        sort($files);

        foreach ($files as $file) {
            (require $file)->up();
        }

        return $this;
    }

    public function destroy(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
        if (is_file($this->path . '-wal')) {
            @unlink($this->path . '-wal');
        }
        if (is_file($this->path . '-shm')) {
            @unlink($this->path . '-shm');
        }
    }
}
