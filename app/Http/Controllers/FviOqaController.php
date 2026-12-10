<?php

namespace App\Http\Controllers;

use App\Models\Qdn;
use App\Models\QdnPhoto;
use App\Support\ImageTableExport;
use App\Support\QdnExportDetails;
use App\Support\QdnPhotoFile;
use App\Support\TableExport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * FVI / OQA list: every QDN whose Detection Area is Final Visual
 * Inspection or OQA (the same areas that require photos, see
 * Qdn::PHOTO_REQUIRED_AREAS), with photo count and a thumbnail.
 *
 * Open / Closed / Invalid tabs (?state=, Open by default) split the list
 * the same way the QDN Dashboard and QDN Records do; the All / FVI / OQA
 * tabs and the Status filter work inside the active one.
 *
 * Search (q, date_from, date_to, status), both tab rows and the column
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
     * Open / Closed / Invalid tabs. Same buckets as QDN Records' Pending /
     * Valid / Invalid and the Dashboard's tabs, so a QDN is on exactly one.
     */
    public const STATES = [
        'open' => Qdn::OPEN_STATUSES,
        'closed' => [Qdn::STATUS_CLOSED],
        'invalid' => [Qdn::STATUS_INVALID, Qdn::STATUS_INVALID_DISPOSITION],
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
        $state = $this->state($request);
        [$sort, $direction] = $this->sort($request);

        $base = Qdn::query();
        $this->applyFilters($base, $request);

        // Area tab counts inside the active state; state tab counts inside the active area.
        // The Status filter narrows the active tab only, so the other state
        // tabs still show their full counts.
        $inState = (clone $base)->whereIn('status', self::STATES[$state]);
        if ($status = $this->status($request, $state)) {
            $inState->where('status', $status);
        }
        $counts = [
            'all' => (clone $inState)->where(fn ($w) => $this->matchAreas($w, array_merge(...array_values(self::AREAS))))->count(),
            'fvi' => (clone $inState)->where(fn ($w) => $this->matchAreas($w, self::AREAS['fvi']))->count(),
            'oqa' => (clone $inState)->where(fn ($w) => $this->matchAreas($w, self::AREAS['oqa']))->count(),
        ];
        $areaPatterns = $area ? self::AREAS[$area] : array_merge(...array_values(self::AREAS));
        $stateCounts = [];
        foreach (self::STATES as $key => $statuses) {
            $stateCounts[$key] = (clone $base)
                ->where(fn ($w) => $this->matchAreas($w, $areaPatterns))
                ->whereIn('status', $key === $state && $status ? [$status] : $statuses)
                ->count();
        }

        $qdns = $this->listQuery($inState, $area, $state, $sort, $direction)
            ->with('photos')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Qdn $q) => [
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
            'stateCounts' => $stateCounts,
            'filters' => array_merge(
                $request->only(['q', 'date_from', 'date_to']),
                [
                    'status' => $this->status($request, $state),
                    'area' => $area,
                    'state' => $state,
                    'sort' => $sort,
                    'direction' => $direction,
                ],
            ),
            // Only the statuses that belong to the active Open / Closed / Invalid tab.
            'statusOptions' => collect(self::STATES[$state])
                ->map(fn ($value) => ['value' => $value, 'label' => Qdn::STATUS_LABELS[$value] ?? $value])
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
        $state = $this->state($request);
        [$sort, $direction] = $this->sort($request);
        $format = $request->query('format') === 'csv' ? 'csv' : 'xlsx';

        $base = Qdn::query();
        $this->applyFilters($base, $request);
        if ($status = $this->status($request, $state)) {
            $base->where('status', $status);
        }

        $query = $this->listQuery($base, $area, $state, $sort, $direction)
            ->with(array_merge(QdnExportDetails::RELATIONS, ['photos']));

        $name = 'fvi-oqa-qdns-' . $state . ($area ? "-{$area}" : '');
        $headings = array_merge([
            'QDN No', 'Area', 'Detection Area', 'Customer', 'Device', 'Lot ID', 'Lot Qty',
            'Non-Conformity', 'Classification', 'Status', 'Issued Department',
            'Date Issued', 'Photos',
        ], QdnExportDetails::ISSUANCE_HEADINGS, QdnExportDetails::PE_VALIDATION_HEADINGS);

        $cells = fn (Qdn $q) => array_merge([
            $q->qdn_no,
            match ($this->areaKey($q->detection_area)) { 'fvi' => 'FVI', 'oqa' => 'OQA', default => '' },
            $q->detection_area,
            $q->customer_name,
            $q->device_name,
            $q->lot_id,
            $q->lot_qty,
            $q->nonconformity_name,
            $q->classification,
            $q->statusLabel(),
            $q->issued_department,
            $q->created_at?->format('Y-m-d'),
            $q->photos_count,
        ], QdnExportDetails::issuance($q), QdnExportDetails::peValidation($q));

        // CSV can't hold pictures: same columns, "Photos" is the count.
        if ($format === 'csv') {
            return TableExport::download('csv', $name, $headings, $query->lazy(200)->map($cells));
        }

        // Excel: the photos themselves, one per "Photo N" column (up to 5).
        $mostPhotos = (int) DB::table('qdn_photos')
            ->whereIn('qdn_id', (clone $query)->reorder()->select('qdns.id'))
            ->groupBy('qdn_id')
            ->selectRaw('COUNT(*) as c')
            ->pluck('c')
            ->max();
        $maxPhotos = min(self::EXPORT_MAX_PHOTOS, max(1, $mostPhotos));
        // Same places the app serves photos from (App\Support\QdnPhotoFile).
        $files = new QdnPhotoFile();
        $rows = $query->lazy(100)->map(fn (Qdn $q) => [
            'cells' => $cells($q),
            // Every photo: a file that can't be found gets its reason in the Photo N cell.
            'images' => $q->photos
                ->map(fn (QdnPhoto $p) => $files->path($p)
                    ?? ['error' => 'Photo file not found on the server: ' . basename((string) $p->path)
                        . ' (looked in: ' . $files->tried($p) . ')'])
                ->values()
                ->all(),
        ]);

        try {
            return ImageTableExport::download($name . '-' . now()->format('Ymd-His') . '.xlsx', $headings, $rows, $maxPhotos);
        } finally {
            $files->cleanup();
        }
    }

    /** Photos per QDN embedded in the Excel export ("Photo 1".."Photo 5"). */
    private const EXPORT_MAX_PHOTOS = 5;

    private function area(Request $request): string
    {
        return array_key_exists((string) $request->query('area'), self::AREAS) ? $request->query('area') : '';
    }

    private function state(Request $request): string
    {
        return array_key_exists((string) $request->query('state'), self::STATES) ? $request->query('state') : 'open';
    }

    /** ?status= only counts when it belongs to the active state tab. */
    private function status(Request $request, string $state): ?string
    {
        $status = (string) $request->query('status', '');

        return in_array($status, self::STATES[$state], true) ? $status : null;
    }

    /** @return array{0: string, 1: string} */
    private function sort(Request $request): array
    {
        $sort = in_array($request->query('sort'), self::SORTABLE, true) ? $request->query('sort') : 'created_at';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';

        return [$sort, $direction];
    }

    private function listQuery(Builder $base, string $area, string $state, string $sort, string $direction): Builder
    {
        $patterns = $area ? self::AREAS[$area] : array_merge(...array_values(self::AREAS));

        return $base
            ->where(fn ($w) => $this->matchAreas($w, $patterns))
            ->whereIn('status', self::STATES[$state])
            ->withCount('photos')
            ->orderBy($sort, $direction)
            ->orderBy('id', $direction); // stable order across pages / ties
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        $term = trim((string) $request->query('q', ''));
        if ($term !== '') {
            $query->where(fn ($w) => $w
                ->where('qdn_no', 'like', "%{$term}%")
                ->orWhere('customer_name', 'like', "%{$term}%")
                ->orWhere('device_name', 'like', "%{$term}%")
                ->orWhere('lot_id', 'like', "%{$term}%"));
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
