<?php

namespace Tests\Feature;

use App\Models\Qdn;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The flow after PE Validation:
 *   PE issues to one or more departments -> Containment (Yes = lots, No =
 *   remarks) -> every department answers its own RCA and CAPA at the same
 *   time -> PE / EE / QA / Production approval (no Dept Approval).
 */
class IssuedDepartmentFlowTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        $this->makeWorkflowTables();
        $this->makeMasterlist();
        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
    }

    private function makeWorkflowTables(): void
    {
        Schema::create('qdn_rca_causes', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('qdn_id'); $t->unsignedBigInteger('qdn_issued_department_id')->nullable();
            $t->string('cause_type'); $t->unsignedBigInteger('reason_root_cause_id')->nullable(); $t->string('reason_root_cause_name')->nullable();
            $t->text('cause')->nullable(); $t->unsignedBigInteger('defect_source_id')->nullable(); $t->string('defect_source_name')->nullable();
            $t->json('issued_to')->nullable(); $t->string('responsible_employee_id')->nullable(); $t->string('responsible_employee_name')->nullable();
            $t->unsignedInteger('sort_order')->default(0); $t->timestamps();
        });
        Schema::create('qdn_capa_corrections', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('qdn_id'); $t->unsignedBigInteger('qdn_issued_department_id')->nullable();
            $t->unsignedInteger('round')->default(1);
            foreach (['activity', 'operator_employee_id', 'operator_employee_name', 'supervisor_employee_id', 'supervisor_employee_name', 'machine_num'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('qty_in')->nullable(); $t->integer('qty_out')->nullable(); $t->unsignedBigInteger('machine_id')->nullable();
            $t->date('work_date')->nullable(); $t->text('remarks')->nullable(); $t->unsignedInteger('sort_order')->default(0); $t->timestamps();
        });
        Schema::create('qdn_capa_containment_lots', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('qdn_id'); $t->unsignedInteger('round')->default(1);
            $t->dateTime('date_processed')->nullable(); $t->string('lot_id')->nullable(); $t->string('part_name')->nullable();
            $t->unsignedInteger('qty')->nullable(); $t->string('inspected_by_employee_id')->nullable(); $t->string('inspected_by_name')->nullable();
            $t->string('status')->nullable(); $t->text('remarks')->nullable(); $t->string('result_of_inspection')->nullable();
            $t->unsignedInteger('sort_order')->default(0); $t->timestamps();
        });
        Schema::create('qdn_capa_returns', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('qdn_id'); $t->unsignedInteger('round')->default(1); $t->string('stage');
            $t->string('returned_by')->nullable(); $t->dateTime('returned_at')->nullable(); $t->text('remarks')->nullable(); $t->timestamps();
        });
        Schema::create('qdn_cross_approvals', function (Blueprint $t) {
            $t->id(); $t->unsignedBigInteger('qdn_id'); $t->unsignedInteger('round')->default(1); $t->string('department_key', 10);
            $t->string('department_name')->nullable(); $t->string('approved_by_employee_id')->nullable(); $t->string('approved_by_name')->nullable();
            $t->string('approved_by_title')->nullable(); $t->text('remarks')->nullable(); $t->dateTime('approved_at'); $t->timestamps();
        });
        Schema::table('qdn_validations', function (Blueprint $t) {
            foreach (['issued_to_name', 'department', 'station', 'prodline', 'team', 'validated_by', 'remarks'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamp('validated_at')->nullable();
        });
        Schema::table('qdns', function (Blueprint $t) {
            foreach (['pe_disposition_remarks', 'pe_disposition_by'] as $c) {
                $t->string($c)->nullable();
            }
            $t->timestamp('pe_disposition_at')->nullable();
        });
    }

    /** masterlist employees: 2001 + 2002 Production, 3001 Equipment Engineering. */
    private function makeMasterlist(): void
    {
        DashboardTest::makeApproverTable([]);
        $db = DB::connection('masterlist');
        $schema = Schema::connection('masterlist');
        $db->getPdo()->sqliteCreateFunction('CONCAT_WS', fn ($sep, ...$parts) => implode($sep, array_filter($parts, fn ($p) => $p !== null && $p !== '')));
        $schema->create('employee_details', function (Blueprint $t) {
            $t->integer('employid')->primary(); $t->string('firstname')->nullable(); $t->string('middlename')->nullable();
            $t->string('lastname')->nullable(); $t->integer('accstatus')->default(1);
        });
        foreach ([
            ['department', 'dep_name', 'employee_department', 'department_id'],
            ['position', 'emp_position_name', 'employee_position', 'empposition_id'],
            ['position_level', 'position_level_name', 'employee_position_level', 'position_level_id'],
            ['station', 'station_name', 'employee_station', 'station_id'],
            ['prod_lines', 'pl_name', 'employee_production_line', 'prodline_id'],
            ['team', 'team_name', 'employee_team', 'team_id'],
        ] as [$lookup, $col, $pivot, $fk]) {
            $schema->create($lookup, fn (Blueprint $t) => [$t->id(), $t->string($col)]);
            $schema->create($pivot, fn (Blueprint $t) => [$t->id(), $t->integer('employid'), $t->integer($fk)]);
        }
        $stationTable = (new \App\Models\Lookups\Station)->getTable();
        if ($stationTable !== 'station') {
            $schema->rename('station', $stationTable);
        }
        $db->table('employee_details')->insert([
            ['employid' => 2001, 'firstname' => 'Ana', 'lastname' => 'Prod'],
            ['employid' => 2002, 'firstname' => 'Cara', 'lastname' => 'Prod'],
            ['employid' => 3001, 'firstname' => 'Ben', 'lastname' => 'Equip'],
        ]);
        $db->table('department')->insert([['id' => 1, 'dep_name' => 'Production'], ['id' => 2, 'dep_name' => 'Equipment Engineering']]);
        $db->table('prod_lines')->insert([['id' => 1, 'pl_name' => 'Line 3']]);
        $db->table('employee_department')->insert([
            ['employid' => 2001, 'department_id' => 1], ['employid' => 2002, 'department_id' => 1], ['employid' => 3001, 'department_id' => 2],
        ]);
        $db->table('employee_production_line')->insert([['employid' => 2001, 'prodline_id' => 1]]);
    }

    private function as(string $id, string $title, string $dept): static
    {
        return $this->withSession(['emp_data' => [
            'token' => 't', 'emp_id' => $id, 'emp_name' => "User {$id}", 'emp_jobtitle' => $title, 'emp_dept' => $dept, 'emp_position' => '1',
        ]]);
    }

    private function qdn(string $status, array $extra = []): int
    {
        return DB::table('qdns')->insertGetId(array_merge([
            'qdn_no' => '26-0000' . random_int(100, 999), 'status' => $status, 'classification' => 'Major',
            'customer_name' => 'ACME', 'lot_id' => 'LOT1', 'capa_round' => 1, 'created_at' => now(), 'updated_at' => now(),
        ], $extra));
    }

    private function qdnStatus(int $id): string
    {
        return DB::table('qdns')->where('id', $id)->value('status');
    }

    private function capa(string $what = 'Add a second check at wire bond'): array
    {
        return [
            'correction_checked' => false,
            'correction' => [],
            'corrective' => ['what' => $what, 'responsible_employee_id' => '2001', 'when' => '2026-12-20', 'status' => 'open'],
        ];
    }

    private function rca(): array
    {
        return ['event' => [], 'escape' => [], 'system' => []];
    }

    // -- PE Validation ---------------------------------------------------------

    public function test_pe_issues_one_qdn_to_two_departments_then_containment(): void
    {
        $id = $this->qdn(Qdn::STATUS_PENDING_PE);

        $this->as('1001', 'PE Engineer', 'Process Engineering')
            ->post("/pe/qdn/{$id}/validate", [
                'disposition' => 'rework',
                'issued_to' => [['employee_id' => '2001'], ['employee_id' => '3001']],
            ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(Qdn::STATUS_FOR_CONTAINMENT, $this->qdnStatus($id));
        $this->assertSame('Production', DB::table('qdns')->where('id', $id)->value('issued_department'));
        $rows = DB::table('qdn_issued_departments')->where('qdn_id', $id)->orderBy('sort_order')->get();
        $this->assertSame(['Production', 'Equipment Engineering'], $rows->pluck('department')->all());
        $this->assertSame('Line 3', $rows[0]->prodline);
    }

    public function test_pe_cannot_pick_two_people_from_the_same_department(): void
    {
        $id = $this->qdn(Qdn::STATUS_PENDING_PE);

        $this->as('1001', 'PE Engineer', 'Process Engineering')
            ->post("/pe/qdn/{$id}/validate", [
                'disposition' => 'rework',
                'issued_to' => [['employee_id' => '2001'], ['employee_id' => '2002']],
            ])->assertSessionHasErrors('issued_to.1.employee_id');

        $this->assertSame(Qdn::STATUS_PENDING_PE, $this->qdnStatus($id));
        $this->assertSame(0, DB::table('qdn_issued_departments')->count());
    }

    // -- Containment -------------------------------------------------------------

    public function test_containment_no_needs_remarks_and_opens_rca_capa(): void
    {
        $id = $this->qdn(Qdn::STATUS_FOR_CONTAINMENT, ['issued_department' => 'Production']);
        DashboardTest::addIssuedDepartment($id, 'Production', '2001');
        DashboardTest::addIssuedDepartment($id, 'Equipment Engineering', '3001', 1);

        // Listed for an Equipment Engineering supervisor too.
        $this->as('3100', 'EE Supervisor', 'Equipment Engineering')->get('/qdn/containment')
            ->assertInertia(fn (Assert $p) => $p->component('Qdn/Containment/Index')->has('qdns', 1)
                ->where('qdnCounts.containment', 1));

        // An operator can't submit.
        $this->as('2100', 'Production Operator', 'Production')
            ->post("/qdn/containment/{$id}", ['answer' => 'no', 'remarks' => 'x'])->assertForbidden();

        $this->as('2101', 'Production Supervisor', 'Production')
            ->post("/qdn/containment/{$id}", ['answer' => 'no', 'remarks' => ''])
            ->assertSessionHasErrors('remarks');
        $this->assertSame(Qdn::STATUS_FOR_CONTAINMENT, $this->qdnStatus($id));

        $this->as('2101', 'Production Supervisor', 'Production')
            ->post("/qdn/containment/{$id}", ['answer' => 'no', 'remarks' => 'Isolated unit, no other lots affected'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(Qdn::STATUS_FOR_DEPT_RCA_CAPA, $this->qdnStatus($id));
        $q = DB::table('qdns')->where('id', $id)->first();
        $this->assertSame('no', $q->containment_answer);
        $this->assertSame('Isolated unit, no other lots affected', $q->containment_remarks);
        $this->assertSame('User 2101', $q->containment_submitted_by);
    }

    public function test_containment_yes_needs_at_least_one_lot(): void
    {
        $id = $this->qdn(Qdn::STATUS_FOR_CONTAINMENT, ['issued_department' => 'Production']);
        DashboardTest::addIssuedDepartment($id, 'Production', '2001');
        $blank = ['lot_id' => '', 'part_name' => '', 'qty' => ''];

        $this->as('2101', 'Production Supervisor', 'Production')
            ->post("/qdn/containment/{$id}", ['answer' => 'yes', 'lots' => [$blank, $blank, $blank]])
            ->assertSessionHasErrors('lots');

        $this->as('2101', 'Production Supervisor', 'Production')
            ->post("/qdn/containment/{$id}", ['answer' => 'yes', 'lots' => [
                ['lot_id' => 'LOT2', 'part_name' => 'P1', 'qty' => 100, 'status' => 'done'],
                ['lot_id' => 'LOT3', 'qty' => 80],
                $blank,
            ]])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(Qdn::STATUS_FOR_DEPT_RCA_CAPA, $this->qdnStatus($id));
        $this->assertSame(['LOT2', 'LOT3'], DB::table('qdn_capa_containment_lots')->where('qdn_id', $id)->orderBy('sort_order')->pluck('lot_id')->all());
        $this->assertSame('yes', DB::table('qdns')->where('id', $id)->value('containment_answer'));
    }

    // -- RCA + CAPA in parallel ------------------------------------------------

    public function test_each_department_answers_rca_and_capa_at_the_same_time(): void
    {
        $id = $this->qdn(Qdn::STATUS_FOR_DEPT_RCA_CAPA, ['issued_department' => 'Production']);
        $prod = DashboardTest::addIssuedDepartment($id, 'Production', '2001');
        $ee = DashboardTest::addIssuedDepartment($id, 'Equipment Engineering', '3001', 1);

        // Both departments see the QDN in their RCA and CAPA queues.
        $this->as('3100', 'EE Supervisor', 'Equipment Engineering')->get('/qdn/capa')
            ->assertInertia(fn (Assert $p) => $p->has('qdns', 1)->where('qdns.0.dept_id', $ee)->where('qdnCounts.capa', 1)->where('qdnCounts.rca', 1));

        // Production submits CAPA before RCA -- allowed.
        $this->as('2101', 'Production Supervisor', 'Production')
            ->post("/qdn/capa/{$id}?dept={$prod}", $this->capa('Prod: retrain operators'))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(Qdn::STATUS_FOR_DEPT_RCA_CAPA, $this->qdnStatus($id));

        // Equipment Engineering can't answer for Production.
        $this->as('3100', 'EE Supervisor', 'Equipment Engineering')
            ->post("/qdn/rca/{$id}?dept={$prod}", $this->rca())->assertForbidden();

        $this->as('2101', 'Production Supervisor', 'Production')
            ->post("/qdn/rca/{$id}?dept={$prod}", $this->rca())->assertRedirect();
        // Production is done, Equipment Engineering isn't.
        $this->assertSame(Qdn::STATUS_FOR_DEPT_RCA_CAPA, $this->qdnStatus($id));
        $this->assertNull(DB::table('qdns')->where('id', $id)->value('rca_submitted_at'));

        $this->as('3100', 'EE Supervisor', 'Equipment Engineering')
            ->post("/qdn/rca/{$id}", $this->rca())->assertRedirect();
        $this->as('3100', 'EE Supervisor', 'Equipment Engineering')
            ->post("/qdn/capa/{$id}", $this->capa('Replace worn capillary'))->assertRedirect()->assertSessionHasNoErrors();

        // Every department has both -> straight to PE / EE / QA / Production approval.
        $this->assertSame(Qdn::STATUS_FOR_CROSS_APPROVAL, $this->qdnStatus($id));
        $q = DB::table('qdns')->where('id', $id)->first();
        $this->assertNotNull($q->rca_submitted_at);
        $this->assertNotNull($q->capa_submitted_at);
        $this->assertStringContainsString('Production: Prod: retrain operators', $q->capa_corrective_what);
        $this->assertStringContainsString('Equipment Engineering: Replace worn capillary', $q->capa_corrective_what);
        $this->assertSame('open', $q->capa_corrective_status);
    }

    public function test_capa_rejects_na_and_blank_answers(): void
    {
        $id = $this->qdn(Qdn::STATUS_FOR_DEPT_RCA_CAPA, ['issued_department' => 'Production']);
        $prod = DashboardTest::addIssuedDepartment($id, 'Production', '2001');
        $as = fn () => $this->as('2101', 'Production Supervisor', 'Production');

        foreach (['N/A', 'n/a', 'NA', 'n.a.', 'Not Applicable', '-'] as $na) {
            $as()->post("/qdn/capa/{$id}?dept={$prod}", $this->capa($na))->assertSessionHasErrors('corrective.what');
        }

        $blank = $this->capa();
        $blank['corrective']['when'] = '';
        $blank['corrective']['status'] = '';
        $as()->post("/qdn/capa/{$id}?dept={$prod}", $blank)->assertSessionHasErrors(['corrective.when', 'corrective.status']);

        $withNaRow = $this->capa();
        $withNaRow['correction_checked'] = true;
        $withNaRow['correction'] = [['activity' => 'N/A', 'qty_in' => 1]];
        $as()->post("/qdn/capa/{$id}?dept={$prod}", $withNaRow)->assertSessionHasErrors('correction.0.activity');

        $this->assertNull(DB::table('qdn_issued_departments')->where('id', $prod)->value('capa_submitted_at'));

        // A real answer goes through ("NA" inside a sentence is fine).
        $as()->post("/qdn/capa/{$id}?dept={$prod}", $this->capa('Re-check NA region bonds'))->assertSessionHasNoErrors();
        $this->assertNotNull(DB::table('qdn_issued_departments')->where('id', $prod)->value('capa_submitted_at'));
    }

    // -- Returns ----------------------------------------------------------------

    public function test_qa_no_reopens_capa_and_disapproval_reopens_rca_and_capa_for_every_department(): void
    {
        $done = ['rca_submitted_at' => now(), 'rca_submitted_by' => 'x', 'capa_submitted_at' => now(), 'capa_submitted_by' => 'x'];
        $id = $this->qdn(Qdn::STATUS_FOR_QA_VERIFICATION, ['issued_department' => 'Production']);
        DashboardTest::addIssuedDepartment($id, 'Production', '2001', 0, $done);
        DashboardTest::addIssuedDepartment($id, 'Equipment Engineering', '3001', 1, $done);

        $this->as('5001', 'QA Engineer', 'Quality Assurance')
            ->post("/qa/verification/{$id}", ['capa_implemented' => 'no', 'notes' => 'Not done on line 2'])->assertRedirect();

        $this->assertSame(Qdn::STATUS_FOR_DEPT_RCA_CAPA, $this->qdnStatus($id));
        $this->assertSame(2, (int) DB::table('qdns')->where('id', $id)->value('capa_round'));
        $rows = DB::table('qdn_issued_departments')->where('qdn_id', $id)->get();
        $this->assertTrue($rows->every(fn ($r) => $r->rca_submitted_at !== null && $r->capa_submitted_at === null));

        // Cross-approval disapproval reopens both.
        DB::table('qdns')->where('id', $id)->update(['status' => Qdn::STATUS_FOR_CROSS_APPROVAL]);
        DB::table('qdn_issued_departments')->where('qdn_id', $id)->update($done);

        $this->as('6001', 'PE Supervisor', 'Process Engineering')
            ->post("/qdn/cross-approval/{$id}/disapprove", ['remarks' => 'Root cause is wrong'])->assertRedirect();

        $this->assertSame(Qdn::STATUS_FOR_DEPT_RCA_CAPA, $this->qdnStatus($id));
        $rows = DB::table('qdn_issued_departments')->where('qdn_id', $id)->get();
        $this->assertTrue($rows->every(fn ($r) => $r->rca_submitted_at === null && $r->capa_submitted_at === null));
    }

    public function test_record_page_lists_every_department(): void
    {
        $id = $this->qdn(Qdn::STATUS_FOR_DEPT_RCA_CAPA, ['issued_department' => 'Production', 'containment_answer' => 'no', 'containment_remarks' => 'none needed']);
        DashboardTest::addIssuedDepartment($id, 'Production', '2001');
        DashboardTest::addIssuedDepartment($id, 'Equipment Engineering', '3001', 1);

        $this->as('2101', 'Production Supervisor', 'Production')->get("/qdn/records/{$id}")
            ->assertInertia(fn (Assert $p) => $p->component('Qdn/Records/Show')
                ->has('qdn.issued_departments', 2)
                ->where('qdn.issued_departments.1.department', 'Equipment Engineering')
                ->where('qdn.containment_answer', 'no'));
    }

    public function test_pe_rca_validation_step_is_gone(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('pe.rca.show'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('pe.rca.store'));
        $this->assertFalse(defined(Qdn::class . '::STATUS_FOR_PE_RCA_VALIDATION'));
        $this->assertArrayNotHasKey('for_pe_rca_validation', Qdn::STATUS_LABELS);
    }
}
