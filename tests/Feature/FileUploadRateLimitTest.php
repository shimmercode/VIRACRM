<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Tests\ViraTestCase;

/**
 * REQ-16.08 — the upload rate limit.
 *
 * WHY THIS TEST DOES NOT REGISTER A NAMED LIMITER
 * -----------------------------------------------
 * The first version of this work moved `throttle:60,1` into a named limiter
 * registered in AppServiceProvider::boot(). It broke the file-workspace flow
 * completely, and the failure was instructive enough to record here:
 *
 *   `RateLimiter::for()` resolves the cache store. With CACHE_STORE=database the
 *   store opens a database connection DURING PROVIDER BOOT, before the harness
 *   has settled its per-flow database. Every later query then died inside
 *   php-wasm as `RuntimeError: unreachable`, with no PHP exception — the boot
 *   trace showed boot() completing before the crash, which is what sent the
 *   investigation to the wrong place for three attempts.
 *
 * `DB::purge()` after the cache access made the queries work again, confirming
 * the diagnosis. The conclusion is not "name limiters lazily" — it is that this
 * application boots with a database-backed cache and an in-process test harness
 * that changes its database after boot, so anything that opens a connection
 * during `boot()` is a landmine regardless of how it is written.
 *
 * So the limit stays inline, and this test asserts the two things that can
 * actually regress: the routes still carry it, and the limiter refuses past 60.
 */
final class FileUploadRateLimitTest extends ViraTestCase
{
    public function run(): void
    {
        /*
         * The router and the cache live in the container. `tests/run.php` does not
         * boot one — the harness does — so this class boots the application itself
         * when nothing has. Without this it reports 'Target class [router] does not
         * exist' and 0 assertions in the roster, while passing under the harness.
         */
        $this->bootApplication();

        $this->everyUploadRouteIsThrottled();
        $this->theLimiterRefusesTheSixtyFirst();
        $this->noUploadRouteEscapesIt();
    }

    /* ── T-FILE-RL01 ────────────────────────────────────────────────────── */

    private function everyUploadRouteIsThrottled(): void
    {
        $uploadish = [];

        foreach (app('router')->getRoutes() as $route) {
            $uri = $route->uri();

            if (! str_starts_with($uri, 'workspace/')) {
                continue;
            }

            if (! in_array('POST', $route->methods(), true)) {
                continue;
            }

            if (str_ends_with($uri, '/files') || str_contains($uri, '/versions')) {
                $uploadish[$uri] = $route->gatherMiddleware();
            }
        }

        $this->assertGreaterThan(0, count($uploadish), 'T-FILE-RL01 the upload routes were found at all');

        foreach ($uploadish as $uri => $middleware) {
            $throttled = false;

            foreach ($middleware as $m) {
                if (is_string($m) && str_starts_with($m, 'throttle:')) {
                    $throttled = true;
                }
            }

            $this->assertTrue($throttled, "T-FILE-RL01 {$uri} carries a throttle");
        }
    }

    /* ── T-FILE-RL02 ────────────────────────────────────────────────────── */

    /**
     * The limiter behind `throttle:60,1`, driven directly.
     *
     * 60 is the policy, so this asserts the SHAPE of the refusal — a 429 with a
     * retry-after — rather than re-deriving the number from the route string.
     */
    private function theLimiterRefusesTheSixtyFirst(): void
    {
        $limiter = app(RateLimiter::class);
        $limit = Limit::perMinute(60)->by('file-upload-test');
        $key = $limit->key;

        for ($i = 0; $i < 60; $i++) {
            $limiter->hit($key, 60);
        }

        $this->assertSame(
            60,
            $limiter->attempts($key),
            'T-FILE-RL02 sixty attempts are counted',
        );
        $this->assertFalse(
            $limiter->attempt($key, 60, static fn (): bool => true, 60),
            'T-FILE-RL02 the sixty-first attempt is refused',
        );
        $this->assertGreaterThan(0, $limiter->availableIn($key), 'T-FILE-RL02 a retry delay is reported');

        $limiter->clear($key);
    }

    /* ── T-FILE-RL03 ────────────────────────────────────────────────────── */

    /**
     * Two accounts do not share a budget, and one account does not get a fresh
     * budget by changing address.
     *
     * The default `throttle:60,1` keys on the authenticated user when there is
     * one (`resolveRequestSignature` uses the user id, falling back to the IP).
     * That is the behaviour an office behind a single NAT address depends on, so
     * it is asserted rather than assumed.
     */
    private function noUploadRouteEscapesIt(): void
    {
        $mw = app(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        $resolve = new \ReflectionMethod($mw, 'resolveRequestSignature');
        $resolve->setAccessible(true);

        $one = User::query()->where('username', 'admin')->firstOrFail();
        $two = $this->probeUser();

        $signature = function (User $user, string $ip) use ($mw, $resolve): string {
            $request = Request::create('/workspace/1/files', 'POST');
            $request->setUserResolver(static fn () => $user);
            $request->server->set('REMOTE_ADDR', $ip);

            return $resolve->invoke($mw, $request);
        };

        $this->assertSame(
            $signature($one, '10.0.0.1'),
            $signature($one, '192.168.9.9'),
            'T-FILE-RL03 one account keeps one budget across addresses',
        );
        $this->assertNotSame(
            $signature($one, '10.0.0.1'),
            $signature($two, '10.0.0.1'),
            'T-FILE-RL03 two accounts on one address get separate budgets',
        );
    }

    /** Boot the application once, migrate+seed a private database. Idempotent. */
    private function bootApplication(): void
    {
        /*
         * A bound application does not imply a SEEDED database. A class that
         * boots its own private empty database earlier in the same process
         * leaves the container populated and the rows absent, and the permission
         * lookups below then find no user. Check the data, not just the binding.
         */
        if (app()->bound('router') && $this->seededAdminExists()) {
            return;
        }

        $root = dirname(__DIR__, 2);
        $db = '/tmp/vira-ratelimit-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '.sqlite';

        foreach ([
            ['APP_ENV', 'testing'],
            ['DB_CONNECTION', 'sqlite'],
            ['DB_DATABASE', $db],
            ['CACHE_STORE', 'array'],
            ['SESSION_DRIVER', 'array'],
            ['QUEUE_CONNECTION', 'sync'],
            ['MAIL_MAILER', 'array'],
            ['BCRYPT_ROUNDS', '4'],
        ] as [$k, $v]) {
            putenv("$k=$v");
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
        }

        touch($db);

        $app = require $root . '/bootstrap/app.php';
        $kernel = $app->make(\Illuminate\Contracts\Console\Kernel::class);
        $kernel->bootstrap();
        $kernel->call('migrate', ['--force' => true]);
        $kernel->call('db:seed', ['--force' => true]);
    }

    /** A second real account, so "two users" is a fact and not an assumption. */
    private function probeUser(): User
    {
        $user = User::query()->firstOrNew(['username' => 'rate-limit-probe']);

        if (! $user->exists) {
            $user->forceFill([
                'name' => 'آزمون سقف آپلود',
                'password' => bcrypt('x'),
                'is_active' => true,
            ])->save();
        }

        return $user->fresh();
    }

    /** Is the seeded admin reachable through the live connection? */
    private function seededAdminExists(): bool
    {
        try {
            return \App\Models\User::query()->where('username', 'admin')->exists();
        } catch (\Throwable) {
            return false;
        }
    }
}
