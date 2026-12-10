<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Details of Issuance: Issued To employee's production line comes from the
 * masterlist (employee_production_line -> prod_lines), falling back to the
 * prodline saved on the QDN.
 */
class IssuedToProductionLineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        Schema::table('qdn_validations', function (Blueprint $t) {
            foreach (['issued_to_name', 'department', 'station', 'prodline', 'team'] as $c) {
                $t->string($c)->nullable();
            }
        });

        config(['database.connections.masterlist' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('masterlist');
        $schema = Schema::connection('masterlist');
        $schema->create('employee_details', function (Blueprint $t) {
            $t->integer('employid')->primary();
            $t->string('firstname')->nullable();
            $t->string('middlename')->nullable();
            $t->string('lastname')->nullable();
            $t->integer('accstatus')->default(1);
        });
        $schema->create('prod_lines', fn (Blueprint $t) => [$t->id(), $t->string('pl_name')]);
        $schema->create('employee_production_line', fn (Blueprint $t) => [$t->id(), $t->integer('employid'), $t->integer('prodline_id')]);

        $db = DB::connection('masterlist');
        $db->table('employee_details')->insert([
            ['employid' => 1001, 'firstname' => 'Ana', 'middlename' => null, 'lastname' => 'Reyes', 'accstatus' => 1],
            ['employid' => 1002, 'firstname' => 'Ben', 'middlename' => null, 'lastname' => 'Santos', 'accstatus' => 1],
        ]);
        $db->table('prod_lines')->insert([['id' => 1, 'pl_name' => 'Line 3']]);
        $db->table('employee_production_line')->insert([['employid' => 1001, 'prodline_id' => 1]]);

        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
        $this->withSession(['emp_data' => ['token' => 't', 'emp_id' => '1705', 'emp_name' => 'Juan', 'emp_jobtitle' => 'Operator', 'emp_dept' => 'Production']]);
    }

    private function qdnIssuedTo(?string $employeeId, ?string $savedProdline = null): int
    {
        $id = DB::table('qdns')->insertGetId(['qdn_no' => 'QDN-1', 'status' => 'pending_rca', 'created_at' => now(), 'updated_at' => now()]);
        if ($employeeId) {
            DB::table('qdn_validations')->insert([
                'qdn_id' => $id, 'issued_to_employee_id' => $employeeId, 'issued_to_name' => 'Saved Name',
                'department' => 'Production', 'prodline' => $savedProdline, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $id;
    }

    public function test_production_line_comes_from_masterlist(): void
    {
        $id = $this->qdnIssuedTo('1001', 'Old Line');

        $this->getJson("/qdn/{$id}/issued-to-production-lines")
            ->assertOk()
            ->assertJsonCount(1, 'employees')
            ->assertJsonPath('employees.0.employee_id', '1001')
            ->assertJsonPath('employees.0.name', 'Ana Reyes')
            ->assertJsonPath('employees.0.production_line', 'Line 3');
    }

    public function test_falls_back_to_saved_prodline_when_masterlist_has_none(): void
    {
        $id = $this->qdnIssuedTo('1002', 'Line 7');

        $this->getJson("/qdn/{$id}/issued-to-production-lines")
            ->assertJsonPath('employees.0.production_line', 'Line 7');
    }

    public function test_empty_before_issued_to_is_set(): void
    {
        $id = $this->qdnIssuedTo(null);

        $this->getJson("/qdn/{$id}/issued-to-production-lines")
            ->assertOk()
            ->assertJsonCount(0, 'employees');
    }
}
