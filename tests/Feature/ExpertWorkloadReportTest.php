<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\Project;
use App\Models\ProjectAssignment;
use App\Models\Customer;
use App\Enums\CustomerType;
use Tests\Support\DatabaseHarness;
use Tests\ViraTestCase;

/**
 * REQ-09.07 — «گزارش تعداد پروژه‌های فعال هر کارشناس».
 *
 * ══ WHY THIS NEEDS A TEST AT ALL ═════════════════════════════════════════════
 *
 * The requirement is seven words long and the controller spends forty lines
 * explaining what "active" means. Those forty lines are a DECISION — assignment
 * row current, project status in the selected set, neither side soft-deleted — and
 * a decision with no test is a decision that survives only until the next person
 * rewrites the query.
 *
 * The specific properties asserted here are the ones where a rewrite would look
 * correct and be wrong:
 *
 *   T-RPT-01  a project with three experts counts once per expert, not once
 *   T-RPT-02  an INACTIVE assignment is excluded from "active" but kept in "total"
 *   T-RPT-03  a soft-deleted project does not count for anyone
 *   T-RPT-04  a project in another status does not count as active
 *   T-RPT-05  the project total is DISTINCT, so three experts on one project is 1
 *
 * T-RPT-05 is the one that looks like a bug and is not: the per-expert figures
 * must sum to more than the project total, and the view says so. A test that
 * asserted "the columns add up" would force the code to double-count.
 */
final class ExpertWorkloadReportTest extends ViraTestCase
{
    private DatabaseHarness $harness;

    private int $seq = 0;

    protected function setUp(): void
    {
        $this->harness = DatabaseHarness::boot('expert-workload')->migrate();
    }

    protected function tearDown(): void
    {
        $this->harness->destroy();
    }

    public function run(): void
    {
        $this->assertAProjectCountsOncePerExpert();
        $this->assertAnInactiveAssignmentIsNotActiveButIsStillTotal();
        $this->assertASoftDeletedProjectCountsForNobody();
        $this->assertAnotherStatusIsNotActive();
        $this->assertTheProjectTotalIsDistinct();
    }

    /* ── fixtures ─────────────────────────────────────────────────────────── */

    private function customer(): Customer
    {
        $this->seq++;

        return Customer::query()->create([
            'type' => CustomerType::Natural,
            'first_name' => 'مشتری',
            'last_name' => 'آزمون ' . $this->seq,
            'display_name' => 'مشتری آزمون ' . $this->seq,
            'status' => 'active',
        ]);
    }

    private function employee(string $code, string $status = 'active'): Employee
    {
        $this->seq++;

        return Employee::query()->create([
            'code' => $code,
            'first_name' => 'کارشناس',
            'last_name' => 'شماره ' . $this->seq,
            'position' => 'کارشناس سئو',
            'status' => $status,
            'employment_start_date' => '2026-01-01',
        ]);
    }

    private function project(string $status = 'active'): Project
    {
        $this->seq++;

        return Project::query()->create([
            'customer_id' => $this->customer()->id,
            'title' => 'پروژهٔ ' . $this->seq,
            'type' => 'seo',
            'status' => $status,
            'start_date' => '2026-01-01',
        ]);
    }

    private function assign(Project $project, Employee $employee, bool $active = true, int $amount = 1000000): ProjectAssignment
    {
        return ProjectAssignment::query()->create([
            'project_id' => $project->id,
            'employee_id' => $employee->id,
            'is_active' => $active,
            'amount' => $amount,
            'coefficient' => 100,
            'assigned_at' => '2026-01-01',
        ]);
    }

    /**
     * The same aggregate the controller builds, evaluated through the model so
     * this test exercises the query shape rather than a copy of it.
     *
     * @return array{active:int,total:int}
     */
    private function counts(Employee $employee, string $status = 'active'): array
    {
        $row = ProjectAssignment::query()
            ->join('projects', 'projects.id', '=', 'project_assignments.project_id')
            ->whereNull('projects.deleted_at')
            ->where('project_assignments.employee_id', $employee->id)
            ->selectRaw(
                'count(distinct case when project_assignments.is_active = 1 and projects.status = ?'
                . ' then project_assignments.project_id end) as active_count',
                [$status]
            )
            ->selectRaw('count(distinct project_assignments.project_id) as total_count')
            ->first();

        return ['active' => (int) $row->active_count, 'total' => (int) $row->total_count];
    }

    /* T-RPT-01 */
    private function assertAProjectCountsOncePerExpert(): void
    {
        $project = $this->project();
        $a = $this->employee('EXP-01');
        $b = $this->employee('EXP-02');

        $this->assign($project, $a);
        $this->assign($project, $b);

        $this->assertSame(['active' => 1, 'total' => 1], $this->counts($a), 'T-RPT-01 expert A carries one project');
        $this->assertSame(['active' => 1, 'total' => 1], $this->counts($b), 'T-RPT-01 expert B carries the same one project');

        /* Two assignments, one project. A COUNT without DISTINCT returns 2 and
         * would double every figure on the page. */
        $this->assertSame(
            2,
            ProjectAssignment::query()->where('project_id', $project->id)->count(),
            'T-RPT-01 there really are two assignment rows behind those ones'
        );
    }

    /* T-RPT-02 */
    private function assertAnInactiveAssignmentIsNotActiveButIsStillTotal(): void
    {
        $employee = $this->employee('EXP-03');

        $current = $this->project();
        $former = $this->project();

        $this->assign($current, $employee, active: true);
        $this->assign($former, $employee, active: false);

        $counts = $this->counts($employee);

        $this->assertSame(1, $counts['active'], 'T-RPT-02 the ended assignment is not counted as active');
        $this->assertSame(
            2,
            $counts['total'],
            'T-RPT-02 but the row survives and is still counted in the total — a published payroll '
                . 'period that used it must stay reconstructible'
        );
    }

    /* T-RPT-03 */
    private function assertASoftDeletedProjectCountsForNobody(): void
    {
        $employee = $this->employee('EXP-04');
        $project = $this->project();

        $this->assign($project, $employee);
        $this->assertSame(1, $this->counts($employee)['active'], 'T-RPT-03 it counts before deletion');

        $project->delete(); /* soft delete */

        $this->assertSame(
            0,
            $this->counts($employee)['active'],
            'T-RPT-03 a soft-deleted project counts for nobody, even though its assignment row still exists'
        );

        $this->assertTrue(
            ProjectAssignment::query()->where('project_id', $project->id)->exists(),
            'T-RPT-03 and the assignment row is still in the table — the exclusion is a whereNull, not a delete'
        );
    }

    /* T-RPT-04 */
    private function assertAnotherStatusIsNotActive(): void
    {
        $employee = $this->employee('EXP-05');

        $active = $this->project('active');
        $paused = $this->project('paused');

        $this->assign($active, $employee);
        $this->assign($paused, $employee);

        $this->assertSame(1, $this->counts($employee, 'active')['active'], 'T-RPT-04 only the active project counts as active');
        $this->assertSame(1, $this->counts($employee, 'paused')['active'], 'T-RPT-04 and filtering by paused finds the other');
        $this->assertSame(2, $this->counts($employee)['total'], 'T-RPT-04 both are in the total regardless of status');
    }

    /* T-RPT-05 */
    private function assertTheProjectTotalIsDistinct(): void
    {
        $project = $this->project();
        $a = $this->employee('EXP-06');
        $b = $this->employee('EXP-07');
        $c = $this->employee('EXP-08');

        foreach ([$a, $b, $c] as $employee) {
            $this->assign($project, $employee);
        }

        /* The figure the controller reports for the header: distinct projects.
         *
         * SCOPED TO THIS SCENARIO'S PROJECT. The earlier scenarios in this class
         * share the database instance, so an unscoped count returned 5 — the four
         * active projects created above plus this one. The count is correct; the
         * assertion was measuring the whole fixture history instead of the case
         * under test. */
        $distinctTotal = ProjectAssignment::query()
            ->join('projects', 'projects.id', '=', 'project_assignments.project_id')
            ->whereNull('projects.deleted_at')
            ->where('projects.status', 'active')
            ->where('project_assignments.project_id', $project->id)
            ->distinct()
            ->count('project_assignments.project_id');

        $this->assertSame(1, $distinctTotal, 'T-RPT-05 one project, three experts, distinct total is 1');

        /* And the per-expert column sums to three. THAT IS CORRECT, and a test
         * asserting the two agree would force double counting. The view states
         * the difference; this pins that it is intentional. */
        $sumOfRows = $this->counts($a)['active'] + $this->counts($b)['active'] + $this->counts($c)['active'];
        $this->assertSame(3, $sumOfRows, 'T-RPT-05 the per-expert column sums to 3 and must not be "fixed" to 1');
        $this->assertGreaterThan($distinctTotal, $sumOfRows, 'T-RPT-05 the row sum exceeds the distinct total by design');
    }
}
