<?php

declare(strict_types=1);

namespace App\Http\Controllers\Install;

use App\Http\Controllers\Controller;
use App\Services\Install\Installer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;
use Throwable;

/**
 * THE INSTALLER — three steps, one session, one token.
 *
 * STEP ORDER IS A SECURITY DECISION, NOT A UI CHOICE
 * --------------------------------------------------
 *   1. token + requirements   — nothing is written. A stranger who finds the
 *                               page cannot get past this, because the token is
 *                               on the filesystem.
 *   2. database + app url     — a connection is proved with a read-only probe
 *                               before `.env` is written. Nothing is created.
 *   3. administrator          — migrations and baseline data run only here,
 *                               after the connection has been proved.
 *
 * If step 2 fails, no `.env` exists and the site is still untouched. If step 3
 * fails, `.env` exists but no data was overwritten, and the operator can retry
 * without redoing the connection.
 *
 * EVERY ACTION RE-CHECKS THE LOCK. A controller that trusted "the form was
 * posted" would run migrations for anyone who replayed the request after a
 * successful install, and the lock file exists precisely so that cannot happen.
 */
class InstallController extends Controller
{
    public function __construct(private readonly Installer $installer) {}

    public function index(Request $request): View|RedirectResponse
    {
        if ($this->installer->isInstalled()) {
            return $this->lockedView();
        }

        return $this->welcome($request);
    }

    /* ── step 1 ───────────────────────────────────────────────────────────── */

    public function verifyToken(Request $request): RedirectResponse
    {
        if ($this->installer->isInstalled()) {
            return redirect()->route('install.index');
        }

        $key = 'install-token:' . $request->ip();

        if (RateLimiter::tooManyAttempts($key, 10)) {
            return back()->withErrors([
                'token' => 'تلاش‌های ناموفق بیش از حد. ' . RateLimiter::availableIn($key) . ' ثانیهٔ دیگر دوباره تلاش کنید.',
            ]);
        }

        $candidate = (string) $request->input('token', '');

        if (! $this->installer->tokenMatches($candidate)) {
            RateLimiter::hit($key, 300);

            /* The message never reveals whether a token file exists, whether it
             * was read, or how close the guess was. */
            return back()->withErrors(['token' => 'توکن نصب معتبر نیست.']);
        }

        RateLimiter::clear($key);

        $request->session()->put('install.token_ok', true);
        $request->session()->regenerate();

        return redirect()->route('install.database');
    }

    /* ── step 2 ───────────────────────────────────────────────────────────── */

    public function database(Request $request): View|RedirectResponse
    {
        if ($this->installer->isInstalled()) {
            return $this->lockedView();
        }

        if (! $request->session()->get('install.token_ok')) {
            return redirect()->route('install.index');
        }

        return view('install.database', [
            'step' => 2,
            'defaults' => [
                'host' => 'localhost',
                'port' => '3306',
                'database' => '',
                'username' => '',
            ],
            'result' => $request->session()->get('install.db_result'),
        ]);
    }

    public function storeDatabase(Request $request): RedirectResponse
    {
        if ($this->installer->isInstalled()) {
            return redirect()->route('install.index');
        }

        if (! $request->session()->get('install.token_ok')) {
            return redirect()->route('install.index');
        }

        $data = $request->validate([
            'db_host' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._:-]+$/'],
            'db_port' => ['required', 'integer', 'between:1,65535'],
            'db_name' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/'],
            'db_user' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_.-]+$/'],
            'db_pass' => ['nullable', 'string', 'max:255'],
            'app_url' => ['required', 'string', 'max:255'],
        ]);

        $probe = $this->installer->testConnection(
            $data['db_host'],
            (string) $data['db_port'],
            $data['db_name'],
            $data['db_user'],
            (string) ($data['db_pass'] ?? '')
        );

        if (! $probe['ok']) {
            return back()
                ->withInput($request->except('db_pass'))
                ->withErrors(['db_host' => $probe['message']]);
        }

        /* AN EXISTING DATABASE IS REFUSED, NOT OVERWRITTEN.
         *
         * This is the check that turns "install" into "install" instead of
         * "migrate over someone's data". A cPanel user who picked the wrong
         * database from the dropdown is the normal case, not the exotic one. */
        $tables = $this->installer->databaseHasData(
            $data['db_host'],
            (string) $data['db_port'],
            $data['db_name'],
            $data['db_user'],
            (string) ($data['db_pass'] ?? '')
        );

        if ($tables !== null && $tables > 0) {
            return back()
                ->withInput($request->except('db_pass'))
                ->withErrors([
                    'db_name' => "این دیتابیس از قبل {$tables} جدول دارد. نصب روی دیتابیس موجود انجام نمی‌شود چون داده‌های شما را بازنویسی می‌کند. دیتابیس خالی جدید بسازید یا پشتیبان بگیرید و جداگانه نصب کنید.",
                ]);
        }

        try {
            $this->installer->writeEnv([
                'APP_ENV' => 'production',
                'APP_DEBUG' => 'false',
                'APP_URL' => rtrim($data['app_url'], '/'),
                'APP_KEY' => $this->installer->generateAppKey(),
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => $data['db_host'],
                'DB_PORT' => (string) $data['db_port'],
                'DB_DATABASE' => $data['db_name'],
                'DB_USERNAME' => $data['db_user'],
                'DB_PASSWORD' => (string) ($data['db_pass'] ?? ''),
            ]);
        } catch (Throwable $e) {
            return back()
                ->withInput($request->except('db_pass'))
                ->withErrors(['db_host' => $this->installer->sanitise($e->getMessage())]);
        }

        $this->installer->reloadConfig();

        $request->session()->put('install.db_ok', true);

        return redirect()->route('install.admin');
    }

    /* ── step 3 ───────────────────────────────────────────────────────────── */

    public function admin(Request $request): View|RedirectResponse
    {
        if ($this->installer->isInstalled()) {
            return $this->lockedView();
        }

        if (! $request->session()->get('install.db_ok')) {
            return redirect()->route('install.database');
        }

        return view('install.admin', ['step' => 3]);
    }

    public function finish(Request $request): View|RedirectResponse
    {
        if ($this->installer->isInstalled()) {
            return $this->lockedView();
        }

        if (! $request->session()->get('install.db_ok')) {
            return redirect()->route('install.database');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'username' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9._-]{3,32}$/'],
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ], [
            'username.regex' => 'نام کاربری: ۳ تا ۳۲ نویسه، حروف کوچک انگلیسی، رقم، نقطه، خط تیره یا زیرخط.',
            'password.min' => 'رمز عبور باید حداقل ۱۲ نویسه باشد.',
            'password.confirmed' => 'تکرار رمز عبور مطابقت ندارد.',
        ]);

        $steps = [];

        $migrate = $this->installer->migrate();

        if (! $migrate['ok']) {
            return view('install.admin', [
                'step' => 3,
                'failure' => 'اجرای Migrationها ناموفق بود.',
                'output' => $this->installer->sanitise($migrate['output']),
            ]);
        }

        $steps[] = 'Migrationها اجرا شدند.';

        $seed = $this->installer->seed();

        if (! $seed['ok']) {
            return view('install.admin', [
                'step' => 3,
                'failure' => 'ایجاد داده‌های پایه ناموفق بود.',
                'output' => $this->installer->sanitise($seed['output']),
            ]);
        }

        $steps[] = 'داده‌های پایه (نقش‌ها، مجوزها، تنظیمات) ایجاد شدند.';

        $admin = $this->installer->createSuperadmin(
            $data['username'],
            (string) $data['name'],
            (string) $data['password']
        );

        if (! $admin['ok']) {
            return view('install.admin', [
                'step' => 3,
                'failure' => $admin['message'],
            ]);
        }

        $steps[] = $admin['message'];

        $this->installer->warmCaches();
        $this->installer->lock();

        $request->session()->forget(['install.token_ok', 'install.db_ok']);

        return view('install.done', [
            'username' => $data['username'],
            'steps' => $steps,
        ]);
    }

    private function welcome(Request $request): View
    {
        $checks = $this->installer->preflight();

        return view('install.index', [
            'step' => 1,
            'checks' => $checks,
            'blocking' => array_values(array_filter($checks, fn ($c) => $c['status'] === 'FAIL')),
            'warnings' => array_values(array_filter($checks, fn ($c) => $c['status'] === 'WARN')),
            'hasToken' => $this->installer->token() !== null,
        ]);
    }

    private function lockedView(): View
    {
        return view('install.locked');
    }
}
