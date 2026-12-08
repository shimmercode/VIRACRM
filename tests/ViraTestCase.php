<?php

namespace Tests;

use Throwable;

/**
 * Minimal test case.
 *
 * WHY NOT PHPUNIT: in this environment Packagist is unreachable, so PHPUnit's
 * ~20 transitive packages cannot be installed. Rather than claim tests ran when
 * they didn't, we ship a small runner that supports the assertions this project
 * actually needs. On the client host PHPUnit is installed with Composer and
 * these same test bodies run under it unchanged — the assertion methods mirror
 * PHPUnit's signatures on purpose.
 */
abstract class ViraTestCase
{
    public int $assertions = 0;

    /** @var list<string> */
    private array $failures = [];

    abstract public function run(): void;

    protected function setUp(): void
    {
        //
    }

    /**
     * Every test runs in the SAME PHP process as the other 42, so anything a
     * test changes on global state is still changed when the next one starts.
     *
     * That is not hypothetical. C4CriticalRemediationTest flaked once in six
     * full-suite runs and always passed in isolation: it asserts that a
     * transplanted anchor is ACCEPTED when two installations share an APP_KEY
     * and a path, and whether that holds depends on the static ledger paths and
     * `config('app.key')` a previous class left behind. A test whose verdict
     * depends on execution order is not measuring the system.
     *
     * Declared here so a test can reset what it touched; the runner also calls
     * the canonical reset below between classes, so a test that forgets is
     * still isolated.
     */
    protected function tearDown(): void
    {
        //
    }

    /**
     * Return every global this suite is known to mutate to its initial value.
     *
     * Called by tests/run.php before each test class and after the last one.
     * Keep it boring: only state that tests are documented to change.
     */
    public static function resetGlobalState(): void
    {
        if (class_exists(\App\Support\Migrations\MigrationGrantLedger::class)) {
            \App\Support\Migrations\MigrationGrantLedger::usePath(null);
            \App\Support\Migrations\MigrationGrantLedger::useAnchorPath(null);
            \App\Support\Migrations\MigrationGrantLedger::overrideInstallationIdForTests(null);
            \App\Support\Migrations\MigrationGrantLedger::forgetDerivedKey();
            \App\Support\Migrations\MigrationGrantLedger::clearIdentityOverrideForTests();
        }

        if (class_exists(\App\Support\Migrations\InstallationIdentity::class)) {
            /* The F8 identity caches a filesystem read for the life of the process.
             * A test that points it at a temp directory and forgets to reset would
             * make the next class read that directory -- the same order-dependent
             * failure F11a fixed for the ledger paths. */
            \App\Support\Migrations\InstallationIdentity::useDirectory(null);
        }
    }

    public function execute(): array
    {
        $this->assertions = 0;
        $this->failures = [];
        $start = microtime(true);

        /*
         * ── A METHOD-LEVEL JOURNAL, BECAUSE THE INTERPRETER CAN DIE ──────────
         *
         * php-wasm can trap with `RuntimeError: unreachable` — not a Throwable,
         * so no catch and no finally runs, and stdout AND stderr are discarded
         * with the process. When that happens at class granularity all you know
         * is "this class killed the run"; the class may have nine methods and
         * eight of them may be fine.
         *
         * Writing the method name to a FILE before calling it survives a trap,
         * so the last line in the journal names the method that died. This is
         * the technique the project already trusts: C4WebSecurityTest records
         * that an earlier "attempt() aborts the runtime" conclusion was an
         * artefact of tracing to buffered stderr, and that tracing to a file
         * showed every step completing.
         *
         * Off unless VIRA_PROGRESS_FILE is set, so a normal run is unaffected.
         */
        $journal = getenv('VIRA_PROGRESS_FILE');

        try {
            self::resetGlobalState();
            $this->setUp();
            if ($journal !== false && $journal !== '') {
                @file_put_contents($journal, 'METHOD ' . static::class . '::run start' . "\n", FILE_APPEND);
            }
            $this->run();
        } catch (Throwable $e) {
            $trace = collect($e->getTrace())->take(4)->map(
                fn ($f) => basename($f['file'] ?? '?') . ':' . ($f['line'] ?? '?')
                    . ' ' . ($f['class'] ?? '') . '::' . ($f['function'] ?? '')
            )->implode(' < ');
            $this->failures[] = sprintf(
                '%s: %s (%s:%d)  via %s',
                get_class($e),
                $e->getMessage(),
                basename($e->getFile()),
                $e->getLine(),
                $trace
            );
        } finally {
            /* Isolation must not depend on the test being polite. This runs even
             * when run() threw halfway through, which is exactly the case where
             * the next class would otherwise inherit a half-applied mutation. */
            try {
                $this->tearDown();
            } catch (Throwable) {
                /* a failing tearDown must not mask the real failure */
            }

            self::resetGlobalState();
        }

        return [
            'assertions' => $this->assertions,
            'failures' => $this->failures,
            'duration_ms' => round((microtime(true) - $start) * 1000, 2),
        ];
    }

    private function fail(string $message, string $detail = ''): void
    {
        $this->failures[] = $detail === '' ? $message : "{$message} — {$detail}";
    }

    public function assertTrue(bool $condition, string $message = 'Expected true'): void
    {
        $this->assertions++;
        if (! $condition) {
            $this->fail($message);
        }
    }

    public function assertFalse(bool $condition, string $message = 'Expected false'): void
    {
        $this->assertTrue(! $condition, $message);
    }

    public function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        $this->assertions++;
        if ($expected !== $actual) {
            $this->fail(
                $message !== '' ? $message : 'Values are not identical',
                'expected ' . $this->stringify($expected) . ', got ' . $this->stringify($actual)
            );
        }
    }

    public function assertEquals(mixed $expected, mixed $actual, string $message = ''): void
    {
        $this->assertions++;
        if ($expected != $actual) {
            $this->fail(
                $message !== '' ? $message : 'Values are not equal',
                'expected ' . $this->stringify($expected) . ', got ' . $this->stringify($actual)
            );
        }
    }

    public function assertNull(mixed $actual, string $message = 'Expected null'): void
    {
        $this->assertSame(null, $actual, $message);
    }

    public function assertNotNull(mixed $actual, string $message = 'Expected not null'): void
    {
        $this->assertions++;
        if ($actual === null) {
            $this->fail($message);
        }
    }

    public function assertContains(string $needle, string $haystack, string $message = ''): void
    {
        $this->assertions++;
        if (! str_contains($haystack, $needle)) {
            $this->fail(
                $message !== '' ? $message : 'String does not contain expected fragment',
                "needle '{$needle}' in '{$haystack}'"
            );
        }
    }

    public function assertNotContains(string $needle, string $haystack, string $message = ''): void
    {
        $this->assertions++;
        if (str_contains($haystack, $needle)) {
            $this->fail(
                $message !== '' ? $message : 'String unexpectedly contains fragment',
                "needle '{$needle}' in '{$haystack}'"
            );
        }
    }

    public function assertMatches(string $pattern, string $subject, string $message = ''): void
    {
        $this->assertions++;
        if (! preg_match($pattern, $subject)) {
            $this->fail(
                $message !== '' ? $message : 'Subject does not match pattern',
                "pattern {$pattern} against '{$subject}'"
            );
        }
    }

    /** Accepts arrays and any Countable (Eloquent collections included). */
    public function assertCount(int $expected, array|\Countable $actual, string $message = ''): void
    {
        $this->assertSame($expected, count($actual), $message !== '' ? $message : 'Unexpected item count');
    }

    public function assertThrows(string $expectedClass, callable $fn, string $message = ''): void
    {
        $this->assertions++;
        try {
            $fn();
        } catch (Throwable $e) {
            if ($e instanceof $expectedClass) {
                return;
            }
            $this->fail(
                $message !== '' ? $message : 'Wrong exception type',
                'expected ' . $expectedClass . ', got ' . get_class($e)
            );

            return;
        }
        $this->fail($message !== '' ? $message : 'Expected exception was not thrown', $expectedClass);
    }

    public function assertGreaterThan(float|int $expected, float|int $actual, string $message = ''): void
    {
        $this->assertions++;
        if (! ($actual > $expected)) {
            $this->fail($message !== '' ? $message : 'Value is not greater', "expected > {$expected}, got {$actual}");
        }
    }

    public function assertNotSame(mixed $unexpected, mixed $actual, string $message = ''): void
    {
        $this->assertions++;
        if ($unexpected === $actual) {
            $this->fail($message !== '' ? $message : 'Expected values to differ, both were ' . $this->describe($actual));
        }
    }

    public function assertIsArray(mixed $actual, string $message = ''): void
    {
        $this->assertions++;
        if (! is_array($actual)) {
            $this->fail($message !== '' ? $message : 'Expected array, got ' . get_debug_type($actual));
        }
    }

    public function assertArrayHasKey(string|int $key, array $array, string $message = ''): void
    {
        $this->assertions++;
        if (! array_key_exists($key, $array)) {
            $this->fail(
                $message !== '' ? $message : 'Expected key ' . $key . ', have: ' . implode(', ', array_keys($array))
            );
        }
    }

    /**
     * Reads through the active connection — the same SQLite file the test
     * wrote to. Not a mock.
     */
    public function assertDatabaseHas(string $table, array $criteria, string $message = ''): void
    {
        $this->assertions++;

        $query = \Illuminate\Support\Facades\DB::table($table);
        foreach ($criteria as $column => $value) {
            $query->where($column, '=', $value);
        }

        if (! $query->exists()) {
            $this->fail(
                $message !== '' ? $message : "No row in {$table} matching " . json_encode($criteria, JSON_UNESCAPED_UNICODE)
            );
        }
    }

    public function assertLessThan(float|int $expected, float|int $actual, string $message = ''): void
    {
        $this->assertions++;
        if (! ($actual < $expected)) {
            $this->fail($message !== '' ? $message : 'Value is not less', "expected < {$expected}, got {$actual}");
        }
    }

    private function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return "'" . $value . "'";
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }

        return (string) (is_scalar($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE));
    }
}
