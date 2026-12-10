<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * QDN Dashboard "QDNs Matching Filters" Export Excel (qdn.dashboard.export).
 */
class QdnDashboardExportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        foreach (
            [
                'detected_at',
                'lot_qty',
                'pe_disposition',
                'rca_validation_remarks',
                'rca_validated_by',
                'capa_corrective_what',
                'qa_capa_implemented',
                'qa_verified_by',
                'nonconformity_id',
                'customer_id',
                'nonconformity_name',
                'customer_name',
                'device_name',
                'detection_area',
                'classification',
                'issued_department',
                'lot_id',
                'package_name'
            ] as $col
        ) {
            if (!Schema::hasColumn('qdns', $col)) {
                Schema::table('qdns', fn(Blueprint $t) => $t->string($col)->nullable());
            }
        }
        if (!Schema::hasTable('qdn_capa_containment_lots')) {
            Schema::create('qdn_capa_containment_lots', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('qdn_id');
                $t->unsignedSmallInteger('round')->default(1);
                $t->unsignedSmallInteger('sort_order')->default(0);
                $t->timestamps();
            });
        }
        if (!Schema::hasTable('qdn_rca_causes')) {
            Schema::create('qdn_rca_causes', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('qdn_id');
                $t->string('cause_type')->nullable();
                $t->string('defect_source_name')->nullable();
                $t->unsignedSmallInteger('sort_order')->default(0);
                $t->timestamps();
            });
        }
        foreach (['nonconformity_list' => 'nonconformity_name', 'customer_list' => 'customer_name'] as $table => $name) {
            if (!Schema::hasTable($table)) {
                Schema::create($table, function (Blueprint $t) use ($name) {
                    $t->id();
                    $t->string($name)->nullable();
                    $t->timestamps();
                });
            }
        }
        if (!Schema::hasTable('telford_calendar')) {
            Schema::create('telford_calendar', function (Blueprint $t) {
                $t->id();
                $t->date('cal_date')->nullable();
                $t->integer('cal_year')->nullable();
                $t->integer('cal_workweek')->nullable();
            });
        }
        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
        $this->withSession(['emp_data' => ['token' => 't', 'emp_id' => '1705', 'emp_name' => 'Juan', 'emp_jobtitle' => 'Operator', 'emp_dept' => 'Production']]);
    }

    public function test_export_follows_tab_filters_search_and_sort(): void
    {
        $this->makeQdn(['qdn_no' => 'Q-A', 'customer_name' => 'Acme', 'lot_id' => 'LOT-77', 'detection_area' => 'FVI']);
        $this->makeQdn(['qdn_no' => 'Q-B', 'customer_name' => 'Beta', 'detection_area' => 'FVI']);
        $this->makeQdn(['qdn_no' => 'Q-C', 'customer_name' => 'Acme', 'detection_area' => 'Wire Bond']);
        $this->makeQdn(['qdn_no' => 'Q-QAV', 'customer_name' => 'Acme', 'detection_area' => 'FVI', 'status' => 'for_qa_verification']);
        $this->makeQdn(['qdn_no' => 'Q-CL', 'customer_name' => 'Acme', 'detection_area' => 'FVI', 'status' => 'closed']);
        $this->makeQdn(['qdn_no' => 'Q-INV', 'customer_name' => 'Acme', 'detection_area' => 'FVI', 'status' => 'invalid']);

        // Default = Open tab, every open QDN.
        $csv = $this->get('/qdn/dashboard/export?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('QDN No', $csv);
        foreach (['Q-A', 'Q-B', 'Q-C'] as $no) {
            $this->assertStringContainsString($no, $csv);
        }
        $this->assertStringNotContainsString('Q-CL', $csv);
        $this->assertStringNotContainsString('Q-QAV', $csv);
        $this->assertStringNotContainsString('Q-INV', $csv);

        // Dashboard filter (detection_area[]) + search box (q) + sort.
        $csv = $this->get('/qdn/dashboard/export?format=csv&detection_area[]=FVI&q=acme')->assertOk()->streamedContent();
        $this->assertStringContainsString('Q-A', $csv);
        $this->assertStringContainsString('LOT-77', $csv);
        $this->assertStringNotContainsString('Q-B', $csv);
        $this->assertStringNotContainsString('Q-C,', $csv);

        $csv = $this->get('/qdn/dashboard/export?format=csv&sort=qdn_no&direction=asc')->assertOk()->streamedContent();
        $this->assertLessThan(strpos($csv, 'Q-B'), strpos($csv, 'Q-A'));
        $this->assertLessThan(strpos($csv, 'Q-C'), strpos($csv, 'Q-B'));

        // Status search matches the label the user sees.
        $csv = $this->get('/qdn/dashboard/export?format=csv&tab=closed&q=closed')->assertOk()->streamedContent();
        $this->assertStringContainsString('Q-CL', $csv);

        $csv = $this->get('/qdn/dashboard/export?format=csv&tab=invalid')->assertOk()->streamedContent();
        $this->assertStringContainsString('Q-INV', $csv);
        $this->assertStringNotContainsString('Q-A', $csv);

        // QA Verification tab: only For QA Verification.
        $csv = $this->get('/qdn/dashboard/export?format=csv&tab=qa_verification')->assertOk()->streamedContent();
        $this->assertStringContainsString('Q-QAV', $csv);
        $this->assertStringNotContainsString('Q-A,', $csv);
        $this->assertStringNotContainsString('Q-CL', $csv);

        // Overall tab: every status.
        $csv = $this->get('/qdn/dashboard/export?format=csv&tab=overall')->assertOk()->streamedContent();
        foreach (['Q-A', 'Q-B', 'Q-C', 'Q-QAV', 'Q-CL', 'Q-INV'] as $no) {
            $this->assertStringContainsString($no, $csv);
        }

        if (class_exists(\ZipArchive::class)) {
            $res = $this->get('/qdn/dashboard/export')->assertOk();
            $this->assertStringContainsString('.xlsx', (string) $res->headers->get('content-disposition'));
        }
    }

    private function makeQdn(array $attrs): int
    {
        return DB::table('qdns')->insertGetId($attrs + ['status' => 'pending_pe', 'created_at' => now(), 'updated_at' => now()]);
    }
}
