<?php

namespace Tests\Unit;

use App\Domain\Payments\PaymentAllocator;
use PHPUnit\Framework\TestCase;

class PaymentAllocatorTest extends TestCase
{
    private function charges(int ...$outstanding): array
    {
        return array_map(fn ($o, $i) => ['id' => "c$i", 'outstanding' => $o], $outstanding, array_keys($outstanding));
    }

    public function test_pays_oldest_first_and_partially_pays_the_last_one(): void
    {
        $r = (new PaymentAllocator)->allocate(3000, $this->charges(2000, 2000));

        $this->assertSame(['c0' => 2000, 'c1' => 1000], $r['allocations']);
        $this->assertSame(0, $r['remainder']);
    }

    public function test_overpayment_leaves_a_remainder(): void
    {
        $r = (new PaymentAllocator)->allocate(5000, $this->charges(2000, 2000));

        $this->assertSame(['c0' => 2000, 'c1' => 2000], $r['allocations']);
        $this->assertSame(1000, $r['remainder']);
    }

    public function test_no_charges_means_everything_is_advance(): void
    {
        $this->assertSame(['allocations' => [], 'remainder' => 700], (new PaymentAllocator)->allocate(700, []));
    }

    public function test_already_settled_charges_and_zero_amounts_are_skipped(): void
    {
        $r = (new PaymentAllocator)->allocate(100, $this->charges(0, 500));

        $this->assertSame(['c1' => 100], $r['allocations']);
        $this->assertSame(['allocations' => [], 'remainder' => 0], (new PaymentAllocator)->allocate(0, $this->charges(500)));
    }
}
