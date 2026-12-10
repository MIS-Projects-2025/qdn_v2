<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Reworks the flow after PE Validation:
 *
 *   pending_pe -> for_containment -> for_dept_rca_capa
 *   -> for_cross_approval -> for_qa_verification -> closed
 *
 * 1. Issued To can name several departments under one QDN No. Each one gets
 *    a qdn_issued_departments row and answers its own RCA and CAPA, in any
 *    order and at the same time as the other departments. The QDN moves on
 *    to PE / EE / QA / Production approval once every department has
 *    submitted both.
 * 2. Dept Approval is gone. QDNs sitting at for_dept_approval are moved on to
 *    for_cross_approval (their CAPA was already submitted).
 * 3. Containment is its own step right after PE Validation (Yes / No).
 *    Yes = lot rows in qdn_capa_containment_lots, No = containment_remarks.
 *
 * In-flight QDNs at for_dept_rca / for_dept_capa become for_dept_rca_capa,
 * with one qdn_issued_departments row built from their current Issued To.
 * They skip the new containment step (they are already past it).
 */
return new class extends Migration
{
    private const STATUSES = [
        'pending_pe', 'issued', 'invalid', 'for_containment', 'for_dept_rca_capa',
        // Legacy values kept in the ENUM so down() and old history rows stay valid.
        'for_dept_rca', 'for_dept_capa', 'for_dept_approval',
        'for_cross_approval', 'for_qa_verification', 'closed', 'invalid_disposition',
    ];

    private const OLD_STATUSES = [
        'pending_pe', 'issued', 'invalid', 'for_dept_rca',
        'for_dept_capa', 'for_dept_approval', 'for_cross_approval',
        'for_qa_verification', 'closed', 'invalid_disposition',
    ];

    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE `qdns` MODIFY `status` ENUM('" . implode("','", self::STATUSES) . "') NOT NULL DEFAULT 'pending_pe'"
            );
        }

        if (!Schema::hasTable('qdn_issued_departments')) {
            Schema::create('qdn_issued_departments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('qdn_id')->constrained('qdns')->cascadeOnDelete();
                $table->unsignedSmallInteger('sort_order')->default(0);

                // Issued To (masterlist snapshot, same fields as qdn_validations)
                $table->string('issued_to_employee_id')->nullable();
                $table->string('issued_to_name')->nullable();
                $table->string('department')->nullable();
                $table->string('station')->nullable();
                $table->string('prodline')->nullable();
                $table->string('team')->nullable();

                // RCA (rows in qdn_rca_causes.qdn_issued_department_id)
                $table->string('rca_submitted_by')->nullable();
                $table->timestamp('rca_submitted_at')->nullable();

                // CAPA (correction rows in qdn_capa_corrections.qdn_issued_department_id)
                $table->boolean('capa_correction_checked')->default(false);
                $table->text('capa_corrective_what')->nullable();
                $table->string('capa_corrective_responsible_employee_id')->nullable();
                $table->string('capa_corrective_responsible_name')->nullable();
                $table->date('capa_corrective_when')->nullable();
                $table->string('capa_corrective_status', 20)->nullable();
                $table->string('capa_submitted_by')->nullable();
                $table->timestamp('capa_submitted_at')->nullable();

                $table->timestamps();

                $table->index(['qdn_id', 'sort_order']);
                $table->index('department');
                $table->index('issued_to_employee_id');
            });
        }

        foreach (['qdn_rca_causes', 'qdn_capa_corrections'] as $child) {
            if (!Schema::hasColumn($child, 'qdn_issued_department_id')) {
                Schema::table($child, function (Blueprint $table) {
                    $table->unsignedBigInteger('qdn_issued_department_id')->nullable()->after('qdn_id');
                    $table->index('qdn_issued_department_id');
                });
            }
        }

        Schema::table('qdns', function (Blueprint $table) {
            if (!Schema::hasColumn('qdns', 'containment_answer')) {
                // 'yes' (lots in qdn_capa_containment_lots) or 'no' (containment_remarks)
                $table->string('containment_answer', 3)->nullable();
                $table->text('containment_remarks')->nullable();
                $table->string('containment_submitted_by')->nullable();
                $table->timestamp('containment_submitted_at')->nullable();
            }
        });

        $this->backfillIssuedDepartments();

        $toRcaCapa = DB::table('qdns')->whereIn('status', ['for_dept_rca', 'for_dept_capa'])->pluck('qdn_no')->all();
        DB::table('qdns')->whereIn('status', ['for_dept_rca', 'for_dept_capa'])
            ->update(['status' => 'for_dept_rca_capa', 'updated_at' => now()]);

        $toCross = DB::table('qdns')->where('status', 'for_dept_approval')->pluck('qdn_no')->all();
        DB::table('qdns')->where('status', 'for_dept_approval')
            ->update(['status' => 'for_cross_approval', 'updated_at' => now()]);

        if ($toRcaCapa || $toCross) {
            Log::info('QDN flow rework: ' . count($toRcaCapa) . ' QDN(s) moved to For Dept RCA / CAPA'
                . ($toRcaCapa ? ' (' . implode(', ', $toRcaCapa) . ')' : '')
                . '; ' . count($toCross) . ' QDN(s) moved from Dept Approval to PE / EE / QA / Production Approval'
                . ($toCross ? ' (' . implode(', ', $toCross) . ')' : '') . '.');
        }
    }

    /**
     * One qdn_issued_departments row for every QDN that already has an Issued
     * To (latest qdn_validations row), carrying over its RCA / CAPA fields,
     * and linking its existing RCA cause / correction rows to it.
     */
    private function backfillIssuedDepartments(): void
    {
        $qdns = DB::table('qdns')
            ->whereNotIn('status', ['pending_pe', 'invalid'])
            ->whereNotExists(fn ($q) => $q->from('qdn_issued_departments')->whereColumn('qdn_issued_departments.qdn_id', 'qdns.id'))
            ->get();

        foreach ($qdns as $qdn) {
            $validation = DB::table('qdn_validations')->where('qdn_id', $qdn->id)
                ->orderByDesc('created_at')->orderByDesc('id')->first();

            if (!$validation && !$qdn->issued_department) {
                continue;
            }

            $rcaOpen = $qdn->status === 'for_dept_rca';
            $capaOpen = in_array($qdn->status, ['for_dept_rca', 'for_dept_capa'], true);

            $id = DB::table('qdn_issued_departments')->insertGetId([
                'qdn_id' => $qdn->id,
                'sort_order' => 0,
                'issued_to_employee_id' => $validation->issued_to_employee_id ?? null,
                'issued_to_name' => $validation->issued_to_name ?? null,
                'department' => ($validation->department ?? null) ?: $qdn->issued_department,
                'station' => $validation->station ?? null,
                'prodline' => $validation->prodline ?? null,
                'team' => $validation->team ?? null,
                'rca_submitted_by' => $rcaOpen ? null : $qdn->rca_submitted_by,
                'rca_submitted_at' => $rcaOpen ? null : $qdn->rca_submitted_at,
                'capa_correction_checked' => (bool) ($qdn->capa_correction_checked ?? false),
                'capa_corrective_what' => $qdn->capa_corrective_what ?? null,
                'capa_corrective_responsible_employee_id' => $qdn->capa_corrective_responsible_employee_id ?? null,
                'capa_corrective_responsible_name' => $qdn->capa_corrective_responsible_name ?? null,
                'capa_corrective_when' => $qdn->capa_corrective_when ?? null,
                'capa_corrective_status' => $qdn->capa_corrective_status ?? null,
                'capa_submitted_by' => $capaOpen ? null : ($qdn->capa_submitted_by ?? null),
                'capa_submitted_at' => $capaOpen ? null : ($qdn->capa_submitted_at ?? null),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('qdn_rca_causes')->where('qdn_id', $qdn->id)->whereNull('qdn_issued_department_id')
                ->update(['qdn_issued_department_id' => $id]);
            DB::table('qdn_capa_corrections')->where('qdn_id', $qdn->id)->whereNull('qdn_issued_department_id')
                ->update(['qdn_issued_department_id' => $id]);
        }
    }

    public function down(): void
    {
        // QDNs in the new statuses go back to the closest old one.
        DB::table('qdns')->where('status', 'for_containment')->update(['status' => 'for_dept_rca']);
        foreach (DB::table('qdns')->where('status', 'for_dept_rca_capa')->get(['id']) as $qdn) {
            $rcaDone = DB::table('qdn_issued_departments')->where('qdn_id', $qdn->id)->whereNull('rca_submitted_at')->doesntExist();
            DB::table('qdns')->where('id', $qdn->id)->update(['status' => $rcaDone ? 'for_dept_capa' : 'for_dept_rca']);
        }

        Schema::table('qdns', function (Blueprint $table) {
            $table->dropColumn(['containment_answer', 'containment_remarks', 'containment_submitted_by', 'containment_submitted_at']);
        });

        foreach (['qdn_rca_causes', 'qdn_capa_corrections'] as $child) {
            Schema::table($child, function (Blueprint $table) {
                $table->dropIndex(['qdn_issued_department_id']);
                $table->dropColumn('qdn_issued_department_id');
            });
        }

        Schema::dropIfExists('qdn_issued_departments');

        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE `qdns` MODIFY `status` ENUM('" . implode("','", self::OLD_STATUSES) . "') NOT NULL DEFAULT 'pending_pe'"
            );
        }
    }
};
