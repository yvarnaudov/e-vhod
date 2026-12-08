<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Epay\Checksum;
use App\Enums\BankTransactionStatus;
use App\Enums\ChargeStatus;
use App\Enums\SystemRole;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Building;
use App\Models\Charge;
use App\Models\EpayMerchant;
use App\Models\EpayNotification;
use App\Models\EpaySettlement;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Payment;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** The staff screen of ePay: setting it up, placing the payments nobody could place, and tying ePay's transfers to their payments. */
class EpayPagesTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private User $cashier;

    private Building $building;

    private BankAccount $account;

    private Unit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create(['name' => 'Блок 12']);
            $this->account = BankAccount::factory()->create(['building_id' => $this->building->id]);
            $this->unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '7']);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}/epay{$path}";
    }

    private function merchantBody(array $extra = []): array
    {
        return ['merchant_id' => '0000334', 'display_name' => 'ЕС Блок 12', 'secret' => 'a-very-secret-word', 'bank_account_id' => $this->account->id, 'active' => false, ...$extra];
    }

    private function save(array $extra = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->put($this->url(), $this->merchantBody($extra));
    }

    private function merchant(): ?EpayMerchant
    {
        return $this->inTenant($this->tenant, fn () => EpayMerchant::first());
    }

    private function props(?User $as = null): array
    {
        return $this->actingAs($as ?? $this->admin)->get($this->url())->assertOk()->viewData('page')['props'];
    }

    // ---- setup ---------------------------------------------------------------------------------------------------

    public function test_the_page_walks_from_nothing_to_live(): void
    {
        $this->assertSame('contract', $this->props()['stage']);
        $this->assertNull($this->props()['merchant']);
        $this->assertNull($this->props()['email']);

        $this->save()->assertRedirect($this->url());
        $props = $this->props();
        $this->assertSame('activation', $props['stage']);
        $this->assertSame('0000334', $props['merchant']['merchant_id']);
        $this->assertStringContainsString('0000334', $props['email']['subject']);
        $this->assertStringContainsString(url('/epay'), $props['email']['body']);
        $this->assertSame('merchant@epay.bg', $props['email']['to']);

        $this->save(['secret' => '', 'active' => true])->assertRedirect($this->url());
        $this->assertSame('live', $this->props()['stage']);
    }

    public function test_the_email_to_epay_names_the_buildings_bulstat_once_it_is_known(): void
    {
        $this->save()->assertRedirect();
        $this->assertNull($this->props()['building']['bulstat']);
        $this->assertStringNotContainsString('БУЛСТАТ', $this->props()['email']['body']);

        $this->inTenant($this->tenant, fn () => $this->building->update(['bulstat' => '176543210']));

        $props = $this->props();
        $this->assertSame('176543210', $props['building']['bulstat']);
        $this->assertStringContainsString('КИН 0000334 (ЕС Блок 12, БУЛСТАТ 176543210)', $props['email']['body']);
    }

    public function test_the_secret_is_kept_when_left_empty_and_never_sent_to_the_browser(): void
    {
        $this->save()->assertRedirect();
        $this->save(['secret' => '', 'display_name' => 'Ново име'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('a-very-secret-word', $this->merchant()->secret);
        $this->assertSame('Ново име', $this->merchant()->display_name);
        $this->assertStringNotContainsString('a-very-secret-word', json_encode($this->props()));

        $this->save(['secret' => 'another-secret-word'])->assertRedirect();
        $this->assertSame('another-secret-word', $this->merchant()->secret);
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => EpayMerchant::count()));
    }

    public function test_the_first_save_needs_a_secret_and_a_valid_number(): void
    {
        $this->save(['secret' => ''])->assertSessionHasErrors('secret');
        $this->save(['merchant_id' => 'ABC'])->assertSessionHasErrors('merchant_id');
        $this->save(['merchant_id' => '1234567890123'])->assertSessionHasErrors('merchant_id');
        $this->save(['merchant_id' => ''])->assertSessionHasErrors('merchant_id');
        $this->save(['secret' => 'short'])->assertSessionHasErrors('secret');
        $this->assertNull($this->merchant());
    }

    public function test_going_live_needs_the_account_e_pay_pays_into_and_it_must_be_this_buildings(): void
    {
        $this->save(['active' => true, 'bank_account_id' => ''])->assertSessionHasErrors('bank_account_id');
        $this->save(['active' => false, 'bank_account_id' => ''])->assertSessionHasNoErrors();   // fine while still being set up

        // Named to sort after «Блок 12»: with no building chosen, the screen works on the first by name.
        $foreign = $this->inTenant($this->tenant, fn () => BankAccount::factory()->create(['building_id' => Building::factory()->create(['name' => 'Я блок'])->id]));
        $this->save(['bank_account_id' => $foreign->id])->assertSessionHasErrors('bank_account_id');
    }

    public function test_a_number_e_pay_gave_to_another_organization_is_taken(): void
    {
        $other = $this->createTenant();
        $this->inTenant($other, fn () => EpayMerchant::create(['building_id' => Building::factory()->create()->id, 'merchant_id' => '0000334', 'secret' => 'x-other-secret']));

        $this->save()->assertSessionHasErrors('merchant_id');
        $this->assertNull($this->merchant());
    }

    public function test_only_the_administrator_sets_it_up_but_a_cashier_can_look(): void
    {
        $this->save([], $this->cashier)->assertForbidden();
        $this->assertNull($this->merchant());

        $this->save()->assertRedirect();
        $props = $this->props($this->cashier);
        $this->assertFalse($props['can']['configure']);
        $this->assertTrue($props['can']['record']);
        $this->assertSame('0000334', $props['merchant']['merchant_id']);
        $this->assertStringNotContainsString('a-very-secret-word', json_encode($props));
    }

    public function test_owners_and_residents_have_no_access(): void
    {
        $owner = $this->addMember($this->tenant, SystemRole::Owner);

        $this->actingAs($owner)->get($this->url())->assertForbidden();
        $this->actingAs($owner)->put($this->url(), $this->merchantBody())->assertForbidden();
    }

    public function test_the_setup_is_journalled_but_the_secret_never_is(): void
    {
        $this->save()->assertRedirect();
        $this->save(['secret' => 'another-secret-word'])->assertRedirect();

        $entries = $this->inTenant($this->tenant, fn () => AuditLog::where('auditable_type', 'epay_merchant')->orderBy('created_at')->get());

        $this->assertCount(2, $entries);
        $this->assertSame('0000334', $entries[0]->label);
        $this->assertSame('•••', $entries[1]->new_values['secret']);
        $this->assertStringNotContainsString('secret-word', json_encode($entries->toArray()));
        $this->assertStringNotContainsString('secret-word', json_encode(DB::table('audit_logs')->get()));
    }

    public function test_the_numbers_of_all_units_are_listed_for_handing_out(): void
    {
        $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => $this->building->id, 'number' => '9']));

        $numbers = $this->props()['numbers'];

        $this->assertCount(2, $numbers);
        $this->assertSame($this->unit->payment_code, $numbers[0]['code']);
        $this->assertSame('Апартамент 7', $numbers[0]['label']);
    }

    public function test_another_organization_sees_nothing_of_this_one(): void
    {
        $this->save()->assertRedirect();
        $other = $this->createTenant($stranger = User::factory()->create());
        $this->inTenant($other, fn () => Building::factory()->create());

        $props = $this->actingAs($stranger)->get("/app/t/{$other->slug}/epay")->assertOk()->viewData('page')['props'];

        $this->assertNull($props['merchant']);
        $this->assertSame([], $props['numbers']);
    }

    // ---- payments nobody could place -----------------------------------------------------------------------------

    private function notification(string $idn = '999999', int $amount = 2500): EpayNotification
    {
        $this->inTenant($this->tenant, fn () => EpayMerchant::create(['building_id' => $this->building->id, 'merchant_id' => '0000334', 'secret' => 'a-very-secret-word', 'active' => true]));
        $params = ['MERCHANTID' => '0000334', 'IDN' => $idn, 'TYPE' => 'BILLING', 'TID' => '20261203101010123456700020', 'DATE' => '20261203101010', 'TOTAL' => (string) $amount];
        $this->getJson('/epay/pay/confirm?'.http_build_query($params + ['CHECKSUM' => Checksum::sign($params, 'a-very-secret-word')]))->assertJson(['STATUS' => '00']);

        return $this->inTenant($this->tenant, fn () => EpayNotification::sole());
    }

    public function test_a_payment_without_a_unit_is_listed_and_a_cashier_places_it(): void
    {
        $notification = $this->notification();

        $unmatched = $this->props($this->cashier)['unmatched'];
        $this->assertCount(1, $unmatched);
        $this->assertSame('25.00', $unmatched[0]['amount']);
        $this->assertSame('999999', $unmatched[0]['idn']);
        $this->assertSame('2026-12-03', $unmatched[0]['paid_on']);

        $this->actingAs($this->cashier)->post($this->url("/notifications/{$notification->id}/assign"), ['unit_id' => $this->unit->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([], $this->props($this->cashier)['unmatched']);
        $payment = $this->inTenant($this->tenant, fn () => Payment::sole());
        $this->assertSame($this->unit->id, $payment->unit_id);
        $this->assertSame(2500, $payment->amount_minor);

        // Once only.
        $this->actingAs($this->cashier)->post($this->url("/notifications/{$notification->id}/assign"), ['unit_id' => $this->unit->id])->assertSessionHasErrors('notification');
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Payment::count()));
    }

    public function test_only_a_unit_of_the_same_building_can_be_chosen_and_a_stranger_gets_a_404(): void
    {
        $notification = $this->notification();
        $elsewhere = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => Building::factory()->create(['name' => 'Я блок'])->id]));

        $this->actingAs($this->admin)->post($this->url("/notifications/{$notification->id}/assign"), ['unit_id' => $elsewhere->id])->assertSessionHasErrors('unit_id');
        $this->actingAs($this->admin)->post($this->url("/notifications/{$notification->id}/assign"), [])->assertSessionHasErrors('unit_id');

        $other = $this->createTenant($stranger = User::factory()->create());
        $foreignUnit = $this->inTenant($other, fn () => Unit::factory()->create(['building_id' => Building::factory()->create()->id]));
        $this->actingAs($stranger)->post("/app/t/{$other->slug}/epay/notifications/{$notification->id}/assign", ['unit_id' => $foreignUnit->id])->assertNotFound();

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Payment::count()));
    }

    public function test_a_viewer_who_cannot_record_payments_cannot_place_them(): void
    {
        $notification = $this->notification();
        $board = $this->addMember($this->tenant, SystemRole::Board);

        $this->actingAs($board)->post($this->url("/notifications/{$notification->id}/assign"), ['unit_id' => $this->unit->id])->assertForbidden();
        $this->assertFalse($this->props($board)['can']['record']);
    }

    // ---- the transfer ePay makes ---------------------------------------------------------------------------------

    private function paid(int $amount, string $tid, string $date = '20261203101010'): Payment
    {
        $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $this->building->id, 'unit_id' => $this->unit->id, 'period' => '2026-12', 'description' => 'Такса', 'amount_minor' => $amount,
            'currency' => 'EUR', 'due_date' => '2026-12-10', 'status' => ChargeStatus::Open, 'generated_at' => now(),
        ]));
        $params = ['MERCHANTID' => '0000334', 'IDN' => $this->unit->payment_code, 'TYPE' => 'BILLING', 'TID' => $tid, 'DATE' => $date, 'TOTAL' => (string) $amount];
        $this->getJson('/epay/pay/confirm?'.http_build_query($params + ['CHECKSUM' => Checksum::sign($params, 'a-very-secret-word')]))->assertJson(['STATUS' => '00']);

        return $this->inTenant($this->tenant, fn () => Payment::latest('created_at')->latest('receipt_number')->firstOrFail());
    }

    private function transfer(int $amount): BankTransaction
    {
        return $this->inTenant($this->tenant, fn () => BankTransaction::create([
            'bank_account_id' => $this->account->id, 'booked_on' => '2026-12-10', 'amount_minor' => $amount, 'currency' => 'EUR', 'counterparty_name' => 'Ипей АД',
            'reference' => 'ePay', 'fingerprint' => hash('sha256', 'p'.$amount.microtime()), 'status' => 'unmatched',
        ]));
    }

    public function test_the_page_offers_the_payments_on_their_way_and_the_transfers_to_tie_them_to(): void
    {
        $this->notification();                                    // creates the merchant
        $payment = $this->paid(3000, '20261203101010123456700021');
        $transfer = $this->transfer(2900);
        $this->transfer(-500);                                    // an outgoing movement is not an ePay payout

        $props = $this->props($this->cashier);

        $this->assertSame([$payment->id], collect($props['in_transit'])->pluck('id')->all());
        $this->assertSame(3000, $props['in_transit'][0]['amount_minor']);
        $this->assertSame([$transfer->id], collect($props['transfers'])->pluck('id')->all());
    }

    public function test_transfers_that_look_like_e_pays_payout_come_first_and_the_others_are_still_offered(): void
    {
        $this->notification();                                    // creates the merchant
        $this->paid(3000, '20261203101010123456700021');
        $row = fn (string $counterparty, string $reference, string $on, int $amount = 100) => $this->inTenant($this->tenant, fn () => BankTransaction::create([
            'bank_account_id' => $this->account->id, 'booked_on' => $on, 'amount_minor' => $amount, 'currency' => 'EUR', 'counterparty_name' => $counterparty,
            'reference' => $reference, 'fingerprint' => hash('sha256', $counterparty.$reference.$on.$amount), 'status' => 'unmatched',
        ]));
        $old = $row('ИПЕЙ АД', 'Превод на събрани суми', '2026-10-01', 1990);   // older than the 30 latest others
        foreach (range(1, 31) as $i) {
            $row("Собственик $i", "Ап. $i вноска", '2026-11-'.str_pad((string) min($i, 28), 2, '0', STR_PAD_LEFT), $i * 100);
        }
        $recent = $row('Банка ДСК', 'EasyPay payout 12/2026', '2026-12-04', 2950);

        $transfers = collect($this->props()['transfers']);

        $this->assertSame(['EasyPay payout 12/2026', 'Превод на събрани суми'], $transfers->where('from_epay', true)->pluck('reference')->all());
        $this->assertSame([true, true], $transfers->take(2)->pluck('from_epay')->all());
        $this->assertContains($old->id, $transfers->pluck('id'));
        $this->assertCount(30, $transfers->where('from_epay', false));

        // 30.00 paid through ePay on 3.12: the 29.50 payout of 4.12 covers it with a 0.50 fee; the one of 1.10 came before it was paid.
        $this->assertSame(['ids' => [$this->props()['in_transit'][0]['id']], 'fee_minor' => 50], $transfers->firstWhere('id', $recent->id)['suggested']);
        $this->assertNull($transfers->firstWhere('id', $old->id)['suggested']);
        $this->assertNull($transfers->firstWhere('from_epay', false)['suggested']);
    }

    public function test_a_cashier_ties_the_transfer_to_its_payments_and_the_fee_is_booked(): void
    {
        $this->notification();
        $payment = $this->paid(3000, '20261203101010123456700021');
        $transfer = $this->transfer(2900);

        $this->actingAs($this->cashier)->post($this->url('/settlements'), ['bank_transaction_id' => $transfer->id, 'payment_ids' => [$payment->id]])
            ->assertRedirect()->assertSessionHasNoErrors();

        $settlement = $this->inTenant($this->tenant, fn () => EpaySettlement::sole());
        $this->assertSame(3000, $settlement->gross_minor);
        $this->assertSame(100, $settlement->fee_minor);
        $this->assertSame(BankTransactionStatus::Matched, $transfer->fresh()->status);

        $props = $this->props($this->cashier);
        $this->assertSame([], $props['in_transit']);
        $this->assertSame([], $props['transfers']);
        $this->assertSame('1.00', $props['settlements'][0]['fee']);
        $this->assertSame(1, $props['settlements'][0]['payments']);
    }

    public function test_a_wrong_choice_is_explained_and_changes_nothing(): void
    {
        $this->notification();
        $payment = $this->paid(3000, '20261203101010123456700021');
        $tooMuch = $this->transfer(5000);

        $post = fn (array $body) => $this->actingAs($this->cashier)->post($this->url('/settlements'), $body);

        $post(['bank_transaction_id' => $tooMuch->id, 'payment_ids' => [$payment->id]])->assertSessionHasErrors('payments');
        $post(['bank_transaction_id' => $tooMuch->id, 'payment_ids' => []])->assertSessionHasErrors('payment_ids');
        $post(['payment_ids' => [$payment->id]])->assertSessionHasErrors('bank_transaction_id');
        $post(['bank_transaction_id' => $tooMuch->id, 'payment_ids' => ['not-a-payment']])->assertSessionHasErrors('payment_ids.0');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => EpaySettlement::count()));
        $this->assertSame(BankTransactionStatus::Unmatched, $tooMuch->fresh()->status);
    }

    public function test_another_organizations_payments_and_transfers_cannot_be_used(): void
    {
        $this->notification();
        $mine = $this->paid(3000, '20261203101010123456700021');

        $other = $this->createTenant($stranger = User::factory()->create());
        [$theirPayment, $theirTransfer] = $this->inTenant($other, function () {
            $building = Building::factory()->create();
            $account = BankAccount::factory()->create(['building_id' => $building->id]);
            $unit = Unit::factory()->create(['building_id' => $building->id]);

            return [
                Payment::create(['building_id' => $building->id, 'unit_id' => $unit->id, 'amount_minor' => 100, 'unallocated_minor' => 100, 'currency' => 'EUR', 'method' => 'epay', 'received_on' => '2026-12-03', 'receipt_number' => '2026-000001']),
                BankTransaction::create(['bank_account_id' => $account->id, 'booked_on' => '2026-12-10', 'amount_minor' => 100, 'currency' => 'EUR', 'fingerprint' => 'x', 'status' => 'unmatched']),
            ];
        });

        $this->actingAs($this->admin)->post($this->url('/settlements'), ['bank_transaction_id' => $theirTransfer->id, 'payment_ids' => [$mine->id]])->assertSessionHasErrors('bank_transaction_id');
        $this->actingAs($this->admin)->post($this->url('/settlements'), ['bank_transaction_id' => $this->transfer(100)->id, 'payment_ids' => [$theirPayment->id]])->assertSessionHasErrors('payment_ids.0');
    }

    /** @param  list<list<string>>  $rows  date, amount, counterparty, reason */
    private function importStatement(array $rows)
    {
        $csv = "date;amount;currency;counterparty;counterparty_iban;reference;external_id\n";
        foreach ($rows as $i => [$date, $amount, $counterparty, $reference]) {
            $csv .= "$date;$amount;EUR;$counterparty;;$reference;TX-$i\n";
        }

        return $this->actingAs($this->cashier)->post("/app/t/{$this->tenant->slug}/bank/import", [
            'bank_account_id' => $this->account->id, 'file' => UploadedFile::fake()->createWithContent('statement.csv', $csv),
        ]);
    }

    public function test_a_payout_of_exactly_what_is_on_its_way_is_tied_when_the_statement_is_uploaded(): void
    {
        $this->notification();
        $first = $this->paid(3000, '20261203101010123456700021', '20261203101010');
        $second = $this->paid(2000, '20261205101010123456700022', '20261205101010');
        $later = $this->paid(1500, '20261211101010123456700023', '20261211101010');

        // Two payouts in one file, the later one first: each takes the oldest payments still on their way.
        $this->importStatement([['11.12.2026', '20,00', 'ИПЕЙ АД', 'Превод на събрани суми'], ['10.12.2026', '30,00', 'Ипей АД', 'ePay']])
            ->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $m) => str_contains($m, __('bank.epay_settled', ['count' => 2])));

        $settlements = $this->inTenant($this->tenant, fn () => EpaySettlement::with('transaction')->get()->sortBy('transaction.booked_on')->values());
        $this->assertCount(2, $settlements);
        $this->assertSame([3000, 2000], $settlements->pluck('gross_minor')->all());
        $this->assertSame([0, 0], $settlements->pluck('fee_minor')->all());
        $this->assertNull($settlements[0]->expense_id);
        $this->assertSame($settlements[0]->id, $first->fresh()->epay_settlement_id);
        $this->assertSame($settlements[1]->id, $second->fresh()->epay_settlement_id);
        $this->assertNull($later->fresh()->epay_settlement_id);
        $this->assertSame([$later->id], collect($this->props()['in_transit'])->pluck('id')->all());
    }

    public function test_a_payout_less_its_fee_or_from_someone_else_waits_for_a_person(): void
    {
        $this->notification();
        $this->paid(3000, '20261203101010123456700021');

        $this->importStatement([
            ['10.12.2026', '29,70', 'Ипей АД', 'ePay'],                    // ePay's, but less its fee: a person checks the fee
            ['10.12.2026', '30,00', 'Иван Петров', 'Ап. 7 вноска'],        // the exact sum, but not from ePay
        ])->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $m) => ! str_contains($m, 'ePay'));

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => EpaySettlement::count()));
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => BankTransaction::where('status', BankTransactionStatus::Unmatched)->count()));
        $this->assertSame(['ids' => [$this->props()['in_transit'][0]['id']], 'fee_minor' => 30], collect($this->props()['transfers'])->firstWhere('from_epay', true)['suggested']);
    }

    public function test_only_who_may_void_payments_may_take_a_transfer_apart(): void
    {
        $this->notification();
        $payment = $this->paid(3000, '20261203101010123456700021');
        $this->actingAs($this->cashier)->post($this->url('/settlements'), ['bank_transaction_id' => $this->transfer(2900)->id, 'payment_ids' => [$payment->id]])->assertRedirect();
        $settlement = $this->inTenant($this->tenant, fn () => EpaySettlement::sole());

        $this->actingAs($this->cashier)->post($this->url("/settlements/{$settlement->id}/undo"))->assertForbidden();
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => EpaySettlement::count()));

        $this->actingAs($this->admin)->post($this->url("/settlements/{$settlement->id}/undo"))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => EpaySettlement::count()));
        $this->assertCount(1, $this->props()['in_transit']);
        $this->assertCount(1, $this->props()['transfers']);
    }

    // ---- the owner ------------------------------------------------------------------------------------------------

    public function test_an_owner_sees_the_number_only_when_the_building_is_live_and_a_resident_never(): void
    {
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);
        $maria = User::factory()->create(['email' => 'maria@example.com']);
        $petar = User::factory()->create(['email' => 'petar@example.com']);
        $this->addMember($this->tenant, SystemRole::Owner, $maria);
        $this->addMember($this->tenant, SystemRole::Resident, $petar);
        $this->inTenant($this->tenant, function () use ($maria, $petar) {
            $owner = Person::factory()->create(['name' => 'Мария', 'email' => 'maria@example.com', 'user_id' => $maria->id]);
            $tenantPerson = Person::factory()->create(['name' => 'Петър', 'email' => 'petar@example.com', 'user_id' => $petar->id]);
            Ownership::create(['unit_id' => $this->unit->id, 'person_id' => $owner->id]);
            Occupancy::create(['unit_id' => $this->unit->id, 'person_id' => $tenantPerson->id, 'kind' => 'tenant']);
        });
        $home = fn (User $u) => $this->actingAs($u)->get("/app/t/{$this->tenant->slug}/portal")->assertOk()->viewData('page')['props']['units'][0];

        $this->assertNull($home($maria)['epay']);                                              // no merchant yet

        $merchant = $this->inTenant($this->tenant, fn () => EpayMerchant::create(['building_id' => $this->building->id, 'merchant_id' => '0000334', 'display_name' => 'ЕС Блок 12', 'secret' => 'a-very-secret-word', 'active' => false]));
        $this->assertNull($home($maria)['epay']);                                              // set up, not live

        $this->inTenant($this->tenant, fn () => $merchant->update(['active' => true]));
        $this->assertSame(['merchant' => 'ЕС Блок 12', 'number' => $this->unit->payment_code, 'online' => false], $home($maria)['epay']);   // nothing owed: no online button
        $this->assertNull($home($petar)['epay']);                                              // residents see no money
    }
}
