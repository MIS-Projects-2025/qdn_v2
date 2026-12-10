<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One new lot (lot ID + quantity) split off the QDN's original lot when PE
 * records the "Split Lot" disposition. Saved by PeValidationController@store.
 */
class QdnSplitLot extends Model
{
    protected $table = 'qdn_split_lots';

    protected $fillable = [
        'qdn_id',
        'lot_id',
        'quantity',
        'sort_order',
        'created_by',
    ];

    protected $casts = [
        'quantity' => 'integer',
        'sort_order' => 'integer',
    ];

    public function qdn(): BelongsTo
    {
        return $this->belongsTo(Qdn::class);
    }
}
