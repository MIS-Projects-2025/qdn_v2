<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Qdn extends Model
{
    // Default connection -- now qdn_new_db (via DB_DATABASE in .env),
    // alongside the copied customer_list/package_list/machine_list/
    // location_list/nonconformity_list, and your users/sessions tables.

    protected $fillable = [
        'qdn_no',
        'customer_id',
        'customer_name',
        'lot_id',
        'lot_qty',
        'device_name',
        'package_name',
        'machine_id',
        'machine_num',
        'location_id',
        'detection_area',
        'detected_at',
        'nonconformity_id',
        'nonconformity_name',
        'nonconformity_category',
        'classification',
        'details',
        'status',
        'issued_department',
        'issued_by',
        'issued_by_employee_id',
        'issuing_department',
        'rca_details',
        'rca_submitted_by',
        'rca_submitted_at',
        'rca_validated_by',
        'rca_validated_at',
        'rca_validation_remarks',
        'pe_disposition',
        'pe_disposition_remarks',
        'pe_disposition_by',
        'pe_disposition_at',
        'capa_details',
        'capa_submitted_by',
        'capa_submitted_at',
        'capa_approved_by',
        'capa_approved_at',
        'capa_approval_remarks',
        'capa_approval_status',
        'capa_round',
        'qa_verified_by',
        'qa_verified_at',
        'qa_verification_remarks',
        'qa_capa_implemented',
        'capa_containment_checked',
        'capa_correction_checked',
        'capa_corrective_what',
        'capa_corrective_responsible_employee_id',
        'capa_corrective_responsible_name',
        'capa_corrective_when',
        'capa_corrective_status',
        'containment_answer',
        'containment_remarks',
        'containment_submitted_by',
        'containment_submitted_at',
    ];

    // Split Lot disposition: the new lots PE entered in the Split Lot modal.
    // Always loaded so every page that shows the PE Validation section
    // (QdnDetailCard -> QdnValidationFields) gets them without each
    // controller having to load them.
    protected $with = ['splitLots'];

    protected $casts = [
        'detected_at' => 'datetime',
        'lot_qty' => 'integer',
        'nonconformity_category' => 'integer',
        'rca_submitted_at' => 'datetime',
        'rca_validated_at' => 'datetime',
        'pe_disposition_at' => 'datetime',
        'capa_submitted_at' => 'datetime',
        'capa_approved_at' => 'datetime',
        'qa_verified_at' => 'datetime',
        'capa_containment_checked' => 'boolean',
        'capa_correction_checked' => 'boolean',
        'capa_corrective_when' => 'date',
        'capa_round' => 'integer',
        'containment_submitted_at' => 'datetime',
    ];

    public const STATUS_PENDING_PE = 'pending_pe';
    // Legacy -- rows already in this state from before the workflow was
    // expanded.
    public const STATUS_ISSUED = 'issued';
    public const STATUS_INVALID = 'invalid';
    // Right after PE Validation (or Create QDN for Customer: Others): one of
    // the Issued To departments answers Containment -- Yes (first 3 lots)
    // or No (remarks). See QdnWorkflowController@containmentStore.
    public const STATUS_FOR_CONTAINMENT = 'for_containment';
    // After Containment: every Issued To department answers its own RCA
    // (qdn_issued_departments), at the same time. When all have submitted,
    // the QDN moves to STATUS_FOR_DEPT_CAPA.
    public const STATUS_FOR_DEPT_RCA = 'for_dept_rca';
    // Every Issued To department answers its own CAPA. When all have
    // submitted, the QDN moves to STATUS_FOR_CROSS_APPROVAL.
    public const STATUS_FOR_DEPT_CAPA = 'for_dept_capa';
    // Legacy -- the short-lived combined RCA / CAPA step. Migration
    // 2026_12_10_000001 moves every QDN off it. Kept for old labels only.
    public const STATUS_FOR_DEPT_RCA_CAPA = 'for_dept_rca_capa';
    // Legacy -- the Dept Approval step was removed; QDNs that were waiting
    // there were moved on to STATUS_FOR_CROSS_APPROVAL.
    public const STATUS_FOR_DEPT_APPROVAL = 'for_dept_approval';
    // After every department's RCA + CAPA: one Supervisor/Section
    // Head/Manager each from Process Engineering, Equipment Engineering, QA
    // and Production must approve. See QdnCrossApprovalController.
    public const STATUS_FOR_CROSS_APPROVAL = 'for_cross_approval';
    public const STATUS_FOR_QA_VERIFICATION = 'for_qa_verification';
    public const STATUS_CLOSED = 'closed';
    // PE's post-RCA disposition was "Invalid" (retired step), older QDNs only.
    public const STATUS_INVALID_DISPOSITION = 'invalid_disposition';

    public const STATUS_LABELS = [
        self::STATUS_PENDING_PE => 'For PE Validation and Assigning',
        self::STATUS_ISSUED => 'Issued',
        self::STATUS_INVALID => 'Invalid',
        self::STATUS_FOR_CONTAINMENT => 'For Containment',
        self::STATUS_FOR_DEPT_RCA_CAPA => 'For Dept RCA / CAPA',
        self::STATUS_FOR_DEPT_RCA => 'For Dept RCA',
        self::STATUS_FOR_DEPT_CAPA => 'For Dept CAPA',
        self::STATUS_FOR_DEPT_APPROVAL => 'For Dept Approval',
        self::STATUS_FOR_CROSS_APPROVAL => 'For PE / EE / QA / Production Approval',
        self::STATUS_FOR_QA_VERIFICATION => 'For QA Verification',
        self::STATUS_CLOSED => 'Closed',
        self::STATUS_INVALID_DISPOSITION => 'Invalid Disposition',
    ];

    // Containment answer (qdns.containment_answer).
    public const CONTAINMENT_YES = 'yes';
    public const CONTAINMENT_NO = 'no';

    // Statuses still moving through the workflow (not closed / invalid).
    // The legacy for_dept_rca / for_dept_capa / for_dept_approval values are
    // left out: migration 2026_12_09_000001 moves every QDN off them.
    public const OPEN_STATUSES = [
        self::STATUS_PENDING_PE,
        self::STATUS_ISSUED,
        self::STATUS_FOR_CONTAINMENT,
        self::STATUS_FOR_DEPT_RCA,
        self::STATUS_FOR_DEPT_CAPA,
        self::STATUS_FOR_CROSS_APPROVAL,
        self::STATUS_FOR_QA_VERIFICATION,
    ];

    /** config/qdn.php require_containment (.env QDN_REQUIRE_CONTAINMENT). */
    public static function containmentRequired(): bool
    {
        return (bool) config('qdn.require_containment', true);
    }

    /**
     * With Containment switched off, any code that sends a QDN to For
     * Containment (PE Validation, Create QDN for Customer: Others) sends it
     * to For Dept RCA instead.
     */
    protected static function booted(): void
    {
        static::saving(function (Qdn $qdn) {
            if ($qdn->status === self::STATUS_FOR_CONTAINMENT && $qdn->isDirty('status') && !self::containmentRequired()) {
                $qdn->status = self::STATUS_FOR_DEPT_RCA;
            }
        });
    }

    public function statusLabel(): string
    {
        return self::STATUS_LABELS[$this->status] ?? $this->status;
    }

    // PE Disposition -- exactly one of these six, now recorded upfront on
    // PeValidationController@store (PE only reviews a QDN once). The old
    // post-RCA PE step (for_pe_rca_validation) has been removed entirely;
    // migration 2026_12_09_000001 moves any QDN still there to Dept RCA / CAPA.
    // DISPOSITION_INVALID closes the QDN immediately (STATUS_INVALID);
    // everything else routes it to the selected employee's department for
    // RCA, then straight to CAPA once RCA is submitted.
    public const DISPOSITION_REWORK = 'rework';
    public const DISPOSITION_SPLIT_LOT = 'split_lot';
    public const DISPOSITION_SHUTDOWN = 'shutdown';
    public const DISPOSITION_SHIPBACK = 'shipback';
    public const DISPOSITION_USE_AS_IS = 'use_as_is';
    public const DISPOSITION_INVALID = 'invalid';

    public const DISPOSITIONS = [
        self::DISPOSITION_REWORK,
        self::DISPOSITION_SPLIT_LOT,
        self::DISPOSITION_SHUTDOWN,
        self::DISPOSITION_SHIPBACK,
        self::DISPOSITION_USE_AS_IS,
        self::DISPOSITION_INVALID,
    ];

    public const DISPOSITION_LABELS = [
        self::DISPOSITION_REWORK => 'Rework',
        self::DISPOSITION_SPLIT_LOT => 'Split Lot',
        self::DISPOSITION_SHUTDOWN => 'Shutdown',
        self::DISPOSITION_SHIPBACK => 'Shipback',
        self::DISPOSITION_USE_AS_IS => 'Use As Is',
        self::DISPOSITION_INVALID => 'Invalid',
    ];

    public function peDispositionLabel(): ?string
    {
        if (!$this->pe_disposition) {
            return null;
        }

        return self::DISPOSITION_LABELS[$this->pe_disposition] ?? $this->pe_disposition;
    }

    // Legacy Dept Approval decision (step removed) -- still shown on older
    // QDNs that went through it.
    public const CAPA_APPROVAL_STATUS_CORRECT = 'correct';
    public const CAPA_APPROVAL_STATUS_WRONG = 'wrong';

    // QA Verification's "Corrective Action implemented?" radio -- Yes
    // closes the QDN; No logs a QdnCapaReturn (stage=qa), bumps
    // capa_round, and reopens CAPA for every Issued To department. See
    // QdnWorkflowController@qaStore.
    public const QA_CAPA_IMPLEMENTED_YES = 'yes';
    public const QA_CAPA_IMPLEMENTED_NO = 'no';

    // Statuses "owned" by the Issued To departments (qdn_issued_departments).
    // Used by IssuedQdnController's "QDNs for My Department" page.
    public const DEPARTMENT_OWNED_STATUSES = [
        self::STATUS_FOR_CONTAINMENT,
        self::STATUS_FOR_DEPT_RCA,
        self::STATUS_FOR_DEPT_CAPA,
    ];

    // Every status a QDN can sit in once it's been routed to a department,
    // i.e. anything the receiving department should be able to see on its
    // "QDNs for My Department" page.
    public const DEPARTMENT_VISIBLE_STATUSES = [
        self::STATUS_ISSUED,
        self::STATUS_FOR_CONTAINMENT,
        self::STATUS_FOR_DEPT_RCA,
        self::STATUS_FOR_DEPT_CAPA,
        self::STATUS_FOR_CROSS_APPROVAL,
        self::STATUS_FOR_QA_VERIFICATION,
        self::STATUS_CLOSED,
        self::STATUS_INVALID_DISPOSITION,
    ];

    // Statuses a QDN can be in while PE reassigns one of its Issued To
    // departments. See QdnReassignController.
    public const REASSIGNABLE_STATUSES = [
        self::STATUS_FOR_CONTAINMENT,
        self::STATUS_FOR_DEPT_RCA,
        self::STATUS_FOR_DEPT_CAPA,
        self::STATUS_FOR_QA_VERIFICATION,
    ];

    // Same-connection relations now that qdns lives in qdn_db too.
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'machine_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id');
    }

    public function nonconformity(): BelongsTo
    {
        return $this->belongsTo(Nonconformity::class, 'nonconformity_id');
    }

    // The current "Issued To" record -- originally always the one-and-only
    // QdnValidation row, but a QDN can now pick up additional rows via
    // QdnReassignController (type=reassignment), so this resolves to the
    // most recent row of either type rather than an arbitrary one.
    public function validation(): HasOne
    {
        return $this->hasOne(QdnValidation::class)->latestOfMany();
    }

    // Full "Issued To" history, oldest first -- the original PE validation
    // plus every later reassignment. See Qdn/Reassign/Edit.jsx.
    public function validations(): HasMany
    {
        return $this->hasMany(QdnValidation::class)->orderBy('created_at');
    }

    // Every Issued To department on this QDN (one per department), in the
    // order PE picked them. Each answers its own RCA and CAPA.
    public function issuedDepartments(): HasMany
    {
        return $this->hasMany(QdnIssuedDepartment::class)->orderBy('sort_order')->orderBy('id');
    }

    /** "Production, Equipment Engineering" -- every Issued To department, or qdns.issued_department. */
    public function issuedDepartmentNames(): string
    {
        $names = $this->relationLoaded('issuedDepartments')
            ? $this->issuedDepartments->pluck('department')
            : $this->issuedDepartments()->pluck('department');
        $names = $names->filter()->unique()->values();

        return $names->isNotEmpty() ? $names->implode(', ') : (string) $this->issued_department;
    }

    /**
     * New lots split off the original lot when pe_disposition is split_lot.
     */
    public function splitLots(): HasMany
    {
        return $this->hasMany(QdnSplitLot::class)->orderBy('sort_order')->orderBy('id');
    }

    // Structured RCA -- Root Cause of Event / Escape / System Cause rows,
    // see QdnRcaCause::TYPE_* and QdnWorkflowController@rcaShow/rcaStore.
    public function rcaCauses(): HasMany
    {
        return $this->hasMany(QdnRcaCause::class)->orderBy('sort_order');
    }

    // Containment lots -- answered once, right after PE Validation, when
    // containment_answer is 'yes' (see QdnWorkflowController@containmentStore).
    // Older QDNs also have rows here from when Containment was part of CAPA
    // (capa_containment_checked).
    public function capaContainmentLots(): HasMany
    {
        return $this->hasMany(QdnCapaContainmentLot::class)->orderBy('round')->orderBy('sort_order');
    }

    // Structured CAPA -- Correction Action rows ("Rework Traveller"), only
    // meaningful when capa_correction_checked is true. Same full-history
    // note as capaContainmentLots() above.
    public function capaCorrections(): HasMany
    {
        return $this->hasMany(QdnCapaCorrection::class)->orderBy('round')->orderBy('sort_order');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(QdnPhoto::class)->orderBy('sort_order')->orderBy('id');
    }

    /**
     * Detection Areas that require JPG photos at Create QDN. Matched
     * case-insensitively as a substring of location_list.location_name,
     * so "FVI", "Final Visual Inspection" and "OQA Station 2" all count.
     */
    public const PHOTO_REQUIRED_AREAS = ['Final Visual Inspection', 'FVI', 'OQA'];

    public static function requiresPhotos(?string $detectionArea): bool
    {
        if (!$detectionArea) {
            return false;
        }
        foreach (self::PHOTO_REQUIRED_AREAS as $area) {
            if (stripos($detectionArea, $area) !== false) {
                return true;
            }
        }

        return false;
    }

    public function crossApprovals(): HasMany
    {
        return $this->hasMany(QdnCrossApproval::class)->orderBy('approved_at');
    }

    // Log of every "sent back" event -- QA Verification marking Corrective
    // Action Implemented? No, PE / EE / QA / Production disapproving, or
    // (older QDNs) Dept Approval marking a CAPA Wrong. See QdnCapaReturn.
    public function capaReturns(): HasMany
    {
        return $this->hasMany(QdnCapaReturn::class)->orderBy('created_at');
    }
}
