<?php

namespace App\Http\Controllers;

use App\Models\Qdn;
use App\Support\CurrentEmployee;
use App\Support\IssuedDepartmentAccess;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "QDNs for My Department": every QDN with at least one Issued To department
 * the employee belongs to (or whose Issued To employee they approve for),
 * across the whole lifecycle (Qdn::DEPARTMENT_VISIBLE_STATUSES). A QDN can
 * be issued to several departments; each of them sees it here.
 */
class IssuedQdnController extends Controller
{
    public function index(): Response
    {
        $query = IssuedDepartmentAccess::queueQuery();

        return Inertia::render('Qdn/IssuedIndex', [
            'department' => CurrentEmployee::department(),
            'qdns' => $query
                ? $query->whereIn('status', Qdn::DEPARTMENT_VISIBLE_STATUSES)
                ->with('issuedDepartments')
                ->orderByDesc('created_at')
                ->get(['id', 'qdn_no', 'lot_id', 'customer_name', 'device_name', 'classification', 'status', 'issued_department', 'created_at'])
                ->map(fn(Qdn $qdn) => [
                    'id' => $qdn->id,
                    'qdn_no' => $qdn->qdn_no,
                    'lot_id' => $qdn->lot_id,
                    'customer_name' => $qdn->customer_name,
                    'device_name' => $qdn->device_name,
                    'classification' => $qdn->classification,
                    'issued_department' => $qdn->issuedDepartmentNames(),
                    'status_label' => $qdn->statusLabel(),
                    'created_at' => $qdn->created_at,
                ])
                : collect(),
        ]);
    }

    public function show(Qdn $qdn): Response
    {
        $qdn->load('issuedDepartments');
        abort_unless(
            IssuedDepartmentAccess::canViewQdn($qdn) || $qdn->issued_department === CurrentEmployee::department(),
            403,
            'This QDN was not issued to your department.'
        );

        return Inertia::render('Qdn/IssuedShow', [
            'qdn' => array_merge(
                $qdn->load(['validation', 'issuedDepartments.rcaCauses', 'issuedDepartments.capaCorrections', 'rcaCauses', 'capaContainmentLots', 'capaCorrections', 'capaReturns'])->toArray(),
                ['status_label' => $qdn->statusLabel()]
            ),
        ]);
    }
}
