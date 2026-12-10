<?php

namespace App\Http\Controllers;

use App\Models\QdnRecord;
use App\Support\ListQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Read-only browser for the legacy qdn_db.qdn_record table (the OLD QDN
 * system's full record set) -- distinct from this app's own "QDN
 * Records" page (QdnController::records(), which reads the current
 * `qdns` table). Nothing here ever writes back to qdn_record.
 */
class LegacyQdnRecordController extends Controller
{
    // Searchable columns, whitelisted the same way QdnController's
    // RECORDS_SORTABLE is -- qdn_no is the obvious primary identifier;
    // lot_id_no was specifically asked for too.
    private const SEARCHABLE_COLUMNS = ['qdn_no', 'lot_id_no', 'customer', 'device_name', 'issued_by_name', 'issued_to_name'];

    // Sortable headings (page key = qdn_record column), see ListQuery::sort.
    private const SORTABLE = ['qdn_no', 'customer', 'device_name', 'lot_id_no', 'issued_by_name', 'issued_to_name', 'qdn_status', 'date_created'];

    /**
     * Server-side search -- GET /qdn/legacy-records?q=... re-queries the
     * database on every search (not a client-side filter of a fully
     * loaded list), same pattern as QdnController::records().
     */
    public function index(Request $request): Response
    {
        $query = QdnRecord::query();

        ListQuery::search($query, $request, self::SEARCHABLE_COLUMNS);
        ListQuery::dateRange($query, $request, 'date_created');

        // Status filter: one of QdnRecord::STATUS_LABELS' codes.
        $status = $request->query('qdn_status');
        if (is_numeric($status) && array_key_exists((int) $status, QdnRecord::STATUS_LABELS)) {
            $query->where('qdn_status', (int) $status);
        }

        $sortState = ListQuery::sort($query, $request, self::SORTABLE, 'date_created');

        $records = $query->paginate(20)
            ->withQueryString()
            ->through(fn (QdnRecord $r) => [
                'id' => $r->id,
                'qdn_no' => $r->qdn_no,
                'customer' => $r->customer,
                'device_name' => $r->device_name,
                'lot_id_no' => $r->lot_id_no,
                'issued_by_name' => $r->issued_by_name,
                'issued_to_name' => $r->issued_to_name,
                'qdn_status_label' => $r->statusLabel(),
                'date_created' => $r->date_created,
            ]);

        return Inertia::render('Qdn/LegacyRecords/Index', [
            'records' => $records,
            'filters' => ListQuery::filters($request, ['q', 'qdn_status', 'date_from', 'date_to'], $sortState),
            'statusOptions' => collect(QdnRecord::STATUS_LABELS)
                ->map(fn ($label, $value) => ['value' => (string) $value, 'label' => $label])
                ->values(),
        ]);
    }

    /**
     * Legacy child tables (same qdn_db connection as qdn_record) shown on
     * the Legacy Record page, joined by qdn_code. Key => [table, primary key].
     * Every column of each row is sent (select *), so columns that were not
     * in the list we were given still reach the page.
     */
    private const RELATED_TABLES = [
        'root_cause_events' => ['qdn_root_cause_event', 'root_cause_event_no'],
        'root_cause_escapes' => ['qdn_root_cause_escape', 'root_cause_escape_no'],
        'system_causes' => ['qdn_system_cause', 'root_cause_system_no'],
        'containment_actions' => ['qdn_containment_action', 'containment_action_no'],
        'correction_actions' => ['qdn_correction_action', 'correction_action_no'],
    ];

    /**
     * Every column on the record, rendered as a read-only form on the
     * frontend (Qdn/LegacyRecords/Show.jsx) -- not a table row, a filled-
     * out form, per your request. Also sends the root cause / containment /
     * correction rows for this QDN from the legacy child tables.
     */
    public function show(QdnRecord $qdnRecord): Response
    {
        return Inertia::render('Qdn/LegacyRecords/Show', array_merge([
            'record' => array_merge($qdnRecord->toArray(), [
                'qdn_status_label' => $qdnRecord->statusLabel(),
                'nonconformity_classification_label' => $qdnRecord->classificationLabel(),
                'response_status_label' => $qdnRecord->responseStatusLabel(),
            ]),
        ], $this->relatedRows($qdnRecord)));
    }

    /**
     * Rows from each RELATED_TABLES table whose qdn_code matches this
     * record, read from the legacy qdn_db database.
     *
     * Which connection: the first of these that actually has the table --
     * qdn_record's own connection (tspi_qa, QDB_* in .env), then any
     * configured connection whose database is named qdn_db, then the app's
     * default connection. So it works whichever of them points at qdn_db.
     *
     * Which code: qdn_record.qdn_code if the record has it, then qdn_no
     * (both trimmed, compared against TRIM(qdn_code)); only if nothing
     * matches, the record's id.
     *
     * Each section also gets a `<key>_lookup` entry saying which database,
     * table and codes were searched (or the error), shown on the page when
     * a section is empty, so a mismatch is easy to see.
     */
    private function relatedRows(QdnRecord $qdnRecord): array
    {
        $codes = array_values(array_unique(array_filter(array_map(
            fn ($v) => $v === null ? '' : trim((string) $v),
            [$qdnRecord->getAttribute('qdn_code'), $qdnRecord->getAttribute('qdn_no')]
        ), fn ($v) => $v !== '')));
        $idCode = $qdnRecord->getKey() !== null ? (string) $qdnRecord->getKey() : null;

        $out = [];

        foreach (self::RELATED_TABLES as $key => [$table, $primaryKey]) {
            $out[$key] = [];
            $lookup = ['table' => $table, 'database' => null, 'connection' => null, 'codes' => $codes, 'error' => null];

            try {
                $connection = $this->connectionWithTable($table, $qdnRecord->getConnectionName());

                if ($connection === null) {
                    $lookup['error'] = "Table {$table} was not found on any qdn_db connection.";
                } else {
                    $db = DB::connection($connection);
                    $lookup['connection'] = $connection;
                    $lookup['database'] = $db->getDatabaseName();

                    $fetch = fn (array $values) => $db->table($table)
                        ->whereIn(DB::raw('TRIM(qdn_code)'), $values)
                        ->orderBy($primaryKey)
                        ->get()
                        ->map(fn ($row) => (array) $row)
                        ->all();

                    $rows = $codes !== [] ? $fetch($codes) : [];

                    if ($rows === [] && $idCode !== null) {
                        $rows = $fetch([$idCode]);
                        $lookup['codes'][] = $idCode . ' (record id)';
                    }

                    $out[$key] = $rows;
                }
            } catch (\Throwable $e) {
                $lookup['error'] = $e->getMessage();
                Log::warning("Legacy Record: could not read {$table}", $lookup);
            }

            $out[$key . '_lookup'] = $lookup;
        }

        return $out;
    }

    /**
     * First connection (record's own, any whose database is qdn_db, then
     * the default) that has $table. Null if none has it.
     */
    private function connectionWithTable(string $table, ?string $recordConnection): ?string
    {
        $candidates = [$recordConnection];

        foreach ((array) config('database.connections', []) as $name => $cfg) {
            if (is_array($cfg) && strtolower((string) ($cfg['database'] ?? '')) === 'qdn_db') {
                $candidates[] = $name;
            }
        }
        $candidates[] = config('database.default');

        foreach (array_unique(array_filter($candidates)) as $name) {
            try {
                if (Schema::connection($name)->hasTable($table)) {
                    return $name;
                }
            } catch (\Throwable $e) {
                // Connection not reachable: try the next one.
            }
        }

        return null;
    }
}
