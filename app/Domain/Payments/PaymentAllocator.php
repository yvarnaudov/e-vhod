<?php

namespace App\Domain\Payments;

/** Pure: distributes an amount over charges that are already in the desired order (oldest first). */
class PaymentAllocator
{
    /**
     * @param  list<array{id: string, outstanding: int}>  $charges  ordered, oldest first
     * @return array{allocations: array<string, int>, remainder: int}
     */
    public function allocate(int $amountMinor, array $charges): array
    {
        $left = max(0, $amountMinor);
        $allocations = [];

        foreach ($charges as $charge) {
            if ($left === 0) {
                break;
            }

            $take = min($left, max(0, $charge['outstanding']));
            if ($take > 0) {
                $allocations[$charge['id']] = $take;
                $left -= $take;
            }
        }

        return ['allocations' => $allocations, 'remainder' => $left];
    }
}
