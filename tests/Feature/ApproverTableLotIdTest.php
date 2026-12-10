<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Main Dashboard "QDNs of Employees I Approve" table carries and searches Lot ID. */
class ApproverTableLotIdTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        DashboardTest::seedQdns();
        DashboardTest::makeApproverTable([
            ['employid' => '2001', 'approver1' => '1705', 'approver2' => null, 'approver3' => null],
        ]);
        DB::table('qdns')->where('qdn_no', 'QDN-0004')->update(['lot_id' => 'LOT-APPR-77']);
        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
        $this->withSession(['emp_data' => [
            'token' => 't', 'emp_id' => '1705', 'emp_name' => 'Juan', 'emp_firstname' => 'Juan',
            'emp_jobtitle' => 'Operator', 'emp_dept' => 'Production', 'emp_position' => '1',
        ]]);
    }

    public function test_approver_table_rows_carry_lot_id(): void
    {
        $this->get('/' . env('APP_NAME', ''))->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('departmentQdns.total', 1)
            ->where('departmentQdns.data.0.qdn_no', 'QDN-0004')
            ->where('departmentQdns.data.0.lot_id', 'LOT-APPR-77'));
    }

    public function test_approver_table_search_matches_lot_id(): void
    {
        $this->get('/' . env('APP_NAME', '') . '?search=APPR-77')->assertInertia(fn (Assert $p) => $p
            ->where('departmentQdns.total', 1)
            ->where('departmentQdns.data.0.lot_id', 'LOT-APPR-77'));

        $this->get('/' . env('APP_NAME', '') . '?search=NO-SUCH-LOT')->assertInertia(fn (Assert $p) => $p
            ->where('departmentQdns.total', 0));
    }
}
