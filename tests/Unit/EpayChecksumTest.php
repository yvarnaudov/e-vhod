<?php

namespace Tests\Unit;

use App\Domain\Epay\Checksum;
use App\Domain\Epay\PaymentCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EpayChecksumTest extends TestCase
{
    private const SECRET = '3EA1ABD845C3D684';

    /** The signed example requests of https://kb.epay.bg/bg/billing/protocol/ (all signed with the secret ePay prints there). */
    public static function documentedRequests(): array
    {
        $tid = '20170317121650591535700020';

        return [
            'check' => [['IDN' => '12345', 'MERCHANTID' => '0000334', 'TYPE' => 'CHECK'], '702de02734d25c719c6ccc87526478e851f6271d'],
            'billing check' => [['IDN' => '12345', 'MERCHANTID' => '0000334', 'TYPE' => 'BILLING', 'TID' => $tid], '2736e17a183ed4b6923f7e0395b6c0523fdf0404'],
            'full payment' => [['DATE' => '20170316181226', 'TYPE' => 'BILLING', 'MERCHANTID' => '0000334', 'IDN' => '12345', 'TOTAL' => '16600', 'TID' => $tid], '823383f09ab489fe172762703f8c047ce4428530'],
            'one invoice paid' => [['DATE' => '20170316181226', 'TYPE' => 'BILLING', 'MERCHANTID' => '0000334', 'IDN' => '12345', 'TOTAL' => '7800', 'TID' => $tid, 'INVOICES' => '12345.001'], '06c5786385a673bfcc25a10a6d59722769bca25f'],
            'partial payment' => [['DATE' => '20170316181226', 'TYPE' => 'PARTIAL', 'MERCHANTID' => '0000334', 'IDN' => '12345', 'TOTAL' => '100', 'TID' => $tid], '70514b288b2167b5bcf6324eaddc1a8179cebd57'],
            'deposit check' => [['IDN' => '12345', 'MERCHANTID' => '0000334', 'TYPE' => 'DEPOSIT', 'TID' => $tid, 'TOTAL' => '2000'], '123c13322543764d4af33d87a4a8dd0965777ed6'],
        ];
    }

    #[DataProvider('documentedRequests')]
    public function test_it_reproduces_the_signatures_in_the_epay_documentation(array $params, string $expected): void
    {
        $this->assertSame($expected, Checksum::sign($params, self::SECRET));
        $this->assertTrue(Checksum::isValid($params + ['CHECKSUM' => $expected], self::SECRET));
        $this->assertTrue(Checksum::isValid($params + ['CHECKSUM' => strtoupper($expected)], self::SECRET), 'hex case does not matter');
    }

    public function test_the_order_of_the_parameters_does_not_matter_and_the_checksum_itself_is_not_signed(): void
    {
        [$params, $expected] = self::documentedRequests()['full payment'];

        $this->assertSame($expected, Checksum::sign(array_reverse($params) + ['CHECKSUM' => 'whatever'], self::SECRET));
    }

    public function test_a_changed_wrong_missing_or_array_value_is_refused(): void
    {
        [$params, $expected] = self::documentedRequests()['full payment'];
        $signed = $params + ['CHECKSUM' => $expected];

        $this->assertFalse(Checksum::isValid(['TOTAL' => '99999'] + $signed, self::SECRET), 'amount changed after signing');
        $this->assertFalse(Checksum::isValid($signed, 'another secret'));
        $this->assertFalse(Checksum::isValid($params, self::SECRET), 'no checksum');
        $this->assertFalse(Checksum::isValid(['CHECKSUM' => ''] + $params, self::SECRET));
        $this->assertFalse(Checksum::isValid(['IDN' => ['12345']] + $signed, self::SECRET), 'an array is never a valid value');
        $this->assertFalse(Checksum::isValid($params + ['CHECKSUM' => [$expected]], self::SECRET));
    }

    public function test_payment_codes_are_six_digits_without_a_leading_zero_and_carry_a_check_digit(): void
    {
        for ($i = 0; $i < 300; $i++) {
            $code = PaymentCode::random();

            $this->assertMatchesRegularExpression('/^[1-9]\d{5}$/', $code);
            $this->assertTrue(PaymentCode::isValid($code));
        }
    }

    public function test_a_single_wrong_digit_or_swapped_neighbours_never_make_another_valid_code(): void
    {
        for ($n = 0; $n < 50; $n++) {
            $code = PaymentCode::random();

            // Luhn catches every single mistyped digit...
            foreach (str_split($code) as $position => $digit) {
                foreach (range($position === 0 ? 1 : 0, 9) as $other) {
                    if ((string) $other !== $digit) {
                        $this->assertFalse(PaymentCode::isValid(substr_replace($code, (string) $other, $position, 1)), "{$code}: digit {$position} typed as {$other}");
                    }
                }
            }

            // ...and every swap of two neighbours, except 09 <-> 90 (a known blind spot of the algorithm).
            foreach (range(0, 4) as $i) {
                if ($code[$i] === $code[$i + 1] || abs((int) $code[$i] - (int) $code[$i + 1]) === 9) {
                    continue;
                }

                $swapped = $code;
                [$swapped[$i], $swapped[$i + 1]] = [$swapped[$i + 1], $swapped[$i]];

                if ($swapped[0] !== '0') {
                    $this->assertFalse(PaymentCode::isValid($swapped), "{$code} with positions {$i} and ".($i + 1).' swapped');
                }
            }
        }

        $this->assertFalse(PaymentCode::isValid('12345'), 'too short');
        $this->assertFalse(PaymentCode::isValid('1234567'), 'too long');
        $this->assertFalse(PaymentCode::isValid('abcdef'));
        $this->assertFalse(PaymentCode::isValid('012345'), 'a leading zero is never issued');
    }
}
