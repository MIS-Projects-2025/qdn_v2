<?php

namespace Tests\Feature;

use App\Http\Controllers\QdnDetailsController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Edit "Details of Non-Conformity / Failure Mode" while the QDN is open:
 * any signed-in employee, never once Closed / Invalid / Invalid
 * Disposition, and every save lands in qdn_details_edits.
 */
class QdnDetailsEditTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DashboardTest::makeQdnTables();
        Schema::create('qdn_details_edits', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('qdn_id');
            $t->longText('old_details')->nullable();
            $t->longText('new_details')->nullable();
            $t->string('status_at_edit')->nullable();
            $t->string('edited_by')->nullable();
            $t->string('edited_by_employee_id')->nullable();
            $t->timestamps();
        });
        $this->withoutMiddleware(\App\Http\Middleware\AuthMiddleware::class);
    }

    private function as(string $id, string $name, string $dept): void
    {
        $this->withSession(['emp_data' => ['token' => 't', 'emp_id' => $id, 'emp_name' => $name, 'emp_jobtitle' => 'Operator', 'emp_dept' => $dept]]);
    }

    private function qdn(string $status = 'for_containment'): int
    {
        return DB::table('qdns')->insertGetId([
            'qdn_no' => 'QDN-1', 'status' => $status, 'details' => '<p>old</p>',
            'issued_by' => 'Ana Reyes', 'issued_by_employee_id' => '1001',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_issuer_can_edit_open_qdn_and_it_is_audited(): void
    {
        $id = $this->qdn();
        $this->as('1001', 'Ana Reyes', 'Production');

        $this->getJson("/qdn/{$id}/details-edit")->assertOk()->assertJsonPath('can_edit', true);
        $this->post("/qdn/{$id}/details", ['details' => '<p style="text-align: center" onclick="x()">new <script>alert(1)</script></p>'])
            ->assertRedirect();

        $this->assertSame('<p style="text-align: center">new </p>', DB::table('qdns')->find($id)->details);
        $edit = DB::table('qdn_details_edits')->first();
        $this->assertSame('<p>old</p>', $edit->old_details);
        $this->assertSame('Ana Reyes', $edit->edited_by);
        $this->getJson("/qdn/{$id}/details-edit")->assertJsonCount(1, 'history');
    }

    public function test_pe_can_edit(): void
    {
        $id = $this->qdn('pending_pe');
        $this->as('2002', 'Pat PE', 'PE');

        $this->post("/qdn/{$id}/details", ['details' => '<p>by pe</p>'])->assertRedirect();
        $this->assertSame('<p>by pe</p>', DB::table('qdns')->find($id)->details);
    }

    public function test_any_signed_in_employee_can_edit_open_qdn(): void
    {
        $id = $this->qdn();
        $this->as('3003', 'Someone Else', 'Production');

        $this->getJson("/qdn/{$id}/details-edit")->assertJsonPath('can_edit', true);
        $this->post("/qdn/{$id}/details", ['details' => '<p>by anyone</p>'])->assertRedirect();
        $this->assertSame('<p>by anyone</p>', DB::table('qdns')->find($id)->details);
        $this->assertSame('3003', DB::table('qdn_details_edits')->first()->edited_by_employee_id);
    }

    public function test_locked_once_closed_or_invalid(): void
    {
        $this->as('1001', 'Ana Reyes', 'Production');
        foreach (QdnDetailsController::LOCKED_STATUSES as $status) {
            $id = $this->qdn($status);
            $this->getJson("/qdn/{$id}/details-edit")->assertJsonPath('can_edit', false);
            $this->post("/qdn/{$id}/details", ['details' => '<p>late</p>'])->assertForbidden();
        }
        $this->assertSame(0, DB::table('qdn_details_edits')->count());
    }

    public function test_blank_details_rejected(): void
    {
        $id = $this->qdn();
        $this->as('1001', 'Ana Reyes', 'Production');

        $this->post("/qdn/{$id}/details", ['details' => '<p></p>'])->assertSessionHasErrors('details');
    }
}
