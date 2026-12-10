<?php

namespace App\Support;

use App\Models\Qdn;
use App\Models\QdnIssuedDepartment;

/**
 * The "Update" action on the dashboard lists (My Dashboard and the QDN
 * Dashboard's "QDNs Matching Filters"): the page of the step a QDN is at
 * now, and whether the signed-in employee can act on it there.
 *
 *   For PE Validation and Assigning -> PE Validation   (CurrentEmployee::isPe)
 *   For Containment                 -> Containment     (IssuedDepartmentAccess::canAnswerContainment)
 *   For Dept RCA                    -> RCA, ?dept=     (IssuedDepartmentAccess::canAnswer, RCA not submitted yet)
 *   For Dept CAPA                   -> CAPA, ?dept=    (IssuedDepartmentAccess::canAnswer, CAPA not submitted yet)
 *   For PE / EE / QA / Production   -> Approval        (CurrentEmployee::crossApprovalDepartmentKeyFor, not approved yet this round)
 *   For QA Verification             -> QA Verification (CurrentEmployee::isQa)
 *   Closed / Invalid                -> null (no Update)
 *
 * Returns ['step', 'can_act', 'url', 'reason']:
 *   can_act true  -> url opens the step page (the list shows a pencil link)
 *   can_act false -> url null, reason says why (the list shows a greyed
 *                    pencil with the reason as its tooltip)
 *
 * The same checks the step pages and their submit actions use, so an
 * Update link never leads to a page that refuses the employee.
 * Uses CurrentEmployee only (no DepartmentRole).
 *
 * Eager-load withRelations() (issuedDepartments, for Containment / RCA /
 * CAPA) on the list query. crossApprovals is loaded only for rows at PE /
 * EE / QA / Production approval when the employee can approve.
 */
class QdnNextStep
{
    /** Statuses that have a step page. */
    public const ACTIONABLE_STATUSES = [
        Qdn::STATUS_PENDING_PE,
        Qdn::STATUS_FOR_CONTAINMENT,
        Qdn::STATUS_FOR_DEPT_RCA,
        Qdn::STATUS_FOR_DEPT_CAPA,
        Qdn::STATUS_FOR_CROSS_APPROVAL,
        Qdn::STATUS_FOR_QA_VERIFICATION,
    ];

    /** Relations for(): eager-load these on the list query. */
    public static function withRelations(): array
    {
        return ['issuedDepartments'];
    }

    public static function for(Qdn $qdn): ?array
    {
        try {
            if (in_array($qdn->status, self::DEPARTMENT_STEP_STATUSES, true)) {
                self::ensureIssuedDepartments($qdn);
            }

            return match ($qdn->status) {
                Qdn::STATUS_PENDING_PE => self::isPe()
                    ? self::step('PE Validation', route('pe.qdn.show', $qdn->id))
                    : self::blocked('PE Validation', 'Only Process Engineering can do PE Validation and Assigning.'),
                Qdn::STATUS_FOR_CONTAINMENT => IssuedDepartmentAccess::canAnswerContainment($qdn)
                    ? self::step('Containment', route('qdn.containment.show', $qdn->id))
                    : self::blocked('Containment', IssuedDepartmentAccess::containmentBlockReason($qdn)),
                Qdn::STATUS_FOR_DEPT_RCA => self::departmentStep($qdn, 'rca_submitted_at', 'RCA', 'qdn.rca.show'),
                Qdn::STATUS_FOR_DEPT_CAPA => self::departmentStep($qdn, 'capa_submitted_at', 'CAPA', 'qdn.capa.show'),
                Qdn::STATUS_FOR_CROSS_APPROVAL => self::crossApprovalStep($qdn),
                Qdn::STATUS_FOR_QA_VERIFICATION => self::isQa()
                    ? self::step('QA Verification', route('qa.verification.show', $qdn->id))
                    : self::blocked('QA Verification', 'Only QA (Quality Assurance / Quality Management System) can do QA Verification.'),
                default => null,
            };
        } catch (\Throwable $e) {
            // A masterlist hiccup must not break the whole dashboard.
            report($e);

            return self::blocked($qdn->statusLabel(), 'Could not check your access right now (see the Laravel log). Open the QDN with View.');
        }
    }

    // -- Internals ------------------------------------------------------------

    /** Steps whose access check reads the QDN's Issued To departments. */
    private const DEPARTMENT_STEP_STATUSES = [
        Qdn::STATUS_FOR_CONTAINMENT,
        Qdn::STATUS_FOR_DEPT_RCA,
        Qdn::STATUS_FOR_DEPT_CAPA,
    ];

    /**
     * Older QDNs (issued before qdn_issued_departments existed, or by an
     * older PE Validation / Create QDN) have no Issued To department row,
     * only the Issued To on qdn_validations / qdns.issued_department.
     * IssuedDepartmentAccess::ensureFor() saves that row, the same way the
     * Containment / RCA / CAPA pages do before their own access check, so
     * Update and the page always agree (no amber Update that ends in a 403).
     */
    private static function ensureIssuedDepartments(Qdn $qdn): void
    {
        if ($qdn->relationLoaded('issuedDepartments') && $qdn->issuedDepartments->isNotEmpty()) {
            return;
        }

        if (method_exists(IssuedDepartmentAccess::class, 'ensureFor')) {
            IssuedDepartmentAccess::ensureFor($qdn);
        } elseif (method_exists(IssuedDepartmentAccess::class, 'backfillMissingDepartments')) {
            IssuedDepartmentAccess::backfillMissingDepartments();
            $qdn->load('issuedDepartments');
        }
    }

    private static function step(string $label, string $url): array
    {
        return ['step' => $label, 'can_act' => true, 'url' => $url, 'reason' => null];
    }

    private static function blocked(string $label, ?string $reason): array
    {
        return ['step' => $label, 'can_act' => false, 'url' => null, 'reason' => $reason ?: "You can't act on this step."];
    }

    /**
     * RCA / CAPA: the first Issued To department this employee can answer
     * for that hasn't submitted yet (?dept= picks it on the step page).
     */
    private static function departmentStep(Qdn $qdn, string $openField, string $label, string $routeName): array
    {
        $open = $qdn->issuedDepartments->filter(fn (QdnIssuedDepartment $d) => $d->{$openField} === null);
        $dept = $open->first(fn (QdnIssuedDepartment $d) => IssuedDepartmentAccess::canAnswer($qdn, $d));

        if ($dept) {
            $name = trim((string) $dept->department);

            return self::step(
                $name !== '' && $qdn->issuedDepartments->count() > 1 ? "{$label} ({$name})" : $label,
                route($routeName, ['qdn' => $qdn->id, 'dept' => $dept->id])
            );
        }

        // Why not: your department already submitted, or you can't answer
        // for any department still waiting.
        $mine = $qdn->issuedDepartments->first(fn (QdnIssuedDepartment $d) => $d->{$openField} !== null
            && IssuedDepartmentAccess::canAnswer($qdn, $d));
        $waiting = $open->pluck('department')->filter()->unique()->implode(', ');
        if ($mine) {
            return self::blocked($label, "Your department already submitted {$label}. Waiting for: "
                . ($waiting !== '' ? $waiting : 'the other departments') . '.');
        }
        $first = $open->first() ?? $qdn->issuedDepartments->first();
        if (!$first) {
            return self::blocked($label, 'This QDN has no Issued To department yet.');
        }

        return self::blocked($label, IssuedDepartmentAccess::blockReason($qdn, $first, "submit {$label}"));
    }

    /** Approver's department hasn't approved yet this round. */
    private static function crossApprovalStep(Qdn $qdn): array
    {
        $key = CurrentEmployee::crossApprovalDepartmentKeyFor($qdn);
        if ($key === null) {
            return self::blocked('Approval', 'Only a Supervisor, Section Head, Engineer or Manager of Process Engineering, '
                . 'Equipment Engineering, QA or Production (or the issuing department, for Customer: Others) can approve.');
        }

        // Loaded here, not on the list query: only rows at this step, and
        // only for employees who can approve, need it.
        $qdn->loadMissing('crossApprovals');
        $round = (int) ($qdn->capa_round ?: 1);
        $approved = $qdn->crossApprovals
            ->where('round', $round)
            ->contains('department_key', $key);

        return $approved
            ? self::blocked('Approval', 'Your department already approved this QDN. Waiting for the other departments.')
            : self::step('Approval', route('qdn.cross-approval.show', $qdn->id));
    }

    private static function isPe(): bool
    {
        return IssuedDepartmentAccess::perRequest('is_pe', fn () => CurrentEmployee::isPe());
    }

    private static function isQa(): bool
    {
        return IssuedDepartmentAccess::perRequest('is_qa', fn () => CurrentEmployee::isQa());
    }
}
