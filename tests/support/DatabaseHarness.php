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
            'app' => ['timezone' => 'Asia/Tehran'],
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
    private const FORBIDDEN_MIGRATIONS = [
        '2026_04_01_000100_create_customer_phones_table.php',
    ];

    /** Run every migration in filename order, except those C-4 forbids. */
    public function migrate(): self
    {
        $root = dirname(__DIR__, 2);
        $files = glob($root . '/database/migrations/*.php');
        sort($files);

        foreach ($files as $file) {
            if (in_array(basename($file), self::FORBIDDEN_MIGRATIONS, true)) {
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
