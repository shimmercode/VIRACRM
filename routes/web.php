<?php

use App\Http\Controllers\Audit\AuditLogController;
use App\Http\Controllers\Reports\ContractReportController;
use App\Http\Controllers\Reports\ExpertWorkloadController;
use App\Http\Controllers\Reports\ReportExportController;
use App\Http\Controllers\Reports\WorkItemReportController;
use App\Http\Controllers\Settings\AccessRequirementController;
use App\Http\Controllers\Settings\ContractTypeController;
use App\Http\Controllers\Settings\PayrollRuleController;
use App\Http\Controllers\Settings\ProjectTypeController;
use App\Http\Controllers\Settings\RoleController;
use App\Http\Controllers\Settings\SeoPackageController;
use App\Http\Controllers\Settings\SettingController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Contracts\ContractController;
use App\Http\Controllers\Contracts\ContractTemplateController;
use App\Http\Controllers\Credentials\CredentialController;
use App\Http\Controllers\Files\AttachmentController;
use App\Http\Controllers\Files\FileWorkspaceController;
use App\Http\Controllers\Customers\CustomerController;
use App\Http\Controllers\Accounting\AccountingController;
use App\Http\Controllers\Invoices\InvoiceController;
use App\Http\Controllers\Hr\EmployeeController;
use App\Http\Controllers\Hr\PayrollController;
use App\Http\Controllers\Notes\NoteController;
use App\Http\Controllers\Organization\DepartmentController;
use App\Http\Controllers\WorkItems\WorkItemController;
use App\Http\Controllers\Documents\ExportController;
use App\Http\Controllers\Projects\AssignmentController;
use App\Http\Controllers\Projects\KeywordController;
use App\Http\Controllers\Projects\ProjectController;
use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| VIRA CRM — routes
|--------------------------------------------------------------------------
|
| Every authenticated route declares the permission it needs. The check runs
| in middleware on the server, so typing a URL directly is refused exactly the
| same way as clicking a hidden link. Hiding the link is a usability decision,
| never a security one (REQ-10.03).
|
*/

// ── Installer ──────────────────────────────────────────────────────────────
/*
 * Deliberately OUTSIDE the `guest` and `auth` groups: on a fresh upload there is
 * no database, so the session driver (database) cannot start and `guest` would
 * fail before the installer ever ran. CSRF still applies — it is part of the
 * `web` group these routes sit in by default.
 *
 * These routes refuse to do anything once storage/installer.lock exists, and
 * every POST re-checks that lock. See App\Services\Install\Installer.
 */
Route::prefix('install')->name('install.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Install\InstallController::class, 'index'])->name('index');
    Route::post('/token', [\App\Http\Controllers\Install\InstallController::class, 'verifyToken'])
        ->middleware('throttle:10,1')->name('token');
    Route::get('/database', [\App\Http\Controllers\Install\InstallController::class, 'database'])->name('database');
    Route::post('/database', [\App\Http\Controllers\Install\InstallController::class, 'storeDatabase'])
        ->middleware('throttle:10,1')->name('database.store');
    Route::get('/admin', [\App\Http\Controllers\Install\InstallController::class, 'admin'])->name('admin');
    Route::post('/finish', [\App\Http\Controllers\Install\InstallController::class, 'finish'])
        ->middleware('throttle:5,1')->name('finish');
});

// ── Guest ──────────────────────────────────────────────────────────────────
Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('login.store');
});

// ── Authenticated ──────────────────────────────────────────────────────────
Route::middleware(['auth'])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    // Password change must stay reachable even when `must_change_password` is
    // set, otherwise the user is trapped in a redirect loop.
    Route::get('/password', [PasswordController::class, 'edit'])->name('password.change');
    Route::put('/password', [PasswordController::class, 'update'])->name('password.update');

    // Everything below additionally requires a settled password.
    Route::middleware(['password.settled'])->group(function () {
        // The dashboard is the landing page for every signed-in user; the
        // individual counts inside it are permission-gated per area (§2).
        Route::get('/', DashboardController::class)->name('dashboard');

        /*
         * ── Audit trail (§10) ──────────────────────────────────────────
         *
         * ONE route, and it reads. There is deliberately no POST, PUT, PATCH or
         * DELETE here: an audit log an administrator can amend is not evidence.
         * The absence is enforced by AuditLogPageTest, which asserts those verbs
         * are refused, so a later "quick fix" that adds one fails a test.
         *
         * `audit.view` is granted to no seeded role, which means in practice
         * only a superadmin reaches this page — the log names who did what, so
         * the people who appear in it must not be the ones reading it.
         */
        Route::get('/audit', [AuditLogController::class, 'index'])
            ->middleware('permission:audit.view')->name('audit.index');

        /*
         * §15 — configurable settings.
         *
         * View and manage are separate permissions: reading a threshold and
         * moving it are different powers. The update route is POST, not PUT, so
         * the whole form is one submission and the CSRF token covers every
         * field at once.
         *
         * There is deliberately no store or destroy here. The set of settings is
         * defined by the seeder, not by the user: an endpoint that accepts
         * arbitrary keys is how a typo becomes a permanent orphan row.
         */
        Route::get('/settings', [SettingController::class, 'index'])
            ->middleware('permission:settings.view')->name('settings.index');
        Route::post('/settings', [SettingController::class, 'update'])
            ->middleware('permission:settings.manage')->name('settings.update');

        /*
         * §15 / REQ-15.01 — SEO service packages.
         *
         * These live outside the key/value settings screen on purpose: that
         * screen is deliberately fixed-set with no store or destroy, and a
         * package is a row in a table, not a setting. The table was read by the
         * project form's dropdown and by nothing else, so the keyword ceiling a
         * package imposes could not be changed by anyone.
         */
        Route::prefix('settings/seo-packages')->name('settings.seo-packages.')->group(function () {
            Route::get('/', [SeoPackageController::class, 'index'])
                ->middleware('permission:settings.view')->name('index');
            Route::get('/create', [SeoPackageController::class, 'create'])
                ->middleware('permission:settings.manage')->name('create');
            Route::post('/', [SeoPackageController::class, 'store'])
                ->middleware('permission:settings.manage')->name('store');
            Route::get('/{seoPackage}/edit', [SeoPackageController::class, 'edit'])
                ->middleware('permission:settings.manage')->name('edit');
            Route::put('/{seoPackage}', [SeoPackageController::class, 'update'])
                ->middleware('permission:settings.manage')->name('update');
            Route::delete('/{seoPackage}', [SeoPackageController::class, 'destroy'])
                ->middleware('permission:settings.manage')->name('destroy');
        });

        /*
         * §15 / REQ-15.01 — «تعریف انواع قرارداد».
         *
         * `contract_types` was seeded and read by ContractController and
         * ContractTemplateController, so the list was already doing real work;
         * what never existed was a way to change it. A type in use is retired
         * rather than deleted: the FK is ON DELETE SET NULL, so a delete would
         * wipe the type off every contract written on it.
         */
        Route::prefix('settings/contract-types')->name('settings.contract-types.')->group(function () {
            Route::get('/', [ContractTypeController::class, 'index'])
                ->middleware('permission:settings.view')->name('index');
            Route::get('/create', [ContractTypeController::class, 'create'])
                ->middleware('permission:settings.manage')->name('create');
            Route::post('/', [ContractTypeController::class, 'store'])
                ->middleware('permission:settings.manage')->name('store');
            Route::get('/{contractType}/edit', [ContractTypeController::class, 'edit'])
                ->middleware('permission:settings.manage')->name('edit');
            Route::put('/{contractType}', [ContractTypeController::class, 'update'])
                ->middleware('permission:settings.manage')->name('update');
            Route::delete('/{contractType}', [ContractTypeController::class, 'destroy'])
                ->middleware('permission:settings.manage')->name('destroy');
        });

        /*
         * §15 / REQ-15.01 — «تعریف انواع پروژه».
         *
         * `project_types` was seeded and read by nothing; the form and the
         * validator both used the Project::TYPES constant, so the table was an
         * uneditable copy of a constant. ProjectType::options() now feeds both.
         */
        Route::prefix('settings/project-types')->name('settings.project-types.')->group(function () {
            Route::get('/', [ProjectTypeController::class, 'index'])
                ->middleware('permission:settings.view')->name('index');
            Route::get('/create', [ProjectTypeController::class, 'create'])
                ->middleware('permission:settings.manage')->name('create');
            Route::post('/', [ProjectTypeController::class, 'store'])
                ->middleware('permission:settings.manage')->name('store');
            Route::get('/{projectType}/edit', [ProjectTypeController::class, 'edit'])
                ->middleware('permission:settings.manage')->name('edit');
            Route::put('/{projectType}', [ProjectTypeController::class, 'update'])
                ->middleware('permission:settings.manage')->name('update');
            Route::delete('/{projectType}', [ProjectTypeController::class, 'destroy'])
                ->middleware('permission:settings.manage')->name('destroy');
        });

        /*
         * §15 / REQ-15.01 — «فهرست دسترسی‌های الزامی», which is also §6's
         * finalisation gate in editable form: FinalizationGate::blockingFor()
         * reads credential_requirements on every gated save.
         */
        Route::prefix('settings/access-requirements')->name('settings.access-requirements.')->group(function () {
            Route::get('/', [AccessRequirementController::class, 'index'])
                ->middleware('permission:settings.view')->name('index');
            Route::get('/create', [AccessRequirementController::class, 'create'])
                ->middleware('permission:settings.manage')->name('create');
            Route::post('/', [AccessRequirementController::class, 'store'])
                ->middleware('permission:settings.manage')->name('store');
            Route::get('/{accessRequirement}/edit', [AccessRequirementController::class, 'edit'])
                ->middleware('permission:settings.manage')->name('edit');
            Route::put('/{accessRequirement}', [AccessRequirementController::class, 'update'])
                ->middleware('permission:settings.manage')->name('update');
            Route::delete('/{accessRequirement}', [AccessRequirementController::class, 'destroy'])
                ->middleware('permission:settings.manage')->name('destroy');
        });

        /*
         * §15 / REQ-15.01 — «نحوه محاسبه حقوق». The screen records and approves
         * a rule; it does not create a formula. Client decision OD-16 fixes the
         * method at salary plus manual lines, and PayrollRule::METHODS holds
         * exactly that one entry.
         */
        Route::prefix('settings/payroll-rules')->name('settings.payroll-rules.')->group(function () {
            Route::get('/', [PayrollRuleController::class, 'index'])
                ->middleware('permission:settings.view')->name('index');
            Route::get('/create', [PayrollRuleController::class, 'create'])
                ->middleware('permission:settings.manage')->name('create');
            Route::post('/', [PayrollRuleController::class, 'store'])
                ->middleware('permission:settings.manage')->name('store');
            Route::get('/{payrollRule}/edit', [PayrollRuleController::class, 'edit'])
                ->middleware('permission:settings.manage')->name('edit');
            Route::put('/{payrollRule}', [PayrollRuleController::class, 'update'])
                ->middleware('permission:settings.manage')->name('update');
            Route::delete('/{payrollRule}', [PayrollRuleController::class, 'destroy'])
                ->middleware('permission:settings.manage')->name('destroy');
        });

        /*
         * §15 / REQ-15.01 — «نقش‌ها و مجوزهای کاربران».
         *
         * Behind `users.manage`, which no seeded role holds, so only a
         * superadmin can reach it. RoleRequest additionally refuses to hand out
         * a permission the actor does not hold, so widening access to this
         * screen later cannot become a way to widen one's own access.
         */
        Route::prefix('settings/roles')->name('settings.roles.')->group(function () {
            Route::get('/', [RoleController::class, 'index'])
                ->middleware('permission:users.manage')->name('index');
            Route::get('/create', [RoleController::class, 'create'])
                ->middleware('permission:users.manage')->name('create');
            Route::post('/', [RoleController::class, 'store'])
                ->middleware('permission:users.manage')->name('store');
            Route::get('/{role}/edit', [RoleController::class, 'edit'])
                ->middleware('permission:users.manage')->name('edit');
            Route::put('/{role}', [RoleController::class, 'update'])
                ->middleware('permission:users.manage')->name('update');
            Route::delete('/{role}', [RoleController::class, 'destroy'])
                ->middleware('permission:users.manage')->name('destroy');
        });

        /*
         * ── Reports (§9) ───────────────────────────────────────────────
         *
         * `reports.view` has been in the permission catalogue and granted to
         * seeded roles since the first release, with no route behind it — the
         * same gap `settings.view` had. §9-6 asks for the number of projects
         * each expert carries together with what payroll needs from it.
         *
         * The counts sit behind `reports.view`. The per-project amounts are
         * payroll inputs, so the controller reveals them only to a user who
         * also holds `projects.view_financials`.
         */
        Route::prefix('reports')->name('reports.')->group(function () {
            Route::get('/expert-workload', ExpertWorkloadController::class)
                ->middleware('permission:reports.view')->name('expert-workload');

            /*
             * §9-4 — active, finished and near-expiry contracts. The contracts
             * index filters by status; this classifies every contract into one
             * mutually exclusive bucket and reconciles the sum against the
             * total, so the figures can be checked rather than believed.
             */
            Route::get('/contracts', [ContractReportController::class, 'index'])
                ->middleware('permission:reports.view')->name('contracts');

            /*
             * §9-4 — «مشاهده فهرست فاکتورها و گزارش‌های موعددار، انجام‌شده و
             * عقب‌افتاده». Reads work_items, the same rows the operational
             * screens write; no new entity is introduced.
             */
            Route::get('/work-items', [WorkItemReportController::class, 'index'])
                ->middleware('permission:reports.view')->name('work-items');

            /*
             * §9 / REQ-09.06 — «خروجی Excel تکمیلی … نه جایگزین خروجی‌های
             * الزامی». Each export reads the same query as the screen of the
             * same name, so the paper total and the screen total cannot
             * disagree. GET, because it is a read: a link is enough, and a POST
             * would make "download this again" awkward without buying anything.
             *
             * The amount columns are gated separately inside the controller by
             * `projects.view_financials`: an export is the easiest way to walk
             * a number out of a system that would not show it on screen.
             */
            Route::get('/work-items/export', [ReportExportController::class, 'workItems'])
                ->middleware('permission:reports.view')->name('work-items.export');
            Route::get('/contracts/export', [ReportExportController::class, 'contracts'])
                ->middleware('permission:reports.view')->name('contracts.export');
            Route::get('/projects/export', [ReportExportController::class, 'projects'])
                ->middleware('permission:reports.view')->name('projects.export');
        });

        // ── Customers (§3) ─────────────────────────────────────────────
        Route::prefix('customers')->name('customers.')->group(function () {
            Route::get('/', [CustomerController::class, 'index'])
                ->middleware('permission:customers.view')->name('index');
            Route::get('/create', [CustomerController::class, 'create'])
                ->middleware('permission:customers.create')->name('create');
            Route::post('/', [CustomerController::class, 'store'])
                ->middleware('permission:customers.create')->name('store');
            Route::get('/{customer}', [CustomerController::class, 'show'])
                ->middleware('permission:customers.view')->name('show');
            Route::get('/{customer}/edit', [CustomerController::class, 'edit'])
                ->middleware('permission:customers.update')->name('edit');
            Route::put('/{customer}', [CustomerController::class, 'update'])
                ->middleware('permission:customers.update')->name('update');
            Route::delete('/{customer}', [CustomerController::class, 'destroy'])
                ->middleware('permission:customers.delete')->name('destroy');
        });

        // ── Contracts (§4) ─────────────────────────────────────────────
        Route::prefix('contracts')->name('contracts.')->group(function () {
            Route::get('/', [ContractController::class, 'index'])
                ->middleware('permission:contracts.view')->name('index');
            Route::get('/create', [ContractController::class, 'create'])
                ->middleware('permission:contracts.create')->name('create');
            Route::post('/', [ContractController::class, 'store'])
                ->middleware('permission:contracts.create')->name('store');
            /*
             * TEMPLATES MUST BE REGISTERED BEFORE THE `{contract}` WILDCARD.
             *
             * Laravel matches routes in registration order. With `/{contract}`
             * first, `GET /contracts/templates` binds "templates" as a contract
             * id and returns 404 — the page exists, the link is in the sidebar,
             * and it never loads. This is the classic ordering trap and it is
             * noted here because the correct order looks arbitrary otherwise.
             */
            // REQ-04.04 — templates. Senior to the contract itself: a template is
            // the wording every future contract inherits.
            Route::get('/templates', [ContractTemplateController::class, 'index'])
                ->middleware('permission:contracts.finalize')->name('templates.index');
            Route::get('/templates/create', [ContractTemplateController::class, 'create'])
                ->middleware('permission:contracts.finalize')->name('templates.create');
            Route::post('/templates', [ContractTemplateController::class, 'store'])
                ->middleware('permission:contracts.finalize')->name('templates.store');
            Route::get('/templates/{template}/edit', [ContractTemplateController::class, 'edit'])
                ->middleware('permission:contracts.finalize')->name('templates.edit');
            Route::put('/templates/{template}', [ContractTemplateController::class, 'update'])
                ->middleware('permission:contracts.finalize')->name('templates.update');
            Route::delete('/templates/{template}', [ContractTemplateController::class, 'destroy'])
                ->middleware('permission:contracts.finalize')->name('templates.destroy');

            // REQ-09.05 / T-PDF-01 — the printable contract. Declared before
            // `GET /{contract}` for the same reason /templates is: a static
            // segment registered after a wildcard is swallowed by it, so
            // /contracts/12/pdf would look up id "pdf".
            //
            // `contracts.view` is enough to read the document, but the amount is
            // rendered inside it, so the financial permission is required too.
            Route::get('/{contract}/pdf', [ExportController::class, 'contract'])
                ->middleware('permission:contracts.view')
                ->middleware('permission:contracts.view_financials')
                ->name('pdf');

            /*
             * The password for THAT contract — policy §4.2.
             *
             * Bound to `{contract}`, so the derivation subject is the contract's
             * own id, the same one ContractPdf uses. The project-scoped route
             * this replaces could only ever derive from a project id and so
             * showed a password that opened nothing.
             */
            Route::post('/{contract}/pdf/password', [ExportController::class, 'contractPassword'])
                ->middleware('permission:contracts.view')
                ->middleware('permission:contracts.view_financials')
                ->name('pdf.password');

            Route::get('/{contract}', [ContractController::class, 'show'])
                ->middleware('permission:contracts.view')->name('show');
            Route::get('/{contract}/edit', [ContractController::class, 'edit'])
                ->middleware('permission:contracts.update')->name('edit');
            Route::put('/{contract}', [ContractController::class, 'update'])
                ->middleware('permission:contracts.update')->name('update');
            Route::delete('/{contract}', [ContractController::class, 'destroy'])
                ->middleware('permission:contracts.delete')->name('destroy');

            // REQ-04.05 — finalising renders the template, assigns the permanent
            // number and snapshots the contract. Its own permission: an account
            // manager may prepare a contract, but committing it to the client is
            // a different act.
            Route::post('/{contract}/finalize', [ContractController::class, 'finalize'])
                ->middleware('permission:contracts.finalize')->name('finalize');
            Route::post('/{contract}/renew', [ContractController::class, 'renew'])
                ->middleware('permission:contracts.finalize')->name('renew');

            /*
             * §4 «نسخهٔ اسکن‌شدهٔ قرارداد امضاشده» — the signed scan.
             *
             * `{file}` is a ContractFile id, and the controller asserts it
             * belongs to `{contract}` before doing anything. Without that check
             * the pair of ids would let a user read any file by walking ids.
             */
            Route::post('/{contract}/files', [AttachmentController::class, 'storeContractFile'])
                ->middleware('permission:files.upload')->name('files.store');
            Route::get('/{contract}/files/{file}', [AttachmentController::class, 'downloadContractFile'])
                ->middleware('permission:files.download')->name('files.download');
            Route::delete('/{contract}/files/{file}', [AttachmentController::class, 'destroyContractFile'])
                ->middleware('permission:files.delete')->name('files.destroy');
        });

        // ── File workspace (§16) ──────────────────────────────────────
        /*
         * REQ-16.02/16.04/16.05 — the explorer, its versions and its locks.
         *
         * Every one of these also checks a per-node capability inside the
         * controller. The `permission:` middleware below is the module-level
         * gate: "may this user touch the files area at all". The node-level
         * check is what decides whether this particular folder or file is
         * theirs to act on, and it cannot be expressed as a route rule because
         * it depends on a row.
         */
        /* The sidebar target: no id in the URL, resolved per user. Declared BEFORE
         * the `{workspace}` group so `workspace` is not read as a workspace id. */
        Route::get('workspace', [FileWorkspaceController::class, 'landing'])
            ->middleware('permission:files.download')->name('workspace.landing');

        Route::prefix('workspace/{workspace}')->name('workspace.')->group(function () {
            Route::get('/', [FileWorkspaceController::class, 'index'])
                ->middleware('permission:files.download')->name('index');

            /*
             * THROTTLED, BECAUSE AN UPLOAD IS THE MOST EXPENSIVE THING A USER CAN
             * ASK FOR. REQ-16.08 names Rate Limit in the same breath as size and
             * MIME validation, and until now an authenticated account could POST
             * files as fast as the disk accepted them.
             *
             * 60 per minute, not 10: dragging a folder of twenty documents into
             * the explorer is ordinary work, and a limit that fires on normal use
             * gets raised by whoever hits it first. 60 still turns a scripted
             * flood into an hour-long crawl.
             */
            Route::post('/files', [FileWorkspaceController::class, 'store'])
                ->middleware(['permission:files.upload', 'throttle:60,1'])->name('store');

            Route::prefix('files/{file:uuid}')->name('files.')->group(function () {
                Route::get('/download', [FileWorkspaceController::class, 'download'])
                    ->middleware('permission:files.download')->name('download');

                Route::get('/versions/{versionNo}/download', [FileWorkspaceController::class, 'downloadVersion'])
                    ->whereNumber('versionNo')
                    ->middleware('permission:files.download')->name('version.download');

                Route::post('/versions/{versionNo}/restore', [FileWorkspaceController::class, 'restoreVersion'])
                    ->whereNumber('versionNo')
                    ->middleware(['permission:files.upload', 'throttle:60,1'])->name('version.restore');

                Route::post('/versions', [FileWorkspaceController::class, 'addVersion'])
                    ->middleware(['permission:files.upload', 'throttle:60,1'])->name('version.store');

                /* Drag-and-drop lands here. */
                Route::patch('/move', [FileWorkspaceController::class, 'move'])
                    ->middleware('permission:files.manage')->name('move');

                Route::patch('/rename', [FileWorkspaceController::class, 'rename'])
                    ->middleware('permission:files.manage')->name('rename');

                Route::delete('/', [FileWorkspaceController::class, 'destroy'])
                    ->middleware('permission:files.delete')->name('destroy');

                Route::post('/lock', [FileWorkspaceController::class, 'lock'])
                    ->middleware('permission:files.manage')->name('lock');

                Route::delete('/lock', [FileWorkspaceController::class, 'unlock'])
                    ->middleware('permission:files.manage')->name('unlock');
            });

            /* Folder drag-and-drop. Cycle refusal lives in the service. */
            Route::patch('/folders/{folder}/move', [FileWorkspaceController::class, 'moveFolder'])
                ->middleware('permission:files.manage')->name('folders.move');

            Route::post('/trash/{uuid}/restore', [FileWorkspaceController::class, 'undelete'])
                ->middleware('permission:files.restore')->name('undelete');
        });

        // ── Projects (§5) ──────────────────────────────────────────────
        Route::prefix('projects')->name('projects.')->group(function () {
            Route::get('/', [ProjectController::class, 'index'])
                ->middleware('permission:projects.view')->name('index');
            Route::get('/create', [ProjectController::class, 'create'])
                ->middleware('permission:projects.create')->name('create');
            Route::post('/', [ProjectController::class, 'store'])
                ->middleware('permission:projects.create')->name('store');
            // REQ-06.06 / T-PDF-08 — the PUBLIC project document. Declared
            // before `GET /{project}` so "pdf" is not read as a project id.
            Route::get('/{project}/pdf', [ExportController::class, 'project'])
                ->middleware('permission:projects.view')->name('pdf');

            Route::get('/{project}', [ProjectController::class, 'show'])
                ->middleware('permission:projects.view')->name('show');
            Route::get('/{project}/edit', [ProjectController::class, 'edit'])
                ->middleware('permission:projects.update')->name('edit');
            Route::put('/{project}', [ProjectController::class, 'update'])
                ->middleware('permission:projects.update')->name('update');
            Route::delete('/{project}', [ProjectController::class, 'destroy'])
                ->middleware('permission:projects.delete')->name('destroy');

            /*
             * ── Project assignments (§5-3, REQ-05.05) ──────────────────
             * «اتصال پروژه به کارشناس». Gated by `projects.update`, not by a
             * new permission area: naming who works on a project is an edit of
             * that project. Without this group the table behind
             * /reports/expert-workload could only be filled by a seeder, so the
             * report described a state the product could never reach.
             *
             * No index route: assignments are read on the project page, which is
             * already gated by `projects.view`.
             */
            /*
             * ── Project keywords (§5-1, REQ-05.03) ─────────────────────
             * «فهرست کلمات کلیدی هدف و تعداد کلمات». The count on the project
             * page was already computed from rows; nothing could create one, so
             * it was permanently zero. Gated by `projects.update` for the same
             * reason as assignments.
             */
            Route::prefix('{project}/keywords')->name('keywords.')->group(function () {
                Route::post('/', [KeywordController::class, 'store'])
                    ->middleware('permission:projects.update')->name('store');
                Route::put('/{keyword}', [KeywordController::class, 'update'])
                    ->middleware('permission:projects.update')->name('update');
                Route::delete('/{keyword}', [KeywordController::class, 'destroy'])
                    ->middleware('permission:projects.update')->name('destroy');
            });

            Route::prefix('{project}/assignments')->name('assignments.')->group(function () {
                Route::post('/', [AssignmentController::class, 'store'])
                    ->middleware('permission:projects.update')->name('store');
                Route::put('/{assignment}', [AssignmentController::class, 'update'])
                    ->middleware('permission:projects.update')->name('update');
                Route::delete('/{assignment}', [AssignmentController::class, 'destroy'])
                    ->middleware('permission:projects.update')->name('destroy');
            });
        });

        // ── فاکتورها (OD-41 §19.6) ────────────────────────────────────
        Route::prefix('invoices')->name('invoices.')->group(function () {
            Route::get('/', [InvoiceController::class, 'index'])
                ->middleware('permission:invoices.view')->name('index');
            Route::get('/create', [InvoiceController::class, 'create'])
                ->middleware('permission:invoices.create')->name('create');
            Route::post('/', [InvoiceController::class, 'store'])
                ->middleware('permission:invoices.create')->name('store');
            Route::get('/{invoice}', [InvoiceController::class, 'show'])
                ->middleware('permission:invoices.view')->name('show');
            Route::post('/{invoice}/issue', [InvoiceController::class, 'issue'])
                ->middleware('permission:invoices.issue')->name('issue');
            Route::post('/{invoice}/payments', [InvoiceController::class, 'recordPayment'])
                ->middleware('permission:invoices.record_payment')->name('payments.store');
        });

        // ── حسابداری (OD-41) ──────────────────────────────────────────
        // Every financial route is sensitive. `accounting.view` gates reading,
        // `post` writing, and close/reopen separately (§19.2).
        Route::prefix('accounting')->name('accounting.')->group(function () {
            Route::get('/chart', [AccountingController::class, 'chart'])
                ->middleware('permission:accounting.view')->name('chart');
            Route::get('/trial-balance', [AccountingController::class, 'trialBalance'])
                ->middleware('permission:accounting.view')->name('trial-balance');
            Route::get('/profit-loss', [AccountingController::class, 'profitLoss'])
                ->middleware('permission:accounting.view')->name('profit-loss');
            Route::get('/balance-sheet', [AccountingController::class, 'balanceSheet'])
                ->middleware('permission:accounting.view')->name('balance-sheet');
            Route::get('/journal', [AccountingController::class, 'journal'])
                ->middleware('permission:accounting.view')->name('journal');
            Route::get('/journal/{entry}', [AccountingController::class, 'journalShow'])
                ->middleware('permission:accounting.view')->name('journal.show');
            Route::get('/payments', [AccountingController::class, 'payments'])
                ->middleware('permission:accounting.view')->name('payments');

            Route::get('/periods', [AccountingController::class, 'periods'])
                ->middleware('permission:accounting.view')->name('periods');
            Route::post('/periods/{period}/close', [AccountingController::class, 'closePeriod'])
                ->middleware('permission:accounting.close')->name('periods.close');
            Route::post('/periods/{period}/reopen', [AccountingController::class, 'reopenPeriod'])
                ->middleware('permission:accounting.reopen')->name('periods.reopen');

            Route::post('/invoices/{invoice}/void', [AccountingController::class, 'voidInvoice'])
                ->middleware('permission:invoices.void')->name('invoices.void');
        });

        // ── ساختار سازمانی (§17 / §19.3) ─────────────────────────────
        // One screen for departments and their cost centres. Editing the
        // structure is an administrative act, deliberately NOT implied by
        // `accounting.post`: an accountant posts against the dimensions, a
        // manager restructures them.
        Route::prefix('organization')->name('organization.')->group(function () {
            Route::get('/', [DepartmentController::class, 'index'])
                ->middleware('permission:departments.view')->name('index');
            Route::post('/departments', [DepartmentController::class, 'store'])
                ->middleware('permission:departments.manage')->name('departments.store');
            Route::put('/departments/{department}', [DepartmentController::class, 'update'])
                ->middleware('permission:departments.manage')->name('departments.update');
            Route::delete('/departments/{department}', [DepartmentController::class, 'destroy'])
                ->middleware('permission:departments.delete')->name('departments.destroy');
            Route::post('/cost-centers', [DepartmentController::class, 'storeCostCenter'])
                ->middleware('permission:departments.manage')->name('cost-centers.store');
            Route::delete('/cost-centers/{costCenter}', [DepartmentController::class, 'destroyCostCenter'])
                ->middleware('permission:departments.delete')->name('cost-centers.destroy');
        });

        // ── پرسنل (§15 / REQ-07) ─────────────────────────────────────
        // Personal data, so the whole module sits behind `personnel.view`.
        // Deleting an employee is a separate grant: it archives a personnel
        // file, which HR owns but a project manager does not.
        Route::prefix('employees')->name('employees.')->group(function () {
            Route::get('/', [EmployeeController::class, 'index'])
                ->middleware('permission:personnel.view')->name('index');
            Route::get('/create', [EmployeeController::class, 'create'])
                ->middleware('permission:personnel.create')->name('create');
            Route::post('/', [EmployeeController::class, 'store'])
                ->middleware('permission:personnel.create')->name('store');
            Route::get('/{employee}', [EmployeeController::class, 'show'])
                ->middleware('permission:personnel.view')->name('show');
            Route::get('/{employee}/edit', [EmployeeController::class, 'edit'])
                ->middleware('permission:personnel.update')->name('edit');
            Route::put('/{employee}', [EmployeeController::class, 'update'])
                ->middleware('permission:personnel.update')->name('update');
            Route::delete('/{employee}', [EmployeeController::class, 'destroy'])
                ->middleware('permission:personnel.delete')->name('destroy');

            /* §15 «قرارداد پرسنل» — the employment contract file. */
            Route::post('/{employee}/contracts', [AttachmentController::class, 'storeEmployeeContractFile'])
                ->middleware('permission:files.upload')->name('contracts.store');
            Route::get('/{employee}/contracts/{contract}', [AttachmentController::class, 'downloadEmployeeContractFile'])
                ->middleware('permission:files.download')->name('contracts.download');
        });

        // ── حقوق و دستمزد (OD-16) ─────────────────────────────────────
        // Every payroll route carries a SENSITIVE permission (the catalogue
        // marks payroll.* sensitive) because a payslip is personal financial
        // data. Publishing is gated separately from editing: the accountant
        // prepares, the approver commits it to the ledger.
        Route::prefix('payroll')->name('payroll.')->group(function () {
            Route::get('/', [PayrollController::class, 'index'])
                ->middleware('permission:payroll.view')->name('index');
            Route::post('/periods', [PayrollController::class, 'storePeriod'])
                ->middleware('permission:payroll.manage')->name('periods.store');
            Route::get('/periods/{period}', [PayrollController::class, 'show'])
                ->middleware('permission:payroll.view')->name('show');
            Route::post('/periods/{period}/build', [PayrollController::class, 'build'])
                ->middleware('permission:payroll.manage')->name('build');
            Route::post('/periods/{period}/compute', [PayrollController::class, 'compute'])
                ->middleware('permission:payroll.manage')->name('compute');
            Route::post('/periods/{period}/publish', [PayrollController::class, 'publish'])
                ->middleware('permission:payroll.approve')->name('publish');

            Route::get('/payslips/{payslip}', [PayrollController::class, 'payslip'])
                ->middleware('permission:payroll.view')->name('payslip');
            // REQ-07.03 / T-PDF-10 — the printable payslip.
            Route::get('/payslips/{payslip}/pdf', [ExportController::class, 'payslip'])
                ->middleware('permission:payroll.view')->name('payslip.pdf');

            /* The password for THAT payslip — bound to `{payslip}`, so the
             * derivation subject is the payslip's own id. See the contract route
             * above for why this is per-document rather than project-scoped. */
            Route::post('/payslips/{payslip}/pdf/password', [ExportController::class, 'payslipPassword'])
                ->middleware('permission:payroll.view')->name('payslip.pdf.password');
            Route::put('/payslips/{payslip}', [PayrollController::class, 'updatePayslip'])
                ->middleware('permission:payroll.manage')->name('payslip.update');
            Route::post('/payslips/{payslip}/items', [PayrollController::class, 'storeItem'])
                ->middleware('permission:payroll.manage')->name('items.store');
            Route::delete('/items/{item}', [PayrollController::class, 'destroyItem'])
                ->middleware('permission:payroll.manage')->name('items.destroy');
        });

        // ── کارتابل (EXP-WORKITEM-001) ───────────────────────────────
        // Reading the cartable is ordinary operational awareness; closing an
        // item is a separate grant because it is what records revenue.
        Route::prefix('work-items')->name('work-items.')->group(function () {
            Route::get('/', [WorkItemController::class, 'index'])
                ->middleware('permission:work_items.view')->name('index');
            Route::post('/', [WorkItemController::class, 'store'])
                ->middleware('permission:work_items.create')->name('store');
            Route::get('/{workItem}', [WorkItemController::class, 'show'])
                ->middleware('permission:work_items.view')->name('show');
            Route::post('/{workItem}/complete', [WorkItemController::class, 'complete'])
                ->middleware('permission:work_items.complete')->name('complete');
            Route::post('/{workItem}/reopen', [WorkItemController::class, 'reopen'])
                ->middleware('permission:work_items.complete')->name('reopen');
            Route::post('/{workItem}/cancel', [WorkItemController::class, 'cancel'])
                ->middleware('permission:work_items.cancel')->name('cancel');

            /*
             * §12 — «در صورت تغییر تاریخ سررسید، یادآور هم به‌روزرسانی شود».
             *
             * Same grant as creating an item. Moving a deadline is not a completion:
             * `work_items.complete` is what records revenue, and using it here would
             * mean an operator who may not mark work done could still change when the
             * reminder fires.
             */
            Route::post('/{workItem}/reschedule', [WorkItemController::class, 'reschedule'])
                ->middleware('permission:work_items.create')->name('reschedule');

            /*
             * REQ-05.14 — «و در صورت نیاز فایل فاکتور را ثبت کند».
             *
             * `work_items.document_attachment_id` existed and nothing ever wrote
             * to it. This is the endpoint that does.
             */
            Route::post('/{workItem}/invoice-file', [AttachmentController::class, 'storeInvoiceFile'])
                ->middleware('permission:files.upload')->name('invoice-file.store');
            Route::get('/{workItem}/invoice-file', [AttachmentController::class, 'downloadInvoiceFile'])
                ->middleware('permission:files.download')->name('invoice-file.download');
        });

        // ── یادداشت و وظیفه (EXP-NOTE-001) ───────────────────────────
        Route::prefix('notes')->name('notes.')->group(function () {
            Route::get('/', [NoteController::class, 'index'])
                ->middleware('permission:notes.view')->name('index');
            Route::get('/create', [NoteController::class, 'create'])
                ->middleware('permission:notes.create')->name('create');
            Route::post('/', [NoteController::class, 'store'])
                ->middleware('permission:notes.create')->name('store');
            Route::get('/{note}/edit', [NoteController::class, 'edit'])
                ->middleware('permission:notes.update')->name('edit');
            Route::put('/{note}', [NoteController::class, 'update'])
                ->middleware('permission:notes.update')->name('update');
            Route::post('/{note}/complete', [NoteController::class, 'complete'])
                ->middleware('permission:notes.update')->name('complete');
            Route::post('/{note}/reopen', [NoteController::class, 'reopen'])
                ->middleware('permission:notes.update')->name('reopen');
            Route::delete('/{note}', [NoteController::class, 'destroy'])
                ->middleware('permission:notes.delete')->name('destroy');
        });

        // ── Project credentials (§6, REQ-06.01/03/04) ──────────────────
        // Three distinct permissions rather than one. Seeing the list is
        // `view`, writing a secret is `manage`, and reading one back is
        // `reveal` — a separate, audited, sensitive action.
        Route::prefix('projects/{project}/credentials')->name('credentials.')->group(function () {
            Route::get('/', [CredentialController::class, 'index'])
                ->middleware('permission:credentials.view')->name('index');
            Route::get('/create', [CredentialController::class, 'create'])
                ->middleware('permission:credentials.manage')->name('create');
            Route::post('/', [CredentialController::class, 'store'])
                ->middleware('permission:credentials.manage')->name('store');
            Route::get('/{credential}/edit', [CredentialController::class, 'edit'])
                ->middleware('permission:credentials.manage')->name('edit');
            Route::put('/{credential}', [CredentialController::class, 'update'])
                ->middleware('permission:credentials.manage')->name('update');
            Route::delete('/{credential}', [CredentialController::class, 'destroy'])
                ->middleware('permission:credentials.manage')->name('destroy');

            // POST, never GET: a secret must not appear in a URL, a browser
            // history entry or a proxy log (REQ-06.04).
            Route::post('/{credential}/reveal', [CredentialController::class, 'reveal'])
                ->middleware('permission:credentials.reveal')->name('reveal');

            /*
             * REQ-06.05 / T-PDF-09 — the confidential document.
             *
             * POST for the same reason reveal is: it concentrates every secret
             * on the project into one portable file. A GET would put that act in
             * browser history, proxy logs and any Referer header, and would let
             * a link in a chat app trigger it. `credentials.export` is separate
             * from `view` and `reveal` because "may see there is a login" and
             * "may carry all the logins away in a PDF" are different powers.
             */
            Route::post('/export', [ExportController::class, 'credentials'])
                ->middleware('permission:credentials.export')->name('export');

            /*
             * WP-6 / policy §4.2 — the open password for the CREDENTIALS export.
             *
             * THE FIRST VERSION OF THIS ROUTE WAS WRONG, and every test passed.
             * It took only `doc_type` and always derived from the PROJECT id. For
             * `credential` that is correct, because `CredentialPdf` is keyed by
             * the project. For `payslip` and `contract` it was not: those
             * documents are keyed by their own ids, so the password shown was a
             * perfectly well-formed string that opened nothing.
             *
             * The fix is structural rather than a lookup: each document now has
             * its own password route bound to the model whose id is in the
             * derivation. A route cannot then derive from the wrong subject,
             * because it has no other subject to hand.
             *
             * POST only (a GET password would live in history and proxy logs),
             * `no-store`, and audited without the password itself (§6).
             */
            Route::post('/password', [ExportController::class, 'credentialPassword'])
                ->middleware('permission:credentials.export')->name('password');
        });
    });
});
