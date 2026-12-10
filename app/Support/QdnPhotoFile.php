<?php

namespace App\Support;

use App\Models\QdnPhoto;
use Illuminate\Support\Facades\Storage;

/**
 * Finds the file behind a QDN photo for exports, looking where the app can
 * serve it from. Photos are normally on Storage::disk(QdnPhoto::DISK) (what
 * QdnPhotoController@show streams), but older uploads or a different
 * filesystems.php can put them elsewhere, e.g. storage/app (Laravel 10
 * "local" root) vs storage/app/private (Laravel 11), or the public disk.
 *
 * path() returns an absolute file path (copying the bytes to a temp file
 * when the disk isn't on the local filesystem), or null. tried() lists the
 * places checked, for the "not found" message in the export.
 */
class QdnPhotoFile
{
    /** @var string[] temp files to delete after the export */
    private array $temp = [];

    public function path(QdnPhoto $photo): ?string
    {
        $rel = ltrim(str_replace('\\', '/', (string) $photo->path), '/');
        if ($rel === '') {
            return null;
        }

        // 1. The disks, the same way QdnPhotoController@show reads them.
        foreach ($this->disks() as $name) {
            $found = rescue(function () use ($name, $rel) {
                $disk = Storage::disk($name);
                if (!$disk->exists($rel)) {
                    return null;
                }
                $local = rescue(fn () => $disk->path($rel), null, report: false);
                if ($local && is_file($local)) {
                    return $local;
                }
                // Not a plain local file (e.g. S3 / FTP): copy the bytes.
                $bytes = $disk->get($rel);
                if ($bytes === null || $bytes === '') {
                    return null;
                }
                $tmp = tempnam(sys_get_temp_dir(), 'qdnph');
                file_put_contents($tmp, $bytes);
                $this->temp[] = $tmp;

                return $tmp;
            }, null, report: false);
            if ($found) {
                return $found;
            }
        }

        // 2. Common storage folders directly.
        foreach (self::folders() as $dir) {
            $candidate = $dir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /** Where path() looked, for the export's "not found" note. */
    public function tried(QdnPhoto $photo): string
    {
        $rel = ltrim(str_replace('\\', '/', (string) $photo->path), '/');
        $places = [];
        foreach ($this->disks() as $name) {
            $places[] = rescue(fn () => Storage::disk($name)->path($rel), "disk {$name}", report: false);
        }

        return implode(' | ', array_unique($places));
    }

    public function cleanup(): void
    {
        foreach ($this->temp as $f) {
            @unlink($f);
        }
        $this->temp = [];
    }

    /** QdnPhoto::DISK first, then the default disk, local and public. */
    private function disks(): array
    {
        return array_values(array_unique(array_filter([
            QdnPhoto::DISK,
            config('filesystems.default'),
            'local',
            'public',
        ], fn ($d) => is_string($d) && config("filesystems.disks.{$d}") !== null)));
    }

    private static function folders(): array
    {
        return [
            storage_path('app/private'),
            storage_path('app'),
            storage_path('app/public'),
            public_path('storage'),
            public_path(),
        ];
    }
}
