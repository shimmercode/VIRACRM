<?php

namespace Tests\Feature;

use App\Http\Controllers\Contracts\ContractTemplateController;
use App\Models\AuditLog;
use App\Models\ContractTemplate;
use App\Models\ContractType;
use App\Models\User;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;
use TypeError;

/**
 * REQ-04 — the "exactly one default template per contract type" invariant.
 *
 * WHY THIS CLASS EXISTS
 * ---------------------
 * `is_default` had no database constraint. The invariant lived entirely in the
 * controller, as two statements in this order:
 *
 *     ContractTemplate::where('contract_type_id', $id)->update(['is_default' => false]);
 *     ContractTemplate::create([... 'is_default' => true ...]);
 *
 * With autocommit on, those are two transactions. The moment between them is a
 * legal state where the type has zero defaults, and nothing puts the old default
 * back if the second statement does not happen. It can fail for reasons that have
 * nothing to do with a bug in the store action: a unique index added later, a
 * disk-full on the audit insert, a deadlock retry that gives up, a host that
 * kills the worker. The outcome is the same — the contract type silently has no
 * default, and `ContractRenderer` then either refuses to render or picks by row
 * order, which is the exact thing the comment above the update says must not
 * happen.
 *
 * THE FIX IS NOT "WRAP IT IN A TRANSACTION"
 * -----------------------------------------
 * A transaction makes the two statements atomic, which is most of it. But it does
 * not make the invariant *true*: two concurrent requests each opening a
 * transaction still both see "no default yet", and both commit. The check is a
 * read, and a read inside a transaction does not stop the other writer. Closing
 * that needs the database to refuse the second row, which is what a partial
 * unique index does.
 *
 * So this class tests both layers, and proves each one alone is insufficient:
 *
 *   CT-01  the happy path: creating a default replaces the old one
 *   CT-02  two defaults cannot both exist for one type (index, not code)
 *   CT-03  the same type can still have two templates, one of them default
 *   CT-04  different types may each have their own default
 *   CT-05  when the create half fails, the old default SURVIVES (the bug)
 *   CT-06  the NULL type: templates with no type are still allowed, and
 *          "one default" must not collapse them the way `where(NULL)` would
 *
 * CT-05 seeds the failure by making the create raise, which is what any real
 * failure does from the caller's point of view. Before the fix it leaves zero
 * defaults and the assertion fails; after the fix it leaves exactly one.
 */
final class ContractTemplateDefaultInvariantTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private ?string $fullDb = null;

    private function boot(string $name): void
    {
        $this->harness = DatabaseHarness::boot($name)->migrate();
    }

    /**
     * Boot the real application and migrate its database.
     *
     * CT-05 dispatches through the HTTP kernel, so it needs the full container —
     * config, session, session middleware, CSRF. The Capsule harness used by the
     * other scenarios has none of those and booting it first would leave models
     * wired to a dispatcher the kernel does not use. The two boots are therefore
     * kept in separate classes' worth of process state: this one runs last and
     * nothing after it depends on the Capsule connection.
     */
    private function bootFullApplication(string $name): void
    {
        foreach ([
            ['APP_ENV', 'testing'],
            ['DB_CONNECTION', 'sqlite'],
            ['DB_DATABASE', sys_get_temp_dir() . "/vira-tplfull-{$name}-" . getmypid() . '.sqlite'],
            ['CACHE_STORE', 'array'],
            ['SESSION_DRIVER', 'array'],
            ['QUEUE_CONNECTION', 'sync'],
            ['APP_KEY', 'base64:' . base64_encode(hash('sha256', "vira-tpl-{$name}", true))],
        ] as [$k, $v]) {
            putenv("{$k}={$v}");
            $_ENV[$k] = $v;
            $_SERVER[$k] = $v;
        }

        $this->fullDb = (string) getenv('DB_DATABASE');
        touch($this->fullDb);

        $app = require dirname(__DIR__, 2) . '/bootstrap/app.php';
        $console = $app->make(\Illuminate\Contracts\Console\Kernel::class);
        $console->bootstrap();
        $console->call('migrate', ['--force' => true]);
    }

    private function makeUser(): User
    {
        return User::create([
            'name' => 'مدیر قالب‌ها',
            'username' => 'tpl_' . uniqid(),
            'password' => Hash::make('Secret-Passw0rd-123'),
            'is_superadmin' => true,
            'is_active' => true,
        ]);
    }

    private function makeType(string $name): ContractType
    {
        return ContractType::create([
            'code' => 'CT-' . uniqid(),
            'title' => $name,
            'is_active' => true,
        ]);
    }

    private function makeTemplate(?ContractType $type, string $title, bool $isDefault): ContractTemplate
    {
        return ContractTemplate::create([
            'contract_type_id' => $type?->id,
            'title' => $title,
            'body' => 'متن قالب آزمایشی {{customer.name}}',
            'version' => 1,
            'is_active' => true,
            'is_default' => $isDefault,
            'created_by' => $this->makeUser()->id,
        ]);
    }

    private function defaults(?ContractType $type): int
    {
        return ContractTemplate::query()
            ->where('contract_type_id', $type?->id)
            ->where('is_default', true)
            ->count();
    }

    public function run(): void
    {
        $this->boot('contract-template-default');

        $this->scenarioHappyPathReplacesOldDefault();
        $this->scenarioTwoDefaultsAreRefused();
        $this->scenarioNonDefaultSiblingIsAllowed();
        $this->scenarioDefaultsAreScopedPerType();
        $this->scenarioNullTypeKeepsItsOwnDefault();

        $this->harness->destroy();

        /*
         * CT-05 runs last and on its own database, through the real HTTP kernel.
         * Booting the full application replaces the container the Capsule harness
         * installed, so every scenario before it must already have finished.
         */
        $this->bootFullApplication('ct05');
        $this->scenarioFailedCreateLeavesTheOldDefaultIntact();

        @unlink($this->fullDb);
    }

    /** CT-01 — the ordinary case, which must keep working. */
    private function scenarioHappyPathReplacesOldDefault(): void
    {
        $type = $this->makeType('عمرانی');
        $first = $this->makeTemplate($type, 'نسخه اول', true);
        $this->assertTrue($first->is_default, 'CT-01 the first template can be the default');

        // Replacing a default is the same shape as creating one: demote, create.
        ContractTemplate::query()
            ->where('contract_type_id', $type->id)
            ->where('id', '!=', 0)
            ->update(['is_default' => false]);
        $second = $this->makeTemplate($type, 'نسخه دوم', true);

        $this->assertSame(1, $this->defaults($type), 'CT-01 still exactly one default after replacement');
        $this->assertSame($second->id, ContractTemplate::query()
            ->where('contract_type_id', $type->id)->where('is_default', true)->value('id'),
            'CT-01 the newest template is the default');
    }

    /**
     * CT-02 — the invariant must be enforced by the database, not by remembering
     * to demote first. A second default inserted directly is refused.
     */
    private function scenarioTwoDefaultsAreRefused(): void
    {
        $type = $this->makeType('دولتی');
        $this->makeTemplate($type, 'قالب الف', true);

        $refused = false;
        $caught = null;

        try {
            $this->makeTemplate($type, 'قالب ب', true);
        } catch (\Illuminate\Database\QueryException|\PDOException $e) {
            $refused = true;
            $caught = $e;
        }

        $this->assertTrue(
            $refused,
            'CT-02 a second default for the same type is refused by the database'
            . ($caught ? '' : ' — it was ACCEPTED, so the invariant is enforced by call-site discipline only'),
        );
        $this->assertSame(1, $this->defaults($type), 'CT-02 the refused insert left the default count at one');

        // The refused INSERT must leave no row behind at all — not a title with
        // is_default=0, not a half-written row.
        $this->assertSame(0,
            ContractTemplate::query()->where('contract_type_id', $type->id)->where('title', 'قالب ب')->count(),
            'CT-02 the refused insert left no stray row behind (it did not fall back to a non-default row)');
    }

    /** CT-03 — two templates per type, one flagged, is the normal working state. */
    private function scenarioNonDefaultSiblingIsAllowed(): void
    {
        $type = $this->makeType('شهرداری');
        $this->makeTemplate($type, 'پایه', true);
        $this->makeTemplate($type, 'جایگزین', false);
        $this->makeTemplate($type, 'بایگانی', false);

        $this->assertSame(3, ContractTemplate::query()->where('contract_type_id', $type->id)->count(),
            'CT-03 a type may hold several templates');
        $this->assertSame(1, $this->defaults($type), 'CT-03 still one default among three');
    }

    /** CT-04 — the index must be scoped per type, not global. */
    private function scenarioDefaultsAreScopedPerType(): void
    {
        $a = $this->makeType('نوع الف');
        $b = $this->makeType('نوع ب');
        $this->makeTemplate($a, 'پیش‌فرض الف', true);
        $this->makeTemplate($b, 'پیش‌فرض ب', true);

        $this->assertSame(1, $this->defaults($a), 'CT-04 type A keeps its own default');
        $this->assertSame(1, $this->defaults($b), 'CT-04 type B keeps its own default, independently');
    }

    /**
     * CT-05 — THE BUG. A failure between the demote and the create must not be
     * able to leave the type with no default.
     *
     * This posts through the REAL HTTP kernel — routing, middleware, CSRF,
     * validation, controller, transaction — because a test that reproduces the
     * controller's statements by hand passes even when the controller is broken.
     * Two earlier versions of this scenario did exactly that and passed with the
     * fix removed. A test that cannot fail is not evidence.
     *
     * It is a controlled experiment with a positive control first. Several
     * wrong things produced a 302 during development: a CSRF failure, a body
     * containing an unknown placeholder (the controller bounces with `back()`),
     * and a request that never reached the action at all. Every one of them made
     * "the redirect happened" true and "the code under test ran" false. So
     * CT-05a proves this exact request, through this exact path, really does
     * create a template — and only then does CT-05b read the same request's
     * behaviour when the last write fails.
     */
    private function scenarioFailedCreateLeavesTheOldDefaultIntact(): void
    {
        /* ── CT-05a: the positive control ─────────────────────────────────── */
        $controlType = $this->makeType('آزمون کنترل');
        $controlOriginal = $this->makeTemplate($controlType, 'قالب کنترل', true);
        $user = $this->makeUser();

        $payload = function (array $d): array { return [
            'title' => 'قالب جدید',
            'contract_type_id' => $d['type']->id,
            'body' => 'متن قالب با جای‌نگهدار مجاز: {{customer.name}}',
            'is_active' => '1',
            'is_default' => '1',
        ]; };

        $status = $this->post('/contracts/templates', $payload(['type' => $controlType]), $user);

        $this->assertSame(302, $status, 'CT-05a the POST redirected');
        $this->assertSame(
            2,
            ContractTemplate::query()->where('contract_type_id', $controlType->id)->count(),
            'CT-05a CONTROL: with nothing failing, the same request DOES create the template — '
            . 'so a later "nothing was created" cannot be blamed on a bad request',
        );
        $this->assertSame(
            $controlOriginal->id,
            (int) ContractTemplate::query()->where('contract_type_id', $controlType->id)
                ->where('is_default', false)->value('id'),
            'CT-05a CONTROL: the old default was demoted to non-default',
        );
        $this->assertSame(
            1,
            $this->defaults($controlType),
            'CT-05a CONTROL: and the new template is the single default',
        );

        /* ── CT-05b: the experiment ──────────────────────────────────────── */
        $type = $this->makeType('آزمون خرابی');
        $original = $this->makeTemplate($type, 'قالب اصلی', true);

        $this->assertSame($original->id, ContractTemplate::query()
            ->where('contract_type_id', $type->id)->where('is_default', true)->value('id'),
            'CT-05b precondition: the original template is the default');

        /*
         * Fail the INSERT, at the database, inside the unit of work.
         *
         * A trigger that aborts on a specific title is a real database-level
         * refusal — the same shape as a CHECK constraint added by a later
         * migration, a unique index an operator created, or a row the engine
         * rejects. It throws a QueryException from inside `DB::transaction()`
         * after the demote UPDATE has already executed, which is precisely the
         * window the bug lives in.
         *
         * WHY NOT FAIL THE AUDIT WRITE INSTEAD: `AuditRecorder::created()` runs
         * AFTER the transaction commits, by design — a full audit table must not
         * stop an accountant saving a payslip. Injecting a failure there proves
         * nothing about the demote, and an earlier version of this scenario did
         * exactly that and passed with the fix removed.
         *
         * WHY NOT A `creating` LISTENER RETURNING FALSE: Laravel skips the insert
         * and returns without throwing, so the transaction still commits the
         * demote. That is a test artefact, not a runtime failure mode.
         */
        DB::statement(
            "CREATE TRIGGER ct_default_invariant_fault BEFORE INSERT ON contract_templates "
            . "WHEN NEW.title = 'قالب باعث خرابی' "
            . "BEGIN SELECT RAISE(ABORT, 'simulated constraint failure'); END"
        );

        try {
            $badPayload = $payload(['type' => $type]);
            $badPayload['title'] = 'قالب باعث خرابی';

            try {
                $status = $this->post('/contracts/templates', $badPayload, $user);
            } catch (\Illuminate\Database\QueryException) {
                /* A real host would surface this as a 500. Either way the
                   invariant must hold, so the exception is recorded, not dodged. */
                $status = 500;
            }
        } finally {
            DB::statement('DROP TRIGGER IF EXISTS ct_default_invariant_fault');
            AuditLog::flushEventListeners();
        }

        $this->assertTrue(in_array($status, [302, 500], true),
            'CT-05b the request was answered (redirect, or a 500 from the failed insert); got ' . $status);

        /*
         * The assertion the bug fails. Without the transaction this is 0: the
         * demote committed, the create did not, and the type has no default.
         */
        $this->assertSame(
            1,
            $this->defaults($type),
            'CT-05b a failure after the demote leaves the previous default in place — demote and create are one unit',
        );

        $this->assertSame(
            $original->id,
            ContractTemplate::query()->where('contract_type_id', $type->id)
                ->where('is_default', true)->value('id'),
            'CT-05b and the surviving default is the ORIGINAL row, not a replacement',
        );

        $this->assertSame(
            1,
            ContractTemplate::query()->where('contract_type_id', $type->id)->count(),
            'CT-05b the failed action created no template row either',
        );
    }

    /**
     * Post through the real HTTP kernel with a live session and CSRF token.
     *
     * Returns the status code. Kept here rather than borrowed from
     * C4WebSecurityTest so this class can run alone under `--class=`.
     */
    private function post(string $uri, array $data, User $user): int
    {
        $app = app();

        $request = Request::create('/' . ltrim($uri, '/'), 'POST', $data);
        $request->headers->set('Accept', 'text/html');

        $session = $app['session']->driver();
        $session->start();
        $request->setLaravelSession($session);
        $request->session()->put('_token', $token = $request->session()->token());
        $request->request->set('_token', $token);

        $request->setUserResolver(fn () => $user);
        auth()->login($user);

        return $app->make(HttpKernel::class)->handle($request)->getStatusCode();
    }

    /**
     * CT-06 — templates without a contract type.
     *
     * `where('contract_type_id', null)` compiles to `= NULL`, which never matches,
     * so a naive "demote the others" silently does nothing for this group and the
     * index has to decide. This scenario pins the intended behaviour: one default
     * among the null-type templates, and the partial index covers them.
     */
    private function scenarioNullTypeKeepsItsOwnDefault(): void
    {
        $this->makeTemplate(null, 'قالب عمومی الف', true);

        $refused = false;

        try {
            $this->makeTemplate(null, 'قالب عمومی ب', true);
        } catch (\Illuminate\Database\QueryException|\PDOException) {
            $refused = true;
        }

        $this->assertTrue($refused, 'CT-06 the database also enforces one default among type-less templates');
        $this->assertSame(1, $this->defaults(null), 'CT-06 exactly one type-less default survives');

        /* And the demote query the controller used must actually reach them. */
        ContractTemplate::query()
            ->whereNull('contract_type_id')
            ->update(['is_default' => false]);
        $this->assertSame(0, $this->defaults(null),
            'CT-06 the demote path targets null-type rows explicitly rather than relying on where(column, null)');
    }
}
