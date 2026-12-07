<?php

namespace Tests\Feature;

use Tests\ViraTestCase;

/**
 * ══ THE PHP FLOOR IS A PROMISE TO THE OPERATOR, NOT A COMMENT ════════════════
 *
 * composer.json declares `php: ^8.2`. app/Services/Install/Installer.php gates a
 * cPanel install on `version_compare(PHP_VERSION, '8.2.0', '>=')`. A customer on
 * shared hosting reads that PASS and goes on to click Install.
 *
 * That promise was false. laravel/framework 12.40.0 calls array_last() and
 * array_first() in 44 places — Illuminate\Container\Container,
 * Illuminate\Collections\Arr, the Eloquent builder, the query grammars — and
 * those are PHP 8.5 functions. They are not in 8.2, 8.3 or 8.4, and
 * symfony/polyfill-php84 does not define them (it ships array_find,
 * array_find_key, array_any and array_all, and stops). On a PHP 8.3 host the
 * install therefore passed preflight and then died on the first container
 * resolution with "Call to undefined function
 * Illuminate\Container\array_last()" — during boot, before the error handler is
 * installed, so the operator saw a blank 500 and nothing in the log.
 *
 * app/Support/php85-polyfill.php closes the gap. This test exists so the claim
 * cannot quietly become false again: if someone removes the shim, drops the
 * `files` entry from composer.json, or raises the framework pin past what the
 * shim covers, this fails before a customer host does.
 *
 * ══ WHAT THIS TEST DOES AND DOES NOT PROVE ══════════════════════════════════
 *
 * It proves the functions exist, behave identically to the natives on the edge
 * cases that matter, and that the framework's actual call sites resolve. It does
 * NOT prove the whole application runs on every supported PHP — that is what
 * tests/run.php as a whole does, on whichever interpreter the host provides.
 */
final class PhpFloorCompatibilityTest extends ViraTestCase
{
    /** The declared floor. If composer.json changes, this must change with it. */
    private const DECLARED_FLOOR = '8.2.0';

    public function run(): void
    {
        $this->theDeclaredFloorMatchesTheInstallerGate();
        $this->thePolyfillIsRegisteredInTheComposerManifest();
        $this->theNativeFloorsAreCovered();
        $this->arrayLastMatchesTheNativeSemantics();
        $this->arrayFirstMatchesTheNativeSemantics();
        $this->theFrameworkCallSitesResolve();
    }

    /* ══ the promise ══════════════════════════════════════════════════════ */

    private function theDeclaredFloorMatchesTheInstallerGate(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true
        );

        /* composer.json writes `^8.2`; the installer compares against the full
         * `8.2.0`. Both mean the same floor, so the assertion normalises rather
         * than demanding a spelling that does not matter. */
        $this->assertSame(
            self::DECLARED_FLOOR,
            ltrim((string) ($manifest['require']['php'] ?? ''), '^') . '.0',
            'composer.json declares the PHP floor the installer checks'
        );

        $installer = (string) file_get_contents(
            dirname(__DIR__, 2) . '/app/Services/Install/Installer.php'
        );

        $this->assertTrue(
            str_contains($installer, "'" . self::DECLARED_FLOOR . "'"),
            'Installer::preflight() gates on the same floor composer.json declares'
        );
    }

    /**
     * A polyfill that is present but never loaded is the same defect as one that
     * is absent — and it is worse to diagnose, because the file is right there.
     */
    private function thePolyfillIsRegisteredInTheComposerManifest(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'),
            true
        );

        $files = $manifest['autoload']['files'] ?? [];

        $this->assertTrue(
            in_array('app/Support/php85-polyfill.php', $files, true),
            'composer.json autoload.files loads the PHP 8.5 polyfill'
        );

        $this->assertTrue(
            is_file(dirname(__DIR__, 2) . '/app/Support/php85-polyfill.php'),
            'the polyfill file autoload.files names actually exists'
        );
    }

    /**
     * Everything the framework calls that is newer than the declared floor must
     * be defined by the time the autoloader is done.
     *
     * This is a FLOOR check, not an inventory: it only asserts the functions this
     * project has been bitten by. Extending it is the correct response to a new
     * "undefined function" report, not weakening it.
     */
    private function theNativeFloorsAreCovered(): void
    {
        $aboveFloor = ['array_last', 'array_first'];

        foreach ($aboveFloor as $fn) {
            $this->assertTrue(
                function_exists($fn),
                "{$fn}() must exist on PHP " . PHP_VERSION . ' — the framework calls it'
            );
        }

        /*
         * And the ones the framework relies on that PHP 8.4 DID add must still be
         * there, so a future pin cannot silently raise the floor without this
         * test going red. symfony/polyfill-php84 supplies these.
         */
        foreach (['array_find', 'array_find_key', 'array_any', 'array_all'] as $fn) {
            $this->assertTrue(
                function_exists($fn),
                "{$fn}() must exist on PHP " . PHP_VERSION . ' — the framework calls it'
            );
        }
    }

    /* ══ the semantics ════════════════════════════════════════════════════ */

    private function arrayLastMatchesTheNativeSemantics(): void
    {
        /*
         * The empty case is the whole reason a hand-written shim is risky: the
         * native returns null, while the obvious implementation `end()` returns
         * false. The framework branches on null in several places, so returning
         * false would turn an absence into a value that passes an `!== null`
         * check. That is why it is asserted explicitly rather than folded into a
         * loop over non-empty arrays.
         */
        $this->assertSame(null, array_last([]), 'array_last([]) is null, not false');

        /* The natives use the internal pointer's position via array_key_last(),
         * which is the LAST KEY, not the highest key. These differ the moment an
         * array is built out of order. */
        $this->assertSame('d', array_last([1 => 'a', 0 => 'b', 3 => 'c', 2 => 'd']), 'array_last follows insertion order');
        $this->assertSame('y', array_last(['a' => 'x', 'b' => 'y']), 'array_last reads the last key');
        $this->assertSame([3], array_last([1, 2, [3]]), 'array_last returns the value untouched');
        $this->assertSame(null, array_last([null]), 'a stored null is returned as null');
        $this->assertSame(false, array_last([false]), 'a stored false is returned as false, not confused with empty');
        $this->assertSame(0, array_last([1, 2, 0]), 'a stored 0 is returned as 0');
    }

    private function arrayFirstMatchesTheNativeSemantics(): void
    {
        $this->assertSame(null, array_first([]), 'array_first([]) is null, not false');

        /* Insertion order, NOT key order: key 1 was written first, so 'a' is
         * first even though 0 sorts below 1. That is the property the framework
         * relies on, and the one a naive min(array_keys()) implementation would
         * get wrong. */
        $this->assertSame('a', array_first([1 => 'a', 0 => 'b']), 'array_first follows insertion order, not key order');
        $this->assertSame('x', array_first(['a' => 'x']), 'array_first reads the first key');
        $this->assertSame(false, array_first([false]), 'a stored false is returned as false');
    }

    /**
     * The shim is only useful if the code that needed it can reach it. These are
     * the concrete framework entry points that used to fatal, taken from the
     * stack traces during the fix rather than from the documentation.
     */
    private function theFrameworkCallSitesResolve(): void
    {
        $this->assertTrue(
            class_exists(\Illuminate\Container\Container::class),
            'the container the fatal came from is loadable'
        );

        $this->assertTrue(
            class_exists(\Illuminate\Support\Arr::class),
            'Illuminate\Support\Arr is loadable'
        );

        /* Arr::last() is the shortest path to the framework's own array_last()
         * call: it reaches it through helpers.php last(), not through this
         * project's code, so a passing assertion means the framework itself is
         * served, not a stub. */
        $this->assertSame('c', \Illuminate\Support\Arr::last(['a', 'b', 'c']), 'Arr::last() reaches array_last()');
        $this->assertSame('a', \Illuminate\Support\Arr::first(['a', 'b', 'c']), 'Arr::first() reaches array_first()');
        $this->assertSame(null, \Illuminate\Support\Arr::last([]), 'Arr::last([]) is null');
        $this->assertSame(null, \Illuminate\Support\Arr::first([]), 'Arr::first([]) is null');

        /*
         * The container path, called directly. getLastParameterOverride() is the
         * exact method whose body threw "undefined function
         * Illuminate\Container\array_last()" before the shim existed, so
         * resolving it is the regression assertion.
         *
         * It is `protected`, and widening it to public in vendor/ would be
         * editing a third-party file to suit a test. Reflection calls the real
         * implementation without changing it.
         */
        $container = new \Illuminate\Container\Container();
        $method = new \ReflectionMethod($container, 'getLastParameterOverride');
        $method->setAccessible(true);

        $this->assertSame([], $method->invoke($container), 'the container resolves its parameter override');

        /* `with` only becomes non-empty while the container is mid-resolution of
         * a contextual binding, so it cannot be populated by hand here without
         * standing up that whole path — which other suites already cover. What
         * this test needs from the container is narrower: that the method
         * executes at all on this interpreter. Asserting the empty branch is the
         * honest version of that. */
        $override = new \ReflectionProperty($container, 'with');
        $override->setAccessible(true);

        $this->assertSame([], $override->getValue($container), 'the container starts with no parameter overrides');
    }
}
