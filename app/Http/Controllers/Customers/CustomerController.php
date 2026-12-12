<?php

namespace App\Http\Controllers\Customers;

use App\Enums\CustomerType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\StoreCustomerRequest;
use App\Http\Requests\Customer\UpdateCustomerRequest;
use App\Models\Customer;
use App\Models\FileObject;
use App\Models\WorkItem;
use App\Services\Security\AuditRecorder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

/**
 * REQ-03.01–03.08 — the customer module.
 *
 * PERMISSIONS: every action is guarded by the route middleware. This class does
 * not repeat the check; doing it twice invites the two copies to drift.
 *
 * N+1: the list eager-loads `websites` and the owner, and uses `withCount` for
 * the contract/project tallies, so a page of 25 rows issues a constant number
 * of queries rather than growing with the page.
 */
class CustomerController extends Controller
{
    public function index(Request $request): View
    {
        $filters = [
            'q' => trim((string) $request->query('q', '')),
            'type' => (string) $request->query('type', ''),
            'status' => (string) $request->query('status', ''),
            'sort' => (string) $request->query('sort', 'created_at'),
            'dir' => strtolower((string) $request->query('dir', 'desc')) === 'asc' ? 'asc' : 'desc',
        ];

        // Whitelist: a sort parameter taken from the URL must never reach SQL.
        $sortable = [
            'created_at', 'company_name', 'last_name', 'first_name',
            'status', 'type', 'contracts_count',
        ];
        if (! in_array($filters['sort'], $sortable, true)) {
            $filters['sort'] = 'created_at';
        }

        $customers = Customer::query()
            ->with(['websites', 'owner'])
            ->withCount(['contracts', 'projects'])
            ->when($filters['q'] !== '', fn ($q) => $q->search($filters['q']))
            ->when($filters['type'] !== '', fn ($q) => $q->where('type', $filters['type']))
            ->when($filters['status'] !== '', fn ($q) => $q->where('status', $filters['status']))
            ->orderBy($filters['sort'], $filters['dir'])
            ->paginate(20)
            ->withQueryString();

        return view('customers.index', [
            'customers' => $customers,
            'filters' => $filters,
            'total' => Customer::query()->count(),
            'statuses' => [
                'lead' => 'سرنخ',
                'prospect' => 'در مذاکره',
                'active' => 'مشتری فعال',
                'inactive' => 'غیرفعال',
                'archived' => 'بایگانی',
            ],
        ]);
    }

    public function create(): View
    {
        return view('customers.create', [
            'types' => [CustomerType::Natural, CustomerType::Legal],
        ]);
    }

    public function store(StoreCustomerRequest $request): RedirectResponse
    {
        // Wrapped in a transaction: a customer without its websites is a
        // half-written record, and the user would have no way to know.
        $customer = DB::transaction(function () use ($request): Customer {
            $customer = Customer::create($request->validatedForModel());

            // §3: websites are part of the profile, saved with it.
            foreach ($request->websiteRows() as $row) {
                $customer->websites()->create($row);
            }

            /* GAP-P2-01: the extra numbers, same transaction — a customer saved
             * without the numbers that were typed into the form is a silent data
             * loss the user cannot see.
             *
             * SKIPPED WHEN THE TABLE IS ABSENT. Decision C-4 authorises the
             * design and forbids the migration, so a host can legitimately be
             * running this code without `customer_phones`. Writing would throw
             * "no such table" and roll back the WHOLE customer — so a host that
             * has not run the migration would be unable to create customers at
             * all, which is far worse than losing an optional number. The form
             * does not offer the field in that state either (see `_form`). */
            if (Customer::extraPhonesAvailable()) {
                foreach ($request->phoneRows() as $row) {
                    $customer->extraPhones()->create($row);
                }
            }

            return $customer;
        });

        AuditRecorder::created($customer, 'ایجاد مشتری: ' . $customer->display_name);

        return redirect()
            ->route('customers.show', $customer)
            ->with('success', 'مشتری با موفقیت ثبت شد.');
    }

    public function show(Customer $customer): View
    {
        /*
         * §6 «داده‌های مالی و رمزها محدود شوند». The invoice block is gated on
         * `invoices.view`, the same permission that guards the invoices module —
         * a customer dossier must not become a way to read figures that the
         * invoices page itself would refuse.
         *
         * Gated in the CONTROLLER rather than only in Blade, so the query never
         * runs for a user who may not see the result. Hiding a rendered row is
         * not access control; not fetching it is.
         */
        $user = auth()->user();
        $canSeeInvoices = $user !== null && $user->hasPermission('invoices.view');

        $relations = [
            'websites',
            'contacts',
            'owner',
            'contracts' => fn ($q) => $q->orderByDesc('start_date')->limit(10),
            'projects' => fn ($q) => $q->orderByDesc('created_at')->limit(10),
            'noteEntries' => fn ($q) => $q->orderByDesc('created_at')->limit(10),
        ];

        if ($canSeeInvoices) {
            // §3 names invoices among the things the central dossier must show.
            $relations['invoices'] = fn ($q) => $q->orderByDesc('issue_date')->limit(10);
        }

        $customer->load($relations);

        // §3 requires a central profile: counts for every relationship, taken in
        // one query each rather than per row.
        $stats = [
            'contracts' => $customer->contracts()->count(),
            'active_contracts' => $customer->contracts()->live()->count(),
            'projects' => $customer->projects()->count(),
            'notes' => $customer->noteEntries()->where('status', 'open')->count(),
        ];

        // Counted only for users who may see them: an invoice count is itself
        // financial information — "this customer has 14 invoices" says something
        // even without the amounts.
        $invoiceStats = null;

        if ($canSeeInvoices) {
            // The columns are `status` (draft|issued|void) and `payment_state`
            // (unpaid|partial|paid) — there is no issued_at/paid_at timestamp.
            $invoiceStats = [
                'total' => $customer->invoices()->count(),
                'issued' => $customer->invoices()->where('status', 'issued')->count(),
                'unpaid' => $customer->invoices()->where('payment_state', '!=', 'paid')->count(),
            ];
        }

        $totalValue = $customer->contracts()->live()->sum('amount');

        /*
         * §3 names FILES and DUE-DATED ACTIONS among the nine parts of the
         * central dossier. Both were missing from this page while the traceability
         * row said "four of five kinds" — the page had the four, and these two
         * were simply never built. Adding them here rather than downgrading the
         * requirement, because the data for both already exists:
         *
         *   • a file is attached to its subject through `attachable_type` /
         *     `attachable_id` (a morph pair), so `FileObject` rows pointed at a
         *     Customer ARE the customer's files;
         *   • a work item reaches its customer through `project_id`, and
         *     `WorkItem::scopeOverdue()` already defines what overdue means. Using
         *     the scope matters: an inline `due_date < now()` here would be a
         *     second definition, free to drift from the one the reports use.
         *
         * Both are capped and eager-loaded. A dossier that grew with every file
         * and every work item would be slow on exactly the customers that matter
         * most, and the caps match the 10 used by the four blocks above.
         */
        /*
         * Guarded by table existence rather than assumed. The files migration is
         * UNRESTRICTED today, so the table exists wherever this application runs
         * — but this page is the busiest screen in the product, and an install
         * whose schema is behind (a restore into an older database, the install
         * path interrupted halfway) would get a 500 on every customer instead of
         * a dossier without a files block. A missing optional section is
         * survivable; a broken customer page is not.
         */
        $files = Schema::hasTable('file_objects')
            ? FileObject::query()
                ->where('attachable_type', (new Customer)->getMorphClass())
                ->where('attachable_id', $customer->id)
                ->orderByDesc('created_at')
                ->limit(10)
                ->get()
            : collect();

        $projectIds = $customer->projects()->select('id');

        $overdueWork = WorkItem::query()
            ->with('project')
            ->overdue()
            ->whereIn('project_id', $projectIds)
            ->orderBy('due_date')
            ->limit(10)
            ->get();

        $overdueCount = WorkItem::query()
            ->overdue()
            ->whereIn('project_id', $projectIds)
            ->count();

        return view('customers.show', [
            'customer' => $customer,
            'stats' => $stats,
            'invoiceStats' => $invoiceStats,
            'canSeeInvoices' => $canSeeInvoices,
            'totalValue' => \App\Support\Money::fromRial((int) $totalValue),
            'auditTrail' => $this->recentAudit($customer),
            'files' => $files,
            'overdueWork' => $overdueWork,
            'overdueCount' => $overdueCount,
        ]);
    }

    public function edit(Customer $customer): View
    {
        $customer->load('websites');

        return view('customers.edit', [
            'customer' => $customer,
            'types' => [CustomerType::Natural, CustomerType::Legal],
        ]);
    }

    public function update(UpdateCustomerRequest $request, Customer $customer): RedirectResponse
    {
        $before = $customer->getAttributes();

        DB::transaction(function () use ($request, $customer): void {
            $customer->update($request->validatedForModel());

            // Replace the website set. Diffing per row would be more code for
            // the same visible result, and the table is tiny (max 10 rows).
            $customer->websites()->delete();

            foreach ($request->websiteRows() as $row) {
                $customer->websites()->create($row);
            }

            if (Customer::extraPhonesAvailable()) {
                $customer->extraPhones()->delete();

                foreach ($request->phoneRows() as $row) {
                    $customer->extraPhones()->create($row);
                }
            }
        });

        $after = $customer->fresh()->getAttributes();

        $changes = \App\Models\AuditLog::diff($before, $after);
        if ($changes !== []) {
            AuditRecorder::updated($customer, $changes, 'ویرایش مشتری: ' . $customer->display_name);
        }

        return redirect()
            ->route('customers.show', $customer)
            ->with('success', 'تغییرات مشتری ذخیره شد.');
    }

    public function destroy(Customer $customer): RedirectResponse
    {
        $name = $customer->display_name;
        $customer->delete();

        AuditRecorder::deleted($customer, 'حذف مشتری: ' . $name);

        return redirect()
            ->route('customers.index')
            ->with('success', 'مشتری حذف شد.');
    }

    /** §3 timeline: real audit rows for this record, never a fabricated feed. */
    private function recentAudit(Customer $customer)
    {
        return \App\Models\AuditLog::query()
            ->with('user:id,name,username')
            ->where('subject_type', Customer::class)
            ->where('subject_id', $customer->id)
            ->orderByDesc('created_at')
            ->limit(12)
            ->get();
    }
}
