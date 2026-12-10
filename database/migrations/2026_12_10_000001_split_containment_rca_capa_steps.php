<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Containment, RCA and CAPA are three separate steps again:
 *
 *   for_containment -> for_dept_rca -> for_dept_capa -> for_cross_approval
 *
 * Moves every QDN off the combined for_dept_rca_capa step (added by
 * 2026_12_09_000001), and sends QDNs that were waiting for RCA through
 * Containment first:
 *
 *   - Containment not answered yet and RCA still open  -> for_containment
 *   - Containment not answered, RCA done (was at CAPA)  -> for_dept_capa
 *   - Containment answered, some department's RCA open -> for_dept_rca
 *   - Containment answered, every department's RCA done -> for_dept_capa
 *
 * The status ENUM already has every value (2026_12_09_000001 kept them).
 */
return new class extends Migration
{
    public function up(): void
    {
        $moved = ['for_containment' => [], 'for_dept_rca' => [], 'for_dept_capa' => []];

        $qdns = DB::table('qdns')->whereIn('status', ['for_dept_rca_capa', 'for_dept_rca'])
            ->get(['id', 'qdn_no', 'status', 'containment_submitted_at']);

        foreach ($qdns as $qdn) {
            $rcaOpen = DB::table('qdn_issued_departments')->where('qdn_id', $qdn->id)
                ->whereNull('rca_submitted_at')->exists();
            $hasDepts = DB::table('qdn_issued_departments')->where('qdn_id', $qdn->id)->exists();
            $rcaOpen = $rcaOpen || !$hasDepts;

            $target = match (true) {
                $qdn->containment_submitted_at === null && $rcaOpen => 'for_containment',
                $rcaOpen => 'for_dept_rca',
                default => 'for_dept_capa',
            };

            if ($target !== $qdn->status) {
                DB::table('qdns')->where('id', $qdn->id)->update(['status' => $target, 'updated_at' => now()]);
                $moved[$target][] = $qdn->qdn_no;
            }
        }

        foreach ($moved as $status => $nos) {
            if ($nos) {
                Log::info('QDN step split: ' . count($nos) . " QDN(s) moved to {$status} (" . implode(', ', $nos) . ').');
            }
        }
    }

    public function down(): void
    {
        DB::table('qdns')->whereIn('status', ['for_dept_rca', 'for_dept_capa'])
            ->update(['status' => 'for_dept_rca_capa', 'updated_at' => now()]);
    }
};
