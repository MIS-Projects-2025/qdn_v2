<?php

namespace App\Http\Requests;

use App\Models\Qdn;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreQdnValidationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // restrict to Department: PE once auth/roles are wired up
    }

    public function rules(): array
    {
        return [
            // PE records its disposition (Rework / Split Lot / Shutdown /
            // Shipback / Use As Is / Invalid) here, once.
            'disposition' => ['required', 'in:' . implode(',', Qdn::DISPOSITIONS)],
            // Issued To: one employee per department (the QDN can be issued
            // to several departments under the same QDN No). Required unless
            // the QDN is being closed as Invalid.
            'issued_to' => ['required_unless:disposition,' . Qdn::DISPOSITION_INVALID, 'nullable', 'array', 'max:10'],
            'issued_to.*.employee_id' => ['required', 'string', 'distinct'],
            'remarks' => ['nullable', 'string'],
            // Split Lot: at least one new lot (lot ID + quantity) from the
            // Split Lot modal. Ignored for every other disposition.
            'split_lots' => ['exclude_unless:disposition,' . Qdn::DISPOSITION_SPLIT_LOT, 'required', 'array', 'min:1', 'max:50'],
            'split_lots.*.lot_id' => ['exclude_unless:disposition,' . Qdn::DISPOSITION_SPLIT_LOT, 'required', 'string', 'max:100', 'distinct:ignore_case'],
            'split_lots.*.quantity' => ['exclude_unless:disposition,' . Qdn::DISPOSITION_SPLIT_LOT, 'required', 'integer', 'min:1'],
        ];
    }

    public function attributes(): array
    {
        return [
            'split_lots' => 'new lots',
            'split_lots.*.lot_id' => 'new lot ID',
            'split_lots.*.quantity' => 'new quantity',
        ];
    }

    /**
     * Checks that need the QDN itself: a new lot ID can't be the original
     * lot ID, and the new quantities together can't be more than the
     * original Lot Qty (when one was recorded).
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            if ($v->errors()->isNotEmpty() || $this->input('disposition') !== Qdn::DISPOSITION_SPLIT_LOT) {
                return;
            }

            $qdn = $this->route('qdn');
            foreach (
                self::splitLotErrors(
                    (array) $this->input('split_lots', []),
                    $qdn instanceof Qdn ? $qdn->lot_id : null,
                    $qdn instanceof Qdn ? $qdn->lot_qty : null,
                ) as $key => $message
            ) {
                $v->errors()->add($key, $message);
            }
        });
    }

    /**
     * @return array<string, string> error key => message
     */
    public static function splitLotErrors(array $rows, ?string $originalLotId, ?int $originalQty): array
    {
        $errors = [];
        $original = strtolower(trim((string) $originalLotId));

        foreach (array_values($rows) as $i => $row) {
            $lot = strtolower(trim((string) ($row['lot_id'] ?? '')));
            if ($original !== '' && $lot === $original) {
                $errors["split_lots.{$i}.lot_id"] = 'The new lot ID must be different from the original lot ID.';
            }
        }

        $total = array_sum(array_map(fn($r) => (int) ($r['quantity'] ?? 0), $rows));
        if ($originalQty !== null && $originalQty > 0 && $total > $originalQty) {
            $errors['split_lots'] = "The new quantities add up to {$total}, more than the original Lot Qty of {$originalQty}.";
        }

        return $errors;
    }

    public function messages(): array
    {
        return [
            'issued_to.required_unless' => 'Add at least one Issued To employee.',
            'issued_to.*.employee_id.distinct' => 'The same employee is listed twice.',
            'split_lots.required' => 'Split Lot needs at least one new lot ID and quantity.',
        ];
    }

    /**
     * Older clients (and the Customer: Others path) send a single
     * issued_to_employee_id -- treat it as a one-row issued_to list.
     */
    protected function prepareForValidation(): void
    {
        if (!$this->has('issued_to') && $this->filled('issued_to_employee_id')) {
            $this->merge(['issued_to' => [['employee_id' => (string) $this->input('issued_to_employee_id')]]]);
        }
    }
}
