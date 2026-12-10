<?php

namespace Tests\Feature;

use App\Http\Requests\StoreQdnValidationRequest;
use Tests\TestCase;

class SplitLotDispositionTest extends TestCase
{
    private function errors(array $input): array
    {
        $request = new StoreQdnValidationRequest;

        return validator($input, $request->rules(), $request->messages(), $request->attributes())->errors()->keys();
    }

    public function test_split_lot_needs_at_least_one_new_lot(): void
    {
        $this->assertContains('split_lots', $this->errors(['disposition' => 'split_lot', 'issued_to' => [['employee_id' => '1705']]]));
        $this->assertContains('split_lots', $this->errors(['disposition' => 'split_lot', 'issued_to' => [['employee_id' => '1705']], 'split_lots' => []]));
    }

    public function test_each_new_lot_needs_lot_id_and_positive_quantity(): void
    {
        $keys = $this->errors([
            'disposition' => 'split_lot',
            'issued_to' => [['employee_id' => '1705']],
            'split_lots' => [['lot_id' => '', 'quantity' => 0], ['lot_id' => 'B2', 'quantity' => 'x']],
        ]);
        $this->assertContains('split_lots.0.lot_id', $keys);
        $this->assertContains('split_lots.0.quantity', $keys);
        $this->assertContains('split_lots.1.quantity', $keys);
    }

    public function test_duplicate_new_lot_ids_fail(): void
    {
        $keys = $this->errors([
            'disposition' => 'split_lot',
            'issued_to' => [['employee_id' => '1705']],
            'split_lots' => [['lot_id' => 'A1', 'quantity' => 5], ['lot_id' => 'a1', 'quantity' => 5]],
        ]);
        $this->assertNotEmpty(array_filter($keys, fn($k) => str_starts_with($k, 'split_lots.')));
    }

    public function test_valid_split_lot_passes(): void
    {
        $this->assertSame([], $this->errors([
            'disposition' => 'split_lot',
            'issued_to' => [['employee_id' => '1705']],
            'split_lots' => [['lot_id' => 'A1-S1', 'quantity' => 40], ['lot_id' => 'A1-S2', 'quantity' => 60]],
        ]));
    }

    public function test_other_dispositions_ignore_split_lots(): void
    {
        $this->assertSame([], $this->errors(['disposition' => 'rework', 'issued_to' => [['employee_id' => '1705']]]));
        $this->assertSame([], $this->errors(['disposition' => 'invalid', 'split_lots' => [['lot_id' => '', 'quantity' => 0]]]));
    }

    public function test_new_lot_cannot_reuse_original_lot_or_exceed_lot_qty(): void
    {
        $errors = StoreQdnValidationRequest::splitLotErrors(
            [['lot_id' => ' a1 ', 'quantity' => 70], ['lot_id' => 'A1-S2', 'quantity' => 40]],
            'A1',
            100,
        );
        $this->assertArrayHasKey('split_lots.0.lot_id', $errors);
        $this->assertArrayHasKey('split_lots', $errors);

        $this->assertSame([], StoreQdnValidationRequest::splitLotErrors(
            [['lot_id' => 'A1-S1', 'quantity' => 100]], 'A1', 100,
        ));
        // No Lot Qty recorded: no total check.
        $this->assertSame([], StoreQdnValidationRequest::splitLotErrors(
            [['lot_id' => 'A1-S1', 'quantity' => 999]], 'A1', null,
        ));
    }
}
