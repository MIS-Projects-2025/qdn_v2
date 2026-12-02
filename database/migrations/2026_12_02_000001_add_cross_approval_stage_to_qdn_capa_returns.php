<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * qdn_capa_returns.stage was enum('approval', 'qa'). PE / EE / QA /
 * Production "Disapprove" logs a third kind of return, 'cross_approval'
 * (QdnCrossApprovalController@disapprove), so the enum needs it too.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('qdn_capa_returns') || DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("ALTER TABLE qdn_capa_returns MODIFY stage ENUM('approval', 'qa', 'cross_approval') NOT NULL");
    }

    public function down(): void
    {
        if (!Schema::hasTable('qdn_capa_returns') || DB::getDriverName() !== 'mysql') {
            return;
        }

        DB::table('qdn_capa_returns')->where('stage', 'cross_approval')->update(['stage' => 'approval']);
        DB::statement("ALTER TABLE qdn_capa_returns MODIFY stage ENUM('approval', 'qa') NOT NULL");
    }
};
