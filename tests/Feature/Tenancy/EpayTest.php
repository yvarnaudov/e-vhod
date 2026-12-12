<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Epay\Checksum;
use App\Domain\Epay\EpayService;
use App\Domain\Epay\PaymentCode;
use App\Domain\Payments\PaymentService;
use App\Enums\BankTransactionStatus;
use App\Enums\ChargeStatus;
use App\Enums\ExpenseStatus;
use App\Enums\PaymentMethod;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Building;
use App\Models\Charge;
use App\Models\EpayMerchant;
use App\Models\EpayNotification;
use App\Models\EpaySettlement;
use App\Models\Expense;
use App\Models\Fund;
use App\Models\Ownership;
use App\Models\Payment;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** The ePay Billing protocol (https://kb.epay.bg/bg/billing/protocol/) from the merchant's side, and what happens to the money afterwards. */
class EpayTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private const SECRET = '3EA1ABD845C3D684';

    private const MERCHANT = '0000334';

    private const TID = '20261203101010123456700020'; // DATE + STAN + AID (70002x = an EasyPay cash desk)

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private BankAccount $account;

    private Unit $unit;

    private Unit $other;

    private EpayMerchant $merchant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create(['name' => 'Блок 12']);
            $this->account = BankAccount::factory()->create(['building_id' => $this->building->id]);
            $this->unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '7']);
            $this->other = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '8']);
            $this->merchant = EpayMerchant::create([
                'building_id' => $this->building->id, 'merchant_id' => self::MERCHANT, 'secret' => self::SECRET, 'bank_account_id' => $this->account->id, 'active' => true,
            ]);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function charge(string $period, int $minor, ?Unit $unit = null, ?Building $building = null): Charge
    {
        return $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => ($building ?? $this->building)->id, 'unit_id' => ($unit ?? $this->unit)->id, 'period' => $period, 'description' => "Такса $period",
            'amount_minor' => $minor, 'currency' => 'EUR', 'due_date' => "$period-10", 'status' => ChargeStatus::Open, 'generated_at' => now(),
        ]));
    }

    private function signed(array $params, string $secret = self::SECRET): string
    {
        return http_build_query($params + ['CHECKSUM' => Checksum::sign($params, $secret)]);
    }

    private function init(array $params, string $secret = self::SECRET)
    {
        return $this->getJson('/epay/pay/init?'.$this->signed($params + ['MERCHANTID' => self::MERCHANT, 'IDN' => $this->unit->payment_code, 'TYPE' => 'BILLING', 'TID' => self::TID], $secret));
    }

    private function confirm(array $params = [], string $secret = self::SECRET)
    {
        return $this->getJson('/epay/pay/confirm?'.$this->signed($params + [
            'MERCHANTID' => self::MERCHANT, 'IDN' => $this->unit->payment_code, 'TYPE' => 'BILLING', 'TID' => self::TID, 'DATE' => '20261203101010', 'TOTAL' => '2500',
        ], $secret));
    }

    private function payments(): Collection
    {
        return $this->inTenant($this->tenant, fn () => Payment::orderBy('created_at')->get());
    }

    // ---- the number ----------------------------------------------------------------------------------------------

    public function test_every_unit_gets_its_own_valid_payment_code_unique_in_the_building(): void
    {
        $codes = $this->inTenant($this->tenant, function () {
            Unit::factory()->count(40)->create(['building_id' => $this->building->id]);

            return Unit::where('building_id', $this->building->id)->pluck('payment_code');
        });

        $this->assertCount(42, $codes);
        $this->assertSame($codes->count(), $codes->unique()->count());
        $codes->each(fn ($c) => $this->assertTrue(PaymentCode::isValid($c)));
    }

    // ---- pay/init ------------------------------------------------------------------------------------------------

    public function test_a_single_obligation_is_answered_as_one_amount(): void
    {
        $this->charge('2026-12', 2500);

        $this->init([])->assertOk()->assertJson([
            'STATUS' => '00', 'IDN' => $this->unit->payment_code, 'AMOUNT' => '2500', 'SHORTDESC' => 'Апартамент 7', 'VALIDTO' => max(today(), Carbon::parse('2026-12-10'))->format('Ymd'),
        ])->assertJsonMissingPath('INVOICES')
            ->assertJsonPath('LONGDESC', fn (string $text) => str_contains($text, 'Блок 12') && str_contains($text, 'Такса 2026-12'));
    }

    public function test_several_obligations_are_offered_as_invoices_the_payer_can_pick(): void
    {
        $jan = $this->charge('2026-01', 2000);
        $feb = $this->charge('2026-02', 3000);

        $answer = $this->init([])->assertOk()->assertJson(['STATUS' => '00', 'AMOUNT' => '5000'])->json();

        $this->assertCount(2, $answer['INVOICES']);
        $this->assertSame('2000', $answer['INVOICES'][0]['AMOUNT']);
        $this->assertSame($this->unit->payment_code.'.'.substr(str_replace('-', '', $jan->id), -12), $answer['INVOICES'][0]['IDN']);
        $this->assertSame('3000', $answer['INVOICES'][1]['AMOUNT']);
        $this->assertLessThanOrEqual(40, mb_strlen($answer['INVOICES'][1]['SHORTDESC']));
    }

    public function test_an_overdue_obligation_is_still_valid_today(): void
    {
        $this->charge('2020-01', 2000);

        $this->init([])->assertJson(['STATUS' => '00', 'VALIDTO' => today()->format('Ymd')]);
    }

    public function test_too_many_obligations_are_one_combined_sum(): void
    {
        foreach (range(1, 21) as $month) {
            $this->charge(sprintf('%d-%02d', 2024 + intdiv($month - 1, 12), (($month - 1) % 12) + 1), 100);
        }

        $this->init([])->assertJson(['STATUS' => '00', 'AMOUNT' => '2100'])->assertJsonMissingPath('INVOICES');
    }

    public function test_what_is_not_owed_or_not_ours_gets_the_documented_status(): void
    {
        $this->init([])->assertJson(['STATUS' => '62']);                                       // nothing owed

        $this->charge('2026-12', 2500);
        $this->init(['IDN' => '999999'])->assertJson(['STATUS' => '14']);                      // unknown number
        $this->init(['IDN' => '12345'])->assertJson(['STATUS' => '14']);                       // not even a valid number
        $this->init(['TYPE' => 'NONSENSE'])->assertJson(['STATUS' => '96']);
        $this->init([], 'not the secret')->assertJson(['STATUS' => '93']);                     // wrong signature
        $this->getJson('/epay/pay/init?'.$this->signed(['MERCHANTID' => '9999999', 'IDN' => $this->unit->payment_code, 'TYPE' => 'CHECK']))
            ->assertJson(['STATUS' => '93']);                                                  // unknown merchant looks like a wrong signature
        $this->getJson('/epay/pay/init?IDN='.$this->unit->payment_code)->assertJson(['STATUS' => '93']);
        $this->getJson('/epay/pay/init?MERCHANTID[]=1&CHECKSUM[]=2')->assertJson(['STATUS' => '93']);

        $this->inTenant($this->tenant, fn () => $this->merchant->update(['active' => false]));
        $this->init([])->assertJson(['STATUS' => '80']);                                       // not live yet: "try later"
    }

    public function test_a_deposit_check_needs_a_positive_amount_and_shows_only_the_unit(): void
    {
        $this->init(['TYPE' => 'DEPOSIT', 'TOTAL' => '2000'])->assertJson(['STATUS' => '00', 'SHORTDESC' => 'Апартамент 7']);
        $this->init(['TYPE' => 'DEPOSIT', 'TOTAL' => '0'])->assertJson(['STATUS' => '13']);
        $this->init(['TYPE' => 'DEPOSIT', 'TOTAL' => '-5'])->assertJson(['STATUS' => '13']);
        $this->init(['TYPE' => 'DEPOSIT'])->assertJson(['STATUS' => '13']);
    }

    public function test_the_answer_never_names_an_owner(): void
    {
        $this->charge('2026-12', 2500);
        $owner = $this->inTenant($this->tenant, function () {
            $person = Person::factory()->create(['name' => 'Иван Секретов']);
            Ownership::create(['unit_id' => $this->unit->id, 'person_id' => $person->id, 'share_numerator' => 1, 'share_denominator' => 1]);

            return $person;
        });

        $this->assertStringNotContainsString($owner->name, $this->init([])->getContent());
    }

    // ---- pay/confirm ---------------------------------------------------------------------------------------------

    public function test_a_payment_is_recorded_like_any_other_and_oldest_first(): void
    {
        $jan = $this->charge('2026-01', 2000);
        $feb = $this->charge('2026-02', 2000);

        $this->confirm(['TOTAL' => '3000'])->assertOk()->assertExactJson(['STATUS' => '00']);

        $payment = $this->payments()->sole();
        $this->assertSame(PaymentMethod::Epay, $payment->method);
        $this->assertSame(3000, $payment->amount_minor);
        $this->assertSame($this->unit->id, $payment->unit_id);
        $this->assertSame('2026-12-03', $payment->received_on->toDateString());
        $this->assertNotNull($payment->receipt_number);
        $this->assertStringContainsString('каса на EasyPay', $payment->note);
        $this->assertSame('ePay '.self::TID, $payment->reference);
        $this->assertNull($payment->recorded_by);

        $this->assertSame(ChargeStatus::Paid, $jan->fresh()->status);
        $this->assertSame(ChargeStatus::Partial, $feb->fresh()->status);
        $this->assertSame(1000, $feb->fresh()->paid_minor);

        // The money is in the fund of the charge right away (it reaches the bank later).
        $this->assertSame(3000, $this->inTenant($this->tenant, fn () => Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->firstOrFail()->balanceMinor()));
    }

    public function test_an_online_payment_is_told_apart_from_the_cash_desk(): void
    {
        $this->charge('2026-12', 2500);

        $this->confirm(['TID' => '20261203101010123456123456'])->assertJson(['STATUS' => '00']);

        $this->assertStringContainsString('ePay.bg', $this->payments()->sole()->note);
    }

    public function test_the_same_notification_again_and_again_records_one_payment(): void
    {
        $this->charge('2026-12', 2500);

        $this->confirm()->assertExactJson(['STATUS' => '00']);
        $this->confirm()->assertExactJson(['STATUS' => '94']);
        $this->confirm()->assertExactJson(['STATUS' => '94']);

        $this->assertCount(1, $this->payments());
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => EpayNotification::count()));

        // A different TID is a different payment.
        $this->confirm(['TID' => '20261204101010123456700020'])->assertExactJson(['STATUS' => '00']);
        $this->assertCount(2, $this->payments());
    }

    public function test_the_same_tid_of_another_merchant_is_not_a_repeat(): void
    {
        $other = $this->createTenant();
        $theirUnit = $this->inTenant($other, function () {
            $building = Building::factory()->create();
            EpayMerchant::create(['building_id' => $building->id, 'merchant_id' => '0000999', 'secret' => 'other-secret', 'active' => true]);

            return Unit::factory()->create(['building_id' => $building->id]);
        });
        $this->charge('2026-12', 2500);

        $this->confirm()->assertExactJson(['STATUS' => '00']);
        $this->getJson('/epay/pay/confirm?'.$this->signed([
            'MERCHANTID' => '0000999', 'IDN' => $theirUnit->payment_code, 'TYPE' => 'BILLING', 'TID' => self::TID, 'DATE' => '20261203101010', 'TOTAL' => '700',
        ], 'other-secret'))->assertExactJson(['STATUS' => '00']);

        $this->assertSame(1, $this->inTenant($other, fn () => Payment::count()));
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Payment::count()));
    }

    public function test_paying_chosen_invoices_pays_exactly_those(): void
    {
        $jan = $this->charge('2026-01', 2000);
        $feb = $this->charge('2026-02', 3000);
        $key = fn (Charge $c) => $this->unit->payment_code.'.'.substr(str_replace('-', '', $c->id), -12);

        $this->confirm(['TOTAL' => '3000', 'INVOICES' => $key($feb)])->assertExactJson(['STATUS' => '00']);

        $this->assertSame(ChargeStatus::Paid, $feb->fresh()->status);
        $this->assertSame(ChargeStatus::Open, $jan->fresh()->status);   // the older one was not chosen

        $this->confirm(['TID' => '20261203101010123456700021', 'TOTAL' => '2500', 'INVOICES' => $key($jan).','.$key($feb)])->assertExactJson(['STATUS' => '00']);
        $this->assertSame(2000, $jan->fresh()->paid_minor);
        $this->assertSame(500, $this->payments()->last()->unallocated_minor); // nothing else is owed: the rest is an advance
    }

    public function test_a_partial_payment_and_a_deposit_are_recorded(): void
    {
        $this->charge('2026-12', 2500);

        $this->confirm(['TYPE' => 'PARTIAL', 'TOTAL' => '100'])->assertJson(['STATUS' => '00']);
        $this->confirm(['TYPE' => 'DEPOSIT', 'TOTAL' => '5000', 'TID' => '20261203101010123456700099'])->assertJson(['STATUS' => '00']);

        $payments = $this->payments();
        $this->assertSame([100, 5000], $payments->pluck('amount_minor')->all());
        $this->assertSame(0, $payments[0]->unallocated_minor);
        $this->assertSame(2600, $payments[1]->unallocated_minor);        // 25.00 owed - 1.00 = 24.00 paid, the rest of the deposit is an advance
        $this->assertSame(ChargeStatus::Paid, $this->inTenant($this->tenant, fn () => Charge::sole()->status));
    }

    public function test_a_number_nobody_owns_is_kept_as_unmatched_money_and_can_be_assigned(): void
    {
        $this->charge('2026-12', 2500, $this->other);

        $this->confirm(['IDN' => '999999'])->assertExactJson(['STATUS' => '00']);   // it cannot be refused

        $this->assertCount(0, $this->payments());
        $notification = $this->inTenant($this->tenant, fn () => EpayNotification::sole());
        $this->assertSame(EpayNotification::UNMATCHED, $notification->status);
        $this->assertSame(2500, $notification->amount_minor);

        $this->confirm(['IDN' => '999999'])->assertExactJson(['STATUS' => '94']);   // and it is not recorded twice

        $payment = $this->inTenant($this->tenant, fn () => app(EpayService::class)->assign($notification, $this->other, $this->admin));
        $this->assertSame($this->other->id, $payment->unit_id);
        $this->assertSame(PaymentMethod::Epay, $payment->method);
        $this->assertSame(EpayNotification::APPLIED, $notification->fresh()->status);
        $this->assertSame($payment->id, $notification->fresh()->payment_id);

        // ...once only, and only for a unit of that building.
        $this->expectException(ValidationException::class);
        $this->inTenant($this->tenant, fn () => app(EpayService::class)->assign($notification->fresh(), $this->other, $this->admin));
    }

    public function test_an_unmatched_payment_cannot_be_assigned_to_a_unit_of_another_building(): void
    {
        $this->confirm(['IDN' => '999999'])->assertJson(['STATUS' => '00']);
        $stranger = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => Building::factory()->create()->id]));

        $this->expectException(ValidationException::class);
        $this->inTenant($this->tenant, fn () => app(EpayService::class)->assign(EpayNotification::sole(), $stranger, $this->admin));
    }

    public function test_a_notification_is_recorded_even_when_the_merchant_is_switched_off(): void
    {
        $this->charge('2026-12', 2500);
        $this->inTenant($this->tenant, fn () => $this->merchant->update(['active' => false]));

        $this->confirm()->assertExactJson(['STATUS' => '00']);   // a payment ePay already took cannot be refused

        $this->assertCount(1, $this->payments());
    }

    public function test_a_forged_or_malformed_notification_records_nothing(): void
    {
        $this->charge('2026-12', 2500);

        $this->confirm([], 'not the secret')->assertExactJson(['STATUS' => '93']);
        $this->getJson('/epay/pay/confirm?MERCHANTID='.self::MERCHANT.'&IDN='.$this->unit->payment_code.'&TID=1&DATE=20261203101010&TOTAL=2500&TYPE=BILLING')->assertExactJson(['STATUS' => '93']);
        $this->confirm(['TOTAL' => '0'])->assertExactJson(['STATUS' => '96']);
        $this->confirm(['TOTAL' => '-100'])->assertExactJson(['STATUS' => '96']);
        $this->confirm(['TOTAL' => '12.5'])->assertExactJson(['STATUS' => '96']);
        $this->confirm(['TID' => ''])->assertExactJson(['STATUS' => '96']);
        $this->confirm(['TYPE' => 'CHECK'])->assertExactJson(['STATUS' => '96']);

        // A signed request cannot be changed on the way: raising the amount breaks the signature.
        $params = ['MERCHANTID' => self::MERCHANT, 'IDN' => $this->unit->payment_code, 'TYPE' => 'BILLING', 'TID' => self::TID, 'DATE' => '20261203101010', 'TOTAL' => '100'];
        $this->getJson('/epay/pay/confirm?'.http_build_query(['TOTAL' => '999900'] + $params + ['CHECKSUM' => Checksum::sign($params, self::SECRET)]))
            ->assertExactJson(['STATUS' => '93']);

        $this->assertCount(0, $this->payments());
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => EpayNotification::count()));
    }

    public function test_a_bad_date_does_not_make_the_payment_fail(): void
    {
        $this->charge('2026-12', 2500);

        $this->confirm(['DATE' => 'yesterday'])->assertExactJson(['STATUS' => '00']);

        $this->assertCount(1, $this->payments());
    }

    public function test_the_callbacks_are_stateless(): void
    {
        $this->charge('2026-12', 2500);

        $response = $this->init([])->assertOk();

        $this->assertEmpty($response->headers->getCookies(), 'no session or XSRF cookie for ePay');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    // ---- isolation -----------------------------------------------------------------------------------------------

    public function test_a_merchant_only_reaches_the_units_of_its_own_building(): void
    {
        $second = $this->inTenant($this->tenant, function () {
            $building = Building::factory()->create(['name' => 'Блок 14']);

            return ['building' => $building, 'unit' => Unit::factory()->create(['building_id' => $building->id])];
        });
        $this->charge('2026-12', 2500, $second['unit'], $second['building']);

        // Building 12's merchant, signed correctly, asks about a number of building 14: not found, and nothing is paid.
        $this->init(['IDN' => $second['unit']->payment_code])->assertJson(['STATUS' => '14']);
        $this->confirm(['IDN' => $second['unit']->payment_code])->assertJson(['STATUS' => '00']);
        $this->assertCount(0, $this->payments());
        $this->assertSame(EpayNotification::UNMATCHED, $this->inTenant($this->tenant, fn () => EpayNotification::sole()->status));
    }

    public function test_another_organization_sees_none_of_it(): void
    {
        $this->charge('2026-12', 2500);
        $this->confirm()->assertJson(['STATUS' => '00']);

        $other = $this->createTenant();

        $this->inTenant($other, function () {
            $this->assertSame(0, EpayMerchant::count());
            $this->assertSame(0, EpayNotification::count());
            $this->assertSame(0, EpaySettlement::count());
        });
    }

    public function test_the_secret_is_encrypted_and_never_serialised(): void
    {
        $raw = DB::table('epay_merchants')->where('id', $this->merchant->id)->value('secret');

        $this->assertNotSame(self::SECRET, $raw);
        $this->assertStringNotContainsString(self::SECRET, $raw);
        $this->assertArrayNotHasKey('secret', $this->merchant->fresh()->toArray());
    }

    public function test_a_merchant_number_is_issued_once(): void
    {
        $other = $this->createTenant();

        $this->expectException(UniqueConstraintViolationException::class);
        $this->inTenant($other, fn () => EpayMerchant::create(['building_id' => Building::factory()->create()->id, 'merchant_id' => self::MERCHANT, 'secret' => 'x']));
    }

    // ---- staff side ----------------------------------------------------------------------------------------------

    public function test_an_epay_payment_cannot_be_typed_in_by_hand(): void
    {
        $this->actingAs($this->admin)->post($this->url('/payments'), [
            'unit_id' => $this->unit->id, 'amount' => '10.00', 'method' => 'epay', 'received_on' => '2026-12-03',
        ])->assertSessionHasErrors('method');

        $this->actingAs($this->admin)->get($this->url('/payments/create'))
            ->assertInertia(fn (Assert $p) => $p->where('methods', fn ($methods) => ! collect($methods)->pluck('value')->contains('epay')));
        $this->actingAs($this->admin)->get($this->url('/payments'))
            ->assertInertia(fn (Assert $p) => $p->where('methods', fn ($methods) => collect($methods)->pluck('value')->contains('epay')));
    }

    // ---- the payout ----------------------------------------------------------------------------------------------

    private function epayPayments(int ...$amounts): array
    {
        $this->charge('2026-12', array_sum($amounts));

        return array_map(function (int $amount, int $i) {
            $this->confirm(['TOTAL' => (string) $amount, 'TID' => '2026120310101012345670'.sprintf('%04d', $i)])->assertJson(['STATUS' => '00']);

            return $this->payments()->last();
        }, $amounts, array_keys($amounts));
    }

    private function payout(int $amount, ?BankAccount $account = null): BankTransaction
    {
        return $this->inTenant($this->tenant, fn () => BankTransaction::create([
            'bank_account_id' => ($account ?? $this->account)->id, 'booked_on' => '2026-12-10', 'amount_minor' => $amount, 'currency' => 'EUR',
            'counterparty_name' => 'Ипей АД', 'reference' => 'Плащания през ePay', 'fingerprint' => hash('sha256', 'payout'.$amount.microtime()), 'status' => 'unmatched',
        ]));
    }

    private function fundBalance(): int
    {
        return $this->inTenant($this->tenant, fn () => Fund::where('building_id', $this->building->id)->get()->sum(fn (Fund $f) => $f->balanceMinor()));
    }

    public function test_the_payout_is_tied_to_its_payments_and_the_fee_becomes_an_expense(): void
    {
        [$a, $b] = $this->epayPayments(3000, 2000);
        $tx = $this->payout(4900);                                            // ePay kept 1.00

        $this->assertSame(5000, $this->inTenant($this->tenant, fn () => app(EpayService::class)->inTransitMinor($this->building->id)));
        $this->assertSame(5000, $this->fundBalance());

        $settlement = $this->inTenant($this->tenant, fn () => app(EpayService::class)->settle($tx, [$a->id, $b->id], $this->admin));

        $this->assertSame(5000, $settlement->gross_minor);
        $this->assertSame(100, $settlement->fee_minor);
        $this->assertSame(BankTransactionStatus::Matched, $tx->fresh()->status);
        $this->assertSame($settlement->id, $a->fresh()->epay_settlement_id);
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => app(EpayService::class)->inTransitMinor($this->building->id)));

        $fee = $this->inTenant($this->tenant, fn () => Expense::with('category')->findOrFail($settlement->expense_id));
        $this->assertSame(100, $fee->amount_minor);
        $this->assertSame(ExpenseStatus::Paid, $fee->status);
        $this->assertSame('Банкови такси', $fee->category->name);
        $this->assertSame('2026-12-10', $fee->paid_on->toDateString());

        // The books now say what the bank says: 50.00 collected, 1.00 kept by ePay, 49.00 received.
        $this->assertSame(4900, $this->fundBalance());
    }

    public function test_a_payout_without_a_fee_makes_no_expense(): void
    {
        [$a] = $this->epayPayments(2500);

        $settlement = $this->inTenant($this->tenant, fn () => app(EpayService::class)->settle($this->payout(2500), [$a->id], $this->admin));

        $this->assertSame(0, $settlement->fee_minor);
        $this->assertNull($settlement->expense_id);
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Expense::count()));
    }

    public function test_a_payout_that_cannot_be_right_is_refused_and_nothing_changes(): void
    {
        [$a, $b] = $this->epayPayments(3000, 2000);
        $service = fn () => app(EpayService::class);
        $refuse = function (callable $try) {
            try {
                $this->inTenant($this->tenant, $try);
                $this->fail('expected a validation error');
            } catch (ValidationException) {
                $this->addToAssertionCount(1);
            }
        };

        $refuse(fn () => $service()->settle($this->payout(4900), [], $this->admin));                       // nothing chosen
        $refuse(fn () => $service()->settle($this->payout(6000), [$a->id, $b->id], $this->admin));         // bank got MORE than the payments
        $refuse(fn () => $service()->settle($this->payout(-4900), [$a->id, $b->id], $this->admin));        // not incoming
        $refuse(fn () => $service()->settle($this->payout(4900), [$a->id, 'no-such-payment'], $this->admin));

        $cash = $this->inTenant($this->tenant, fn () => app(PaymentService::class)->record($this->unit, 500, PaymentMethod::Cash, now()));
        $refuse(fn () => $service()->settle($this->payout(500), [$cash->id], $this->admin));              // not an ePay payment

        $voided = $this->payments()->first();
        $this->inTenant($this->tenant, fn () => app(PaymentService::class)->void($voided, 'грешка'));
        $refuse(fn () => $service()->settle($this->payout(2000), [$voided->id], $this->admin));            // voided

        $foreign = $this->inTenant($this->tenant, fn () => BankAccount::factory()->create(['building_id' => Building::factory()->create()->id]));
        $refuse(fn () => $service()->settle($this->payout(2000, $foreign), [$b->id], $this->admin));       // another building's account

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => EpaySettlement::count()));
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Expense::count()));
        $this->assertNull($b->fresh()->epay_settlement_id);
    }

    public function test_a_payment_cannot_be_settled_twice_or_voided_while_settled(): void
    {
        [$a] = $this->epayPayments(2500);
        $this->inTenant($this->tenant, fn () => app(EpayService::class)->settle($this->payout(2400), [$a->id], $this->admin));

        $this->expectException(ValidationException::class);
        $this->inTenant($this->tenant, fn () => app(EpayService::class)->settle($this->payout(2400), [$a->id], $this->admin));
    }

    public function test_a_settled_payment_is_voided_only_after_the_settlement_is_undone(): void
    {
        [$a] = $this->epayPayments(2500);
        $service = app(EpayService::class);
        $tx = $this->payout(2400);
        $settlement = $this->inTenant($this->tenant, fn () => $service->settle($tx, [$a->id], $this->admin));

        $this->actingAs($this->admin)->post($this->url("/payments/{$a->id}/void"), ['reason' => 'върнато'])->assertSessionHasErrors('payment');
        $this->assertNull($a->fresh()->voided_at);

        $this->inTenant($this->tenant, fn () => $service->undo($settlement));

        $this->assertNull($a->fresh()->epay_settlement_id);
        $this->assertSame(BankTransactionStatus::Unmatched, $tx->fresh()->status);
        $this->assertSame(ExpenseStatus::Void, $this->inTenant($this->tenant, fn () => Expense::sole()->status));
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => EpaySettlement::count()));
        $this->assertSame(2500, $this->fundBalance());                                                     // the fee is back in the fund
        $this->assertSame(2500, $this->inTenant($this->tenant, fn () => $service->inTransitMinor($this->building->id)));

        $this->actingAs($this->admin)->post($this->url("/payments/{$a->id}/void"), ['reason' => 'върнато'])->assertSessionHasNoErrors();
        $this->assertNotNull($a->fresh()->voided_at);
    }

    public function test_money_on_its_way_from_epay_is_shown_in_the_reconciliation(): void
    {
        [$a] = $this->epayPayments(2500);
        $reconciliation = fn () => $this->actingAs($this->admin)->get($this->url('/bank-accounts'))->viewData('page')['props']['reconciliation'][0];

        $before = $reconciliation();
        $this->assertSame('25.00', $before['epay_in_transit']);
        $this->assertTrue($before['balanced'], 'payments ePay still holds are not a mismatch');

        $tx = $this->payout(2400);
        $this->inTenant($this->tenant, fn () => app(EpayService::class)->settle($tx, [$a->id], $this->admin));

        $after = $reconciliation();
        $this->assertNull($after['epay_in_transit']);
        $this->assertTrue($after['balanced']);
    }
}
