<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class QdnDashboardTabsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        // Columns the TELFORD compliance rollup reads that the shared test
        // schema doesn't create.
        foreach (['detected_at', 'lot_qty', 'pe_disposition', 'rca_validation_remarks', 'rca_validated_by',
                  'capa_corrective_what', 'qa_capa_implemented', 'qa_verified_by', 'nonconformity_id', 'customer_id',
                  'nonconformity_name', 'customer_name', 'device_name', 'detection_area', 'classification', 'issued_department', 'lot_id'] as $col) {
            if (!Schema::hasColumn('qdns', $col)) {
                Schema::table('qdns', fn (Blueprint $t) => $t->string($col)->nullable());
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
        $this->withSession(['emp_data' => ['token' => 't', 'emp_id' => '1705', 'emp_name' => 'Juan', 'emp_jobtitle' => 'Operator', 'emp_dept' => 'Production']]);
    }

    public function test_matching_filters_list_is_split_into_open_closed_invalid_tabs(): void
    {
        $this->makeQdn(['qdn_no' => 'Q-OPEN-1', 'status' => 'pending_pe', 'customer_name' => 'Acme']);
        $this->makeQdn(['qdn_no' => 'Q-OPEN-2', 'status' => 'for_dept_rca_capa', 'customer_name' => 'Acme']);
        $this->makeQdn(['qdn_no' => 'Q-QAV', 'status' => 'for_qa_verification', 'customer_name' => 'Acme']);
        $this->makeQdn(['qdn_no' => 'Q-CLOSED', 'status' => 'closed', 'customer_name' => 'Acme']);
        $this->makeQdn(['qdn_no' => 'Q-INV-1', 'status' => 'invalid', 'customer_name' => 'Acme']);
        $this->makeQdn(['qdn_no' => 'Q-INV-2', 'status' => 'invalid_disposition', 'customer_name' => 'Acme']);

        $this->get('/qdn/dashboard?group_by=customer')->assertOk()->assertInertia(fn ($p) => $p
            ->component('Qdn/Dashboard')
            ->where('qdnTabCounts', ['open' => 2, 'qa_verification' => 1, 'closed' => 1, 'invalid' => 2, 'overall' => 6])
            ->has('qdnTabs.open', 2)
            // For QA Verification has its own tab and is not on Open.
            ->has('qdnTabs.qa_verification', 1)
            ->where('qdnTabs.qa_verification.0.qdn_no', 'Q-QAV')
            ->has('qdnTabs.closed', 1)
            ->where('qdnTabs.closed.0.qdn_no', 'Q-CLOSED')
            ->has('qdnTabs.invalid', 2)
            // Overall: every status.
            ->has('qdnTabs.overall', 6)
            // Charts and the headline count leave out invalid QDNs.
            ->where('totalCount', 4)
            ->where('paretoData.0.label', 'Acme')
            ->where('paretoData.0.count', 4));
    }

    private function makeQdn(array $attrs): int
    {
        return DB::table('qdns')->insertGetId($attrs + ['status' => 'pending_pe', 'created_at' => now(), 'updated_at' => now()]);
    }
}
