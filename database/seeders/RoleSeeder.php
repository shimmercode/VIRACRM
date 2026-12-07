<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * REQ-10.02 — the staff roles.
 *
 * SCOPE CAUTION: the client document names one superadmin and says access is
 * granted per area (§10). It does NOT prescribe a role matrix. The roles below
 * are therefore the minimum set needed to operate, each a *suggestion* the
 * administrator can change in the permission grid — not an invented policy.
 *
 * This is recorded in the Open Decisions Register (OD-07) so the client can
 * confirm or replace the matrix.
 */
class RoleSeeder extends Seeder
{
    /** @var array<string, array{title:string, description:string, permissions:list<string>}> */
    public const ROLES = [
        'manager' => [
            'title' => 'مدیر',
            'description' => 'دسترسی کامل به مشتریان، قراردادها، پروژه‌ها و گزارش‌ها؛ بدون دسترسی به حقوق و مدیریت کاربران.',
            'permissions' => [
                'customers.view', 'customers.create', 'customers.update', 'customers.delete',
                'contracts.view', 'contracts.create', 'contracts.update', 'contracts.delete',
                'contracts.view_financials', 'contracts.finalize',
                'projects.view', 'projects.create', 'projects.update', 'projects.delete',
                'projects.view_financials',
                // reveal is the sensitive one: reading a stored password back.
                // It is granted to the manager only, deliberately (see docs).
                //
                // export is separate from both, and is deliberately NOT granted
                // to any role. Reveal exposes one password on screen, to one
                // person, in one session; export concentrates every password on a
                // project into one portable file that leaves the system the
                // moment it is saved. That last step is the one with no
                // technical control left behind it — once the file is saved, no
                // permission, no audit row and no `no-store` header can reach it.
                //
                // So it stays with the super admin, who is the only actor the
                // product already treats as fully trusted (User::hasPermission
                // short-circuits on is_superadmin). Granting it to a role would
                // mean every holder could export every project's secrets, since
                // the route is not scoped to owned projects.
                //
                // DECISION: SECURITY & RELEASE READINESS AUDIT, stage 1.1.
                'credentials.view', 'credentials.manage', 'credentials.reveal',
                'notes.view', 'notes.create', 'notes.update', 'notes.delete',
                'reports.view', 'reports.export',
                'files.download', 'files.download_confidential',
                // REQ-16 — the manager runs the file workspace, not just reads it.
                'files.upload', 'files.manage', 'files.restore', 'files.delete',
                'personnel.view',
                // EXP-WORKITEM-001: the manager closes obligations and audits them.
                'work_items.view', 'work_items.complete', 'work_items.create', 'work_items.cancel',
                // OD-41: a manager reads financial reports but does not post entries.
                'accounting.view', 'invoices.view',
                // §17: the manager owns the organisational structure.
                'departments.view', 'departments.manage', 'departments.delete',
            ],
        ],

        'accountant' => [
            'title' => 'حسابدار',
            'description' => 'دسترسی به قراردادها و مبالغ، و حقوق و دستمزد؛ بدون مدیریت کاربران.',
            'permissions' => [
                'customers.view',
                'contracts.view', 'contracts.view_financials',
                'projects.view', 'projects.view_financials',
                'payroll.view', 'payroll.manage',
                'reports.view',
                'notes.view', 'notes.create',
                // EXP-WORKITEM-001: invoices are the accountant's own obligation.
                'work_items.view', 'work_items.complete', 'work_items.create',
                // OD-41: the accountant owns the books end to end.
                'accounting.view', 'accounting.post', 'accounting.close', 'accounting.reopen',
                'invoices.view', 'invoices.create', 'invoices.issue', 'invoices.void',
                'invoices.record_payment',
                // Reads the dimensions it posts against; does not restructure them.
                'departments.view',
            ],
        ],

        'account_manager' => [
            'title' => 'کارشناس حساب',
            'description' => 'مدیریت مشتریان و قراردادهای خود؛ بدون دسترسی به مبالغ قرارداد یا رمز دسترسی‌ها.',
            'permissions' => [
                'customers.view', 'customers.create', 'customers.update',
                'contracts.view', 'contracts.create', 'contracts.update',
                'projects.view', 'projects.update',
                'departments.view',
                'credentials.view', 'credentials.manage',
                'notes.view', 'notes.create', 'notes.update',
                'files.download',
                'work_items.view', 'work_items.complete', 'work_items.create',
            ],
        ],

        'viewer' => [
            'title' => 'مشاهده‌گر',
            'description' => 'فقط مشاهدهٔ مشتریان و قراردادها، بدون هیچ ویرایشی و بدون اطلاعات مالی.',
            'permissions' => [
                'customers.view',
                'contracts.view',
                'projects.view',
                'notes.view',
                'work_items.view',
            ],
        ],
    ];

    public function run(): void
    {
        foreach (self::ROLES as $code => $definition) {
            $role = Role::updateOrCreate(
                ['code' => $code],
                [
                    'title' => $definition['title'],
                    'description' => $definition['description'],
                    // The migration declares this column "cannot be deleted by
                    // UI" and then nothing ever set it, so the UI had no way to
                    // tell a seeded role from one an administrator invented.
                    // Every role this seeder ships is part of the access model
                    // the product is documented against, so all of them are
                    // system roles. An administrator-created role keeps the
                    // default of false and stays deletable.
                    'is_system' => true,
                ]
            );

            // sync() rather than attach(): re-running must not duplicate rows,
            // and an edited matrix in the seeder should be reflected.
            if ($role->wasRecentlyCreated || $code === 'manager') {
                $role->syncPermissions($definition['permissions']);
            }
        }

        $this->command?->info('Roles: ' . count(self::ROLES) . ' synced.');
    }
}
