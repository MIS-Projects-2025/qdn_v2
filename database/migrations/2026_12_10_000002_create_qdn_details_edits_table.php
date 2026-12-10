<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit trail for edits to "Details of Non-Conformity / Failure Mode"
 * (qdns.details) made after the QDN was created. One row per save, holding
 * the text before and after, who saved it and when. qdns.details always
 * holds the current text; these rows are history only.
 * Written by QdnDetailsController@update.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qdn_details_edits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('qdn_id')->constrained('qdns')->cascadeOnDelete();
            $table->longText('old_details')->nullable();
            $table->longText('new_details')->nullable();
            $table->string('status_at_edit', 50)->nullable();
            $table->string('edited_by')->nullable();
            $table->string('edited_by_employee_id', 50)->nullable();
            $table->timestamps();

            $table->index(['qdn_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qdn_details_edits');
    }
};
