<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Epay\EpayWeb;
use App\Enums\ChargeStatus;
use App\Enums\PaymentMethod;
use App\Enums\SystemRole;
use App\Models\BankAccount;
use App\Models\Building;
use App\Models\Charge;
use App\Models\EpayInvoice;
use App\Models\EpayMerchant;
use App\Models\Occupancy;
use App\Models\Ownership;
use App\Models\Payment;
use App\Models\Person;
use App\Models\Plan;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** «Плати с ePay» from the portal (ePay WEB API): the bill, the trip to ePay and back, and ePay's notification. */
class EpayWebTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private const SECRET = 'a-very-secret-word-of-the-merchant';

    private Tenant $tenant;

    private User $owner;

    private User $resident;

    private Building $building;

    private Unit $unit;

    private EpayMerchant $merchant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant();
        $this->tenant->update(['plan_id' => Plan::where('code', 'paid')->value('id')]);
        $this->owner = User::factory()->create(['email' => 'maria@example.com']);
        $this->resident = User::factory()->create(['email' => 'petar@example.com']);
        $this->addMember($this->tenant, SystemRole::Owner, $this->owner);
        $this->addMember($this->tenant, SystemRole::Resident, $this->resident);

        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create(['name' => 'Блок 12']);
            $account = BankAccount::factory()->create(['building_id' => $this->building->id]);
            $this->unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '7']);
            $maria = Person::factory()->create(['name' => 'Мария', 'email' => 'maria@example.com', 'user_id' => $this->owner->id]);
            $petar = Person::factory()->create(['name' => 'Петър', 'email' => 'petar@example.com', 'user_id' => $this->resident->id]);
            Ownership::create(['unit_id' => $this->unit->id, 'person_id' => $maria->id]);
            Occupancy::create(['unit_id' => $this->unit->id, 'person_id' => $petar->id, 'kind' => 'tenant']);
            $this->merchant = EpayMerchant::create([
                'building_id' => $this->building->id, 'merchant_id' => 'D649965942', 'display_name' => 'ЕС Блок 12', 'secret' => self::SECRET,
                'bank_account_id' => $account->id, 'active' => true,
            ]);
        });
    }

    private function portal(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}/portal{$path}";
    }

    private function charge(int $minor, string $period = '2026-11'): Charge
    {
        return $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $this->building->id, 'unit_id' => $this->unit->id, 'period' => $period, 'description' => "Такса $period",
            'amount_minor' => $minor, 'currency' => 'EUR', 'due_date' => "$period-10", 'status' => ChargeStatus::Open, 'generated_at' => now(),
        ]));
    }

    /** Press the button: returns the bill it made. */
    private function start(?User $as = null): EpayInvoice
    {
        $location = $this->actingAs($as ?? $this->owner)->post($this->portal("/units/{$this->unit->id}/epay"), [], ['X-Inertia' => 'true'])
            ->assertStatus(409)->headers->get('X-Inertia-Location');

        return $this->inTenant($this->tenant, fn () => EpayInvoice::findOrFail(basename((string) $location)));
    }

    /** What ePay would POST: the lines, base64 without breaks, and the HMAC of that with the merchant's secret. */
    private function notify(string $lines, string $secret = self::SECRET)
    {
        $encoded = base64_encode($lines);

        return $this->post('/epay', ['ENCODED' => $encoded, 'CHECKSUM' => hash_hmac('sha1', $encoded, $secret)]);
    }

    private function payments()
    {
        return $this->inTenant($this->tenant, fn () => Payment::where('unit_id', $this->unit->id)->get());
    }

    // ---- the bill and the trip to ePay -----------------------------------------------------------------------------

    public function test_the_owner_is_sent_to_e_pay_with_a_signed_bill_for_what_the_unit_owes(): void
    {
        $this->charge(1835);
        $this->charge(1000, '2026-12');

        $home = $this->actingAs($this->owner)->get($this->portal())->viewData('page')['props']['units'][0];
        $this->assertTrue($home['epay']['online']);

        $this->actingAs($this->owner)->post($this->portal("/units/{$this->unit->id}/epay"), [], ['X-Inertia' => 'true'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location');
        $invoice = $this->inTenant($this->tenant, fn () => EpayInvoice::firstOrFail());
        $this->assertSame(2835, $invoice->amount_minor);
        $this->assertSame(EpayInvoice::PENDING, $invoice->status);
        $this->assertSame('23:59', $invoice->expires_at->setTimezone('Europe/Sofia')->format('H:i'));   // the end of the day in Sofia, not two hours later
        $this->assertSame('Блок 12, '.$this->inTenant($this->tenant, fn () => $this->unit->label()), $invoice->description);

        $page = $this->actingAs($this->owner)->get($this->portal("/epay/{$invoice->id}"))->assertOk();
        $form = $page->viewData('form');
        $this->assertSame(EpayWeb::DEMO_URL, $form['action']);                // a "D…" КИН is a demo.epay.bg merchant
        $this->assertSame('paylogin', $form['fields']['PAGE']);
        $this->assertSame(hash_hmac('sha1', $form['fields']['ENCODED'], self::SECRET), $form['fields']['CHECKSUM']);
        $this->assertStringNotContainsString("\n", $form['fields']['ENCODED']);
        $this->assertSame(
            "MIN=D649965942\nINVOICE={$invoice->number}\nAMOUNT=28.35\nCURRENCY=EUR\nEXP_TIME=".$invoice->expires_at->setTimezone('Europe/Sofia')->format('d.m.Y H:i')
                ."\nDESCR={$invoice->description}\nENCODING=utf-8",
            base64_decode($form['fields']['ENCODED']),
        );
        $this->assertStringContainsString("/portal/epay/{$invoice->id}/back/ok", $form['fields']['URL_OK']);
        $this->assertStringContainsString("/portal/epay/{$invoice->id}/back/cancel", $form['fields']['URL_CANCEL']);
        $page->assertSee('action="https://demo.epay.bg/"', false);

        $this->inTenant($this->tenant, fn () => $this->merchant->update(['merchant_id' => '1234567890']));
        $this->assertSame(EpayWeb::LIVE_URL, $this->actingAs($this->owner)->get($this->portal("/epay/{$invoice->id}"))->viewData('form')['action']);
    }

    public function test_pressing_again_for_the_same_debt_uses_the_same_bill_and_a_new_debt_gets_a_new_one(): void
    {
        $this->charge(1835);

        $first = $this->start();
        $this->assertSame($first->id, $this->start()->id);

        $this->charge(500, '2026-12');
        $second = $this->start();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame(2335, $second->amount_minor);
        $this->assertNotSame($first->number, $second->number);
    }

    public function test_only_an_owner_of_a_live_building_with_something_owed_can_pay(): void
    {
        $url = $this->portal("/units/{$this->unit->id}/epay");

        $this->actingAs($this->owner)->post($url)->assertRedirect();                       // nothing owed
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => EpayInvoice::count()));

        $this->charge(1835);
        $this->actingAs($this->resident)->post($url)->assertNotFound();                    // residents pay nothing here

        $this->inTenant($this->tenant, fn () => $this->merchant->update(['active' => false]));
        $this->actingAs($this->owner)->post($url)->assertNotFound();
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => EpayInvoice::count()));

        $this->inTenant($this->tenant, fn () => $this->merchant->update(['active' => true]));
        $invoice = $this->start();
        $this->actingAs($this->resident)->get($this->portal("/epay/{$invoice->id}"))->assertNotFound();
    }

    public function test_another_organizations_bill_or_unit_cannot_be_reached(): void
    {
        $this->charge(1835);
        $invoice = $this->start();

        $other = $this->createTenant($stranger = User::factory()->create());
        $this->actingAs($stranger)->get("/app/t/{$other->slug}/portal/epay/{$invoice->id}")->assertNotFound();
        $this->actingAs($stranger)->post("/app/t/{$other->slug}/portal/units/{$this->unit->id}/epay")->assertNotFound();
        $this->assertSame(0, $this->inTenant($other, fn () => EpayInvoice::count()));
    }

    public function test_coming_back_proves_nothing_and_says_so(): void
    {
        $this->charge(1835);
        $invoice = $this->start();

        $this->actingAs($this->owner)->get($this->portal("/epay/{$invoice->id}/back/ok"))->assertRedirect($this->portal())->assertSessionHas('success', __('epay.web.back_ok'));
        $this->actingAs($this->owner)->get($this->portal("/epay/{$invoice->id}/back/cancel"))->assertRedirect($this->portal())->assertSessionHas('warning');
        $this->assertCount(0, $this->payments());
    }

    // ---- ePay's notification ---------------------------------------------------------------------------------------

    public function test_a_paid_bill_is_recorded_once_and_answered_ok(): void
    {
        $this->charge(1835);
        $invoice = $this->start();

        $this->notify("INVOICE={$invoice->number}:STATUS=PAID:PAY_TIME=20261205101500:STAN=036221:BCODE=036221")
            ->assertOk()->assertHeader('Content-Type', 'text/plain; charset=utf-8')->assertSeeText("INVOICE={$invoice->number}:STATUS=OK");

        $payments = $this->payments();
        $this->assertCount(1, $payments);
        $this->assertSame(1835, $payments[0]->amount_minor);
        $this->assertSame(PaymentMethod::Epay, $payments[0]->method);
        $this->assertSame('2026-12-05', $payments[0]->received_on->toDateString());
        $this->assertStringContainsString('036221', $payments[0]->note);
        $invoice = $this->inTenant($this->tenant, fn () => $invoice->fresh());
        $this->assertSame([EpayInvoice::PAID, '036221', $payments[0]->id], [$invoice->status, $invoice->stan, $invoice->payment_id]);
        $this->assertSame(ChargeStatus::Paid, $this->inTenant($this->tenant, fn () => Charge::first()->status));

        // ePay repeats until it is sure we have it: the same answer, no second payment.
        $this->notify("INVOICE={$invoice->number}:STATUS=PAID:PAY_TIME=20261205101500:STAN=036221:BCODE=036221")->assertSeeText("INVOICE={$invoice->number}:STATUS=OK");
        $this->assertCount(1, $this->payments());

        $this->actingAs($this->owner)->get($this->portal("/epay/{$invoice->id}/back/ok"))->assertSessionHas('success', __('epay.web.back_paid'));
        $this->actingAs($this->owner)->get($this->portal("/epay/{$invoice->id}"))->assertRedirect($this->portal());   // no paying twice
    }

    public function test_the_field_names_are_taken_in_any_case_as_e_pay_itself_sends_them_in_lower_case(): void
    {
        $this->charge(1835);
        $invoice = $this->start();
        $encoded = base64_encode("INVOICE={$invoice->number}:STATUS=PAID:PAY_TIME=20261205101500:STAN=036221:BCODE=036221\n");

        $this->post('/epay', ['encoded' => $encoded, 'checksum' => strtoupper(hash_hmac('sha1', $encoded, self::SECRET))])
            ->assertOk()->assertSeeText("INVOICE={$invoice->number}:STATUS=OK");
        $this->assertCount(1, $this->payments());
    }

    public function test_several_bills_in_one_notification_each_get_their_own_answer(): void
    {
        $this->charge(1835);
        $paid = $this->start();
        $this->charge(500, '2026-12');
        $denied = $this->start();

        $this->notify("INVOICE={$paid->number}:STATUS=PAID:PAY_TIME=20261205101500:STAN=000001:BCODE=000001\nINVOICE={$denied->number}:STATUS=DENIED\nINVOICE=123:STATUS=PAID")
            ->assertOk()->assertSeeText("INVOICE={$paid->number}:STATUS=OK\nINVOICE={$denied->number}:STATUS=OK\nINVOICE=123:STATUS=NO", false);

        $this->assertSame(EpayInvoice::DENIED, $this->inTenant($this->tenant, fn () => $denied->fresh()->status));
        $this->assertCount(1, $this->payments());
    }

    public function test_an_expired_bill_is_marked_and_money_that_comes_for_it_later_is_still_recorded(): void
    {
        $this->charge(1835);
        $invoice = $this->start();

        $this->notify("INVOICE={$invoice->number}:STATUS=EXPIRED")->assertSeeText('STATUS=OK');
        $this->assertSame(EpayInvoice::EXPIRED, $this->inTenant($this->tenant, fn () => $invoice->fresh()->status));

        $this->notify("INVOICE={$invoice->number}:STATUS=PAID:PAY_TIME=20261206090000:STAN=000002:BCODE=000002")->assertSeeText('STATUS=OK');
        $this->assertCount(1, $this->payments());
    }

    public function test_a_forged_or_broken_notification_changes_nothing(): void
    {
        $this->charge(1835);
        $invoice = $this->start();
        $line = "INVOICE={$invoice->number}:STATUS=PAID:PAY_TIME=20261205101500:STAN=036221:BCODE=036221";

        $this->notify($line, 'not-the-secret')->assertOk()->assertSeeText('ERR=Not valid CHECKSUM');
        $this->post('/epay', [])->assertOk()->assertSeeText('ERR=');
        $this->post('/epay', ['ENCODED' => '%%%not base64%%%', 'CHECKSUM' => 'x'])->assertSeeText('ERR=');

        // Another organization's merchant cannot pay our bill with its own secret.
        $other = $this->createTenant();
        $this->inTenant($other, fn () => EpayMerchant::create(['building_id' => Building::factory()->create()->id, 'merchant_id' => '1111111111', 'secret' => 'their-own-secret', 'active' => true]));
        $this->notify($line, 'their-own-secret')->assertSeeText('ERR=Not valid CHECKSUM');

        $this->assertCount(0, $this->payments());
        $this->assertSame(EpayInvoice::PENDING, $this->inTenant($this->tenant, fn () => $invoice->fresh()->status));
    }

    public function test_an_unknown_status_is_answered_err_so_e_pay_tries_again(): void
    {
        $this->charge(1835);
        $invoice = $this->start();

        $this->notify("INVOICE={$invoice->number}:STATUS=SOMETHING")->assertSeeText("INVOICE={$invoice->number}:STATUS=ERR");
        $this->assertSame(EpayInvoice::PENDING, $this->inTenant($this->tenant, fn () => $invoice->fresh()->status));
    }

    public function test_bills_belong_to_their_organization(): void
    {
        $this->charge(1835);
        $this->start();

        $other = $this->createTenant();
        $this->assertSame(0, $this->inTenant($other, fn () => EpayInvoice::count()));
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => EpayInvoice::count()));
    }
}
