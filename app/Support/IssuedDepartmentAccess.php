<?php

namespace App\Support;

use App\Models\Qdn;
use App\Models\QdnIssuedDepartment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who can see and answer Containment, RCA and CAPA for one Issued To
 * department of a QDN (qdn_issued_departments row).
 *
 * Same rule as before, applied per department:
 *   - View: anyone in that department, or approver 1/2/3 of that
 *     department's Issued To employee (masterlist.employee_approver).
 *   - Submit: a Supervisor / Engineer / Section Head / Manager or higher in
 *     that department, or approver 1/2/3 of its Issued To employee.
 *     Customer: Others QDNs also let the issuer and the Issued To employee
 *     submit.
 *
 * Uses CurrentEmployee only (no DepartmentRole): departmentCandidates,
 * normalizeDepartment, approveeIds, isApproverFor, name, employId, jobTitle,
 * and hasDepartmentRole() when your CurrentEmployee has it (falls back to
 * canAnswerRcaOrCapa() otherwise).
 */
class IssuedDepartmentAccess
{
    /** Approver 1/2/3 of the Issued To employee counts, even from another department. */
    public const ALLOW_ISSUED_TO_APPROVER = true;

    /**
     * Supervisor / Section Head / Engineer / Manager or higher, matched as
     * whole words ("Engineer" matches "Senior Engineer", not "Engineering
     * Technician").
     */
    private const ROLE_TITLE_PATTERNS = [
        '/\bsupervisors?\b/i',
        '/\bsection\s+heads?\b/i',
        '/\bengineers?\b/i',
        '/\bmanagers?\b|\bmgr\b/i',
        '/\b(dept\.?|department)\s*head\b/i',
        '/\bdirectors?\b/i',
        '/\b(vice\s*president|a?vp)\b/i',
        '/\bpresident\b/i',
    ];

    // -- One department -------------------------------------------------------

    public static function isInDepartment(QdnIssuedDepartment $dept): bool
    {
        $target = CurrentEmployee::normalizeDepartment((string) $dept->department);

        return $target !== '' && in_array($target, self::departmentKeys(), true);
    }

    public static function isApproverOf(QdnIssuedDepartment $dept): bool
    {
        return self::ALLOW_ISSUED_TO_APPROVER
            && CurrentEmployee::isApproverFor($dept->issued_to_employee_id ? (string) $dept->issued_to_employee_id : null);
    }

    /** The signed-in employee is this department's Issued To employee. */
    public static function isIssuedTo(QdnIssuedDepartment $dept): bool
    {
        $empId = trim((string) CurrentEmployee::employId());

        return $empId !== '' && $empId === trim((string) $dept->issued_to_employee_id);
    }

    public static function canView(QdnIssuedDepartment $dept): bool
    {
        return self::isIssuedTo($dept) || self::isInDepartment($dept) || self::isApproverOf($dept);
    }

    public static function canAnswer(Qdn $qdn, QdnIssuedDepartment $dept): bool
    {
        return self::roleBlockReason($dept) === null
            || self::isApproverOf($dept)
            || self::isOthersIssuerOrIssuedTo($qdn, $dept);
    }

    /** Why the employee can't submit for this department, or null when they can. */
    public static function blockReason(Qdn $qdn, QdnIssuedDepartment $dept, string $action = 'submit'): ?string
    {
        if (self::canAnswer($qdn, $dept)) {
            return null;
        }

        $reasons = [self::roleBlockReason($dept) ?? 'you do not have the role in this department'];
        if (self::ALLOW_ISSUED_TO_APPROVER) {
            $issuedToId = trim((string) $dept->issued_to_employee_id);
            $reasons[] = 'you are not approver 1, 2 or 3 of the Issued To employee'
                . ($issuedToId !== '' ? " ({$issuedToId})" : '');
        }

        return "You can't {$action} because " . implode('; ', $reasons) . '. ' . self::ruleSentence($dept, $action);
    }

    public static function ruleSentence(QdnIssuedDepartment $dept, string $action = 'submit'): string
    {
        $department = trim((string) $dept->department);

        return 'Only a Supervisor, Engineer, Section Head, Manager or higher in '
            . ($department !== '' ? "the {$department} department" : 'the Issued To department')
            . ", or the Issued To employee's approver, can {$action} this.";
    }

    // -- Whole QDN ------------------------------------------------------------

    /** The QDN's Issued To departments this employee can see. */
    public static function viewableDepartments(Qdn $qdn): Collection
    {
        self::ensureFor($qdn);

        return $qdn->issuedDepartments->filter(fn (QdnIssuedDepartment $d) => self::canView($d))->values();
    }

    /** True when the employee can see at least one of the QDN's Issued To departments. */
    public static function canViewQdn(Qdn $qdn): bool
    {
        return self::viewableDepartments($qdn)->isNotEmpty()
            || $qdn->issuedDepartments->contains(fn ($d) => self::isOthersIssuerOrIssuedTo($qdn, $d));
    }

    /** Containment is answered once per QDN, by anyone who can submit for any of its departments. */
    public static function canAnswerContainment(Qdn $qdn): bool
    {
        self::ensureFor($qdn);

        return $qdn->issuedDepartments->contains(fn (QdnIssuedDepartment $d) => self::canAnswer($qdn, $d));
    }

    public static function containmentBlockReason(Qdn $qdn): ?string
    {
        if (self::canAnswerContainment($qdn)) {
            return null;
        }
        $first = $qdn->issuedDepartments->first();
        if (!$first) {
            return 'This QDN has no Issued To department yet.';
        }
        $names = $qdn->issuedDepartments->pluck('department')->filter()->unique()->implode(' / ');

        return "You can't submit Containment. Only a Supervisor, Engineer, Section Head, Manager or higher in {$names}, "
            . "or an Issued To employee's approver, can submit it.";
    }

    /**
     * Qdn query limited to QDNs with at least one Issued To department the
     * employee belongs to or approves for. $deptScope narrows which
     * department rows count (e.g. "RCA not submitted yet"). Returns null when
     * the employee has no department and approves for nobody.
     */
    public static function queueQuery(?callable $deptScope = null): ?Builder
    {
        self::backfillMissingDepartments();

        $departments = self::departmentKeys();
        $approvees = self::ALLOW_ISSUED_TO_APPROVER
            ? (array) rescue(fn () => CurrentEmployee::approveeIds(), [], report: true)
            : [];
        $self = trim((string) CurrentEmployee::employId());

        if (!$departments && !$approvees && $self === '') {
            return null;
        }

        return Qdn::query()->whereHas('issuedDepartments', function ($d) use ($departments, $approvees, $self, $deptScope) {
            $d->where(function ($q) use ($departments, $approvees, $self) {
                if ($self !== '') {
                    $q->orWhere(DB::raw('TRIM(issued_to_employee_id)'), $self);
                }
                if ($departments) {
                    $q->orWhereIn(DB::raw('LOWER(TRIM(department))'), $departments);
                }
                if ($approvees) {
                    $q->orWhereIn('issued_to_employee_id', $approvees);
                }
            });
            if ($deptScope) {
                $deptScope($d);
            }
        });
    }

    /**
     * Self-heal: a QDN at Containment / RCA / CAPA / later steps that has no
     * qdn_issued_departments row (e.g. issued by an older PeValidationController
     * or Create QDN before this change was copied over) gets one built from
     * its latest Issued To (qdn_validations), so it shows in the queues.
     * Runs at most once per request (one cheap query when nothing is missing).
     */
    /**
     * Self-heal: Containment comes before RCA. A QDN at For Dept RCA whose
     * Containment was never answered (sent there by older code, e.g. a PE
     * Validation or Create QDN from before this change, or a disapproval of
     * an older QDN) goes back to For Containment. Logged to laravel.log.
     */
    public static function sendSkippedContainmentBack(): void
    {
        if (!Qdn::containmentRequired()) {
            // Containment switched off: QDNs waiting there move on to RCA.
            rescue(function () {
                $nos = Qdn::query()->where('status', Qdn::STATUS_FOR_CONTAINMENT)->pluck('qdn_no')->all();
                if (!$nos) {
                    return;
                }
                Qdn::query()->where('status', Qdn::STATUS_FOR_CONTAINMENT)
                    ->update(['status' => Qdn::STATUS_FOR_DEPT_RCA, 'updated_at' => now()]);
                \Illuminate\Support\Facades\Log::info('QDN: Containment is off (QDN_REQUIRE_CONTAINMENT=false), moved to For Dept RCA: ' . implode(', ', $nos));
            }, null, report: true);

            return;
        }

        rescue(function () {
            $nos = Qdn::query()->where('status', Qdn::STATUS_FOR_DEPT_RCA)
                ->whereNull('containment_submitted_at')->pluck('qdn_no')->all();
            if (!$nos) {
                return;
            }
            Qdn::query()->where('status', Qdn::STATUS_FOR_DEPT_RCA)->whereNull('containment_submitted_at')
                ->update(['status' => Qdn::STATUS_FOR_CONTAINMENT, 'updated_at' => now()]);
            \Illuminate\Support\Facades\Log::info('QDN: For Dept RCA without Containment moved back to For Containment: ' . implode(', ', $nos));
        }, null, report: true);
    }

    public static function backfillMissingDepartments(): void
    {
        $request = request();
        if ($request->attributes->get('qdn_backfilled_departments')) {
            return;
        }
        $request->attributes->set('qdn_backfilled_departments', true);

        self::sendSkippedContainmentBack();

        (function () {
            rescue(function () {
                $qdns = Qdn::query()
                    ->whereIn('status', array_merge(Qdn::DEPARTMENT_OWNED_STATUSES, [
                        Qdn::STATUS_FOR_CROSS_APPROVAL, Qdn::STATUS_FOR_QA_VERIFICATION,
                    ]))
                    ->whereDoesntHave('issuedDepartments')
                    ->with('validation')
                    ->limit(500)
                    ->get();

                foreach ($qdns as $qdn) {
                    self::createDepartmentRowFrom($qdn);
                }
            }, null, report: true);
        })();
    }

    /** Statuses after PE Validation, where a QDN must have an Issued To department. */
    private const ISSUED_STATUSES = [
        Qdn::STATUS_FOR_CONTAINMENT,
        Qdn::STATUS_FOR_DEPT_RCA,
        Qdn::STATUS_FOR_DEPT_CAPA,
        Qdn::STATUS_FOR_CROSS_APPROVAL,
        Qdn::STATUS_FOR_QA_VERIFICATION,
    ];

    /**
     * Same self-heal as backfillMissingDepartments(), for ONE QDN, right
     * where a page checks access (Containment / RCA / CAPA show + submit,
     * dashboard Update). An older QDN whose Issued To lives only on
     * qdn_validations / qdns.issued_department gets its qdn_issued_departments
     * row saved now, so the page check, the queues and the dashboard's Update
     * all read the same row. No-op when the QDN already has one.
     */
    public static function ensureFor(Qdn $qdn): void
    {
        if (!in_array($qdn->status, self::ISSUED_STATUSES, true)) {
            return;
        }
        $qdn->loadMissing('issuedDepartments');
        if ($qdn->issuedDepartments->isNotEmpty() || !$qdn->exists) {
            return;
        }

        rescue(function () use ($qdn) {
            $qdn->loadMissing('validation');
            // Another request may have just created it.
            if (!QdnIssuedDepartment::where('qdn_id', $qdn->id)->exists()) {
                self::createDepartmentRowFrom($qdn);
            }
        }, null, report: true);

        $qdn->load('issuedDepartments');
    }

    /** Build the missing qdn_issued_departments row from the QDN's latest Issued To. */
    private static function createDepartmentRowFrom(Qdn $qdn): ?QdnIssuedDepartment
    {
        $v = $qdn->validation;
        $department = trim((string) (($v?->department) ?: $qdn->issued_department));
        if ($department === '' && !filled($v?->issued_to_employee_id)) {
            return null;
        }
        $rcaDone = !in_array($qdn->status, [Qdn::STATUS_FOR_CONTAINMENT, Qdn::STATUS_FOR_DEPT_RCA], true);
        $capaDone = !in_array($qdn->status, [Qdn::STATUS_FOR_CONTAINMENT, Qdn::STATUS_FOR_DEPT_RCA, Qdn::STATUS_FOR_DEPT_CAPA], true);

        $row = QdnIssuedDepartment::create([
            'qdn_id' => $qdn->id,
            'sort_order' => 0,
            'issued_to_employee_id' => $v?->issued_to_employee_id,
            'issued_to_name' => $v?->issued_to_name,
            'department' => $department !== '' ? $department : null,
            'station' => $v?->station,
            'prodline' => $v?->prodline,
            'team' => $v?->team,
            'rca_submitted_by' => $rcaDone ? $qdn->rca_submitted_by : null,
            'rca_submitted_at' => $rcaDone ? $qdn->rca_submitted_at : null,
            'capa_submitted_by' => $capaDone ? $qdn->capa_submitted_by : null,
            'capa_submitted_at' => $capaDone ? $qdn->capa_submitted_at : null,
        ]);

        // Attach the QDN's existing RCA / CAPA rows to it (separately, so a
        // missing column on one table doesn't undo the other).
        foreach (['qdn_rca_causes', 'qdn_capa_corrections'] as $table) {
            rescue(fn () => DB::table($table)->where('qdn_id', $qdn->id)->whereNull('qdn_issued_department_id')
                ->update(['qdn_issued_department_id' => $row->id]), null, report: false);
        }

        return $row;
    }

    /**
     * The QDNs at $status this employee should see in the Containment / RCA /
     * CAPA queue, decided with the SAME per-department checks as the step
     * pages and the dashboard's Update (canView: in the department, its
     * Issued To employee, or that employee's approver 1/2/3; canAnswer: also
     * the Customer: Others issuer), in PHP -- not a separate SQL match that
     * could disagree with them (department spelling, spaces, Others issuer).
     * $openField (rca_submitted_at / capa_submitted_at) keeps only QDNs where
     * one of those departments still has it empty. Older QDNs without a
     * qdn_issued_departments row get one first (ensureFor()).
     *
     * Only QDNs at one workflow step are loaded, so the list stays small.
     */
    public static function queueQdns(string $status, ?string $openField = null): Collection
    {
        // Once per request: the page and its sidebar badge share the result.
        return self::perRequest("queue:{$status}:{$openField}", fn () => self::loadQueueQdns($status, $openField));
    }

    private static function loadQueueQdns(string $status, ?string $openField): Collection
    {
        self::backfillMissingDepartments();

        return Qdn::query()
            ->where('status', $status)
            ->with('issuedDepartments')
            ->orderBy('created_at')
            ->get()
            ->filter(function (Qdn $qdn) use ($openField) {
                self::ensureFor($qdn);

                return self::queueDepartments($qdn, $openField)->isNotEmpty();
            })
            ->values();
    }

    /** The QDN's Issued To departments that put it in this employee's queue. */
    public static function queueDepartments(Qdn $qdn, ?string $openField = null): Collection
    {
        return $qdn->issuedDepartments
            ->filter(fn (QdnIssuedDepartment $d) => ($openField === null || $d->{$openField} === null)
                && (self::canView($d) || self::canAnswer($qdn, $d)))
            ->values();
    }

    // -- Internals ------------------------------------------------------------

    /** null when the employee has the role in the department, otherwise why not. */
    private static function roleBlockReason(QdnIssuedDepartment $dept): ?string
    {
        $department = trim((string) $dept->department);
        if ($department === '') {
            return 'this Issued To employee has no department';
        }

        if (!self::isInDepartment($dept)) {
            $mine = CurrentEmployee::departmentCandidates();

            return "you are not in the {$department} department (your department: "
                . ($mine ? implode(' / ', $mine) : 'none found') . ')';
        }

        if (!self::hasRole()) {
            $title = trim((string) CurrentEmployee::jobTitle());

            return 'your title (' . ($title !== '' ? $title : 'none found')
                . ') is not Supervisor, Engineer, Section Head, Manager or higher';
        }

        return null;
    }

    /** Supervisor / Engineer / Section Head / Manager or higher, by title (any department). */

    /** Cache a value on the current request (not the PHP process, unlike once()). */
    public static function perRequest(string $key, callable $compute)
    {
        $attributes = request()->attributes;
        $key = 'qdn_access.' . $key;
        if (!$attributes->has($key)) {
            $attributes->set($key, $compute());
        }

        return $attributes->get($key);
    }

    public static function hasRole(): bool
    {
        // Authify title / position first: no masterlist query needed.
        $titles = [
            CurrentEmployee::jobTitle(),
            session('emp_data.emp_position'),
            session('emp_data.emp_position_level'),
            session('emp_data.emp_job_level'),
        ];
        foreach ($titles as $title) {
            if (!is_scalar($title)) {
                continue;
            }
            $title = str_replace('_', ' ', trim((string) $title));
            if ($title === '' || is_numeric($title)) {
                continue;
            }
            foreach (self::ROLE_TITLE_PATTERNS as $pattern) {
                if (preg_match($pattern, $title)) {
                    return true;
                }
            }
        }

        // Then your CurrentEmployee's own rule (masterlist titles, position
        // codes). A masterlist error counts as "no".
        return (bool) rescue(fn () => method_exists(CurrentEmployee::class, 'hasDepartmentRole')
            ? CurrentEmployee::hasDepartmentRole()
            : CurrentEmployee::canAnswerRcaOrCapa(), false, report: false);
    }

    /** @return string[] the employee's Authify + masterlist departments, normalized (lower-case, trimmed). */
    private static function departmentKeys(): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn ($d) => CurrentEmployee::normalizeDepartment($d),
            CurrentEmployee::departmentCandidates()
        ))));
    }

    /** Customer: Others -- the issuer or this department's Issued To employee can also submit. */
    private static function isOthersIssuerOrIssuedTo(Qdn $qdn, QdnIssuedDepartment $dept): bool
    {
        if (strcasecmp(trim((string) $qdn->customer_name), 'others') !== 0) {
            return false;
        }

        $name = trim((string) CurrentEmployee::name());
        if ($name !== '' && strcasecmp(trim((string) $qdn->issued_by), $name) === 0) {
            return true;
        }

        $empId = trim((string) CurrentEmployee::employId());

        return $empId !== '' && $empId === trim((string) $dept->issued_to_employee_id);
    }
}
