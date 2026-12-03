<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FviOqaListTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        if (!Schema::hasColumn('qdns', 'lot_qty')) {
            Schema::table('qdns', fn(Blueprint $t) => $t->unsignedInteger('lot_qty')->nullable());
        }
        if (!Schema::hasTable('qdn_photos')) {
            Schema::create('qdn_photos', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('qdn_id');
                $t->string('path');
                $t->string('original_name')->nullable();
                $t->unsignedInteger('size')->nullable();
                $t->unsignedSmallInteger('sort_order')->default(0);
                $t->string('uploaded_by')->nullable();
                $t->timestamps();
            });
        }
        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
        $this->withSession(['emp_data' => ['token' => 't', 'emp_id' => '1705', 'emp_name' => 'Juan', 'emp_jobtitle' => 'Operator', 'emp_dept' => 'Production']]);
    }

    public function test_lists_only_fvi_and_oqa_with_tabs(): void
    {
        $fvi = $this->makeQdn(['qdn_no' => 'Q-1', 'detection_area' => 'Final Visual Inspection']);
        $this->makeQdn(['qdn_no' => 'Q-2', 'detection_area' => 'OQA']);
        $this->makeQdn(['qdn_no' => 'Q-3', 'detection_area' => 'Wire Bond']);
        DB::table('qdn_photos')->insert(['qdn_id' => $fvi, 'path' => 'x.jpg', 'sort_order' => 1]);

        $this->get('/qdn/fvi-oqa')->assertOk()->assertInertia(fn($p) => $p
            ->component('Qdn/FviOqa/Index')
            ->where('counts', ['all' => 2, 'fvi' => 1, 'oqa' => 1])
            ->has('qdns.data', 2));

        $this->get('/qdn/fvi-oqa?area=fvi')->assertInertia(fn($p) => $p
            ->has('qdns.data', 1)
            ->where('qdns.data.0.qdn_no', 'Q-1')
            ->where('qdns.data.0.area', 'fvi')
            ->where('qdns.data.0.photos_count', 1));

        $this->get('/qdn/fvi-oqa?area=oqa')->assertInertia(fn($p) => $p
            ->has('qdns.data', 1)
            ->where('qdns.data.0.qdn_no', 'Q-2')
            ->where('qdns.data.0.thumbnail', null));
    }

    public function test_open_closed_invalid_tabs(): void
    {
        $this->makeQdn(['qdn_no' => 'Q-O1', 'detection_area' => 'FVI', 'status' => 'pending_pe']);
        $this->makeQdn(['qdn_no' => 'Q-O2', 'detection_area' => 'OQA', 'status' => 'for_dept_rca']);
        $this->makeQdn(['qdn_no' => 'Q-C1', 'detection_area' => 'OQA', 'status' => 'closed']);
        $this->makeQdn(['qdn_no' => 'Q-I1', 'detection_area' => 'FVI', 'status' => 'invalid']);
        $this->makeQdn(['qdn_no' => 'Q-I2', 'detection_area' => 'OQA', 'status' => 'invalid_disposition']);
        $this->makeQdn(['qdn_no' => 'Q-X', 'detection_area' => 'Wire Bond', 'status' => 'closed']);

        // Open is the default and leaves out closed / invalid.
        $this->get('/qdn/fvi-oqa')->assertOk()->assertInertia(fn($p) => $p
            ->where('filters.state', 'open')
            ->where('stateCounts', ['open' => 2, 'closed' => 1, 'invalid' => 2])
            ->where('counts', ['all' => 2, 'fvi' => 1, 'oqa' => 1])
            ->has('qdns.data', 2)
            ->has('statusOptions', 8));

        $this->get('/qdn/fvi-oqa?state=closed')->assertInertia(fn($p) => $p
            ->has('qdns.data', 1)
            ->where('qdns.data.0.qdn_no', 'Q-C1')
            ->where('counts', ['all' => 1, 'fvi' => 0, 'oqa' => 1]));

        // Area tab narrows the state counts too.
        $this->get('/qdn/fvi-oqa?state=invalid&area=oqa')->assertInertia(fn($p) => $p
            ->has('qdns.data', 1)
            ->where('qdns.data.0.qdn_no', 'Q-I2')
            ->where('stateCounts', ['open' => 1, 'closed' => 1, 'invalid' => 1]));
    }

    public function test_status_filter_and_sorting(): void
    {
        $this->makeQdn(['qdn_no' => 'Q-B', 'detection_area' => 'OQA', 'status' => 'for_dept_rca', 'customer_name' => 'Beta']);
        $this->makeQdn(['qdn_no' => 'Q-A', 'detection_area' => 'FVI', 'status' => 'pending_pe', 'customer_name' => 'Alpha']);
        $this->makeQdn(['qdn_no' => 'Q-C', 'detection_area' => 'OQA', 'status' => 'for_dept_rca', 'customer_name' => 'Gamma']);

        $this->get('/qdn/fvi-oqa?status=for_dept_rca')->assertOk()->assertInertia(fn($p) => $p
            ->where('counts', ['all' => 2, 'fvi' => 0, 'oqa' => 2])
            ->where('stateCounts.open', 2)
            ->has('qdns.data', 2)
            ->where('filters.status', 'for_dept_rca'));

        // A status from another tab is ignored instead of emptying the list.
        $this->get('/qdn/fvi-oqa?status=closed')->assertInertia(fn($p) => $p
            ->has('qdns.data', 3)
            ->where('filters.status', null));

        $this->get('/qdn/fvi-oqa?sort=qdn_no&direction=asc')->assertInertia(fn($p) => $p
            ->where('qdns.data.0.qdn_no', 'Q-A')
            ->where('qdns.data.2.qdn_no', 'Q-C')
            ->where('filters.sort', 'qdn_no')
            ->where('filters.direction', 'asc'));

        $this->get('/qdn/fvi-oqa?sort=customer_name&direction=desc')->assertInertia(fn($p) => $p
            ->where('qdns.data.0.customer_name', 'Gamma'));

        // Unknown sort column falls back to newest first instead of erroring.
        $this->get('/qdn/fvi-oqa?sort=drop_table')->assertOk()->assertInertia(fn($p) => $p
            ->where('filters.sort', 'created_at'));
    }

    public function test_export_downloads_filtered_rows(): void
    {
        $this->makeQdn(['qdn_no' => 'Q-1', 'detection_area' => 'OQA', 'status' => 'closed', 'lot_qty' => 4321]);
        $this->makeQdn(['qdn_no' => 'Q-2', 'detection_area' => 'OQA', 'status' => 'pending_pe']);
        $this->makeQdn(['qdn_no' => 'Q-3', 'detection_area' => 'Wire Bond', 'status' => 'closed']);
        $this->makeQdn(['qdn_no' => 'Q-4', 'detection_area' => 'FVI', 'status' => 'invalid']);

        $csv = $this->get('/qdn/fvi-oqa/export?format=csv&state=closed')->assertOk()->streamedContent();
        $this->assertStringContainsString('QDN No', $csv);
        $this->assertStringContainsString('Q-1', $csv);
        $this->assertStringContainsString('Lot Qty', $csv);
        $this->assertStringContainsString('4321', $csv);
        $this->assertStringNotContainsString('Q-2', $csv);
        $this->assertStringNotContainsString('Q-3', $csv);
        $this->assertStringNotContainsString('Q-4', $csv);

        // Default export = Open tab.
        $csv = $this->get('/qdn/fvi-oqa/export?format=csv')->assertOk()->streamedContent();
        $this->assertStringContainsString('Q-2', $csv);
        $this->assertStringNotContainsString('Q-1', $csv);
        $this->assertStringNotContainsString('Q-4', $csv);

        if (class_exists(\ZipArchive::class)) {
            $res = $this->get('/qdn/fvi-oqa/export?area=oqa')->assertOk();
            $this->assertStringContainsString('.xlsx', (string) $res->headers->get('content-disposition'));
        }
    }

    private function makeQdn(array $attrs): int
    {
        return DB::table('qdns')->insertGetId($attrs + ['status' => 'pending_pe', 'created_at' => now(), 'updated_at' => now()]);
    }
}
