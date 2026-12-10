<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Lot ID is shown on the QDN record lists and the search boxes match it. */
class LotIdListTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        if (!Schema::hasTable('qdn_rca_causes')) {
            // Records list loads each QDN's failure modes from here.
            Schema::create('qdn_rca_causes', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('qdn_id'); $t->string('defect_source_name')->nullable();
                $t->unsignedSmallInteger('sort_order')->default(0); $t->timestamps();
            });
        }
        // Records page loads its filter dropdowns from these.
        $nc = new \App\Models\Nonconformity; $cu = new \App\Models\Customer;
        Schema::connection($nc->getConnectionName())->create($nc->getTable(), fn (Blueprint $t) => [$t->id(), $t->string('nonconformity_name')->nullable()]);
        Schema::connection($cu->getConnectionName())->create($cu->getTable(), fn (Blueprint $t) => [$t->id(), $t->string('customer_name')->nullable()]);
        Schema::create('telford_calendar', function (Blueprint $t) {
            $t->increments('id'); $t->string('cal_year', 45)->nullable(); $t->integer('cal_workweek')->nullable(); $t->date('cal_date')->nullable();
        });
        $this->withoutVite();
        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
        $this->withSession(['emp_data' => ['token' => 't', 'emp_id' => '1705', 'emp_name' => 'Juan', 'emp_jobtitle' => 'Operator', 'emp_dept' => 'Production']]);

        $this->makeQdn(['qdn_no' => 'Q-1', 'lot_id' => 'LOT-AAA111']);
        $this->makeQdn(['qdn_no' => 'Q-2', 'lot_id' => 'LOT-BBB222']);
    }

    public function test_records_search_matches_lot_id_and_rows_carry_it(): void
    {
        $this->get('/qdn/records?q=BBB2')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Qdn/Records/Index')
            ->has('qdns.data', 1)
            ->where('qdns.data.0.qdn_no', 'Q-2')
            ->where('qdns.data.0.lot_id', 'LOT-BBB222'));
    }

    public function test_records_can_sort_by_lot_id(): void
    {
        $this->get('/qdn/records?sort=lot_id&direction=asc')->assertInertia(fn ($p) => $p
            ->where('qdns.data.0.lot_id', 'LOT-AAA111')
            ->where('qdns.data.1.lot_id', 'LOT-BBB222'));
    }

    public function test_issued_list_carries_lot_id(): void
    {
        DB::table('qdns')->update(['status' => 'for_dept_rca_capa', 'issued_department' => 'Production']);
        foreach (DB::table('qdns')->pluck('id') as $id) {
            DashboardTest::addIssuedDepartment($id, 'Production', '2001');
        }

        $this->get('/department/qdn')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Qdn/IssuedIndex')
            ->has('qdns', 2)
            ->has('qdns.0.lot_id'));
    }

    private function makeQdn(array $attrs): int
    {
        return DB::table('qdns')->insertGetId($attrs + ['status' => 'pending_pe', 'created_at' => now(), 'updated_at' => now()]);
    }
}
