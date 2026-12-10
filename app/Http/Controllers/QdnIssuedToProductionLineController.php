<?php

namespace App\Http\Controllers;

use App\Models\Masterlist\Employee;
use App\Models\Qdn;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

/**
 * Production line of each "Issued To" employee, read live from the
 * employee masterlist (employee_production_line -> prod_lines.pl_name),
 * for the "Details of Issuance" section on every QDN view.
 *
 * GET /qdn/{qdn}/issued-to-production-lines
 *
 * Issued To employees come from $qdn->issuedDepartments when that relation
 * exists (one row per issued department), otherwise from the current
 * QdnValidation row. If the masterlist has no production line for an
 * employee (or can't be reached), the prodline saved on the QDN is used.
 * Any signed-in user can read it, same as QDN photos.
 */
class QdnIssuedToProductionLineController extends Controller
{
    public function index(Qdn $qdn): JsonResponse
    {
        // A missing table (migration not run yet) falls back to the
        // validation row instead of a 500 that would hide Issued To.
        $rows = collect(rescue(fn () => method_exists($qdn, 'issuedDepartments')
            ? $qdn->issuedDepartments()->get()
            : [], [], report: true));
        if ($rows->isEmpty()) {
            $validation = rescue(fn () => $qdn->validation, null, report: true);
            if ($validation) {
                $rows = collect([$validation]);
            }
        }

        $rows = $rows->filter(fn ($r) => filled($r->issued_to_employee_id))
            ->unique('issued_to_employee_id')
            ->values();

        $live = collect();
        if ($rows->isNotEmpty()) {
            try {
                $live = Employee::query()
                    ->with('currentProductionLine.productionLine')
                    ->whereIn('employid', $rows->pluck('issued_to_employee_id')->all())
                    ->get()
                    ->keyBy(fn (Employee $e) => (string) $e->EMPLOYID);
            } catch (\Throwable $e) {
                Log::warning('Issued To production line lookup failed', ['qdn_id' => $qdn->id, 'error' => $e->getMessage()]);
            }
        }

        return response()->json([
            'employees' => $rows->map(function ($r) use ($live) {
                $emp = $live->get((string) $r->issued_to_employee_id);

                return [
                    'employee_id' => (string) $r->issued_to_employee_id,
                    'name' => $emp?->EMPLOYNAME ?? $r->issued_to_name,
                    'department' => $r->department,
                    'production_line' => $emp?->PRODLINE ?? $r->prodline,
                ];
            })->values(),
        ]);
    }
}
