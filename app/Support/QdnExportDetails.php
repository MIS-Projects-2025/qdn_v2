<?php

namespace App\Support;

use App\Models\Qdn;

/**
 * Details of Issuance + PE Validation columns for Excel / CSV exports, the
 * same fields the QDN detail page shows in those two sections. Used by the
 * FVI / OQA export; same columns and formatting as the QDN Dashboard export.
 *
 * Load with(QdnExportDetails::RELATIONS) on the export query. A QDN issued
 * to several departments lists them in PE's order, separated by "; ".
 */
class QdnExportDetails
{
    public const RELATIONS = ['validation', 'issuedDepartments'];

    /** qdns columns row() reads. */
    public const COLUMNS = [
        'id', 'customer_name', 'lot_qty', 'package_name', 'machine_num', 'detected_at', 'details',
        'issued_by', 'issuing_department', 'issued_department',
        'pe_disposition', 'pe_disposition_by', 'pe_disposition_at', 'pe_disposition_remarks',
    ];

    public const ISSUANCE_HEADINGS = [
        'Package Type', 'Machine No', 'Date & Time of Detection',
        'Details of Non-Conformity / Failure Mode', 'Issued By', 'Issuing Department',
        'Issued To', 'Issued To Department', 'Prod Line',
    ];

    public const PE_VALIDATION_HEADINGS = [
        'PE Disposition', 'Split Lot - New Lots', 'Issued To Emp No', 'Station', 'Team Responsible',
        'Validated By', 'Validated At', 'PE Validation Remarks',
    ];

    /** Details of Issuance cells, in ISSUANCE_HEADINGS order. */
    public static function issuance(Qdn $q): array
    {
        return [
            $q->package_name,
            $q->machine_num,
            $q->detected_at?->format('Y-m-d H:i'),
            self::plainText($q->details),
            $q->issued_by,
            $q->issuing_department,
            self::joinIssued($q, 'issued_to_name'),
            QdnListColumns::departments($q),
            QdnListColumns::prodlines($q),
        ];
    }

    /** PE Validation cells, in PE_VALIDATION_HEADINGS order. */
    public static function peValidation(Qdn $q): array
    {
        $v = $q->validation;
        // Customer: Others skips PE Validation, so it has no disposition.
        $others = strcasecmp(trim((string) $q->customer_name), 'others') === 0;
        $validatedAt = $v?->validated_at ?? $q->pe_disposition_at;

        return [
            $others ? null : $q->peDispositionLabel(),
            $q->pe_disposition === Qdn::DISPOSITION_SPLIT_LOT
                ? ($q->splitLots->map(fn ($l) => trim("{$l->lot_id} ({$l->quantity})"))->implode('; ') ?: null)
                : null,
            self::joinIssued($q, 'issued_to_employee_id'),
            self::joinIssued($q, 'station'),
            self::joinIssued($q, 'team'),
            $v?->validated_by ?? $q->pe_disposition_by,
            $validatedAt instanceof \DateTimeInterface ? $validatedAt->format('Y-m-d H:i') : ($validatedAt ?: null),
            self::plainText($v?->remarks ?? $q->pe_disposition_remarks),
        ];
    }

    /** One field of every Issued To department (else the latest validation), "; "-separated. */
    private static function joinIssued(Qdn $q, string $field): ?string
    {
        $rows = $q->issuedDepartments->isNotEmpty()
            ? $q->issuedDepartments
            : collect($q->validation ? [$q->validation] : []);
        $joined = $rows->map(fn ($r) => trim((string) $r->{$field}))->filter()->implode('; ');

        return $joined !== '' ? $joined : null;
    }

    /** Rich-text (HTML) field as one line of plain text. */
    public static function plainText(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }
        $text = preg_replace('/<(br|\/p|\/div|\/li)\b[^>]*>/i', ' ', $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text));
        // Control characters break the .xlsx XML; Excel cells stop at 32,767 characters.
        $text = mb_substr(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text), 0, 32000);

        return $text !== '' ? $text : null;
    }
}
