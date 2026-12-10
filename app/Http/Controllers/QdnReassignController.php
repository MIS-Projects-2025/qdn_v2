<?php

namespace App\Http\Controllers;

use App\Models\Masterlist\Employee;
use App\Models\Qdn;
use App\Models\QdnIssuedDepartment;
use App\Models\QdnValidation;
use App\Support\CurrentEmployee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Lets Department: PE correct who a QDN was issued to, after the fact --
 * e.g. PE originally validated it, but the wrong employee/department was
 * picked. Same authority as the original assignment (PeValidationController
 * @store), so it's gated the same way (assertIsPe()).
 *
 * Every reassignment INSERTS a new QdnValidation row (type=reassignment)
 * rather than editing the original one -- see QdnValidation::TYPE_REASSIGNMENT
 * and Qdn::validation()/validations(). The chosen qdn_issued_departments row
 * (a QDN can be issued to several departments) is updated in place, since
 * that is what the Containment / RCA / CAPA queues read.
 */
class QdnReassignController extends Controller
{
    private function assertIsPe(): void
    {
        if (!CurrentEmployee::isPe()) {
            throw new HttpException(403, 'Only Department: PE can reassign QDN issuance.');
        }
    }

    /**
     * Every QDN currently owned by a department (or awaiting PE's RCA
     * validation, which is effectively still that department's QDN) --
     * not scoped to any one department, since PE oversees all of them.
     */
    public function index(): Response
    {
        $this->assertIsPe();

        return Inertia::render('Qdn/Reassign/Index', [
            'qdns' => Qdn::whereIn('status', Qdn::REASSIGNABLE_STATUSES)
                ->orderBy('created_at')
                ->get(['id', 'qdn_no', 'lot_id', 'customer_name', 'device_name', 'classification', 'issued_department', 'status', 'created_at'])
                ->map(fn (Qdn $qdn) => [
                    ...$qdn->toArray(),
                    'status_label' => $qdn->statusLabel(),
                ]),
        ]);
    }

    /**
     * Reassignment form -- current issuance (from the latest QdnValidation
     * row) plus the full history, so PE can see what's being corrected and
     * why before picking a new employee.
     */
    public function edit(Qdn $qdn): Response
    {
        $this->assertIsPe();
        $this->assertReassignable($qdn);

        return Inertia::render('Qdn/Reassign/Edit', [
            'qdn' => $qdn,
            'currentValidation' => $qdn->validation,
            // Every Issued To department -- PE picks which one to reassign.
            'issuedDepartments' => $qdn->issuedDepartments()->get(),
            'history' => $qdn->validations()->get(),
        ]);
    }

    /**
     * Record the correction. Mirrors PeValidationController@store's
     * Employee lookup + snapshot pattern, but always type=reassignment and
     * never touches `status` -- reassigning who owns a QDN doesn't move it
     * to a different workflow step.
     */
    public function update(Request $request, Qdn $qdn): RedirectResponse
    {
        $this->assertIsPe();
        $this->assertReassignable($qdn);

        $data = $request->validate([
            // Which Issued To department row to reassign (a QDN can be
            // issued to several). Defaults to the first one.
            'issued_department_id' => ['nullable', 'integer'],
            'issued_to_employee_id' => ['required', 'string'],
            'remarks' => ['nullable', 'string'],
        ]);

        $employee = Employee::find($data['issued_to_employee_id']);

        if (!$employee) {
            return back()->withErrors(['issued_to_employee_id' => 'Select a valid employee.']);
        }

        $rows = $qdn->issuedDepartments()->get();
        $row = !empty($data['issued_department_id'])
            ? $rows->firstWhere('id', (int) $data['issued_department_id'])
            : $rows->first();
        if ($rows->isNotEmpty() && !$row) {
            return back()->withErrors(['issued_department_id' => 'Pick which Issued To department to reassign.']);
        }

        $newKey = strtolower(trim((string) $employee->DEPARTMENT));
        if ($row && $rows->contains(fn ($r) => $r->id !== $row->id && strtolower(trim((string) $r->department)) === $newKey)) {
            return back()->withErrors(['issued_to_employee_id' => "{$employee->DEPARTMENT} is already an Issued To department on this QDN."]);
        }

        $departmentChanged = !$row || strtolower(trim((string) $row->department)) !== $newKey;
        $fields = [
            'issued_to_employee_id' => $employee->EMPLOYID,
            'issued_to_name' => $employee->EMPLOYNAME,
            'department' => $employee->DEPARTMENT,
            'station' => $employee->STATION,
            'prodline' => $employee->PRODLINE,
            'team' => $employee->TEAM,
        ];
        if ($row) {
            // A different department has to answer the open step itself (RCA
            // and CAPA while at For RCA, CAPA while at For CAPA); the
            // previous answers stay as a prefill.
            $reset = match (true) {
                !$departmentChanged => [],
                $qdn->status === Qdn::STATUS_FOR_DEPT_RCA => ['rca_submitted_by' => null, 'rca_submitted_at' => null, 'capa_submitted_by' => null, 'capa_submitted_at' => null],
                $qdn->status === Qdn::STATUS_FOR_DEPT_CAPA => ['capa_submitted_by' => null, 'capa_submitted_at' => null],
                default => [],
            };
            $row->update($fields + $reset);
        } else {
            $row = QdnIssuedDepartment::create($fields + ['qdn_id' => $qdn->id, 'sort_order' => 0]);
        }

        QdnValidation::create([
            'qdn_id' => $qdn->id,
            'type' => QdnValidation::TYPE_REASSIGNMENT,
            'is_valid' => true,
            'issued_to_employee_id' => $employee->EMPLOYID,
            'issued_to_name' => $employee->EMPLOYNAME,
            'department' => $employee->DEPARTMENT,
            'station' => $employee->STATION,
            'prodline' => $employee->PRODLINE,
            'team' => $employee->TEAM,
            'validated_by' => CurrentEmployee::name(),
            'validated_at' => now(),
            'remarks' => $data['remarks'] ?? null,
        ]);

        if ((int) $row->sort_order === 0 || $rows->count() <= 1) {
            $qdn->update(['issued_department' => $employee->DEPARTMENT]);
        }

        return redirect()
            ->route('pe.reassign.index')
            ->with('success', "QDN {$qdn->qdn_no} reissued to {$employee->EMPLOYNAME} ({$employee->DEPARTMENT}).");
    }

    private function assertReassignable(Qdn $qdn): void
    {
        if (!in_array($qdn->status, Qdn::REASSIGNABLE_STATUSES, true)) {
            throw new HttpException(422, 'This QDN is not currently in a reassignable state.');
        }
    }
}
