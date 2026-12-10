<?php

namespace Tests\Feature;

use App\Models\Qdn;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Who can submit Dept RCA / Dept CAPA for one Issued To department: anyone
 * in that department whose title is Supervisor, Section Head, Engineer or
 * Manager (or position code 2/3/4), plus approver1/2/3 of that department's
 * Issued To employee. Checked per department (App\Support\IssuedDepartmentAccess).
 */
class RcaCapaSubmitPermissionTest extends TestCase
{
    private int $qdnId;
    private int $deptId;

    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        Schema::create('qdn_rca_causes', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('qdn_id');
            $t->unsignedBigInteger('qdn_issued_department_id')->nullable();
            $t->string('cause_type');
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamps();
        });
        foreach (['qdn_capa_returns', 'qdn_capa_containment_lots', 'qdn_capa_corrections'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('qdn_id'); $t->unsignedBigInteger('qdn_issued_department_id')->nullable();
                $t->unsignedInteger('round')->default(1); $t->unsignedInteger('sort_order')->default(0); $t->timestamps();
            });
        }
        Schema::create('reason_root_cause', fn (Blueprint $t) => [$t->id(), $t->string(\App\Models\ReasonRootCause::LABEL_COLUMN)->nullable()]);
        Schema::create('defect_source', fn (Blueprint $t) => [$t->id(), $t->string(\App\Models\Defect::LABEL_COLUMN)->nullable()]);
        // 5001 (Production operator) is the Issued To; 7001 is their approver1.
        DashboardTest::makeApproverTable([
            ['employid' => '5001', 'approver1' => '7001', 'approver2' => null, 'approver3' => null],
        ]);

        $this->qdnId = DB::table('qdns')->insertGetId([
            'qdn_no' => '26-0000001', 'status' => Qdn::STATUS_FOR_DEPT_RCA_CAPA, 'issued_department' => 'Production',
            'classification' => 'Major', 'customer_name' => 'ACME', 'capa_round' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('qdn_validations')->insert([
            'qdn_id' => $this->qdnId, 'issued_to_employee_id' => '5001', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->deptId = DashboardTest::addIssuedDepartment($this->qdnId, 'Production', '5001');

        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
    }

    private function as(string $empId, string $title, string $dept, string $position = '1'): static
    {
        return $this->withSession(['emp_data' => [
            'token' => 't', 'emp_id' => $empId, 'emp_name' => 'Test ' . $empId, 'emp_jobtitle' => $title,
            'emp_dept' => $dept, 'emp_position' => $position,
        ]]);
    }

    private function emptyRca(): array
    {
        return ['event' => [], 'escape' => [], 'system' => []];
    }

    private function rcaSubmitted(): bool
    {
        return DB::table('qdn_issued_departments')->where('id', $this->deptId)->value('rca_submitted_at') !== null;
    }

    public function test_issued_to_approver1_can_submit_rca_without_supervisor_title(): void
    {
        $this->as('7001', 'Line Leader', 'Production')
            ->post("/qdn/rca/{$this->qdnId}?dept={$this->deptId}", $this->emptyRca())
            ->assertRedirect();

        $this->assertTrue($this->rcaSubmitted());
        // CAPA still open, so the QDN stays at RCA / CAPA.
        $this->assertSame(Qdn::STATUS_FOR_DEPT_RCA_CAPA, DB::table('qdns')->value('status'));
    }

    public function test_issued_to_approver1_from_another_department_sees_and_submits_rca(): void
    {
        $this->as('7001', 'Line Leader', 'Production Planning')
            ->get('/qdn/rca')
            ->assertInertia(fn (Assert $p) => $p->has('qdns', 1)->where('qdns.0.dept_id', $this->deptId)->where('qdnCounts.rca', 1));

        $this->as('7001', 'Line Leader', 'Production Planning')
            ->post("/qdn/rca/{$this->qdnId}", $this->emptyRca())
            ->assertRedirect();

        $this->assertTrue($this->rcaSubmitted());
    }

    public function test_engineer_in_issued_to_department_can_submit_rca(): void
    {
        $this->as('8001', 'Process Engineer', 'Production')
            ->post("/qdn/rca/{$this->qdnId}", $this->emptyRca())
            ->assertRedirect();

        $this->assertTrue($this->rcaSubmitted());
    }

    public function test_operator_who_is_not_an_approver_cannot_submit_rca(): void
    {
        $this->as('8002', 'Production Operator', 'Production')
            ->post("/qdn/rca/{$this->qdnId}", $this->emptyRca())
            ->assertForbidden();

        $this->assertFalse($this->rcaSubmitted());
    }

    public function test_engineer_in_another_department_cannot_submit_rca(): void
    {
        $this->as('8004', 'Process Engineer', 'Quality Assurance')
            ->post("/qdn/rca/{$this->qdnId}", $this->emptyRca())
            ->assertForbidden();
    }

    public function test_engineer_by_authify_position_name_can_submit(): void
    {
        $this->withSession(['emp_data' => [
            'token' => 't', 'emp_id' => '8006', 'emp_name' => 'Test 8006', 'emp_jobtitle' => 'Associate',
            'emp_position' => 'Engineer', 'emp_dept' => 'Production',
        ]])->post("/qdn/rca/{$this->qdnId}", $this->emptyRca())->assertRedirect();

        $this->assertTrue($this->rcaSubmitted());
    }

    public function test_blocked_user_is_told_which_check_failed(): void
    {
        $this->as('8002', 'Production Operator', 'Production')
            ->get("/qdn/rca/{$this->qdnId}")
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('canSubmit', false)
                ->where('submitBlockedReason', fn ($r) => str_contains($r, 'Production Operator')
                    && str_contains($r, 'approver 1, 2 or 3 of the Issued To employee (5001)')));
    }

    public function test_title_rule_matches_whole_words(): void
    {
        foreach (['Senior Engineer', 'Production Supervisor', 'Section Head - QA', 'Plant Manager'] as $title) {
            session(['emp_data' => ['emp_jobtitle' => $title, 'emp_position' => '1']]);
            $this->assertTrue(\App\Support\IssuedDepartmentAccess::hasRole(), $title);
        }
        foreach (['Engineering Technician', 'Operator', 'Line Leader'] as $title) {
            session(['emp_data' => ['emp_jobtitle' => $title, 'emp_position' => '1']]);
            $this->assertFalse(\App\Support\IssuedDepartmentAccess::hasRole(), $title);
        }
    }
}
