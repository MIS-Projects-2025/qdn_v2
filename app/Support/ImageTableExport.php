<?php

namespace App\Support;

/**
 * Excel (.xlsx) download with pictures in the cells, for exports that
 * include QDN photos. Same no-extra-package approach as TableExport
 * (PHP ext-zip; ext-gd is used to shrink photos when it's installed).
 *
 * $rows: iterable of ['cells' => [...values...], 'images' => [absolute file paths]].
 * Each row's images go in the "Photo 1", "Photo 2"... columns added after
 * $headings (up to $maxImages per row), one picture per cell, sized to fit
 * the row (aspect ratio kept). Rows with pictures are made taller.
 */
class ImageTableExport
{
    private const ROW_HEIGHT_PT = 90;        // rows that have a picture
    private const IMAGE_MAX_PX = 112;        // picture box inside the cell (height and width)
    private const IMAGE_COL_WIDTH = 17;      // Excel character units (~124 px)
    private const STORE_MAX_PX = 600;        // photos are shrunk to this before embedding
    private const EMU_PER_PX = 9525;

    public static function download(string $filename, array $headings, iterable $rows, int $maxImages = 5)
    {
        abort_unless(class_exists(\ZipArchive::class), 500, 'Excel export needs the PHP zip extension. Use CSV, or enable extension=zip in php.ini.');

        $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
        $tempFiles = [];
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::OVERWRITE);

        $firstImageCol = count($headings);
        $photoHeadings = array_map(fn ($n) => "Photo {$n}", range(1, max(1, $maxImages)));

        $sheetRows = self::xmlRow(1, array_merge($headings, $photoHeadings), true);
        $anchors = '';
        $drawingRels = '';
        $media = 0;
        $r = 2;
        foreach ($rows as $row) {
            $cells = array_values($row['cells'] ?? []);
            $placed = 0;
            foreach (array_slice($row['images'] ?? [], 0, $maxImages) as $slot => $path) {
                // An entry can be ['error' => why] from the caller (file not found).
                $image = is_array($path) ? $path : self::prepare((string) $path, $tempFiles);
                if (isset($image['error'])) {
                    // Say why in the Photo N cell instead of leaving it blank.
                    $cells = array_pad($cells, $firstImageCol + $slot, null);
                    $cells[$firstImageCol + $slot] = $image['error'];
                    continue;
                }
                $media++;
                $zip->addFile($image['path'], "xl/media/image{$media}.{$image['ext']}");
                $drawingRels .= "<Relationship Id=\"rId{$media}\" Type=\"http://schemas.openxmlformats.org/officeDocument/2006/relationships/image\" Target=\"../media/image{$media}.{$image['ext']}\"/>";
                $anchors .= self::anchor($media, $firstImageCol + $slot, $r - 1, $image['w'], $image['h']);
                $placed++;
            }
            $sheetRows .= self::xmlRow($r, $cells, false, $placed > 0 ? self::ROW_HEIGHT_PT : null);
            $r++;
        }

        $cols = '<cols>';
        for ($i = 0; $i < count($headings); $i++) {
            $cols .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="18" customWidth="1"/>';
        }
        $cols .= '<col min="' . ($firstImageCol + 1) . '" max="' . ($firstImageCol + count($photoHeadings)) . '" width="' . self::IMAGE_COL_WIDTH . '" customWidth="1"/>';
        $cols .= '</cols>';

        $hasDrawing = $media > 0;
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="jpeg" ContentType="image/jpeg"/>'
            . '<Default Extension="png" ContentType="image/png"/>'
            . '<Default Extension="gif" ContentType="image/gif"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . ($hasDrawing ? '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>' : '')
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            . '</Relationships>');
        // Style 1 = bold (heading row), style 2 = top-aligned, wrapped (data rows).
        $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
            . '<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
            . '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/>'
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/>'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf></cellXfs>'
            . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles>'
            . '</styleSheet>');

        $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            . $cols
            . '<sheetData>' . $sheetRows . '</sheetData>'
            . ($hasDrawing ? '<drawing r:id="rId1"/>' : '')
            . '</worksheet>');

        if ($hasDrawing) {
            $zip->addFromString('xl/worksheets/_rels/sheet1.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>'
                . '</Relationships>');
            $zip->addFromString('xl/drawings/drawing1.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                . $anchors . '</xdr:wsDr>');
            $zip->addFromString('xl/drawings/_rels/drawing1.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $drawingRels . '</Relationships>');
        }

        $zip->close();
        foreach ($tempFiles as $f) {
            @unlink($f);
        }

        return response()->download($tmp, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    /** Picture anchored to one cell (0-based col / row), with a small margin. */
    private static function anchor(int $id, int $col, int $row, int $w, int $h): string
    {
        $cx = $w * self::EMU_PER_PX;
        $cy = $h * self::EMU_PER_PX;
        $off = 4 * self::EMU_PER_PX;

        return '<xdr:oneCellAnchor>'
            . "<xdr:from><xdr:col>{$col}</xdr:col><xdr:colOff>{$off}</xdr:colOff><xdr:row>{$row}</xdr:row><xdr:rowOff>{$off}</xdr:rowOff></xdr:from>"
            . "<xdr:ext cx=\"{$cx}\" cy=\"{$cy}\"/>"
            . '<xdr:pic><xdr:nvPicPr>'
            . "<xdr:cNvPr id=\"" . ($id + 1) . "\" name=\"Photo {$id}\"/>"
            . '<xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
            . "<xdr:blipFill><a:blip r:embed=\"rId{$id}\"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>"
            . "<xdr:spPr><a:xfrm><a:off x=\"0\" y=\"0\"/><a:ext cx=\"{$cx}\" cy=\"{$cy}\"/></a:xfrm><a:prstGeom prst=\"rect\"><a:avLst/></a:prstGeom></xdr:spPr>"
            . '</xdr:pic><xdr:clientData/></xdr:oneCellAnchor>';
    }

    /**
     * ['path', 'ext', 'w', 'h'] for one photo file (w / h = display size in
     * px), or ['error' => why] when it can't be embedded. JPG / PNG / GIF are
     * embedded as they are; any other format GD can read (WebP, BMP...) is
     * converted to JPG. Big photos are shrunk to STORE_MAX_PX with GD (when
     * installed) so the file stays small.
     */
    private static function prepare(string $path, array &$tempFiles): array
    {
        if ($path === '' || !is_file($path)) {
            return ['error' => 'Photo file not found on the server' . ($path !== '' ? ': ' . basename($path) : '')];
        }
        if (!is_readable($path)) {
            return ['error' => 'Photo file not readable (permissions): ' . basename($path)];
        }
        $info = @getimagesize($path);
        $ext = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'jpeg',
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_GIF => 'gif',
            default => null,
        };
        [$w, $h] = [(int) ($info[0] ?? 0), (int) ($info[1] ?? 0)];
        $hasGd = function_exists('imagecreatefromstring');

        if ((!$ext || !$w || !$h) && !$hasGd) {
            return ['error' => 'Not a JPG / PNG photo (enable PHP ext-gd to convert it): ' . basename($path)];
        }

        if ($hasGd && (!$ext || !$w || !$h || max($w, $h) > self::STORE_MAX_PX)) {
            $src = @imagecreatefromstring((string) file_get_contents($path));
            if (!$src) {
                return $ext && $w && $h
                    ? self::fit($path, $ext, $w, $h)
                    : ['error' => 'Not a readable image: ' . basename($path)];
            }
            [$w, $h] = [imagesx($src), imagesy($src)];
            $scale = min(1, self::STORE_MAX_PX / max($w, $h));
            $nw = max(1, (int) round($w * $scale));
            $nh = max(1, (int) round($h * $scale));
            $dst = imagecreatetruecolor($nw, $nh);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // transparent PNG -> white
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $out = tempnam(sys_get_temp_dir(), 'qdnimg');
            $ok = imagejpeg($dst, $out, 82);
            imagedestroy($src);
            imagedestroy($dst);
            if ($ok) {
                $tempFiles[] = $out;

                return self::fit($out, 'jpeg', $nw, $nh);
            }
            @unlink($out);
            if (!$ext) {
                return ['error' => 'Could not convert photo: ' . basename($path)];
            }
        }

        return self::fit($path, $ext, $w, $h);
    }

    private static function fit(string $path, string $ext, int $w, int $h): array
    {
        $scale = min(1, self::IMAGE_MAX_PX / max($w, $h));

        return [
            'path' => $path,
            'ext' => $ext,
            'w' => max(1, (int) round($w * $scale)),
            'h' => max(1, (int) round($h * $scale)),
        ];
    }

    // -- Cell / row XML (same cell rules as TableExport; data rows top-aligned) --

    private static function xmlRow(int $r, array $values, bool $bold = false, ?float $heightPt = null): string
    {
        $cells = '';
        $style = $bold ? ' s="1"' : ' s="2"';
        foreach (array_values($values) as $i => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $ref = self::column($i) . $r;
            if (is_int($value) || is_float($value)) {
                $cells .= "<c r=\"{$ref}\"{$style}><v>{$value}</v></c>";
            } else {
                $text = htmlspecialchars((string) $value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $cells .= "<c r=\"{$ref}\" t=\"inlineStr\"{$style}><is><t xml:space=\"preserve\">{$text}</t></is></c>";
            }
        }
        $height = $heightPt ? " ht=\"{$heightPt}\" customHeight=\"1\"" : '';

        return "<row r=\"{$r}\"{$height}>{$cells}</row>";
    }

    private static function column(int $index): string
    {
        $name = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $name = chr(65 + ($n - 1) % 26) . $name;
        }

        return $name;
    }
}
