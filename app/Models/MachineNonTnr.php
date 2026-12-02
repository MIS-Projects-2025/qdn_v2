<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Lookup: machine_non_tnr_list (non-TNR machines) in the app's default
 * connection (qdn_new_db), same as Machine (machine_list). Listed
 * alongside machine_list in Create QDN's Machine No dropdown.
 *
 * A non-TNR pick is saved on qdns as machine_id NULL + machine_num set,
 * because qdns.machine_id refers to machine_list ids only.
 */
class MachineNonTnr extends Model
{
    /** Prefix on dropdown values so these ids never clash with machine_list ids. */
    public const VALUE_PREFIX = 'NT-';

    protected $table = 'machine_non_tnr_list';

    public $timestamps = false;

    protected $guarded = [];

    /** Dropdown options: [{value: "NT-<id>", machine_num}], sorted. */
    public static function options()
    {
        try {
            return static::query()
                ->whereNotNull('machine_num')
                ->where('machine_num', '<>', '')
                ->orderBy('machine_num')
                ->get(['id', 'machine_num'])
                ->map(fn($m) => [
                    'value' => self::VALUE_PREFIX . $m->id,
                    'machine_num' => $m->machine_num,
                ])
                ->values();
        } catch (\Throwable $e) {
            // Table missing / DB unreachable: keep Create QDN usable
            // with just machine_list + N/A.
            report($e);

            return collect();
        }
    }

    /** "NT-12" -> 12, anything else -> null. */
    public static function idFromValue($value): ?int
    {
        $value = (string) $value;
        if (!str_starts_with($value, self::VALUE_PREFIX)) {
            return null;
        }
        $id = substr($value, strlen(self::VALUE_PREFIX));

        return ctype_digit($id) ? (int) $id : null;
    }
}
