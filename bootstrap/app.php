<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // The CRM Review Environment is its own route file and is only mounted
        // when VIRA_REVIEW_ENABLED is on. A production deploy therefore has no
        // /review surface to forget to protect.
        then: function () {
            if (config('review.enabled')) {
                \Illuminate\Support\Facades\Route::middleware('web')
                    ->group(__DIR__.'/../routes/review.php');
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        /*
         * Reverse-proxy trust.
         *
         * The framework ships TrustProxies configured to trust NOTHING, which is
         * the right default and wrong for every real deployment: this product is
         * meant to sit behind nginx or a load balancer, and without naming the
         * proxy the application sees the proxy's address as the client's. Three
         * things break, and all three are security evidence rather than cosmetics:
         * audit rows and users.last_login_ip record the proxy instead of the
         * person, IP-based login throttling counts every user as one address,
         * and the forwarded scheme is ignored so a TLS-terminated deployment
         * believes it is serving http and will not set a Secure cookie.
         *
         * Left unset the behaviour is exactly what it was before — trust nothing
         * — so a developer running the app directly is unaffected and nobody is
         * silently taught to trust `*`.
         */
        $middleware->trustProxies(
            // The parameter is `at`, not `proxies` — Middleware::trustProxies()
            // takes (array|string|null $at, ?int $headers). Naming it wrong is a
            // fatal at boot, not a warning, which is why the render check below
            // exists.
            at: ($proxies = env('TRUSTED_PROXIES')) === null || $proxies === ''
                ? null
                : array_values(array_filter(array_map('trim', explode(',', (string) $proxies)))),
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Appended to the web group so it runs after the session starts:
        // the permission middleware needs a resolved user.
        // TrustPreviewProxy must run BEFORE SecurityHeaders: it rewrites the
        // URL root, and SecurityHeaders builds the CSP that has to know whether
        // this deployment may be framed.
        $middleware->web(append: [
            \App\Http\Middleware\TrustPreviewProxy::class,
            \App\Http\Middleware\SecurityHeaders::class,
        ]);

        $middleware->alias([
            'permission' => \App\Http\Middleware\EnsurePermission::class,
            'password.settled' => \App\Http\Middleware\EnsurePasswordChanged::class,
        ]);

        // Authenticated users hitting /login are bounced to the dashboard by
        // the controller instead of the default guest redirect, so no extra
        // configuration is needed here.
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Render 403 and 404 with the application's own layout rather than
        // Laravel's default Symfony page, which appears in English and does
        // not match the product (§8, §12).
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e, $request) {
            $status = $e->getStatusCode();

            if (! in_array($status, [403, 404, 419, 429, 500, 503], true)) {
                return null;
            }

            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage()], $status);
            }

            // A guest who lands on a protected URL is sent to login, not to
            // a 403 that makes the application look broken.
            if ($status === 403 && auth()->guest()) {
                return redirect()->guest(route('login'));
            }

            $view = match ($status) {
                403 => 'errors.403',
                429 => 'errors.429',
                503 => 'errors.503',
                default => 'errors.404',
            };

            if (! view()->exists($view)) {
                return null;
            }

            return response()->view($view, ['exception' => $e], $status);
        });
    })
    /*
     * REQ-05.17 / REQ-12.05 — the recurring-obligation tick.
     *
     * WHAT THIS REGISTERS AND WHAT IT DOES NOT
     * ----------------------------------------
     * A schedule ENTRY. Nothing here fires on its own: Laravel's scheduler runs
     * only when the host calls `php artisan schedule:run` once a minute from
     * cron (or a supervisord timer). This repository cannot create that cron
     * entry and the target host's cron availability is UNVERIFIED — see
     * docs/FINAL_BLOCKER_REGISTER.md V-1 and Production Gate PG-3.
     *
     * So the code is complete and the entry is registered; the OPERATIONAL
     * guarantee stays BLOCKED on the host. Calling this "automatic reminders
     * work" before `schedule:run` is observed firing on the real host would be
     * exactly the kind of unearned claim §1.4 forbids.
     *
     * WHY withSchedule AND NOT Schedule::command IN routes/console.php
     * ---------------------------------------------------------------
     * routes/console.php is required by the console kernel during bootstrap,
     * before the facade root is set, so a `Schedule::` call there throws
     * "A facade root has not been set" and takes the whole kernel down with it
     * — every artisan command and every test harness that boots the kernel.
     * withSchedule defers the callback until Artisan actually starts, which is
     * the supported place for it.
     *
     * WHY 06:00
     * ---------
     * The D-2 reminder must already be in the کارتابل when the manager starts
     * work. Rolling the day at midnight means a 06:00 run has the reminder in
     * place before anyone looks, and a failed run is noticed the same morning.
     */
    /*
     * WHY `call()` AND NOT `command()`
     * --------------------------------
     * `Schedule::command()` builds a shell string through
     * Application::formatCommandString(), which ends in
     * ProcessUtils::escapeArgument(). That path is fine on a normal host, but in
     * the PHP-WASM test runtime `proc_open` throws SPAWN_UNSUPPORTED — so merely
     * REGISTERING the schedule took down `schedule:list`, `migrate`,
     * `migrate:rollback` and every other artisan command, including the ones the
     * regression suites drive. A schedule entry must not be able to break the
     * console.
     *
     * `call()` runs the command in-process through Artisan::call instead, so
     * registration touches no process API at all. What it loses is the
     * `schedule:list` display of the command name; what it gains is that the
     * whole console stays usable — which is the more valuable property here.
     */
    ->withSchedule(function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
        $schedule->call(function (): void {
            \Illuminate\Support\Facades\Artisan::call('vira:generate-work-items');
        })
            ->name('vira:generate-work-items')
            ->dailyAt('06:00')
            ->withoutOverlapping(30)
            ->onOneServer();

        /*
         * CR-05-25 — the reminder sweep.
         *
         * WHY DAILY AND NOT HOURLY
         * ------------------------
         * The rule is stated in CALENDAR DAYS («دو روز تقویمی»), so a reminder becomes
         * active on a date, not at an hour. Running once a day is enough to make the
         * transition happen on the right day.
         *
         * WHY IT DOES NOT MATTER MUCH WHAT TIME
         * -------------------------------------
         * A reminder activated at 06:00 on D-2 and one activated at 23:00 on D-2 are
         * both "active on D-2", which is what the client asked for. Nothing in the
         * requirement says the manager must see it first thing in the morning, and
         * inventing that would be inventing a requirement.
         *
         * WHAT DEPENDS ON THE HOST
         * ------------------------
         * Registration is not execution. `schedule:run` must be called once a minute
         * by the host's cron — that is PG-3, and a reminder that is registered but
         * never swept stays pending. The sweep is written so that a missed day is
         * recovered rather than lost; see SyncReminders.
         */
        $schedule->call(function (): void {
            \Illuminate\Support\Facades\Artisan::call('vira:sync-reminders');
        })
            ->name('vira:sync-reminders')
            ->dailyAt('06:10')
            ->withoutOverlapping(30)
            ->onOneServer();

        /*
         * REQ-16.04 — version retention. WEEKLY, NOT NIGHTLY, AND WITHOUT
         * --apply.
         *
         * Pruning is housekeeping, not operation: nothing a user does today
         * depends on an old version being gone, so a weekly sweep is enough and a
         * nightly one would multiply the chances of running while somebody is
         * reading the history it wants to trim.
         *
         * The command is invoked with no arguments on purpose. Its default is a
         * report, so a host whose cron is installed and forgotten will never
         * destroy a version — it will accumulate one line per week in the log
         * saying how many COULD be pruned. Turning that into a deletion is an
         * operator decision (`--apply`), made after reading the numbers.
         *
         * Registered with call() for the same reason as the sweep above: command()
         * goes through proc_open, which the test runtime rejects, and a schedule
         * entry must not be able to break the console.
         */
        $schedule->call(function (): void {
            \Illuminate\Support\Facades\Artisan::call('vira:prune-file-versions');
        })
            ->name('vira:prune-file-versions')
            ->weeklyOn(6, '03:20')
            ->withoutOverlapping(60)
            ->onOneServer();
    })
    ->create();
