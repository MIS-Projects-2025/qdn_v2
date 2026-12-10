<?php

namespace App\Http\Controllers;

use App\Models\Qdn;
use App\Support\CurrentEmployee;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PeQueueController extends Controller
{
    /**
     * The queue for Department: PE -- QDNs waiting for PE Validation and
     * Assigning. PE reviews a QDN exactly once (the old post-RCA "PE
     * Validates RCA" stage was removed); PeValidationController@show does
     * the validation/disposition work once a row is opened.
     */
    private function assertIsPe(): void
    {
        if (!CurrentEmployee::isPe()) {
            throw new HttpException(403, CurrentEmployee::peDeniedMessage());
        }
    }

    public function index(): Response
    {
        $this->assertIsPe();

        $pendingValidation = Qdn::where('status', Qdn::STATUS_PENDING_PE)
            ->get(['id', 'qdn_no', 'lot_id', 'customer_name', 'device_name', 'classification', 'created_at'])
            ->map(fn(Qdn $qdn) => [
                'id' => $qdn->id,
                'qdn_no' => $qdn->qdn_no,
                'lot_id' => $qdn->lot_id,
                'customer_name' => $qdn->customer_name,
                'device_name' => $qdn->device_name,
                'classification' => $qdn->classification,
                'created_at' => $qdn->created_at,
                'stage' => 'validation',
                'stage_label' => 'For PE Validation and Assigning',
                'action_label' => 'Validate',
                'action_href' => route('pe.qdn.show', $qdn->id),
            ]);


        $qdns = $pendingValidation
            ->sortBy('created_at')
            ->values();

        return Inertia::render('Qdn/PeQueue/Index', [
            'qdns' => $qdns,
        ]);
    }
}
