<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    public static function makeQdnTables(bool $withSystemStatus = true): void
    {
        if ($withSystemStatus) {
            Schema::create('system_status', function (Blueprint $t) {
                $t->id(); $t->string('status')->default('online'); $t->text('message')->nullable(); $t->timestamps();
            });
        }
        Schema::create('qdns', function (Blueprint $t) {
            $t->id();
            $t->string('qdn_no');
            $t->string('detection_area')->nullable();
            $t->string('nonconformity_name')->nullable();
            $t->string('classification')->nullable();
            $t->string('status');
            $t->string('issued_department')->nullable();
            $t->string('issued_by_employee_id')->nullable();
            foreach (['customer_name', 'lot_id', 'device_name', 'package_name', 'issued_by', 'capa_approval_status', 'capa_approved_by', 'capa_approval_remarks'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamp('capa_approved_at')->nullable();
            $t->unsignedInteger('capa_round')->default(1);
            // Containment / RCA / CAPA / QA columns the workflow writes.
            foreach (['containment_answer', 'containment_submitted_by', 'rca_submitted_by', 'capa_submitted_by',
                'capa_corrective_responsible_employee_id', 'capa_corrective_responsible_name', 'capa_corrective_status',
                'qa_capa_implemented', 'qa_verified_by', 'pe_disposition', 'issuing_department'] as $c) {
                $t->string($c)->nullable();
            }
            foreach (['containment_remarks', 'capa_corrective_what', 'qa_verification_remarks', 'details'] as $c) {
                $t->text($c)->nullable();
            }
            foreach (['containment_submitted_at', 'rca_submitted_at', 'capa_submitted_at', 'qa_verified_at'] as $c) {
                $t->timestamp($c)->nullable();
            }
            $t->date('capa_corrective_when')->nullable();
            $t->boolean('capa_containment_checked')->default(false);
            $t->boolean('capa_correction_checked')->default(false);
            $t->unsignedInteger('lot_qty')->nullable();
            $t->timestamps();
        });
        Schema::create('qdn_validations', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('qdn_id');
            $t->string('type')->default('validation');
            $t->boolean('is_valid')->default(true);
            $t->string('issued_to_employee_id')->nullable();
            $t->timestamps();
        });
        // One row per Issued To department (a QDN can have several).
        Schema::create('qdn_issued_departments', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('qdn_id');
            $t->unsignedSmallInteger('sort_order')->default(0);
            foreach (['issued_to_employee_id', 'issued_to_name', 'department', 'station', 'prodline', 'team',
                'rca_submitted_by', 'capa_corrective_responsible_employee_id', 'capa_corrective_responsible_name',
                'capa_corrective_status', 'capa_submitted_by'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamp('rca_submitted_at')->nullable();
            $t->boolean('capa_correction_checked')->default(false);
            $t->text('capa_corrective_what')->nullable();
            $t->date('capa_corrective_when')->nullable();
            $t->timestamp('capa_submitted_at')->nullable();
            $t->timestamps();
        });
        // Split Lot new lots (Qdn eager-loads splitLots).
        Schema::create('qdn_split_lots', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('qdn_id');
            $t->string('lot_id');
            $t->unsignedInteger('quantity');
            $t->unsignedInteger('sort_order')->default(0);
            $t->string('created_by')->nullable();
            $t->timestamps();
        });
    }

    /** One qdn_issued_departments row, as PE Validation creates it. */
    public static function addIssuedDepartment(int $qdnId, string $department, ?string $employeeId, int $sort = 0, array $extra = []): int
    {
        return DB::table('qdn_issued_departments')->insertGetId(array_merge([
            'qdn_id' => $qdnId, 'sort_order' => $sort, 'department' => $department,
            'issued_to_employee_id' => $employeeId, 'issued_to_name' => $employeeId ? "Emp {$employeeId}" : null,
            'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    public static function seedQdns(): void
    {
        $rows = [
            // qdn_no, area, nc, class, status, dept, issued_to, months ago
            ['QDN-0001', 'Wire Bond', 'Lifted Ball', 'Major', 'for_dept_rca_capa', 'Production', '1705', 0],
            ['QDN-0002', 'Die Attach', 'Epoxy Void', 'Minor', 'closed', 'Production', '1705', 1],
            ['QDN-0003', 'Mold', 'Lifted Ball', 'Critical', 'for_dept_rca_capa', 'Production', '1705', 3],
            ['QDN-0004', 'FVI', 'Scratch', 'Minor', 'issued', 'Production', '2001', 0],
            ['QDN-0005', 'FVI', 'Scratch', 'Minor', 'issued', 'Engineering', '3001', 0],
            ['QDN-0006', 'FVI', 'Scratch', 'Minor', 'pending_pe', 'Production', null, 0],
        ];
        foreach ($rows as $i => [$no, $area, $nc, $cls, $status, $dept, $to, $ago]) {
            $at = now()->subMonths($ago);
            $id = DB::table('qdns')->insertGetId([
                'qdn_no' => $no, 'detection_area' => $area, 'nonconformity_name' => $nc,
                'classification' => $cls, 'status' => $status, 'issued_department' => $dept,
                'created_at' => $at, 'updated_at' => $at,
            ]);
            if ($to) {
                DB::table('qdn_validations')->insert(['qdn_id' => $id, 'issued_to_employee_id' => $to, 'created_at' => $at, 'updated_at' => $at]);
                self::addIssuedDepartment($id, $dept, $to);
            }
        }
    }

    /** masterlist.employee_approver on in-memory SQLite. */
    public static function makeApproverTable(array $rows): void
    {
        config(['database.connections.masterlist' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('masterlist');
        Schema::connection('masterlist')->create('employee_approver', function (Blueprint $t) {
            $t->increments('id');
            $t->string('employid', 50);
            $t->string('approver1', 250)->nullable();
            $t->string('approver2', 250)->nullable();
            $t->string('approver3', 250)->nullable();
        });
        DB::connection('masterlist')->table('employee_approver')->insert($rows);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::makeQdnTables();
        self::seedQdns();
        // 1705 approves 2001 (as approver2) and 3001 (as approver1); nobody approves 1705's own QDNs here.
        self::makeApproverTable([
            ['employid' => '2001', 'approver1' => '9999', 'approver2' => '1705', 'approver3' => null],
            ['employid' => '3001', 'approver1' => '1705', 'approver2' => null, 'approver3' => null],
            ['employid' => '1705', 'approver1' => '9999', 'approver2' => null, 'approver3' => null],
        ]);
        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
    }

    private function as(string $jobTitle, string $empId = '1705'): static
    {
        return $this->withSession(['emp_data' => [
            'token' => 't', 'emp_id' => $empId, 'emp_name' => 'Juan Dela Cruz', 'emp_firstname' => 'Juan',
            'emp_jobtitle' => $jobTitle, 'emp_dept' => 'Production', 'emp_position' => '1',
        ]]);
    }

    public function test_non_approver_sees_own_charts_but_no_approver_table(): void
    {
        $this->as('Production Supervisor', '2001')->get('/' . env('APP_NAME', ''))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Dashboard')
                ->where('isLeader', false)
                ->where('departmentQdns', null)
                ->where('personal.total', 1));
    }

    public function test_individual_charts(): void
    {
        $this->as('Operator')->get('/' . env('APP_NAME', ''))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Dashboard')
                ->where('personal.total', 3)
                ->where('personal.open', 2)
                ->where('personal.byClassification.Major', 1)
                ->where('personal.byClassification.Minor', 1)
                ->where('personal.byClassification.Critical', 1)
                ->where('personal.byNonconformity.0.label', 'Lifted Ball')
                ->where('personal.byNonconformity.0.total', 2)
                ->has('personal.byMonth', 12)
                ->where('personal.byMonth.11.total', 1)
                ->has('personal.recent', 3));
    }

    public function test_counts_qdns_i_issued(): void
    {
        // By employee id, plus an older QDN that only has the issuer's name.
        DB::table('qdns')->where('qdn_no', 'QDN-0004')->update(['issued_by_employee_id' => '1705', 'issued_by' => 'Juan Dela Cruz']);
        DB::table('qdns')->where('qdn_no', 'QDN-0005')->update(['issued_by_employee_id' => '1705']);
        DB::table('qdns')->where('qdn_no', 'QDN-0006')->update(['issued_by' => 'Juan Dela Cruz']);
        // Same name but a different employee id: not mine.
        DB::table('qdns')->where('qdn_no', 'QDN-0002')->update(['issued_by_employee_id' => '4004', 'issued_by' => 'Juan Dela Cruz']);

        $this->as('Operator')->get('/' . env('APP_NAME', ''))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('personal.issuedByMe', 3));

        $this->withSession(['emp_data' => [
            'token' => 't', 'emp_id' => '2001', 'emp_name' => 'Maria Santos', 'emp_firstname' => 'Maria',
            'emp_jobtitle' => 'Operator', 'emp_dept' => 'Production', 'emp_position' => '1',
        ]])->get('/' . env('APP_NAME', ''))
            ->assertInertia(fn (Assert $p) => $p->where('personal.issuedByMe', 0));
    }

    public function test_approver_sees_qdns_of_employees_they_approve(): void
    {
        // Job title no longer matters: 1705 is approver for 2001 and 3001.
        $this->as('Operator')->get('/' . env('APP_NAME', ''))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->where('isLeader', true)
                ->where('approveeCount', 2)
                ->where('departmentQdns.total', 2) // QDN-0004 (2001) + QDN-0005 (3001, other dept)
                ->where('departmentQdns.data.0.qdn_no', 'QDN-0005')
                ->has('departmentQdns.data.0.detection_area'));
    }

    public function test_approver_can_filter_table(): void
    {
        $this->as('Operator')->get('/' . env('APP_NAME', '') . '?search=QDN-0004')
            ->assertInertia(fn (Assert $p) => $p
                ->where('departmentQdns.total', 1)
                ->where('departmentQdns.data.0.qdn_no', 'QDN-0004'));
    }

    public function test_dept_approval_step_is_gone(): void
    {
        // Dept Approval was removed: its pages fall through to the 404 page
        // and nothing routes a QDN to for_dept_approval any more.
        $this->as('Operator')->get('/qdn/approval')
            ->assertInertia(fn (Assert $p) => $p->component('404'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('qdn.approval.index'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('qdn.approval.store'));
    }
}
