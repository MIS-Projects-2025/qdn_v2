<?php

namespace App\Support;

use App\Models\Qdn;

/**
 * Extra columns shared by the dashboard lists (My Dashboard tables and the
 * QDN Dashboard's "QDNs Matching Filters"): Machine No, Package Type,
 * Department and Prod Line, plus the Update action (QdnNextStep).
 *
 * Department and Prod Line come from every Issued To department of the QDN
 * (qdn_issued_departments, in PE's order), falling back to the latest
 * qdn_validations row, then qdns.issued_department, for older QDNs. Prod
 * Line is the value saved at PE Validation, not the live masterlist lookup
 * the detail page does, so a list of 500 rows needs no masterlist queries.
 */
class QdnListColumns
{
    /** qdns columns the list rows and QdnNextStep need, on top of the list's own. */
    public const COLUMNS = [
        'id', 'status', 'capa_round', 'customer_name', 'issued_by', 'issuing_department',
        'issued_department', 'machine_num', 'package_name',
    ];

    /** Eager loads for row(): Issued To departments, latest validation, cross approvals. */
    public static function relations(): array
    {
        return array_values(array_unique(array_merge(['validation'], QdnNextStep::withRelations())));
    }

    public static function row(Qdn $qdn): array
    {
        return [
            'machine_num' => $qdn->machine_num,
            'package_name' => $qdn->package_name,
            'department' => self::departments($qdn),
            'prodline' => self::prodlines($qdn),
            'next_step' => QdnNextStep::for($qdn),
        ];
    }

    public static function departments(Qdn $qdn): ?string
    {
        $names = $qdn->issuedDepartments->pluck('department');
        if ($names->filter()->isEmpty() && $qdn->validation) {
            $names = collect([$qdn->validation->department]);
        }
        $names = self::clean($names);

        return $names !== '' ? $names : (trim((string) $qdn->issued_department) ?: null);
    }

    public static function prodlines(Qdn $qdn): ?string
    {
        $lines = $qdn->issuedDepartments->pluck('prodline');
        if ($lines->filter()->isEmpty() && $qdn->validation) {
            $lines = collect([$qdn->validation->prodline]);
        }
        $lines = self::clean($lines);

        return $lines !== '' ? $lines : null;
    }

    private static function clean($values): string
    {
        return $values
            ->map(fn ($v) => trim((string) $v))
            ->filter()
            ->unique()
            ->implode(', ');
    }
}
