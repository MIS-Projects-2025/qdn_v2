<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * New lots created when PE picks the "Split Lot" disposition on PE
 * Validation. Each row is one new lot ID and its quantity, entered in the
 * Split Lot modal (Qdn/Validate). The original lot stays on qdns.lot_id /
 * qdns.lot_qty; these are the lots split off from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qdn_split_lots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('qdn_id')->constrained('qdns')->cascadeOnDelete();
            $table->string('lot_id', 100);
            $table->unsignedInteger('quantity');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->string('created_by')->nullable();
            $table->timestamps();

            $table->index('lot_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qdn_split_lots');
    }
};
