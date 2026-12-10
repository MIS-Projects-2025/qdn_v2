<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * My Dashboard and QDN Dashboard "QDNs Matching Filters": Machine No,
 * Package Type, Department, Prod Line columns and the View / Update action
 * (App\Support\QdnListColumns, QdnNextStep), and the dashboard export's
 * Details of Issuance + PE Validation columns.
 */
class DashboardListActionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        foreach (['detected_at', 'lot_qty', 'pe_disposition', 'rca_validation_remarks', 'rca_validated_by',
                  'capa_corrective_what', 'qa_capa_implemented', 'qa_verified_by', 'nonconformity_id', 'customer_id',
                  'nonconformity_name', 'customer_name', 'device_name', 'detection_area', 'classification',
                  'issued_department', 'lot_id', 'package_name', 'machine_num', 'pe_disposition_by',
                  'pe_disposition_at', 'pe_disposition_remarks'] as $col) {
            if (!Schema::hasColumn('qdns', $col)) {
                Schema::table('qdns', fn (Blueprint $t) => $t->string($col)->nullable());
            }
        }
        foreach (['issued_to_name', 'department', 'station', 'prodline', 'team', 'validated_by', 'validated_at', 'remarks'] as $col) {
            if (!Schema::hasColumn('qdn_validations', $col)) {
                Schema::table('qdn_validations', fn (Blueprint $t) => $t->string($col)->nullable());
            }
        }
        if (!Schema::hasTable('qdn_capa_containment_lots')) {
            Schema::create('qdn_capa_containment_lots', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('qdn_id'); $t->unsignedSmallInteger('round')->default(1);
                $t->unsignedSmallInteger('sort_order')->default(0); $t->timestamps();
            });
        }
        if (!Schema::hasTable('qdn_rca_causes')) {
            Schema::create('qdn_rca_causes', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('qdn_id'); $t->string('cause_type')->nullable();
                $t->string('defect_source_name')->nullable(); $t->unsignedSmallInteger('sort_order')->default(0); $t->timestamps();
            });
        }
        if (!Schema::hasTable('qdn_cross_approvals')) {
            Schema::create('qdn_cross_approvals', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('qdn_id'); $t->unsignedInteger('round')->default(1);
                $t->string('department_key'); $t->timestamp('approved_at')->nullable(); $t->timestamps();
            });
        }
        foreach (['nonconformity_list' => 'nonconformity_name', 'customer_list' => 'customer_name'] as $table => $name) {
            if (!Schema::hasTable($table)) {
                Schema::create($table, function (Blueprint $t) use ($name) { $t->id(); $t->string($name)->nullable(); $t->timestamps(); });
            }
        }
        if (!Schema::hasTable('telford_calendar')) {
            Schema::create('telford_calendar', function (Blueprint $t) {
                $t->id(); $t->date('cal_date')->nullable(); $t->integer('cal_year')->nullable(); $t->integer('cal_workweek')->nullable();
            });
        }
        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
    }

    private function as(string $title, string $dept = 'Production'): self
    {
        return $this->withSession(['emp_data' => [
            'token' => 't', 'emp_id' => '1705', 'emp_name' => 'Juan', 'emp_jobtitle' => $title, 'emp_dept' => $dept,
        ]]);
    }

    /** QDN at For Dept RCA, issued to Production (1705) and Equipment Engineering. */
    private function seedRcaQdn(): array
    {
        $id = DB::table('qdns')->insertGetId([
            'qdn_no' => 'Q-RCA', 'status' => 'for_dept_rca', 'customer_name' => 'Acme', 'lot_id' => 'LOT-1',
            'machine_num' => 'WB-07', 'package_name' => '8 SOIC', 'issued_department' => 'Production',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('qdn_validations')->insert(['qdn_id' => $id, 'issued_to_employee_id' => '1705', 'created_at' => now(), 'updated_at' => now()]);
        $prod = DashboardTest::addIssuedDepartment($id, 'Production', '1705', 0, ['prodline' => 'PL1']);
        DashboardTest::addIssuedDepartment($id, 'Equipment Engineering', '9001', 1, ['prodline' => 'PL2']);

        DB::table('qdns')->insert([
            'qdn_no' => 'Q-CLOSED', 'status' => 'closed', 'customer_name' => 'Acme', 'issued_department' => 'Production',
            'created_at' => now()->subDay(), 'updated_at' => now(),
        ]);

        return [$id, $prod];
    }

    public function test_qdn_dashboard_rows_have_new_columns_and_update_for_who_can_act(): void
    {
        [$id, $prod] = $this->seedRcaQdn();

        $this->as('Production Supervisor')->get('/qdn/dashboard')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Qdn/Dashboard')
            ->where('qdnTabs.open.0.qdn_no', 'Q-RCA')
            ->where('qdnTabs.open.0.machine_num', 'WB-07')
            ->where('qdnTabs.open.0.package_name', '8 SOIC')
            ->where('qdnTabs.open.0.department', 'Production, Equipment Engineering')
            ->where('qdnTabs.open.0.prodline', 'PL1, PL2')
            ->where('qdnTabs.open.0.next_step.step', 'RCA (Production)')
            ->where('qdnTabs.open.0.next_step.url', route('qdn.rca.show', ['qdn' => $id, 'dept' => $prod]))
            // Closed: View only.
            ->where('qdnTabs.closed.0.next_step', null));

        // An Operator can't submit RCA: greyed Update with the reason.
        $this->as('Operator')->get('/qdn/dashboard')->assertOk()->assertInertia(fn ($p) => $p
            ->where('qdnTabs.open.0.next_step.can_act', false)
            ->where('qdnTabs.open.0.next_step.url', null)
            ->where('qdnTabs.open.0.next_step.reason', fn ($r) => str_contains($r, 'Supervisor, Engineer, Section Head, Manager')));
    }

    // Separate tests: CurrentEmployee / QdnNextStep cache per request with once().
    public function test_pending_pe_update_is_greyed_for_non_pe(): void
    {
        DB::table('qdns')->insert(['qdn_no' => 'Q-PE', 'status' => 'pending_pe', 'created_at' => now(), 'updated_at' => now()]);
        $this->as('Production Supervisor')->get('/qdn/dashboard')->assertInertia(fn ($p) => $p
            ->where('qdnTabs.open.0.qdn_no', 'Q-PE')
            ->where('qdnTabs.open.0.next_step.can_act', false)
            ->where('qdnTabs.open.0.next_step.reason', 'Only Process Engineering can do PE Validation and Assigning.'));
    }

    public function test_pending_pe_update_links_for_pe(): void
    {
        DB::table('qdns')->insert(['qdn_no' => 'Q-PE', 'status' => 'pending_pe', 'created_at' => now(), 'updated_at' => now()]);
        $this->as('PE Engineer', 'Process Engineering')->get('/qdn/dashboard')->assertInertia(fn ($p) => $p
            ->where('qdnTabs.open.0.next_step.can_act', true)
            ->where('qdnTabs.open.0.next_step.url', route('pe.qdn.show', DB::table('qdns')->where('qdn_no', 'Q-PE')->value('id'))));
    }

    /** Older QDN at Containment: Issued To only on qdn_validations, no qdn_issued_departments row. */
    public function test_containment_update_works_without_issued_department_row(): void
    {
        $id = DB::table('qdns')->insertGetId([
            'qdn_no' => 'Q-OLD', 'status' => 'for_containment', 'issued_department' => 'Production',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('qdn_validations')->insert([
            'qdn_id' => $id, 'issued_to_employee_id' => '1705', 'issued_to_name' => 'Juan', 'department' => 'Production',
            'prodline' => 'PL1', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->as('Production Supervisor')->get('/qdn/dashboard')->assertOk()->assertInertia(fn ($p) => $p
            ->where('qdnTabs.open.0.qdn_no', 'Q-OLD')
            ->where('qdnTabs.open.0.department', 'Production')
            ->where('qdnTabs.open.0.next_step.can_act', true)
            ->where('qdnTabs.open.0.next_step.url', route('qdn.containment.show', $id)));
    }

    public function test_my_dashboard_rows_have_new_columns_and_update(): void
    {
        [$id, $prod] = $this->seedRcaQdn();

        $this->as('Production Supervisor')->get(route('dashboard'))->assertOk()->assertInertia(fn ($p) => $p
            ->component('Dashboard')
            ->where('personal.recent.0.qdn_no', 'Q-RCA')
            ->where('personal.recent.0.machine_num', 'WB-07')
            ->where('personal.recent.0.package_name', '8 SOIC')
            ->where('personal.recent.0.department', 'Production, Equipment Engineering')
            ->where('personal.recent.0.prodline', 'PL1, PL2')
            ->where('personal.recent.0.next_step.url', route('qdn.rca.show', ['qdn' => $id, 'dept' => $prod])));
    }

    public function test_export_has_issuance_and_pe_validation_details(): void
    {
        $id = DB::table('qdns')->insertGetId([
            'qdn_no' => 'Q-EXP', 'status' => 'for_containment', 'customer_name' => 'Acme', 'lot_id' => 'LOT-9',
            'lot_qty' => 1200, 'machine_num' => 'DA-02', 'package_name' => '16 QFN', 'issued_by' => 'Ann Issuer',
            'details' => '<p>Bad&nbsp;bond</p><p>on unit 3</p>', 'pe_disposition' => 'split_lot',
            'pe_disposition_by' => 'PE Ann', 'pe_disposition_remarks' => 'Split it',
            'issued_department' => 'Production', 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('qdn_validations')->insert([
            'qdn_id' => $id, 'issued_to_employee_id' => '1705', 'validated_by' => 'PE Ann', 'remarks' => 'Split it',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DashboardTest::addIssuedDepartment($id, 'Production', '1705', 0, ['prodline' => 'PL1', 'station' => 'WB', 'team' => 'Team A']);
        DashboardTest::addIssuedDepartment($id, 'Equipment Engineering', '9001', 1, ['prodline' => 'PL2', 'station' => 'EE', 'team' => 'Team B']);
        DB::table('qdn_split_lots')->insert(['qdn_id' => $id, 'lot_id' => 'LOT-9A', 'quantity' => 600, 'created_at' => now(), 'updated_at' => now()]);

        $csv = $this->as('Operator')->get('/qdn/dashboard/export?format=csv')->assertOk()->streamedContent();

        foreach (['Lot Qty', 'Package Type', 'Machine No', 'Date & Time of Detection', 'Details of Non-Conformity / Failure Mode',
                  'Issued By', 'Issued To', 'Prod Line', 'PE Disposition', 'Split Lot - New Lots', 'Issued To Emp No',
                  'Station', 'Team Responsible', 'Validated By', 'Validated At', 'PE Validation Remarks'] as $heading) {
            $this->assertStringContainsString($heading, $csv);
        }
        foreach (['1200', 'DA-02', '16 QFN', 'Bad bond on unit 3', 'Ann Issuer', 'Emp 1705; Emp 9001', '"PL1, PL2"',
                  '"Production, Equipment Engineering"', 'Split Lot', 'LOT-9A (600)', '1705; 9001', 'WB; EE',
                  'Team A; Team B', 'PE Ann', 'Split it'] as $value) {
            $this->assertStringContainsString($value, $csv);
        }
        $this->assertStringNotContainsString('<p>', $csv);

        // Search box also matches the new columns.
        $this->assertStringContainsString('Q-EXP', $this->get('/qdn/dashboard/export?format=csv&q=PL2')->streamedContent());
        $this->assertStringNotContainsString('Q-EXP', $this->get('/qdn/dashboard/export?format=csv&q=nomatch')->streamedContent());
    }
}
