<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One "Issued To" department on a QDN. A QDN can be issued to several
 * departments under the same QDN No (PE Validation picks one employee per
 * department). Each department answers its own RCA and CAPA, in any order
 * and at the same time as the others. The QDN goes on to PE / EE / QA /
 * Production approval once every row has both rca_submitted_at and
 * capa_submitted_at (see QdnWorkflowController::advanceIfAllDepartmentsDone).
 *
 * RCA cause rows (qdn_rca_causes) and CAPA correction rows
 * (qdn_capa_corrections) point back here through qdn_issued_department_id.
 */
class QdnIssuedDepartment extends Model
{
    protected $table = 'qdn_issued_departments';

    protected $fillable = [
        'qdn_id',
        'sort_order',
        'issued_to_employee_id',
        'issued_to_name',
        'department',
        'station',
        'prodline',
        'team',
        'rca_submitted_by',
        'rca_submitted_at',
        'capa_correction_checked',
        'capa_corrective_what',
        'capa_corrective_responsible_employee_id',
        'capa_corrective_responsible_name',
        'capa_corrective_when',
        'capa_corrective_status',
        'capa_submitted_by',
        'capa_submitted_at',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'rca_submitted_at' => 'datetime',
        'capa_submitted_at' => 'datetime',
        'capa_correction_checked' => 'boolean',
        'capa_corrective_when' => 'date',
    ];

    protected $appends = ['rca_done', 'capa_done'];

    public function qdn(): BelongsTo
    {
        return $this->belongsTo(Qdn::class);
    }

    public function rcaCauses(): HasMany
    {
        return $this->hasMany(QdnRcaCause::class)->orderBy('sort_order');
    }

    public function capaCorrections(): HasMany
    {
        return $this->hasMany(QdnCapaCorrection::class)->orderBy('round')->orderBy('sort_order');
    }

    public function getRcaDoneAttribute(): bool
    {
        return $this->rca_submitted_at !== null;
    }

    public function getCapaDoneAttribute(): bool
    {
        return $this->capa_submitted_at !== null;
    }
}
