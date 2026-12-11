<?php

namespace App\Http\Controllers;

use App\Models\Defect;
use App\Models\Masterlist\Employee;
use App\Models\Machine;
use App\Models\Qdn;
use App\Models\QdnCapaContainmentLot;
use App\Models\QdnCapaCorrection;
use App\Models\QdnCapaReturn;
use App\Models\QdnIssuedDepartment;
use App\Models\QdnRcaCause;
use App\Models\ReasonRootCause;
use App\Support\CurrentEmployee;
use App\Support\IssuedDepartmentAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The workflow after PE Validation (PeValidationController@store), which
 * records PE's disposition and picks one Issued To employee per department:
 *
 *   for_containment -> for_dept_rca -> for_dept_capa -> for_cross_approval
 *   -> for_qa_verification -> closed
 *
 * - Containment (once per QDN): Yes = the first 3 lots (lot rows), No =
 *   remarks. Answered by anyone who can submit for one of the Issued To
 *   departments.
 * - RCA: every Issued To department (qdn_issued_departments) answers its
 *   own RCA, at the same time. When all have submitted, the QDN moves to CAPA.
 * - CAPA: every Issued To department answers its own CAPA, at the same
 *   time. When all have submitted, the QDN moves on to PE / EE / QA /
 *   Production approval (QdnCrossApprovalController).
 *   There is no Dept Approval step any more.
 * - QA Verification "No" reopens CAPA for every department; a PE / EE / QA /
 *   Production disapproval sends it back to RCA for every department.
 *
 * Who can view / submit for a department: see App\Support\IssuedDepartmentAccess.
 */
class QdnWorkflowController extends Controller
{
    private const SUMMARY_COLUMNS = [
        'id',
        'qdn_no',
        'lot_id',
        'customer_name',
        'device_name',
        'classification',
        'status',
        'issued_department',
        'created_at',
    ];

    /** Answers CAPA can't take: N/A, NA, n.a., Not Applicable, None, Nil, "-". */
    private const NOT_APPLICABLE_PATTERN = '/^\s*(n\s*\/\s*a|n\.?\s*a\.?|not\s+applicable|none|nil|-+)\s*$/i';

    private function assertIsQa(): void
    {
        if (!CurrentEmployee::isQa()) {
            throw new HttpException(403, 'Only Department: QA can access QA Verification.');
        }
    }

    /**
     * True if any of the given fields on a submitted containment/correction
     * row actually has a value, OR the row's `remarks` has real text once
     * the rich-text editor's empty-paragraph markup is stripped out. Used
     * to drop entirely-blank rows (e.g. the 3 pre-filled lot rows) before
     * they're saved.
     */
    private static function rowHasData(array $row, array $fields): bool
    {
        foreach ($fields as $field) {
            $value = $row[$field] ?? null;
            if ($value !== null && $value !== '') {
                return true;
            }
        }

        $remarks = trim(strip_tags($row['remarks'] ?? ''));

        return $remarks !== '';
    }

    public static function isNotApplicable($value): bool
    {
        if ($value === null || !is_scalar($value)) {
            return false;
        }
        $text = trim(html_entity_decode(strip_tags((string) $value)));

        return $text !== '' && preg_match(self::NOT_APPLICABLE_PATTERN, $text) === 1;
    }

    // -- Issued To department helpers ------------------------------------------

    /**
     * The Issued To department a RCA / CAPA page works on. ?dept=<id> picks
     * one (needed when the employee can see more than one department of the
     * same QDN); otherwise the first one the employee can see that still
     * has $openField empty, else the first one they can see.
     */
    private function resolveDepartment(Request $request, Qdn $qdn, string $openField): QdnIssuedDepartment
    {
        $qdn->loadMissing('issuedDepartments');
        $viewable = IssuedDepartmentAccess::viewableDepartments($qdn);
        // Customer: Others -- the issuer / Issued To employee may answer
        // from any department.
        $answerable = $qdn->issuedDepartments->filter(fn ($d) => IssuedDepartmentAccess::canAnswer($qdn, $d));
        $candidates = $viewable->merge($answerable)->unique('id')->sortBy('sort_order')->values();

        $wanted = $request->input('dept');
        if ($wanted !== null && $wanted !== '') {
            $dept = $candidates->firstWhere('id', (int) $wanted);
            if (!$dept) {
                throw new HttpException(403, 'This QDN was not issued to your department.');
            }

            return $dept;
        }

        $dept = $candidates->first(fn ($d) => $d->{$openField} === null) ?? $candidates->first();
        if (!$dept) {
            throw new HttpException(403, 'This QDN was not issued to your department.');
        }

        return $dept;
    }

    /**
     * Queue rows for RCA / CAPA: one row per (QDN, Issued To department) the
     * employee can see, where that department's $openField is still empty.
     */
    private static function stageStatus(string $openField): string
    {
        return $openField === 'rca_submitted_at' ? Qdn::STATUS_FOR_DEPT_RCA : Qdn::STATUS_FOR_DEPT_CAPA;
    }

    private function departmentQueue(string $openField): Collection
    {
        // Same per-department checks as the RCA / CAPA pages and the
        // dashboard's Update (IssuedDepartmentAccess::queueQdns).
        return IssuedDepartmentAccess::queueQdns(self::stageStatus($openField), $openField)
            ->flatMap(fn (Qdn $qdn) => IssuedDepartmentAccess::queueDepartments($qdn, $openField)
                ->map(fn (QdnIssuedDepartment $d) => [
                    'row_key' => "{$qdn->id}-{$d->id}",
                    'id' => $qdn->id,
                    'dept_id' => $d->id,
                    'qdn_no' => $qdn->qdn_no,
                    'lot_id' => $qdn->lot_id,
                    'customer_name' => $qdn->customer_name,
                    'device_name' => $qdn->device_name,
                    'classification' => $qdn->classification,
                    'status' => $qdn->status,
                    'issued_department' => $d->department,
                    'issued_to_name' => $d->issued_to_name,
                    'department_count' => $qdn->issuedDepartments->count(),
                    'created_at' => $qdn->created_at,
                ]))
            ->values();
    }

    /** Count for the sidebar badges -- same scope as departmentQueue() (QDNs, not rows). */
    public static function departmentQueueCount(string $openField): int
    {
        return IssuedDepartmentAccess::queueQdns(self::stageStatus($openField), $openField)->count();
    }

    /**
     * Containment queue (also used by the sidebar badge): a query over the
     * QDNs IssuedDepartmentAccess::queueQdns() picks, or null when none.
     */
    public static function containmentQueueQuery()
    {
        $ids = IssuedDepartmentAccess::queueQdns(Qdn::STATUS_FOR_CONTAINMENT)->pluck('id')->all();

        return $ids ? Qdn::query()->whereKey($ids)->where('status', Qdn::STATUS_FOR_CONTAINMENT) : null;
    }

    /** Short "Department: Name" list of every Issued To department, for the pages. */
    private static function departmentSummary(Qdn $qdn, ?QdnIssuedDepartment $current = null): array
    {
        return $qdn->issuedDepartments->map(fn (QdnIssuedDepartment $d) => [
            'id' => $d->id,
            'department' => $d->department,
            'issued_to_name' => $d->issued_to_name,
            'rca_done' => $d->rca_submitted_at !== null,
            'capa_done' => $d->capa_submitted_at !== null,
            'current' => $current?->id === $d->id,
        ])->values()->all();
    }

    private static function lastReturnPayload(?QdnCapaReturn $return): ?array
    {
        return $return ? [
            'stage' => $return->stage,
            'returned_by' => $return->returned_by,
            'returned_at' => optional($return->returned_at)->toIso8601String(),
            'remarks' => $return->remarks,
            'round' => $return->round,
        ] : null;
    }

    /**
     * Mirror the totals onto qdns (dashboard / exports read these) and move
     * the QDN on when every Issued To department has finished the current
     * step: For RCA -> For CAPA, For CAPA -> PE / EE / QA / Production
     * approval. Returns the new status when it moved, otherwise null.
     */
    private function advanceIfAllDepartmentsDone(Qdn $qdn): ?string
    {
        $qdn = Qdn::whereKey($qdn->id)->lockForUpdate()->firstOrFail();
        $depts = $qdn->issuedDepartments()->get();

        $this->syncQdnSummary($qdn, $depts);

        if ($depts->isEmpty()) {
            return null;
        }

        $next = match (true) {
            $qdn->status === Qdn::STATUS_FOR_DEPT_RCA
                && $depts->every(fn ($d) => $d->rca_submitted_at !== null) => Qdn::STATUS_FOR_DEPT_CAPA,
            $qdn->status === Qdn::STATUS_FOR_DEPT_CAPA
                && $depts->every(fn ($d) => $d->capa_submitted_at !== null) => Qdn::STATUS_FOR_CROSS_APPROVAL,
            default => null,
        };

        if ($next) {
            $qdn->update(['status' => $next]);
        }

        return $next;
    }

    /**
     * qdns.rca_submitted_* / capa_submitted_* are set once every department
     * has submitted (latest submission wins); the Corrective Action columns
     * combine every department's answer ("Department: what" when more than
     * one), so the dashboard, Corrective Action Tracker and exports keep
     * working off qdns.
     */
    private function syncQdnSummary(Qdn $qdn, Collection $depts): void
    {
        $rcaAll = $depts->isNotEmpty() && $depts->every(fn ($d) => $d->rca_submitted_at !== null);
        $capaAll = $depts->isNotEmpty() && $depts->every(fn ($d) => $d->capa_submitted_at !== null);
        $lastRca = $depts->sortByDesc('rca_submitted_at')->first();
        $lastCapa = $depts->sortByDesc('capa_submitted_at')->first();

        $answered = $depts->filter(fn ($d) => trim((string) $d->capa_corrective_what) !== '');
        $multi = $depts->count() > 1;
        $what = $answered->map(fn ($d) => $multi ? trim("{$d->department}: {$d->capa_corrective_what}") : $d->capa_corrective_what)
            ->implode("\n");
        $statuses = $answered->pluck('capa_corrective_status')->filter();

        $qdn->update([
            'rca_submitted_by' => $rcaAll ? $lastRca?->rca_submitted_by : null,
            'rca_submitted_at' => $rcaAll ? $lastRca?->rca_submitted_at : null,
            'capa_submitted_by' => $capaAll ? $lastCapa?->capa_submitted_by : null,
            'capa_submitted_at' => $capaAll ? $lastCapa?->capa_submitted_at : null,
            'capa_correction_checked' => $depts->contains(fn ($d) => (bool) $d->capa_correction_checked),
            'capa_corrective_what' => $what !== '' ? $what : null,
            'capa_corrective_responsible_employee_id' => $answered->first()?->capa_corrective_responsible_employee_id,
            'capa_corrective_responsible_name' => $answered->pluck('capa_corrective_responsible_name')->filter()->unique()->implode(', ') ?: null,
            'capa_corrective_when' => $answered->pluck('capa_corrective_when')->filter()->max(),
            'capa_corrective_status' => $statuses->isEmpty() ? null
                : ($statuses->every(fn ($s) => $s === 'done') && $answered->count() === $depts->count() ? 'done' : 'open'),
        ]);
    }

    // -- Containment ------------------------------------------------------------

    public function containmentIndex(): Response
    {
        $query = self::containmentQueueQuery();

        return Inertia::render('Qdn/Containment/Index', [
            'department' => CurrentEmployee::department(),
            'qdns' => $query
                ? $query->with('issuedDepartments')->orderBy('created_at')->get(self::SUMMARY_COLUMNS)
                    ->map(fn (Qdn $q) => array_merge($q->only(self::SUMMARY_COLUMNS), [
                        'issued_department' => $q->issuedDepartmentNames(),
                    ]))->values()
                : collect(),
        ]);
    }

    public function containmentShow(Qdn $qdn): Response
    {
        $qdn->load(['validation', 'issuedDepartments']);
        $this->assertCanViewQdn($qdn);
        $this->redirectIfNotAt($qdn, Qdn::STATUS_FOR_CONTAINMENT, 'Containment');

        return Inertia::render('Qdn/Containment/Show', [
            'qdn' => $qdn,
            'departments' => self::departmentSummary($qdn),
            'canSubmit' => IssuedDepartmentAccess::canAnswerContainment($qdn),
            'submitBlockedReason' => IssuedDepartmentAccess::containmentBlockReason($qdn),
        ]);
    }

    public function containmentStore(Request $request, Qdn $qdn): RedirectResponse
    {
        $qdn->load('issuedDepartments');
        $this->assertCanViewQdn($qdn);
        if (!IssuedDepartmentAccess::canAnswerContainment($qdn)) {
            throw new HttpException(403, IssuedDepartmentAccess::containmentBlockReason($qdn) ?? 'You can\'t submit Containment.');
        }
        abort_unless($qdn->status === Qdn::STATUS_FOR_CONTAINMENT, 409, 'This QDN is not currently awaiting Containment.');

        $data = $request->validate([
            'answer' => ['required', 'in:yes,no'],
            'remarks' => ['nullable', 'string', 'required_if:answer,no'],
            'lots' => ['array'],
            'lots.*.date_processed' => ['nullable', 'date'],
            'lots.*.lot_id' => ['nullable', 'string', 'max:255'],
            'lots.*.part_name' => ['nullable', 'string', 'max:255'],
            'lots.*.qty' => ['nullable', 'integer', 'min:0'],
            'lots.*.inspected_by_employee_id' => ['nullable', 'string'],
            'lots.*.status' => ['nullable', 'in:open,done'],
            'lots.*.remarks' => ['nullable', 'string'],
            'lots.*.result_of_inspection' => ['nullable', 'string', 'max:255'],
        ], [
            'answer.required' => 'Select Yes or No.',
            'remarks.required_if' => 'Enter the remarks (required when Containment is No).',
        ]);

        $isYes = $data['answer'] === Qdn::CONTAINMENT_YES;
        $lots = [];
        $errors = [];
        if ($isYes) {
            // Every lot row shown must be filled in completely (remove the
            // rows you don't need); N/A is not an answer.
            $labels = [
                'date_processed' => 'Date Processed',
                'lot_id' => 'Lot ID',
                'part_name' => 'Part Name',
                'qty' => 'Qty',
                'inspected_by_employee_id' => 'Inspected By',
                'status' => 'Status',
                'remarks' => 'Remarks',
                'result_of_inspection' => 'Result of Inspection',
            ];
            foreach ($data['lots'] ?? [] as $i => $row) {
                foreach ($labels as $field => $label) {
                    $value = $row[$field] ?? null;
                    $text = trim(html_entity_decode(strip_tags((string) $value)));
                    if ($text === '') {
                        $errors["lots.{$i}.{$field}"] = "Enter {$label}.";
                    } elseif (self::isNotApplicable($value)) {
                        $errors["lots.{$i}.{$field}"] = "N/A is not allowed in {$label}. Enter the actual answer.";
                    }
                }
                $lots[] = $row;
            }
            if (!$lots) {
                $errors['lots'] = 'Enter at least one lot when Containment is Yes.';
            } elseif ($errors) {
                $errors['lots'] = 'Fill in every field of every lot (remove the rows you don\'t need). N/A is not accepted.';
            }
        } else {
            $remarks = trim(html_entity_decode(strip_tags((string) ($data['remarks'] ?? ''))));
            if ($remarks === '') {
                $errors['remarks'] = 'Enter the remarks (required when Containment is No).';
            } elseif (self::isNotApplicable($remarks)) {
                $errors['remarks'] = 'N/A is not allowed in Remarks. Explain why no containment is needed.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        DB::transaction(function () use ($qdn, $data, $isYes, $lots) {
            $round = (int) ($qdn->capa_round ?: 1);
            QdnCapaContainmentLot::where('qdn_id', $qdn->id)->where('round', $round)->delete();

            foreach ($lots as $sortOrder => $row) {
                $employee = !empty($row['inspected_by_employee_id']) ? Employee::find($row['inspected_by_employee_id']) : null;
                QdnCapaContainmentLot::create([
                    'qdn_id' => $qdn->id,
                    'round' => $round,
                    'date_processed' => $row['date_processed'] ?? null,
                    'lot_id' => $row['lot_id'] ?? null,
                    'part_name' => $row['part_name'] ?? null,
                    'qty' => $row['qty'] ?? null,
                    'inspected_by_employee_id' => $row['inspected_by_employee_id'] ?? null,
                    'inspected_by_name' => $employee?->EMPLOYNAME,
                    'status' => $row['status'] ?? null,
                    'remarks' => $row['remarks'] ?? null,
                    'result_of_inspection' => $row['result_of_inspection'] ?? null,
                    'sort_order' => $sortOrder,
                ]);
            }

            $qdn->update([
                'containment_answer' => $data['answer'],
                'containment_remarks' => $isYes ? null : $data['remarks'],
                'containment_submitted_by' => CurrentEmployee::name(),
                'containment_submitted_at' => now(),
                'capa_containment_checked' => $isYes,
                'status' => Qdn::STATUS_FOR_DEPT_RCA,
            ]);
        });

        return redirect()
            ->route('qdn.containment.index')
            ->with('success', "Containment saved for QDN {$qdn->qdn_no}. RCA is now open for "
                . $qdn->issuedDepartmentNames() . '.');
    }

    private function assertCanViewQdn(Qdn $qdn): void
    {
        if (!IssuedDepartmentAccess::canViewQdn($qdn)) {
            throw new HttpException(403, 'This QDN was not issued to your department.');
        }
    }

    // -- Dept RCA ---------------------------------------------------------------

    public function rcaIndex(): Response
    {
        return Inertia::render('Qdn/Rca/Index', [
            'department' => CurrentEmployee::department(),
            'qdns' => $this->departmentQueue('rca_submitted_at'),
        ]);
    }

    public function rcaShow(Request $request, Qdn $qdn): Response
    {
        if (($qdn->status === Qdn::STATUS_FOR_DEPT_RCA && !$qdn->containment_submitted_at && Qdn::containmentRequired())
            || ($qdn->status === Qdn::STATUS_FOR_CONTAINMENT && !Qdn::containmentRequired())) {
            IssuedDepartmentAccess::sendSkippedContainmentBack();
            $qdn->refresh();
        }
        $this->redirectIfNotAt($qdn, Qdn::STATUS_FOR_DEPT_RCA, 'Dept RCA');
        $dept = $this->resolveDepartment($request, $qdn, 'rca_submitted_at');

        $qdn->load(['validation', 'capaReturns', 'capaContainmentLots', 'issuedDepartments.rcaCauses', 'issuedDepartments.capaCorrections']);
        $groups = $dept->rcaCauses()->get()->groupBy('cause_type');

        // Disapproved at PE / EE / QA / Production approval -- shown as a
        // banner so the department sees why RCA came back.
        $lastReturn = $qdn->capaReturns->last();
        $lastReturn = $lastReturn && $lastReturn->stage === QdnCapaReturn::STAGE_CROSS_APPROVAL ? $lastReturn : null;

        return Inertia::render('Qdn/Rca/Show', [
            'qdn' => $qdn,
            'dept' => $dept,
            'departments' => self::departmentSummary($qdn, $dept),
            'lastReturn' => self::lastReturnPayload($lastReturn),
            'canSubmit' => IssuedDepartmentAccess::canAnswer($qdn, $dept),
            'submitBlockedReason' => IssuedDepartmentAccess::blockReason($qdn, $dept),
            'event' => $this->causeRows($groups->get(QdnRcaCause::TYPE_EVENT)),
            'escape' => $this->causeRows($groups->get(QdnRcaCause::TYPE_ESCAPE)),
            'system' => $this->causeRows($groups->get(QdnRcaCause::TYPE_SYSTEM)),
            'reasonRootCauses' => ReasonRootCause::orderBy(ReasonRootCause::LABEL_COLUMN)
                ->get(['id', ReasonRootCause::LABEL_COLUMN])
                ->map(fn(ReasonRootCause $r) => ['id' => $r->id, 'label' => $r->label()])
                ->values(),
            'defects' => Defect::orderBy(Defect::LABEL_COLUMN)
                ->get(['id', Defect::LABEL_COLUMN])
                ->map(fn(Defect $d) => ['id' => $d->id, 'label' => $d->label()])
                ->values(),
        ]);
    }

    private function causeRows($rows): array
    {
        return collect($rows ?? [])
            ->map(fn(QdnRcaCause $r) => [
                'reason_root_cause_id' => $r->reason_root_cause_id,
                'cause' => $r->cause,
                'defect_source_id' => $r->defect_source_id,
                'responsible_employee_id' => $r->responsible_employee_id,
                // Name is stored alongside the id already (denormalized,
                // same as everything else on this row) -- sent along so
                // the EmployeeSearchSelect can render the existing
                // selection without a lookup round-trip when this RCA was
                // previously submitted and sent back for rework.
                'responsible_employee_name' => $r->responsible_employee_name,
                // "Issued To" list -- a JSON column on this row (cast to
                // array by QdnRcaCause), only ever populated when this
                // row's Source of Defect is "Man".
                'issued_to' => $r->issued_to ?? [],
            ])
            ->values()
            ->all();
    }

    public function rcaStore(Request $request, Qdn $qdn): RedirectResponse
    {
        abort_unless($qdn->status === Qdn::STATUS_FOR_DEPT_RCA, 409, 'This QDN is not currently awaiting RCA.');
        abort_unless($qdn->containment_submitted_at !== null || !Qdn::containmentRequired(), 409, 'Containment must be submitted before RCA.');
        $dept = $this->resolveDepartment($request, $qdn, 'rca_submitted_at');
        if (!IssuedDepartmentAccess::canAnswer($qdn, $dept)) {
            throw new HttpException(403, IssuedDepartmentAccess::blockReason($qdn, $dept) ?? IssuedDepartmentAccess::ruleSentence($dept));
        }

        $rowRules = [
            'reason_root_cause_id' => ['nullable'],
            'cause' => ['nullable', 'string'],
            'defect_source_id' => ['nullable'],
            'responsible_employee_id' => ['nullable', 'string'],
            'issued_to' => ['nullable', 'array'],
            'issued_to.*.employee_id' => ['nullable', 'string'],
        ];
        $rules = [];
        foreach (['event', 'escape', 'system'] as $group) {
            $rules[$group] = ['array'];
            foreach ($rowRules as $field => $rule) {
                $rules["{$group}.*.{$field}"] = $rule;
            }
        }
        $data = $request->validate($rules);

        $moved = DB::transaction(function () use ($qdn, $dept, $data) {
            $this->syncRcaCauses($qdn, $dept, QdnRcaCause::TYPE_EVENT, $data['event'] ?? []);
            $this->syncRcaCauses($qdn, $dept, QdnRcaCause::TYPE_ESCAPE, $data['escape'] ?? []);
            $this->syncRcaCauses($qdn, $dept, QdnRcaCause::TYPE_SYSTEM, $data['system'] ?? []);

            $dept->update([
                'rca_submitted_by' => CurrentEmployee::name(),
                'rca_submitted_at' => now(),
            ]);

            return $this->advanceIfAllDepartmentsDone($qdn);
        });

        return redirect()
            ->route('qdn.rca.index')
            ->with('success', "RCA submitted for QDN {$qdn->qdn_no} ({$dept->department})."
                . ($moved ? ' Every department has submitted RCA, so CAPA is now open.'
                    : ' Waiting for the other departments to submit RCA.'));
    }

    /**
     * Full replace of one cause_type's rows for one Issued To department --
     * simpler and safer than diffing against existing rows, and only ever
     * called inside a DB::transaction().
     */
    private function syncRcaCauses(Qdn $qdn, QdnIssuedDepartment $dept, string $type, array $rows): void
    {
        QdnRcaCause::where('qdn_id', $qdn->id)
            ->where('qdn_issued_department_id', $dept->id)
            ->where('cause_type', $type)
            ->delete();

        $sortOrder = 0;
        foreach ($rows as $row) {
            // Skip fully-empty rows (e.g. a "+ add event" row the user
            // never filled in before submitting).
            if (
                empty($row['reason_root_cause_id']) && empty($row['cause'])
                && empty($row['defect_source_id']) && empty($row['responsible_employee_id'])
            ) {
                continue;
            }

            $reason = !empty($row['reason_root_cause_id']) ? ReasonRootCause::find($row['reason_root_cause_id']) : null;
            $defectSource = !empty($row['defect_source_id']) ? Defect::find($row['defect_source_id']) : null;
            $employee = !empty($row['responsible_employee_id']) ? Employee::find($row['responsible_employee_id']) : null;

            // "Issued To" list -- only stored when Source of Defect is
            // "Man" ($defectSource->isMan()), even if the client somehow
            // sent issued_to rows for a non-Man defect (e.g. stale state
            // after switching the dropdown), so this can't be spoofed
            // past the rule the UI enforces. Client-supplied
            // name/department/station/prodline are never trusted --
            // every entry is re-resolved from employee.masterlist here,
            // same snapshot pattern as responsible_employee_name above.
            $issuedTo = [];
            if ($defectSource?->isMan()) {
                foreach ($row['issued_to'] ?? [] as $issuedRow) {
                    if (empty($issuedRow['employee_id'])) {
                        continue;
                    }

                    $issuedEmployee = Employee::find($issuedRow['employee_id']);
                    if (!$issuedEmployee) {
                        continue;
                    }

                    $issuedTo[] = [
                        'employee_id' => $issuedEmployee->EMPLOYID,
                        'employee_name' => $issuedEmployee->EMPLOYNAME,
                        'department' => $issuedEmployee->DEPARTMENT,
                        'station' => $issuedEmployee->STATION,
                        'prodline' => $issuedEmployee->PRODLINE,
                    ];
                }
            }

            QdnRcaCause::create([
                'qdn_id' => $qdn->id,
                'qdn_issued_department_id' => $dept->id,
                'cause_type' => $type,
                'reason_root_cause_id' => $row['reason_root_cause_id'] ?? null,
                'reason_root_cause_name' => $reason?->label(),
                'cause' => $row['cause'] ?? null,
                'defect_source_id' => $row['defect_source_id'] ?? null,
                'defect_source_name' => $defectSource?->label(),
                'issued_to' => $issuedTo,
                'responsible_employee_id' => $row['responsible_employee_id'] ?? null,
                'responsible_employee_name' => $employee?->EMPLOYNAME,
                'sort_order' => $sortOrder++,
            ]);
        }
    }

    // -- Department CAPA --------------------------------------------------------

    public function capaIndex(): Response
    {
        return Inertia::render('Qdn/Capa/Index', [
            'department' => CurrentEmployee::department(),
            'qdns' => $this->departmentQueue('capa_submitted_at'),
        ]);
    }

    public function capaShow(Request $request, Qdn $qdn): Response
    {
        $this->redirectIfNotAt($qdn, Qdn::STATUS_FOR_DEPT_CAPA, 'Dept CAPA');
        $dept = $this->resolveDepartment($request, $qdn, 'capa_submitted_at');

        $qdn->load(['validation', 'capaReturns', 'capaContainmentLots', 'issuedDepartments.rcaCauses', 'issuedDepartments.capaCorrections']);
        $corrections = $dept->capaCorrections()->get();

        // Prefill from the latest round this department submitted.
        $latestRound = $corrections->max('round') ?? $qdn->capa_round;
        $latestCorrection = $corrections->where('round', $latestRound)->values();

        return Inertia::render('Qdn/Capa/Show', [
            'qdn' => $qdn,
            'dept' => $dept,
            'departments' => self::departmentSummary($qdn, $dept),
            'canSubmit' => IssuedDepartmentAccess::canAnswer($qdn, $dept),
            'submitBlockedReason' => IssuedDepartmentAccess::blockReason($qdn, $dept),
            'lastReturn' => self::lastReturnPayload($qdn->capaReturns->last()),
            'correctionChecked' => (bool) $dept->capa_correction_checked,
            'correction' => $latestCorrection->map(fn(QdnCapaCorrection $c) => [
                'activity' => $c->activity,
                'qty_in' => $c->qty_in,
                'qty_out' => $c->qty_out,
                'operator_employee_id' => $c->operator_employee_id,
                'operator_employee_name' => $c->operator_employee_name,
                'supervisor_employee_id' => $c->supervisor_employee_id,
                'supervisor_employee_name' => $c->supervisor_employee_name,
                'machine_id' => $c->machine_id,
                'work_date' => optional($c->work_date)->format('Y-m-d'),
                'remarks' => $c->remarks,
            ])->values(),
            'correctiveAction' => [
                'what' => $dept->capa_corrective_what,
                'responsible_employee_id' => $dept->capa_corrective_responsible_employee_id,
                'responsible_employee_name' => $dept->capa_corrective_responsible_name,
                'when' => optional($dept->capa_corrective_when)->format('Y-m-d'),
                'status' => $dept->capa_corrective_status,
            ],
            'machines' => Machine::orderBy('machine_num')->get(['id', 'machine_num']),
        ]);
    }

    public function capaStore(Request $request, Qdn $qdn): RedirectResponse
    {
        abort_unless($qdn->status === Qdn::STATUS_FOR_DEPT_CAPA, 409, 'This QDN is not currently awaiting CAPA.');
        $dept = $this->resolveDepartment($request, $qdn, 'capa_submitted_at');
        if (!IssuedDepartmentAccess::canAnswer($qdn, $dept)) {
            throw new HttpException(403, IssuedDepartmentAccess::blockReason($qdn, $dept) ?? IssuedDepartmentAccess::ruleSentence($dept));
        }

        $notNa = function (string $attribute, $value, $fail) {
            if (self::isNotApplicable($value)) {
                $fail('N/A is not allowed in CAPA. Enter the actual answer.');
            }
        };

        $data = $request->validate([
            'correction_checked' => ['boolean'],
            'correction' => ['array'],
            'correction.*.activity' => ['nullable', 'string', $notNa],
            'correction.*.qty_in' => ['nullable', 'integer'],
            'correction.*.qty_out' => ['nullable', 'integer'],
            'correction.*.operator_employee_id' => ['nullable', 'string'],
            'correction.*.supervisor_employee_id' => ['nullable', 'string'],
            'correction.*.machine_id' => ['nullable'],
            'correction.*.work_date' => ['nullable', 'date'],
            'correction.*.remarks' => ['nullable', 'string', $notNa],

            // Corrective Action must be answered -- no blanks, no N/A.
            'corrective.what' => ['required', 'string', $notNa],
            'corrective.responsible_employee_id' => ['required', 'string'],
            'corrective.when' => ['required', 'date'],
            'corrective.status' => ['required', 'in:open,done'],
        ], [
            'corrective.what.required' => 'Enter the Corrective Action (What).',
            'corrective.responsible_employee_id.required' => 'Select who is Responsible.',
            'corrective.when.required' => 'Enter When.',
            'corrective.status.required' => 'Select the Status.',
        ]);

        $correctionChecked = (bool) ($data['correction_checked'] ?? false);
        $correctionRows = [];
        if ($correctionChecked) {
            foreach ($data['correction'] ?? [] as $i => $row) {
                if (!self::rowHasData($row, ['activity', 'qty_in', 'qty_out', 'operator_employee_id', 'supervisor_employee_id', 'machine_id', 'work_date'])) {
                    continue;
                }
                if (trim((string) ($row['activity'] ?? '')) === '') {
                    throw ValidationException::withMessages(["correction.{$i}.activity" => 'Enter the Activity for every Rework Traveller row you filled in.']);
                }
                $correctionRows[] = $row;
            }
            if (!$correctionRows) {
                throw ValidationException::withMessages(['correction' => 'Add at least one Rework Traveller row, or untick Rework Traveller.']);
            }
        }

        $moved = DB::transaction(function () use ($qdn, $dept, $data, $correctionChecked, $correctionRows) {
            $round = (int) ($qdn->capa_round ?: 1);

            // Only THIS round's rows for THIS department are replaced --
            // earlier rounds stay as history.
            QdnCapaCorrection::where('qdn_id', $qdn->id)
                ->where('qdn_issued_department_id', $dept->id)
                ->where('round', $round)
                ->delete();

            foreach ($correctionRows as $sortOrder => $row) {
                $operator = !empty($row['operator_employee_id']) ? Employee::find($row['operator_employee_id']) : null;
                $supervisor = !empty($row['supervisor_employee_id']) ? Employee::find($row['supervisor_employee_id']) : null;
                $machine = !empty($row['machine_id']) ? Machine::find($row['machine_id']) : null;
                QdnCapaCorrection::create([
                    'qdn_id' => $qdn->id,
                    'qdn_issued_department_id' => $dept->id,
                    'round' => $round,
                    'activity' => $row['activity'] ?? null,
                    'qty_in' => $row['qty_in'] ?? null,
                    'qty_out' => $row['qty_out'] ?? null,
                    'operator_employee_id' => $row['operator_employee_id'] ?? null,
                    'operator_employee_name' => $operator?->EMPLOYNAME,
                    'supervisor_employee_id' => $row['supervisor_employee_id'] ?? null,
                    'supervisor_employee_name' => $supervisor?->EMPLOYNAME,
                    'machine_id' => $row['machine_id'] ?? null,
                    'machine_num' => $machine?->machine_num,
                    'work_date' => $row['work_date'] ?? null,
                    'remarks' => $row['remarks'] ?? null,
                    'sort_order' => $sortOrder,
                ]);
            }

            $corrective = $data['corrective'];
            $responsible = Employee::find($corrective['responsible_employee_id']);

            $dept->update([
                'capa_correction_checked' => $correctionChecked,
                'capa_corrective_what' => $corrective['what'],
                'capa_corrective_responsible_employee_id' => $corrective['responsible_employee_id'],
                'capa_corrective_responsible_name' => $responsible?->EMPLOYNAME,
                'capa_corrective_when' => $corrective['when'],
                'capa_corrective_status' => $corrective['status'],
                'capa_submitted_by' => CurrentEmployee::name(),
                'capa_submitted_at' => now(),
            ]);

            // A fresh submission supersedes QA's decision about the previous round.
            $qdn->update(['qa_capa_implemented' => null]);

            return $this->advanceIfAllDepartmentsDone($qdn);
        });

        return redirect()
            ->route('qdn.capa.index')
            ->with('success', "CAPA submitted for QDN {$qdn->qdn_no} ({$dept->department})."
                . ($moved ? ' Every department has submitted CAPA, so it moved to PE / EE / QA / Production approval.'
                    : ' Waiting for the other departments to submit CAPA.'));
    }

    // -- QA Verification --------------------------------------------------------

    public function qaIndex(): Response
    {
        $this->assertIsQa();

        return Inertia::render('Qdn/QaVerification/Index', [
            'qdns' => Qdn::where('status', Qdn::STATUS_FOR_QA_VERIFICATION)
                ->orderBy('created_at')
                ->get(self::SUMMARY_COLUMNS),
        ]);
    }

    public function qaShow(Qdn $qdn): Response
    {
        $this->assertIsQa();
        $this->redirectIfNotAt($qdn, Qdn::STATUS_FOR_QA_VERIFICATION, 'QA Verification');

        $qdn->load(['validation', 'issuedDepartments.rcaCauses', 'issuedDepartments.capaCorrections', 'rcaCauses', 'capaContainmentLots', 'capaCorrections', 'capaReturns']);

        return Inertia::render('Qdn/QaVerification/Show', ['qdn' => $qdn]);
    }

    /**
     * QA Verification -- "Corrective Action implemented?" Yes closes the
     * QDN. No logs a QdnCapaReturn (stage=qa), bumps capa_round and reopens
     * CAPA for every Issued To department (RCA stays submitted). Once they
     * have all resubmitted, it goes through PE / EE / QA / Production
     * approval again.
     */
    public function qaStore(Request $request, Qdn $qdn): RedirectResponse
    {
        $this->assertIsQa();
        abort_unless($qdn->status === Qdn::STATUS_FOR_QA_VERIFICATION, 409, 'This QDN is not currently awaiting QA verification.');

        $data = $request->validate([
            'capa_implemented' => ['required', 'in:yes,no'],
            'notes' => ['nullable', 'string', 'required_if:capa_implemented,yes'],
        ]);

        if ($data['capa_implemented'] === 'yes') {
            $qdn->update([
                'qa_capa_implemented' => Qdn::QA_CAPA_IMPLEMENTED_YES,
                'qa_verified_by' => CurrentEmployee::name(),
                'qa_verified_at' => now(),
                'qa_verification_remarks' => $data['notes'] ?? null,
                'status' => Qdn::STATUS_CLOSED,
            ]);
            $message = "QDN {$qdn->qdn_no} verified by QA and closed.";
        } else {
            DB::transaction(function () use ($qdn, $data) {
                QdnCapaReturn::create([
                    'qdn_id' => $qdn->id,
                    'round' => $qdn->capa_round,
                    'stage' => QdnCapaReturn::STAGE_QA,
                    'returned_by' => CurrentEmployee::name(),
                    'returned_at' => now(),
                    'remarks' => $data['notes'] ?? null,
                ]);

                QdnIssuedDepartment::where('qdn_id', $qdn->id)->update([
                    'capa_submitted_by' => null,
                    'capa_submitted_at' => null,
                ]);

                $qdn->update([
                    'qa_capa_implemented' => Qdn::QA_CAPA_IMPLEMENTED_NO,
                    'qa_verified_by' => null,
                    'qa_verified_at' => null,
                    'qa_verification_remarks' => $data['notes'] ?? null,
                    'capa_approval_status' => null,
                    'capa_submitted_by' => null,
                    'capa_submitted_at' => null,
                    'capa_round' => $qdn->capa_round + 1,
                    'status' => Qdn::STATUS_FOR_DEPT_CAPA,
                ]);
            });
            $message = "QDN {$qdn->qdn_no} sent back to {$qdn->issuedDepartmentNames()} for CAPA rework (corrective action not implemented).";
        }

        return redirect()->route('qa.verification.index')->with('success', $message);
    }
}
