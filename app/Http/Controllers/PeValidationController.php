<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreQdnValidationRequest;
use App\Models\Masterlist\Employee;
use App\Models\Qdn;
use App\Models\QdnIssuedDepartment;
use App\Models\QdnValidation;
use App\Support\CurrentEmployee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PeValidationController extends Controller
{
    /**
     * Only employees whose employee.masterlist DEPARTMENT is "PE" can
     * see or act on the validation queue -- this is what makes it
     * visible to "all PE", not just whoever happens to hit the route.
     */
    private function assertIsPe(): void
    {
        if (!CurrentEmployee::isPe()) {
            throw new HttpException(403, CurrentEmployee::peDeniedMessage());
        }
    }

    /**
     * The list view for this queue now lives at pe.queue.index
     * (PeQueueController); this index() was removed.
     */

    /**
     * Step 2: Validate a single QDN.
     */
    public function show(Qdn $qdn): Response
    {
        $this->assertIsPe();

        return Inertia::render('Qdn/Validate', [
            'qdn' => $qdn,
            // "Issued To" is a server-side type-ahead (EmployeeSearchSelect
            // -> GET /employees/search, unscoped -- any employee company-
            // wide) instead of preloading the entire employee_masterlist
            // into every page load. employeeLookup() below is unused by
            // this page now, left in place in case anything else calls it.
        ]);
    }

    /**
     * AJAX lookup used by the Validate form: given an EMPLOYID, resolve
     * DEPARTMENT / STATION / PRODLINE / TEAM from employee.masterlist.
     */
    public function employeeLookup(Request $request): JsonResponse
    {
        $this->assertIsPe();

        $request->validate(['employ_id' => ['required', 'string']]);

        $employee = Employee::find($request->string('employ_id'));

        return response()->json([
            'department' => $employee?->DEPARTMENT,
            'station' => $employee?->STATION,
            'prodline' => $employee?->PRODLINE,
            'team' => $employee?->TEAM,
        ]);
    }

    /**
     * Record the PE decision: a disposition (Rework / Split Lot / Shutdown /
     * Shipback / Use As Is / Invalid) and, unless Invalid, one Issued To
     * employee per department. Invalid closes the QDN immediately; anything
     * else sends it to Containment (QdnWorkflowController@containmentStore),
     * after which every Issued To department answers its own RCA and CAPA
     * at the same time.
     */
    public function store(StoreQdnValidationRequest $request, Qdn $qdn): RedirectResponse
    {
        $this->assertIsPe();
        abort_unless($qdn->status === Qdn::STATUS_PENDING_PE, 409, 'This QDN is not waiting for PE Validation.');

        $data = $request->validated();
        $isInvalid = $data['disposition'] === Qdn::DISPOSITION_INVALID;

        $employees = collect();
        if (!$isInvalid) {
            foreach ($data['issued_to'] ?? [] as $i => $row) {
                $employee = Employee::find($row['employee_id']);
                if (!$employee) {
                    throw ValidationException::withMessages(["issued_to.{$i}.employee_id" => "Employee {$row['employee_id']} was not found in the masterlist."]);
                }
                $employees->push($employee);
            }

            // One Issued To per department -- each department answers its
            // own RCA and CAPA.
            $seen = [];
            foreach ($employees as $i => $employee) {
                $key = strtolower(trim((string) $employee->DEPARTMENT));
                if ($key === '') {
                    throw ValidationException::withMessages(["issued_to.{$i}.employee_id" => "{$employee->EMPLOYNAME} has no department in the masterlist."]);
                }
                if (isset($seen[$key])) {
                    throw ValidationException::withMessages(["issued_to.{$i}.employee_id" => "{$employee->DEPARTMENT} is already listed. Pick one Issued To per department."]);
                }
                $seen[$key] = true;
            }
        }

        $primary = $employees->first();

        DB::transaction(function () use ($qdn, $data, $isInvalid, $employees, $primary) {
            QdnValidation::create([
                'qdn_id' => $qdn->id,
                'type' => QdnValidation::TYPE_VALIDATION,
                'is_valid' => !$isInvalid,
                // The first Issued To; every department is in qdn_issued_departments.
                'issued_to_employee_id' => $primary?->EMPLOYID,
                'issued_to_name' => $primary?->EMPLOYNAME,
                'department' => $primary?->DEPARTMENT,
                'station' => $primary?->STATION,
                'prodline' => $primary?->PRODLINE,
                'team' => $primary?->TEAM,
                'validated_by' => CurrentEmployee::name(),
                'validated_at' => now(),
                'remarks' => $data['remarks'] ?? null,
            ]);

            foreach ($employees->values() as $i => $employee) {
                QdnIssuedDepartment::create([
                    'qdn_id' => $qdn->id,
                    'sort_order' => $i,
                    'issued_to_employee_id' => $employee->EMPLOYID,
                    'issued_to_name' => $employee->EMPLOYNAME,
                    'department' => $employee->DEPARTMENT,
                    'station' => $employee->STATION,
                    'prodline' => $employee->PRODLINE,
                    'team' => $employee->TEAM,
                ]);
            }

            $qdn->update([
                'status' => $isInvalid ? Qdn::STATUS_INVALID : Qdn::STATUS_FOR_CONTAINMENT,
                // First department, for filters and older pages that read
                // one department. Every department: Qdn::issuedDepartments().
                'issued_department' => $isInvalid ? null : $primary?->DEPARTMENT,
                'pe_disposition' => $data['disposition'],
                'pe_disposition_remarks' => $data['remarks'] ?? null,
                'pe_disposition_by' => CurrentEmployee::name(),
                'pe_disposition_at' => now(),
            ]);

            // Split Lot: replace the new lots with what PE entered in the
            // Split Lot modal. Any other disposition clears them.
            $qdn->splitLots()->delete();
            if ($data['disposition'] === Qdn::DISPOSITION_SPLIT_LOT) {
                foreach (array_values($data['split_lots'] ?? []) as $i => $row) {
                    $qdn->splitLots()->create([
                        'lot_id' => trim($row['lot_id']),
                        'quantity' => (int) $row['quantity'],
                        'sort_order' => $i,
                        'created_by' => CurrentEmployee::name(),
                    ]);
                }
            }
        });

        $departments = $employees->pluck('DEPARTMENT')->implode(', ');

        return redirect()
            ->route('pe.queue.index')
            ->with('success', $isInvalid
                ? "QDN {$qdn->qdn_no} marked invalid."
                : "QDN {$qdn->qdn_no} disposition recorded ({$qdn->fresh()->peDispositionLabel()}), issued to {$departments}. Next: Containment.");
    }
}
