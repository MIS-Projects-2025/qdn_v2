<?php

namespace App\Http\Controllers;

use App\Models\Qdn;
use App\Models\QdnCapaReturn;
use App\Models\QdnCrossApproval;
use App\Models\QdnIssuedDepartment;
use App\Support\CurrentEmployee;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * PE / EE / QA / Production approval -- the step after every Issued To
 * department has submitted its RCA and CAPA (there is no Dept Approval).
 *
 * Each of Process Engineering, Equipment Engineering, QA and Production must approve
 * once. Any Supervisor / Section Head / Engineer / Manager in that
 * department can do it (CurrentEmployee::hasDepartmentRole); the first one wins and everyone else in that
 * department then sees "Approved by ... on ...". When all four have
 * approved, the QDN moves on to QA Verification.
 *
 * Any of them can Disapprove instead (reason required): RCA and CAPA reopen
 * for every Issued To department (see disapprove()).
 */
class QdnCrossApprovalController extends Controller
{
    public function index(): Response
    {
        $myKey = CurrentEmployee::crossApprovalDepartmentKey();

        $qdns = Qdn::where('status', Qdn::STATUS_FOR_CROSS_APPROVAL)
            ->with(['crossApprovals', 'issuedDepartments'])
            ->orderBy('created_at')
            ->get(['id', 'qdn_no', 'lot_id', 'customer_name', 'device_name', 'classification', 'issued_department', 'issuing_department', 'capa_round', 'status', 'created_at'])
            ->map(fn(Qdn $qdn) => [
                'id' => $qdn->id,
                'qdn_no' => $qdn->qdn_no,
                'lot_id' => $qdn->lot_id,
                'customer_name' => $qdn->customer_name,
                'device_name' => $qdn->device_name,
                'classification' => $qdn->classification,
                'issued_department' => $qdn->issuedDepartmentNames(),
                'created_at' => $qdn->created_at,
                'approvals' => $this->approvalSummary($qdn),
                // Per QDN: "other" only on Customer: Others QDNs my department raised.
                'my_key' => CurrentEmployee::crossApprovalDepartmentKeyFor($qdn),
            ]);

        return Inertia::render('Qdn/CrossApproval/Index', [
            'qdns' => $qdns,
            'myDepartmentKey' => $myKey,
            'myIssuingDepartment' => $myKey ? null : CurrentEmployee::otherIssuingDepartment(),
            'departments' => $this->departmentLabels(),
        ]);
    }

    public function show(Qdn $qdn): Response
    {
        $this->redirectIfNotAt($qdn, Qdn::STATUS_FOR_CROSS_APPROVAL, 'PE / EE / QA / Production approval');

        $qdn->load(['validation', 'issuedDepartments.rcaCauses', 'issuedDepartments.capaCorrections', 'rcaCauses', 'capaContainmentLots', 'capaCorrections', 'capaReturns', 'crossApprovals']);
        $myKey = CurrentEmployee::crossApprovalDepartmentKeyFor($qdn);
        $approvals = $this->approvalSummary($qdn);
        $disapproveKey = $this->disapproveKeyFor($qdn);

        return Inertia::render('Qdn/CrossApproval/Show', [
            'qdn' => $qdn,
            'approvals' => $approvals,
            'myDepartmentKey' => $myKey,
            'canApprove' => $myKey !== null && ($approvals[$myKey]['approved'] ?? false) === false,
            // Disapprove: PE / EE / QA / Production, plus the issuing
            // department on Customer: Others QDNs -- only while that
            // department hasn't approved yet.
            'canDisapprove' => $disapproveKey !== null && ($approvals[$disapproveKey]['approved'] ?? false) === false,
            // Shown under "Your approval" when the account can't approve,
            // so it's clear which department / titles the app read.
            'viewer' => [
                'department' => implode(' / ', CurrentEmployee::departmentCandidates()),
                'titles' => CurrentEmployee::departmentRoleTitleCandidates(),
            ],
        ]);
    }

    public function store(Request $request, Qdn $qdn): RedirectResponse
    {
        $data = $request->validate(['remarks' => ['nullable', 'string', 'max:2000']]);

        $key = CurrentEmployee::crossApprovalDepartmentKeyFor($qdn);
        abort_if($key === null, 403, 'Only a Supervisor, Section Head, Engineer or Manager of Process Engineering, Equipment Engineering, QA, Production or the issuing department can approve.');

        $label = QdnCrossApproval::departmentsFor($qdn)[$key]['label'];

        $result = DB::transaction(function () use ($qdn, $key, $label, $data) {
            // Lock the QDN row so two departments finishing at the same
            // moment can't both miss the "all three approved" check.
            $qdn = Qdn::whereKey($qdn->id)->lockForUpdate()->firstOrFail();
            abort_unless($qdn->status === Qdn::STATUS_FOR_CROSS_APPROVAL, 409, 'This QDN is not currently awaiting PE / EE / QA / Production approval.');

            $round = (int) ($qdn->capa_round ?: 1);
            $existing = QdnCrossApproval::where(['qdn_id' => $qdn->id, 'round' => $round, 'department_key' => $key])->first();
            if ($existing) {
                return ['already' => $existing];
            }

            try {
                QdnCrossApproval::create([
                    'qdn_id' => $qdn->id,
                    'round' => $round,
                    'department_key' => $key,
                    'department_name' => CurrentEmployee::department(),
                    'approved_by_employee_id' => CurrentEmployee::employId(),
                    'approved_by_name' => CurrentEmployee::name(),
                    'approved_by_title' => CurrentEmployee::jobTitle(),
                    'remarks' => $data['remarks'] ?? null,
                    'approved_at' => now(),
                ]);
            } catch (QueryException $e) {
                // Unique (qdn_id, round, department_key): someone else in
                // this department approved a split second earlier.
                return ['already' => QdnCrossApproval::where(['qdn_id' => $qdn->id, 'round' => $round, 'department_key' => $key])->first()];
            }

            // Every required approver for THIS QDN: the four fixed
            // departments, plus the issuing department when it isn't one.
            $required = array_keys(QdnCrossApproval::departmentsFor($qdn));
            $done = QdnCrossApproval::where('qdn_id', $qdn->id)->where('round', $round)
                ->whereIn('department_key', $required)
                ->distinct()->count('department_key');

            if ($done >= count($required)) {
                $qdn->update(['status' => Qdn::STATUS_FOR_QA_VERIFICATION]);
                return ['complete' => true];
            }

            return ['complete' => false];
        });

        if (isset($result['already'])) {
            $by = $result['already']?->approved_by_name ?? 'someone else';
            return back()->with('error', "{$label} already approved QDN {$qdn->qdn_no} ({$by}).");
        }

        return redirect()->route('qdn.cross-approval.index')->with('success', $result['complete']
            ? "{$label} approved QDN {$qdn->qdn_no}. All required departments have approved, so it moved to QA Verification."
            : "{$label} approved QDN {$qdn->qdn_no}. Waiting for the other departments.");
    }

    /**
     * Disapprove -- instead of approving, send the QDN back to every Issued
     * To department for RCA and CAPA. Reason (remarks) is required. Logs a
     * QdnCapaReturn (stage=cross_approval) for history, bumps capa_round so
     * the redone RCA / CAPA and the next round of approvals start fresh
     * (this round's approvals stay in history), and moves the QDN to
     * STATUS_FOR_DEPT_RCA (then CAPA again). The RCA / CAPA forms pre-fill from the
     * existing answers.
     */
    public function disapprove(Request $request, Qdn $qdn): RedirectResponse
    {
        $data = $request->validate(
            ['remarks' => ['required', 'string', 'max:2000']],
            ['remarks.required' => 'Please enter the reason for disapproving.']
        );

        $myKey = $this->disapproveKeyFor($qdn);
        abort_if($myKey === null, 403, 'Only a Supervisor, Section Head, Engineer or Manager of Process Engineering, Equipment Engineering, QA, Production or the issuing department (Customer: Others) can disapprove.');

        $label = QdnCrossApproval::departmentsFor($qdn)[$myKey]['label'];

        $result = DB::transaction(function () use ($qdn, $myKey, $label, $data) {
            $qdn = Qdn::whereKey($qdn->id)->lockForUpdate()->firstOrFail();
            if ($qdn->status !== Qdn::STATUS_FOR_CROSS_APPROVAL) {
                return ['moved' => true];
            }

            $round = (int) ($qdn->capa_round ?: 1);
            $alreadyApproved = QdnCrossApproval::where(['qdn_id' => $qdn->id, 'round' => $round, 'department_key' => $myKey])->first();
            if ($alreadyApproved) {
                return ['already' => $alreadyApproved];
            }

            QdnCapaReturn::create([
                'qdn_id' => $qdn->id,
                'round' => $round,
                'stage' => QdnCapaReturn::STAGE_CROSS_APPROVAL,
                'returned_by' => trim(CurrentEmployee::name() . " ({$label})"),
                'returned_at' => now(),
                'remarks' => $data['remarks'],
            ]);

            QdnIssuedDepartment::where('qdn_id', $qdn->id)->update([
                'rca_submitted_by' => null,
                'rca_submitted_at' => null,
                'capa_submitted_by' => null,
                'capa_submitted_at' => null,
            ]);

            $qdn->update([
                'capa_approval_status' => null,
                'capa_approved_by' => null,
                'capa_approved_at' => null,
                'rca_submitted_by' => null,
                'rca_submitted_at' => null,
                'capa_submitted_by' => null,
                'capa_submitted_at' => null,
                'capa_round' => $round + 1,
                // Containment comes first if this (older) QDN never had it.
                'status' => ($qdn->containment_submitted_at || !Qdn::containmentRequired()) ? Qdn::STATUS_FOR_DEPT_RCA : Qdn::STATUS_FOR_CONTAINMENT,
            ]);

            return ['done' => true];
        });

        if (isset($result['moved'])) {
            return redirect()->route('qdn.cross-approval.index')
                ->with('error', "QDN {$qdn->qdn_no} is no longer awaiting PE / EE / QA / Production approval.");
        }
        if (isset($result['already'])) {
            $by = $result['already']->approved_by_name ?? 'someone else';
            return back()->with('error', "{$label} already approved QDN {$qdn->qdn_no} ({$by}), so it can't disapprove it.");
        }

        return redirect()->route('qdn.cross-approval.index')->with('success',
            "{$label} disapproved QDN {$qdn->qdn_no}. It was returned to {$qdn->issuedDepartmentNames()} for RCA and CAPA.");
    }

    /**
     * Who can disapprove: $myKey = CurrentEmployee::crossApprovalDepartmentKey()
     * (PE / EE / QA / Production), or, when that's null, the issuing
     * department on Customer: Others QDNs ("other").
     */
    private function disapproveKeyFor(Qdn $qdn): ?string
    {
        $myKey = CurrentEmployee::crossApprovalDepartmentKey();

        return $myKey ?? CurrentEmployee::crossApprovalDepartmentKeyFor($qdn);
    }

    private function departmentLabels(): array
    {
        return collect(QdnCrossApproval::departments())->map(fn($d) => $d['label'])->all();
    }

    /** [key => [label, approved, approved_by, title, approved_at, remarks]] for the current round. */
    private function approvalSummary(Qdn $qdn): array
    {
        $round = (int) ($qdn->capa_round ?: 1);
        $rows = $qdn->crossApprovals->where('round', $round)->keyBy('department_key');

        return collect(QdnCrossApproval::departmentsFor($qdn))->map(function ($dept, $key) use ($rows) {
            $row = $rows->get($key);
            return [
                'label' => $dept['label'],
                'approved' => (bool) $row,
                'approved_by' => $row?->approved_by_name,
                'approved_by_title' => $row?->approved_by_title,
                'approved_at' => $row?->approved_at?->toDateTimeString(),
                'remarks' => $row?->remarks,
            ];
        })->all();
    }
}
