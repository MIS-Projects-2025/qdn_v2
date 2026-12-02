<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Lookup: package_list, copied one-time from qdn_db into your app's
 * default connection (qdn_new_db) via
 * app/Console/Commands/CopyQdnLookupTables.php.
 * devicename -> lead_count + package_type (e.g. "16" + "SOIC" = "16SOIC")
 */
class Package extends Model
{

    protected $table = 'package_list';

    public $timestamps = false;

    protected $guarded = [];

    /**
     * Find the Package Name for a given device name: lead_count and
     * package_type joined with no separator ("16" + "SOIC" -> "16SOIC").
     * If one of the two is blank, the other is returned alone; if the
     * device isn't found (or both are blank) this returns null, same as
     * before.
     */
    public static function typeForDevice(string $deviceName): ?string
    {
        $row = static::where('devicename', $deviceName)
            ->first(['lead_count', 'package_type']);

        if (!$row) {
            return null;
        }

        $name = trim((string) $row->lead_count) . trim((string) $row->package_type);

        return $name === '' ? null : $name;
    }
}
