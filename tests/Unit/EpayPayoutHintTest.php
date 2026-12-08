<?php

namespace Tests\Unit;

use App\Domain\Epay\EpayService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which bank rows are put first as ePay's payout: a hint, so a miss costs a click and a false hit only an extra row on top. */
class EpayPayoutHintTest extends TestCase
{
    public static function rows(): array
    {
        return [
            'ePay AD, Cyrillic' => ['Ипей АД', null, true],
            'upper case' => ['ИПЕЙ АД', 'Превод', true],
            'EasyPay AD, Cyrillic' => ['Изипей АД', null, true],
            'EasyPay, Latin' => ['EASYPAY AD', null, true],
            'only in the reason' => ['Банка ДСК', 'плащания ePay.bg 12/2026', true],
            'e-pay' => [null, 'E-PAY payout', true],
            'an owner' => ['Мария Петрова', 'Ап. 7 такса', false],
            'a word that only contains it' => ['Ремонт Стипей ЕООД', 'repay loan', false],
            'nothing' => [null, null, false],
        ];
    }

    private const PAYMENTS = [
        ['id' => 'c', 'amount_minor' => 5000, 'received_on' => '2026-12-03'],
        ['id' => 'a', 'amount_minor' => 1835, 'received_on' => '2026-12-01'],
        ['id' => 'b', 'amount_minor' => 10627, 'received_on' => '2026-12-02'],
        ['id' => 'late', 'amount_minor' => 900, 'received_on' => '2026-12-09'],
    ];

    public function test_the_oldest_payments_that_reach_the_payout_are_suggested_with_the_fee_left_over(): void
    {
        // 18.35 + 106.27 = 124.62 paid; 123.42 came: 1.20 fee (under 1 %).
        $this->assertSame(['ids' => ['a', 'b'], 'fee_minor' => 120], EpayService::suggest(self::PAYMENTS, 12342, '2026-12-05'));
        // All three, no fee at all.
        $this->assertSame(['ids' => ['a', 'b', 'c'], 'fee_minor' => 0], EpayService::suggest(self::PAYMENTS, 17462, '2026-12-05'));
    }

    public function test_nothing_is_suggested_when_no_run_of_payments_fits_with_a_plausible_fee(): void
    {
        $this->assertNull(EpayService::suggest(self::PAYMENTS, 1000, '2026-12-05'));      // 18.35 for 10.00: a 45 % fee
        $this->assertNull(EpayService::suggest(self::PAYMENTS, 99999, '2026-12-05'));     // more than all of them
        $this->assertNull(EpayService::suggest(self::PAYMENTS, 800, '2026-11-30'));       // nothing paid before that day
        $this->assertNull(EpayService::suggest([], 800, '2026-12-05'));
    }

    public function test_a_payment_made_after_the_payout_is_never_part_of_it(): void
    {
        $this->assertSame(['ids' => ['a', 'b', 'c'], 'fee_minor' => 62], EpayService::suggest(self::PAYMENTS, 17400, '2026-12-05'));
        $this->assertNull(EpayService::suggest(self::PAYMENTS, 18300, '2026-12-05'));     // would need 'late', which came after
    }

    #[DataProvider('rows')]
    public function test_a_row_looks_like_e_pays_payout_or_not(?string $counterparty, ?string $reference, bool $expected): void
    {
        $this->assertSame($expected, EpayService::looksLikePayout($counterparty, $reference));
    }
}
