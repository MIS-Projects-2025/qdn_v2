<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * FVI / OQA Export: Details of Issuance + PE Validation columns, and the
 * QDN's photos embedded in the .xlsx ("Photo 1".."Photo N").
 */
class FviOqaExportDetailsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        foreach (['detected_at', 'machine_num', 'pe_disposition_by', 'pe_disposition_at', 'pe_disposition_remarks'] as $col) {
            if (!Schema::hasColumn('qdns', $col)) {
                Schema::table('qdns', fn (Blueprint $t) => $t->string($col)->nullable());
            }
        }
        foreach (['issued_to_name', 'department', 'station', 'prodline', 'team', 'validated_by', 'validated_at', 'remarks'] as $col) {
            if (!Schema::hasColumn('qdn_validations', $col)) {
                Schema::table('qdn_validations', fn (Blueprint $t) => $t->string($col)->nullable());
            }
        }
        if (!Schema::hasTable('qdn_photos')) {
            Schema::create('qdn_photos', function (Blueprint $t) {
                $t->id(); $t->unsignedBigInteger('qdn_id'); $t->string('path'); $t->string('original_name')->nullable();
                $t->unsignedInteger('size')->nullable(); $t->unsignedSmallInteger('sort_order')->default(0);
                $t->string('uploaded_by')->nullable(); $t->timestamps();
            });
        }
        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
        $this->withSession(['emp_data' => ['token' => 't', 'emp_id' => '1705', 'emp_name' => 'Juan', 'emp_jobtitle' => 'Operator', 'emp_dept' => 'Production']]);
    }

    private function seedFviQdn(): int
    {
        $id = DB::table('qdns')->insertGetId([
            'qdn_no' => 'Q-FVI', 'status' => 'for_containment', 'detection_area' => 'Final Visual Inspection',
            'customer_name' => 'Acme', 'lot_id' => 'LOT-9', 'lot_qty' => 1200, 'machine_num' => 'DA-02',
            'package_name' => '16 QFN', 'issued_by' => 'Ann Issuer', 'details' => '<p>Bad&nbsp;bond</p>',
            'pe_disposition' => 'split_lot', 'pe_disposition_by' => 'PE Ann', 'issued_department' => 'Production',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('qdn_validations')->insert([
            'qdn_id' => $id, 'issued_to_employee_id' => '1705', 'validated_by' => 'PE Ann', 'remarks' => 'Split it',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DashboardTest::addIssuedDepartment($id, 'Production', '1705', 0, ['prodline' => 'PL1', 'station' => 'WB', 'team' => 'Team A']);
        DB::table('qdn_split_lots')->insert(['qdn_id' => $id, 'lot_id' => 'LOT-9A', 'quantity' => 600, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function test_csv_has_issuance_and_pe_validation_columns(): void
    {
        $this->seedFviQdn();
        $csv = $this->get('/qdn/fvi-oqa/export?format=csv')->assertOk()->streamedContent();

        foreach (['Package Type', 'Machine No', 'Details of Non-Conformity / Failure Mode', 'Issued To', 'Prod Line',
                  'PE Disposition', 'Split Lot - New Lots', 'Validated By', 'PE Validation Remarks'] as $heading) {
            $this->assertStringContainsString($heading, $csv);
        }
        foreach (['DA-02', '16 QFN', 'Bad bond', 'Ann Issuer', 'Emp 1705', 'PL1', 'Split Lot', 'LOT-9A (600)', 'WB', 'Team A', 'PE Ann', 'Split it'] as $value) {
            $this->assertStringContainsString($value, $csv);
        }
    }

    public function test_xlsx_embeds_photos(): void
    {
        if (!class_exists(\ZipArchive::class) || !function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('needs ext-zip and ext-gd');
        }
        Storage::fake('local');
        $id = $this->seedFviQdn();
        foreach ([1, 2] as $n) {
            $img = imagecreatetruecolor(800, 600);
            ob_start(); imagejpeg($img); $jpg = ob_get_clean();
            Storage::disk('local')->put("qdn-photos/{$id}/p{$n}.jpg", $jpg);
            DB::table('qdn_photos')->insert(['qdn_id' => $id, 'path' => "qdn-photos/{$id}/p{$n}.jpg", 'sort_order' => $n, 'created_at' => now(), 'updated_at' => now()]);
        }
        // Photo row pointing at a missing file is skipped, not an error.
        DB::table('qdn_photos')->insert(['qdn_id' => $id, 'path' => 'qdn-photos/missing.jpg', 'sort_order' => 3]);

        $res = $this->get('/qdn/fvi-oqa/export')->assertOk();
        $file = $res->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($file) === true);

        $this->assertNotFalse($zip->locateName('xl/media/image1.jpeg'));
        $this->assertNotFalse($zip->locateName('xl/media/image2.jpeg'));
        $this->assertFalse($zip->locateName('xl/media/image3.jpeg'));
        $drawing = $zip->getFromName('xl/drawings/drawing1.xml');
        $this->assertSame(2, substr_count($drawing, '<xdr:pic>'));
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        foreach (['Photo 1', 'Photo 2', 'Photo 3', 'Photo file not found on the server: missing.jpg',
                  'PE Disposition', 'LOT-9A (600)', '<drawing r:id="rId1"/>'] as $text) {
            $this->assertStringContainsString($text, $sheet);
        }
        // Shrunk to at most 600 px before embedding.
        [$w] = getimagesizefromstring($zip->getFromName('xl/media/image1.jpeg'));
        $this->assertLessThanOrEqual(600, $w);
        $zip->close();
    }

    /** Photo saved under storage/app (older Laravel "local" root), not on the disk's root. */
    public function test_xlsx_finds_photos_outside_the_disk_root(): void
    {
        if (!class_exists(\ZipArchive::class) || !function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('needs ext-zip and ext-gd');
        }
        Storage::fake('local');
        Storage::fake('public');
        $id = $this->seedFviQdn();
        $rel = "qdn-photos/{$id}/legacy-" . uniqid() . '.jpg';
        $abs = storage_path('app/' . $rel);
        @mkdir(dirname($abs), 0777, true);
        $img = imagecreatetruecolor(50, 40);
        imagejpeg($img, $abs);
        DB::table('qdn_photos')->insert(['qdn_id' => $id, 'path' => $rel, 'sort_order' => 1]);

        try {
            $file = $this->get('/qdn/fvi-oqa/export')->assertOk()->baseResponse->getFile()->getPathname();
            $zip = new \ZipArchive();
            $zip->open($file);
            $this->assertNotFalse($zip->locateName('xl/media/image1.jpeg'));
            $zip->close();
        } finally {
            @unlink($abs);
            @rmdir(dirname($abs));
        }
    }

    /** A .jpg upload that is really a PNG / WebP still ends up in the file. */
    public function test_xlsx_converts_other_formats(): void
    {
        if (!class_exists(\ZipArchive::class) || !function_exists('imagewebp')) {
            $this->markTestSkipped('needs ext-zip and GD WebP support');
        }
        Storage::fake('local');
        $id = $this->seedFviQdn();
        $img = imagecreatetruecolor(300, 200);
        ob_start(); imagewebp($img); $webp = ob_get_clean();
        Storage::disk('local')->put("qdn-photos/{$id}/w.jpg", $webp);
        DB::table('qdn_photos')->insert(['qdn_id' => $id, 'path' => "qdn-photos/{$id}/w.jpg", 'sort_order' => 1]);

        $file = $this->get('/qdn/fvi-oqa/export')->assertOk()->baseResponse->getFile()->getPathname();
        $zip = new \ZipArchive();
        $zip->open($file);
        $this->assertNotFalse($zip->locateName('xl/media/image1.jpeg'));
        $zip->close();
    }
}
