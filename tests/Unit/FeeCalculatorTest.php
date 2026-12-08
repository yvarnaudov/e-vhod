<?php

namespace Tests\Unit;

use App\Domain\Fees\Decimals;
use App\Domain\Fees\FeeCalculator;
use App\Domain\Fees\UnitFacts;
use App\Enums\CalcMethod;
use App\Support\Money;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class FeeCalculatorTest extends TestCase
{
    private FeeCalculator $calc;

    protected function setUp(): void
    {
        $this->calc = new FeeCalculator;
    }

    private function unit(string $id, string $area = '50', string $parts = '1', int $residents = 1): UnitFacts
    {
        return new UnitFacts($id, Decimals::toScaledInt($area, 2), Decimals::toScaledInt($parts, 6), $residents);
    }

    public function test_fixed_per_unit_gives_everyone_the_same_amount(): void
    {
        $r = $this->calc->calculate(CalcMethod::FixedPerUnit, 500, [$this->unit('a'), $this->unit('b', residents: 4)]);

        $this->assertSame(['a' => 500, 'b' => 500], $r);
    }

    public function test_fixed_per_resident_multiplies_by_residents(): void
    {
        $r = $this->calc->calculate(CalcMethod::FixedPerResident, 300, [$this->unit('a', residents: 0), $this->unit('b', residents: 2), $this->unit('c', residents: 3)]);

        $this->assertSame(['a' => 0, 'b' => 600, 'c' => 900], $r);
    }

    public function test_per_area_is_a_rate_per_square_metre_rounded_half_up(): void
    {
        // 0.15 €/m² × 65.50 m² = 9.825 -> 9.83 €
        $r = $this->calc->calculate(CalcMethod::PerArea, 15, [$this->unit('a', '65.50'), $this->unit('b', '10')]);

        $this->assertSame(['a' => 983, 'b' => 150], $r);
    }

    public function test_split_equal_distributes_the_total_exactly(): void
    {
        // 100.00 / 3 -> 33.33 + 33.33 + 33.34 (remainder to the first of the equally largest weights)
        $r = $this->calc->calculate(CalcMethod::SplitEqual, 10000, [$this->unit('a'), $this->unit('b'), $this->unit('c')]);

        $this->assertSame(10000, array_sum($r));
        $this->assertSame(['a' => 3334, 'b' => 3333, 'c' => 3333], $r);
    }

    public function test_split_by_ideal_parts_sums_exactly_to_the_total(): void
    {
        // Spec acceptance: 50.00 € split by ideal parts of a building whose parts sum to 100 -> exactly 50.00 €.
        $parts = ['1.234567', '2.5', '0.765433', '45.5', '20', '15.1', '10.9', '4'];
        $units = [];
        foreach ($parts as $i => $p) {
            $units[] = $this->unit("u$i", parts: $p);
        }

        $r = $this->calc->calculate(CalcMethod::SplitByIdealParts, 5000, $units);

        $this->assertSame(5000, array_sum($r));
        $this->assertSame(2275, $r['u3']); // 45.5% of 50.00
    }

    public function test_rounding_remainder_goes_to_the_unit_with_the_largest_weight(): void
    {
        // 1.00 € over weights 1:1:98 -> 0.01, 0.01, 0.98
        $r = $this->calc->calculate(CalcMethod::SplitByIdealParts, 100, [$this->unit('a', parts: '1'), $this->unit('b', parts: '1'), $this->unit('c', parts: '98')]);

        $this->assertSame(['a' => 1, 'b' => 1, 'c' => 98], $r);

        // 0.10 € over 1:1:1 -> 3.33c each; remainder 1c goes to the first largest
        $r = $this->calc->calculate(CalcMethod::SplitEqual, 10, [$this->unit('a'), $this->unit('b'), $this->unit('c')]);
        $this->assertSame(10, array_sum($r));
        $this->assertSame(['a' => 4, 'b' => 3, 'c' => 3], $r);
    }

    public function test_split_by_area_and_residents(): void
    {
        $units = [$this->unit('a', '40', residents: 1), $this->unit('b', '60', residents: 3)];

        $this->assertSame(['a' => 2000, 'b' => 3000], $this->calc->calculate(CalcMethod::SplitByArea, 5000, $units));
        $this->assertSame(['a' => 1250, 'b' => 3750], $this->calc->calculate(CalcMethod::SplitByResidents, 5000, $units));
    }

    public function test_splitting_with_no_weight_or_no_units_yields_zero_not_errors(): void
    {
        $this->assertSame(['a' => 0, 'b' => 0], $this->calc->calculate(CalcMethod::SplitByResidents, 5000, [$this->unit('a', residents: 0), $this->unit('b', residents: 0)]));
        $this->assertSame([], $this->calc->calculate(CalcMethod::SplitEqual, 5000, []));
    }

    public function test_sums_are_exact_for_many_random_buildings(): void
    {
        mt_srand(7);

        for ($round = 0; $round < 200; $round++) {
            $units = [];
            for ($i = 0, $n = mt_rand(1, 60); $i < $n; $i++) {
                $units[] = $this->unit("u$i", (string) mt_rand(100, 12000) / 100, (string) (mt_rand(1, 5000000) / 1000000), mt_rand(0, 6));
            }
            $total = mt_rand(1, 5_000_000);

            foreach ([CalcMethod::SplitEqual, CalcMethod::SplitByArea, CalcMethod::SplitByIdealParts] as $method) {
                $this->assertSame($total, array_sum($this->calc->calculate($method, $total, $units)), $method->value);
            }
        }
    }

    public function test_div_round_rounds_half_away_from_zero(): void
    {
        $this->assertSame(3, FeeCalculator::divRound(5, 2));
        $this->assertSame(-3, FeeCalculator::divRound(-5, 2));
        $this->assertSame(2, FeeCalculator::divRound(7, 4));
        $this->assertSame(0, FeeCalculator::divRound(0, 7));
    }

    public function test_decimals_convert_without_float_errors(): void
    {
        $this->assertSame(6550, Decimals::toScaledInt('65.50', 2));
        $this->assertSame(6551, Decimals::toScaledInt('65.505', 2));
        $this->assertSame(1234567, Decimals::toScaledInt('1.234567', 6));
        $this->assertSame(1000000, Decimals::toScaledInt('1', 6));
        $this->assertSame(0, Decimals::toScaledInt(null, 6));
        $this->assertSame(250, Decimals::toScaledInt(2.5, 2));
    }

    public function test_money_parse_and_format(): void
    {
        $this->assertSame(1250, Money::parse('12,5'));
        $this->assertSame(123456, Money::parse('1 234.56'));
        $this->assertSame(5, Money::parse('0.05'));
        $this->assertSame(-1000, Money::parse('-10'));
        $this->assertSame('12.50', Money::format(1250));
        $this->assertSame('-0.05', Money::format(-5));
        $this->assertSame('0.00', Money::format(0));
        $this->assertTrue(Money::isValid('10,5'));
        $this->assertFalse(Money::isValid('10.555'));
        $this->assertFalse(Money::isValid('abc'));

        $this->expectException(InvalidArgumentException::class);
        Money::parse('1.234');
    }
}
