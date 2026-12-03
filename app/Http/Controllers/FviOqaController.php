<?php

namespace App\Http\Controllers;

use App\Models\Qdn;
use App\Support\TableExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FVI / OQA list: every QDN whose Detection Area is Final Visual
 * Inspection or OQA (the same areas that require photos, see
 * Qdn::PHOTO_REQUIRED_AREAS), with photo count and a thumbnail.
 *
 * Search (q, date_from, date_to, status), the area tab and the column
 * sort all round-trip through the query string, and export() reuses the
 * exact same query so "Export Excel" downloads what is on screen (every
 * page, not only the current one).
 */
class FviOqaController extends Controller
{
    /** Tab key => detection_area substrings it matches. */
    public const AREAS = [
        'fvi' => ['Final Visual Inspection', 'FVI'],
        'oqa' => ['OQA'],
    ];

    /**
     * Sortable columns, whitelisted: ?sort= is never passed straight to
     * orderBy(). photos_count comes from withCount('photos').
     */
    public const SORTABLE = [
        'qdn_no',
        'detection_area',
        'customer_name',
        'device_name',
        'lot_id',
        'nonconformity_name',
        'classification',
        'status',
        'created_at',
        'photos_count',
    ];

    public function index(Request $request): Response
    {
        $area = $this->area($request);
        [$sort, $direction] = $this->sort($request);

        $base = Qdn::query();
        $this->applyFilters($base, $request);

        $counts = [
            'all' => (clone $base)->where(fn($w) => $this->matchAreas($w, array_merge(...array_values(self::AREAS))))->count(),
            'fvi' => (clone $base)->where(fn($w) => $this->matchAreas($w, self::AREAS['fvi']))->count(),
            'oqa' => (clone $base)->where(fn($w) => $this->matchAreas($w, self::AREAS['oqa']))->count(),
        ];

        $qdns = $this->listQuery($base, $area, $sort, $direction)
            ->with('photos')
            ->paginate(20)
            ->withQueryString()
            ->through(fn(Qdn $q) => [
                'id' => $q->id,
                'qdn_no' => $q->qdn_no,
                'area' => $this->areaKey($q->detection_area),
                'detection_area' => $q->detection_area,
                'customer_name' => $q->customer_name,
                'device_name' => $q->device_name,
                'lot_id' => $q->lot_id,
                'nonconformity' => $q->nonconformity_name,
                'classification' => $q->classification,
                'status' => $q->status,
                'status_label' => $q->statusLabel(),
                'issued_department' => $q->issued_department,
                'date_issued' => $q->created_at?->format('Y-m-d'),
                'photos_count' => $q->photos_count,
                'thumbnail' => $q->photos->first()?->url(),
            ]);

        return Inertia::render('Qdn/FviOqa/Index', [
            'qdns' => $qdns,
            'counts' => $counts,
            'filters' => array_merge(
                $request->only(['q', 'date_from', 'date_to', 'status']),
                ['area' => $area, 'sort' => $sort, 'direction' => $direction],
            ),
            'statusOptions' => collect(Qdn::STATUS_LABELS)
                ->map(fn($label, $value) => ['value' => $value, 'label' => $label])
                ->values(),
        ]);
    }

    /**
     * Download every QDN matching the current tab, search and sort as an
     * Excel workbook (?format=csv for CSV). Same query as index().
     */
    public function export(Request $request)
    {
        $area = $this->area($request);
        [$sort, $direction] = $this->sort($request);
        $format = $request->query('format') === 'csv' ? 'csv' : 'xlsx';

        $base = Qdn::query();
        $this->applyFilters($base, $request);

        $rows = $this->listQuery($base, $area, $sort, $direction)
            ->lazy()
            ->map(fn(Qdn $q) => [
                $q->qdn_no,
                match ($this->areaKey($q->detection_area)) {
                    'fvi' => 'FVI',
                    'oqa' => 'OQA',
                    default => ''
                },
                $q->detection_area,
                $q->customer_name,
                $q->device_name,
                $q->lot_id,
                $q->nonconformity_name,
                $q->classification,
                $q->statusLabel(),
                $q->issued_department,
                $q->created_at?->format('Y-m-d'),
                $q->photos_count,
            ]);

        $name = 'fvi-oqa-qdns' . ($area ? "-{$area}" : '');

        return TableExport::download($format, $name, [
            'QDN No',
            'Area',
            'Detection Area',
            'Customer',
            'Device',
            'Lot ID',
            'Non-Conformity',
            'Classification',
            'Status',
            'Issued Department',
            'Date Issued',
            'Photos',
        ], $rows);
    }

    private function area(Request $request): string
    {
        return array_key_exists((string) $request->query('area'), self::AREAS) ? $request->query('area') : '';
    }

    /** @return array{0: string, 1: string} */
    private function sort(Request $request): array
    {
        $sort = in_array($request->query('sort'), self::SORTABLE, true) ? $request->query('sort') : 'created_at';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';

        return [$sort, $direction];
    }

    private function listQuery(Builder $base, string $area, string $sort, string $direction): Builder
    {
        $patterns = $area ? self::AREAS[$area] : array_merge(...array_values(self::AREAS));

        return $base
            ->where(fn($w) => $this->matchAreas($w, $patterns))
            ->withCount('photos')
            ->orderBy($sort, $direction)
            ->orderBy('id', $direction); // stable order across pages / ties
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        $term = trim((string) $request->query('q', ''));
        if ($term !== '') {
            $query->where(fn($w) => $w
                ->where('qdn_no', 'like', "%{$term}%")
                ->orWhere('customer_name', 'like', "%{$term}%")
                ->orWhere('device_name', 'like', "%{$term}%")
                ->orWhere('lot_id', 'like', "%{$term}%"));
        }
        if ($request->filled('status') && array_key_exists((string) $request->query('status'), Qdn::STATUS_LABELS)) {
            $query->where('status', $request->query('status'));
        }
        if ($request->filled('date_from')) {
            $query->where('created_at', '>=', Carbon::parse($request->query('date_from'))->startOfDay());
        }
        if ($request->filled('date_to')) {
            $query->where('created_at', '<=', Carbon::parse($request->query('date_to'))->endOfDay());
        }
    }

    private function matchAreas(Builder $w, array $patterns): void
    {
        foreach ($patterns as $p) {
            $w->orWhere('detection_area', 'like', "%{$p}%");
        }
    }

    private function areaKey(?string $detectionArea): ?string
    {
        foreach (self::AREAS as $key => $patterns) {
            foreach ($patterns as $p) {
                if ($detectionArea && stripos($detectionArea, $p) !== false) {
                    return $key;
                }
            }
        }

        return null;
    }
}
