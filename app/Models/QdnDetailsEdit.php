<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One saved edit of "Details of Non-Conformity / Failure Mode" on an open
 * QDN (old and new text, who, when). Saved by QdnDetailsController@update.
 */
class QdnDetailsEdit extends Model
{
    protected $table = 'qdn_details_edits';

    protected $fillable = [
        'qdn_id',
        'old_details',
        'new_details',
        'status_at_edit',
        'edited_by',
        'edited_by_employee_id',
    ];

    public function qdn(): BelongsTo
    {
        return $this->belongsTo(Qdn::class);
    }
}
