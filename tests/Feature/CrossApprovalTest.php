<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * PE / EE / QA approval after Dept Approval: first Supervisor / Section
 * Head / Manager per department wins; all three -> QA Verification.
 */
class CrossApprovalTest extends TestCase
{
    private int $qdnId;

    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        DashboardTest::makeApproverTable([
            ['employid' => '2001', 'approver1' => '1705', 'approver2' => null, 'approver3' => null],
        ]);
        // Relations the Show page eager-loads (empty is fine).
        foreach (['qdn_rca_causes', 'qdn_capa_containment_lots', 'qdn_capa_corrections', 'qdn_capa_returns'] as $table) {
            Schema::create($table, function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('qdn_id');
                $t->unsignedInteger('round')->default(1);
                $t->unsignedInteger('sort_order')->default(0);
                $t->timestamps();
            });
        }
        Schema::create('qdn_cross_approvals', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('qdn_id');
            $t->unsignedInteger('round')->default(1);
            $t->string('department_key', 10);
            $t->string('department_name')->nullable();
            $t->string('approved_by_employee_id')->nullable();
            $t->string('approved_by_name')->nullable();
            $t->string('approved_by_title')->nullable();
            $t->text('remarks')->nullable();
            $t->dateTime('approved_at');
            $t->timestamps();
            $t->unique(['qdn_id', 'round', 'department_key']);
        });

        $this->qdnId = DB::table('qdns')->insertGetId([
            'qdn_no' => 'QDN-0100',
            'status' => 'for_dept_approval',
            'issued_department' => 'Production',
            'classification' => 'Major',
            'capa_round' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('qdn_validations')->insert(['qdn_id' => $this->qdnId, 'issued_to_employee_id' => '2001', 'created_at' => now(), 'updated_at' => now()]);

        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
    }

    private function as(string $id, string $name, string $title, string $dept): static
    {
        return $this->withSession(['emp_data' => [
            'token' => 't',
            'emp_id' => $id,
            'emp_name' => $name,
            'emp_jobtitle' => $title,
            'emp_dept' => $dept,
            'emp_position' => '1',
        ]]);
    }

    private function qdnStatus(): string
    {
        return DB::table('qdns')->where('id', $this->qdnId)->value('status');
    }

    public function test_full_flow_first_approver_per_department_wins(): void
    {
        // Dept approver says Correct -> PE/EE/QA step (not QA Verification yet).
        $this->as('1705', 'Dept Mgr', 'Production Manager', 'Production')
            ->post("/qdn/approval/{$this->qdnId}", ['decision' => 'correct'])->assertRedirect();
        $this->assertSame('for_cross_approval', $this->qdnStatus());

        // Operator in PE can't approve.
        $this->as('3000', 'PE Op', 'Operator', 'Process Engineering')
            ->post("/qdn/cross-approval/{$this->qdnId}")->assertForbidden();

        // First PE supervisor approves.
        $this->as('3001', 'Ana PE', 'PE Supervisor', 'Process Engineering')
            ->post("/qdn/cross-approval/{$this->qdnId}", ['remarks' => 'ok'])->assertRedirect();

        // Second PE section head is told it's already approved; nothing new recorded.
        $this->as('3002', 'Ben PE', 'Section Head - PE', 'Process Engineering')
            ->post("/qdn/cross-approval/{$this->qdnId}")->assertSessionHas('error');
        $this->assertSame(1, DB::table('qdn_cross_approvals')->where('department_key', 'pe')->count());

        // Show page tells PE it's done and who did it; EE still can approve.
        $this->as('3002', 'Ben PE', 'Section Head - PE', 'Process Engineering')
            ->get("/qdn/cross-approval/{$this->qdnId}")
            ->assertInertia(fn(Assert $p) => $p->component('Qdn/CrossApproval/Show')
                ->where('canApprove', false)
                ->where('approvals.pe.approved', true)
                ->where('approvals.pe.approved_by', 'Ana PE')
                ->where('approvals.ee.approved', false));

        $this->as('4001', 'Carl EE', 'Equipment Engineering Manager', 'Equipment Engineering')
            ->post("/qdn/cross-approval/{$this->qdnId}")->assertRedirect();
        $this->assertSame('for_cross_approval', $this->qdnStatus());

        // QA (QMS counts as QA)
        $this->as('5001', 'Dina QA', 'QA Supervisor', 'Quality Management System')
            ->post("/qdn/cross-approval/{$this->qdnId}")->assertRedirect();
        $this->assertSame('for_cross_approval', $this->qdnStatus());

        // Production is the last one -> QA Verification.
        $this->as('6001', 'Eli Prod', 'Production Section Head', 'Production')
            ->post("/qdn/cross-approval/{$this->qdnId}")->assertRedirect();
        $this->assertSame('for_qa_verification', $this->qdnStatus());
        $this->assertSame(4, DB::table('qdn_cross_approvals')->where('qdn_id', $this->qdnId)->count());
    }

    public function test_queue_and_badge_for_department_still_pending(): void
    {
        DB::table('qdns')->where('id', $this->qdnId)->update(['status' => 'for_cross_approval']);

        $this->as('4001', 'Carl EE', 'Equipment Engineering Manager', 'Equipment Engineering')
            ->get('/qdn/cross-approval')
            ->assertInertia(fn(Assert $p) => $p->component('Qdn/CrossApproval/Index')
                ->where('myDepartmentKey', 'ee')
                ->has('qdns', 1)
                ->where('qdns.0.approvals.ee.approved', false)
                ->where('qdnCounts.crossApproval', 1)
                ->where('qdnRoles.crossApprovalDepartment', 'ee'));

        $this->as('4001', 'Carl EE', 'Equipment Engineering Manager', 'Equipment Engineering')
            ->post("/qdn/cross-approval/{$this->qdnId}");

        $this->as('4002', 'Dan EE', 'EE Supervisor', 'Equipment Engineering')
            ->get('/qdn/cross-approval')
            ->assertInertia(fn(Assert $p) => $p
                ->where('qdns.0.approvals.ee.approved', true)
                ->where('qdns.0.approvals.ee.approved_by', 'Carl EE')
                ->where('qdnCounts.crossApproval', 0));
    }

    public function test_back_to_a_stage_page_after_it_moved_on_redirects_to_record(): void
    {
        // QDN already left Dept Approval (e.g. Back pressed after approving).
        DB::table('qdns')->where('id', $this->qdnId)->update(['status' => 'for_cross_approval']);

        $this->as('1705', 'Dept Mgr', 'Production Manager', 'Production')
            ->get("/qdn/approval/{$this->qdnId}")
            ->assertRedirect("/qdn/records/{$this->qdnId}")
            ->assertSessionHas('success');
    }

    public function test_customer_others_adds_issuing_department_as_fifth_approver(): void
    {
        Schema::table('qdns', fn(Blueprint $t) => $t->string('issuing_department')->nullable());
        // Raised by Facilities, issued to Production, Customer: Others.
        DB::table('qdns')->where('id', $this->qdnId)->update([
            'status' => 'for_cross_approval',
            'customer_name' => 'Others',
            'issuing_department' => 'Facilities',
        ]);

        $this->as('7001', 'Fay Fac', 'Facilities Supervisor', 'Facilities')
            ->get('/qdn/cross-approval')
            ->assertInertia(fn(Assert $p) => $p
                ->where('myIssuingDepartment', 'Facilities')
                ->where('qdns.0.my_key', 'other')
                ->where('qdns.0.approvals.other.label', 'Facilities (Issuing Dept)')
                ->where('qdnCounts.crossApproval', 1)
                ->where('qdnRoles.crossApprovalDepartment', 'other'));

        // A supervisor of an unrelated department can't approve it.
        $this->as('8001', 'Gus HR', 'HR Supervisor', 'Human Resources')
            ->post("/qdn/cross-approval/{$this->qdnId}")->assertForbidden();
        $this->as('8001', 'Gus HR', 'HR Supervisor', 'Human Resources')
            ->get('/qdn/cross-approval')
            ->assertInertia(fn(Assert $p) => $p->where('qdnCounts.crossApproval', 0)->where('qdnRoles.crossApprovalDepartment', null));

        foreach (
            [
                ['3001', 'PE Supervisor', 'Process Engineering'],
                ['4001', 'EE Manager', 'Equipment Engineering'],
                ['5001', 'QA Supervisor', 'Quality Assurance'],
                ['6001', 'Production Manager', 'Production']
            ] as [$id, $title, $dept]
        ) {
            $this->as($id, $id, $title, $dept)->post("/qdn/cross-approval/{$this->qdnId}")->assertRedirect();
        }
        // Four fixed approvals are not enough: still waiting on Facilities.
        $this->assertSame('for_cross_approval', $this->qdnStatus());

        $this->as('7001', 'Fay Fac', 'Facilities Supervisor', 'Facilities')
            ->post("/qdn/cross-approval/{$this->qdnId}")->assertRedirect();
        $this->assertSame('for_qa_verification', $this->qdnStatus());
        $this->assertSame('other', DB::table('qdn_cross_approvals')->where('approved_by_employee_id', '7001')->value('department_key'));
    }

    public function test_no_fifth_approver_for_other_customers_or_fixed_issuing_department(): void
    {
        Schema::table('qdns', fn(Blueprint $t) => $t->string('issuing_department')->nullable());
        // Normal customer raised by Facilities: four approvers only.
        DB::table('qdns')->where('id', $this->qdnId)->update([
            'status' => 'for_cross_approval',
            'customer_name' => 'Acme',
            'issuing_department' => 'Facilities',
        ]);
        $this->as('3001', 'Ana PE', 'PE Supervisor', 'Process Engineering')
            ->get("/qdn/cross-approval/{$this->qdnId}")
            ->assertInertia(fn(Assert $p) => $p->has('approvals', 4)->missing('approvals.other'));
        $this->as('7001', 'Fay Fac', 'Facilities Supervisor', 'Facilities')
            ->post("/qdn/cross-approval/{$this->qdnId}")->assertForbidden();

        // Others raised by Production: Production already approves, no fifth card.
        DB::table('qdns')->where('id', $this->qdnId)->update(['customer_name' => 'Others', 'issuing_department' => 'Production']);
        $this->as('3001', 'Ana PE', 'PE Supervisor', 'Process Engineering')
            ->get("/qdn/cross-approval/{$this->qdnId}")
            ->assertInertia(fn(Assert $p) => $p->has('approvals', 4));
    }

    /** /qdn/records/{qdn} carries the CAPA returns and PE / EE / QA / Production approvals the record view shows. */
    public function test_record_view_includes_cross_approvals_and_capa_returns(): void
    {
        $qdnId = $this->qdnId;
        DB::table('qdns')->where('id', $qdnId)->update([
            'status' => 'for_cross_approval',
            'capa_round' => 2,
            'capa_approval_status' => 'correct',
            'capa_approved_by' => 'Dept Mgr',
        ]);
        DB::table('qdn_cross_approvals')->insert([
            [
                'qdn_id' => $qdnId,
                'round' => 1,
                'department_key' => 'pe',
                'department_name' => 'Process Engineering',
                'approved_by_name' => 'Old PE',
                'approved_at' => now()->subDay(),
                'created_at' => now(),
                'updated_at' => now()
            ],
            [
                'qdn_id' => $qdnId,
                'round' => 2,
                'department_key' => 'ee',
                'department_name' => 'Equipment Engineering',
                'approved_by_name' => 'Carl EE',
                'approved_at' => now(),
                'created_at' => now(),
                'updated_at' => now()
            ],
        ]);
        DB::table('qdn_capa_returns')->insert(['qdn_id' => $qdnId, 'round' => 1, 'created_at' => now(), 'updated_at' => now()]);

        $this->withSession(['emp_data' => [
            'token' => 't',
            'emp_id' => '9001',
            'emp_name' => 'Viewer',
            'emp_jobtitle' => 'Engineer',
            'emp_dept' => 'Quality Assurance',
            'emp_position' => '1',
        ]])->get("/qdn/records/{$qdnId}")
            ->assertOk()
            ->assertInertia(fn(Assert $p) => $p->component('Qdn/Records/Show')
                ->where('qdn.capa_approval_status', 'correct')
                ->has('qdn.capa_returns', 1)
                ->has('qdn.cross_approvals', 2)
                ->where('qdn.cross_approval_summary.ee.approved', true)
                ->where('qdn.cross_approval_summary.ee.approved_by', 'Carl EE')
                // Round 1's PE sign-off doesn't count for round 2.
                ->where('qdn.cross_approval_summary.pe.approved', false)
                ->where('qdn.cross_approval_summary.qa.approved', false)
                ->where('qdn.cross_approval_summary.prod.approved', false)
                ->etc());
    }

    public function test_disapprove_requires_reason_and_returns_qdn_to_rca(): void
    {
        Schema::drop('qdn_capa_returns');
        Schema::create('qdn_capa_returns', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('qdn_id');
            $t->unsignedInteger('round');
            $t->string('stage');
            $t->string('returned_by')->nullable();
            $t->dateTime('returned_at')->nullable();
            $t->longText('remarks')->nullable();
            $t->timestamps();
        });
        DB::table('qdns')->where('id', $this->qdnId)->update(['status' => 'for_cross_approval', 'capa_approval_status' => 'correct']);

        // PE approves first.
        $this->as('3001', 'Ana PE', 'PE Supervisor', 'Process Engineering')
            ->post("/qdn/cross-approval/{$this->qdnId}")->assertRedirect();

        // Operator can't disapprove.
        $this->as('3000', 'PE Op', 'Operator', 'Process Engineering')
            ->post("/qdn/cross-approval/{$this->qdnId}/disapprove", ['remarks' => 'no'])->assertForbidden();

        // PE already approved, so PE can't disapprove.
        $this->as('3002', 'Ben PE', 'Section Head - PE', 'Process Engineering')
            ->post("/qdn/cross-approval/{$this->qdnId}/disapprove", ['remarks' => 'no'])->assertSessionHas('error');
        $this->assertSame('for_cross_approval', $this->qdnStatus());

        // Show page offers Disapprove to QA (not yet approved), not to PE.
        $this->as('5001', 'Dina QA', 'QA Supervisor', 'Quality Management System')
            ->get("/qdn/cross-approval/{$this->qdnId}")
            ->assertInertia(fn(Assert $p) => $p->where('canDisapprove', true));
        $this->as('3002', 'Ben PE', 'Section Head - PE', 'Process Engineering')
            ->get("/qdn/cross-approval/{$this->qdnId}")
            ->assertInertia(fn(Assert $p) => $p->where('canDisapprove', false));

        // Reason is required.
        $this->as('5001', 'Dina QA', 'QA Supervisor', 'Quality Management System')
            ->post("/qdn/cross-approval/{$this->qdnId}/disapprove", ['remarks' => ''])->assertSessionHasErrors('remarks');
        $this->assertSame('for_cross_approval', $this->qdnStatus());

        // QA disapproves -> back to Issued To department for RCA, new round.
        $this->as('5001', 'Dina QA', 'QA Supervisor', 'Quality Management System')
            ->post("/qdn/cross-approval/{$this->qdnId}/disapprove", ['remarks' => 'Root cause is wrong'])
            ->assertRedirect('/qdn/cross-approval')->assertSessionHas('success');

        $qdn = DB::table('qdns')->where('id', $this->qdnId)->first();
        $this->assertSame('for_dept_rca', $qdn->status);
        $this->assertSame(2, (int) $qdn->capa_round);
        $this->assertNull($qdn->capa_approval_status);

        $return = DB::table('qdn_capa_returns')->where('qdn_id', $this->qdnId)->first();
        $this->assertSame('cross_approval', $return->stage);
        $this->assertSame(1, (int) $return->round);
        $this->assertSame('Root cause is wrong', $return->remarks);
        $this->assertStringContainsString('Dina QA', $return->returned_by);

        // Round 1 approvals stay as history; round 2 starts with none.
        $this->assertSame(1, DB::table('qdn_cross_approvals')->where('qdn_id', $this->qdnId)->where('round', 1)->count());

        // No longer at cross approval, so a second disapprove does nothing.
        $this->as('4001', 'Carl EE', 'Equipment Engineering Manager', 'Equipment Engineering')
            ->post("/qdn/cross-approval/{$this->qdnId}/disapprove", ['remarks' => 'x'])->assertSessionHas('error');
        $this->assertSame(1, DB::table('qdn_capa_returns')->count());
    }

    public function test_issuing_department_can_disapprove_customer_others_qdn(): void
    {
        Schema::drop('qdn_capa_returns');
        Schema::create('qdn_capa_returns', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('qdn_id');
            $t->unsignedInteger('round');
            $t->string('stage');
            $t->string('returned_by')->nullable();
            $t->dateTime('returned_at')->nullable();
            $t->longText('remarks')->nullable();
            $t->timestamps();
        });
        Schema::table('qdns', fn(Blueprint $t) => $t->string('issuing_department')->nullable());
        DB::table('qdns')->where('id', $this->qdnId)->update([
            'status' => 'for_cross_approval',
            'customer_name' => 'Others',
            'issuing_department' => 'Facilities',
        ]);

        $this->as('7001', 'Fay Fac', 'Facilities Supervisor', 'Facilities')
            ->get("/qdn/cross-approval/{$this->qdnId}")
            ->assertInertia(fn(Assert $p) => $p->where('canDisapprove', true));

        // Another non-fixed department can't.
        $this->as('8001', 'Gus HR', 'HR Supervisor', 'Human Resources')
            ->post("/qdn/cross-approval/{$this->qdnId}/disapprove", ['remarks' => 'no'])->assertForbidden();

        $this->as('7001', 'Fay Fac', 'Facilities Supervisor', 'Facilities')
            ->post("/qdn/cross-approval/{$this->qdnId}/disapprove", ['remarks' => 'Wrong lot'])->assertRedirect();
        $this->assertSame('for_dept_rca', $this->qdnStatus());
        $this->assertSame('cross_approval', DB::table('qdn_capa_returns')->value('stage'));
    }
}
