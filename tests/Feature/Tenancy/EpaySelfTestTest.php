<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Epay\EpayProtocol;
use App\Domain\Epay\EpayWeb;
use App\Enums\ChargeStatus;
use App\Enums\SystemRole;
use App\Models\BankAccount;
use App\Models\Building;
use App\Models\Charge;
use App\Models\EpayInvoice;
use App\Models\EpayMerchant;
use App\Models\EpayNotification;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

/** "Would ePay's call work?" on the ePay screen, and the demo merchants of demo.epay.bg. */
class EpaySelfTestTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private Unit $unit;

    private EpayMerchant $merchant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create(['name' => 'Блок 12']);
            $account = BankAccount::factory()->create(['building_id' => $this->building->id]);
            Unit::factory()->create(['building_id' => $this->building->id, 'number' => '1']);
            $this->unit = Unit::factory()->create(['building_id' => $this->building->id, 'number' => '7']);
            $this->merchant = EpayMerchant::create([
                'building_id' => $this->building->id, 'merchant_id' => 'D649965942', 'secret' => 'a-very-secret-word', 'bank_account_id' => $account->id, 'active' => false,
            ]);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}/epay{$path}";
    }

    /** Runs both checks (for the unit chosen, if any) and returns what the page shows afterwards: unit, billing, web, at. */
    private function checkBoth(?User $as = null, ?string $unitId = null): array
    {
        $this->actingAs($as ?? $this->admin)->from($this->url())->post($this->url('/self-test'), ['unit_id' => $unitId])->assertRedirect($this->url());

        return $this->actingAs($as ?? $this->admin)->get($this->url())->assertOk()->viewData('page')['props']['self_test'];
    }

    /** The Billing check alone. */
    private function check(?User $as = null, ?string $unitId = null): array
    {
        return $this->checkBoth($as, $unitId)['billing'];
    }

    /** Our own address answers both calls, as if they had gone out and come back in. */
    private function answeredByUsBoth(): void
    {
        Http::fake(function (Request $request) {
            if ($request->method() === 'POST') {
                return Http::response(app(EpayWeb::class)->notify($request['ENCODED'], $request['CHECKSUM']));
            }
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response(app(EpayProtocol::class)->check($query));
        });
    }

    /** The outgoing call answered by our own protocol, as if it had gone out and come back in. */
    private function answeredByUs(): void
    {
        Http::fake(function (Request $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response(app(EpayProtocol::class)->check($query));
        });
    }

    public function test_it_asks_our_public_address_what_e_pay_would_ask_and_records_nothing(): void
    {
        $this->answeredByUs();

        $result = $this->check();

        $this->assertTrue($result['ok']);
        $this->assertSame('not_active', $result['result']);   // signed right, merchant found, not switched on yet
        $this->assertSame(url('/epay/pay/init'), $result['url']);
        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), url('/epay/pay/init').'?') && $r['MERCHANTID'] === 'D649965942' && $r['TYPE'] === 'CHECK' && isset($r['CHECKSUM']));

        $this->inTenant($this->tenant, fn () => $this->merchant->update(['active' => true]));
        $this->assertSame('nothing_owed', $this->check()['result']);

        $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $this->building->id, 'unit_id' => $this->unit->id, 'period' => '2026-12', 'description' => 'Такса', 'amount_minor' => 2550,
            'currency' => 'EUR', 'due_date' => '2026-12-10', 'status' => ChargeStatus::Open, 'generated_at' => now(),
        ]));
        $result = $this->check();
        $this->assertSame('owed', $result['result']);
        $this->assertStringContainsString($this->unit->payment_code, $result['message']);   // the unit that owes, not the first one
        $this->assertStringContainsString('25.50 EUR', $result['message']);

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Payment::count() + EpayNotification::count()));
    }

    public function test_the_unit_to_check_can_be_chosen_and_each_charge_is_listed_by_what_it_is_for(): void
    {
        $this->answeredByUs();
        $this->inTenant($this->tenant, function () {
            $this->merchant->update(['active' => true]);
            $first = Unit::where('number', '1')->first();
            foreach ([['Ремонт на покрива', 8717], ['Гаражи — почистване', 400]] as [$what, $amount]) {
                Charge::create([
                    'building_id' => $this->building->id, 'unit_id' => $first->id, 'period' => '2026-12', 'description' => $what, 'amount_minor' => $amount,
                    'currency' => 'EUR', 'due_date' => '2026-12-16', 'status' => ChargeStatus::Open, 'generated_at' => now(),
                ]);
            }
        });
        $first = $this->inTenant($this->tenant, fn () => Unit::where('number', '1')->first());

        // Chosen: that unit, though another (7) is the first by number only if it owed; here only unit 1 owes, and unit 7 is asked for explicitly.
        $other = $this->check(null, $this->unit->id);
        $this->assertSame('nothing_owed', $other['result']);
        $this->assertStringContainsString($this->unit->payment_code, $other['message']);

        $result = $this->checkBoth(null, $first->id)['billing'];
        $this->assertSame('owed', $result['result']);
        $this->assertSame([['title' => 'Ремонт на покрива', 'amount' => '87.17 EUR'], ['title' => 'Гаражи — почистване', 'amount' => '4.00 EUR']], $result['parts']);
        Http::assertSent(fn (Request $r) => $r->method() === 'GET' && $r['IDN'] === $first->payment_code);
    }

    public function test_a_unit_of_another_building_is_not_accepted(): void
    {
        Http::fake();
        $foreign = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => Building::factory()->create()->id]));

        $this->actingAs($this->admin)->post($this->url('/self-test'), ['unit_id' => $foreign->id]);

        $this->assertNotSame($foreign->payment_code, collect(Http::recorded())->map(fn ($pair) => $pair[0]['IDN'] ?? null)->first());
    }

    public function test_the_pay_with_epay_check_makes_a_bill_gets_it_denied_through_our_address_and_leaves_nothing_behind(): void
    {
        $this->answeredByUsBoth();
        $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $this->building->id, 'unit_id' => $this->unit->id, 'period' => '2026-12', 'description' => 'Такса', 'amount_minor' => 2550,
            'currency' => 'EUR', 'due_date' => '2026-12-10', 'status' => ChargeStatus::Open, 'generated_at' => now(),
        ]));

        $web = $this->checkBoth()['web'];

        $this->assertTrue($web['ok']);
        $this->assertSame('web_ok', $web['result']);
        $this->assertSame(url('/epay'), $web['url']);
        $this->assertStringContainsString('25.50 EUR', $web['message']);
        $this->assertStringContainsString('demo.epay.bg', $web['message']);   // the КИН starts with D
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r->url() === url('/epay') && base64_decode($r['ENCODED']) !== false && str_ends_with(base64_decode($r['ENCODED']), ':STATUS=DENIED'));

        // Nothing paid, and the copy of the bill is gone.
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Payment::count() + EpayNotification::count() + EpayInvoice::count()));
    }

    public function test_the_pay_with_epay_check_tells_each_failure_and_still_removes_its_bill(): void
    {
        $answers = [
            fn () => throw new ConnectionException('cURL error 6: Could not resolve host'),
            fn () => Http::response("ERR=Not valid CHECKSUM\n"),
            fn () => Http::response('<html>Not here</html>', 200),
            fn () => Http::response("ERR=Temporary failure\n"),
        ];
        // Only the notification (POST) is answered from the list; the Billing question that runs with it just gets a calm answer.
        Http::fake(function (Request $request) use (&$answers) {
            return $request->method() === 'POST' ? array_shift($answers)() : Http::response(['STATUS' => '62']);
        });

        foreach (['unreachable', 'web_signature', 'bad_response', 'web_error'] as $expected) {
            $web = $this->checkBoth()['web'];
            $this->assertFalse($web['ok']);
            $this->assertSame($expected, $web['result']);
        }

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => EpayInvoice::count()));
    }

    public function test_each_failure_is_told_in_plain_words(): void
    {
        // One answer per check, in this order (a second Http::fake would only add to the first).
        $answers = [
            fn () => throw new ConnectionException('cURL error 6: Could not resolve host'),
            fn () => Http::response('<html>Not here</html>', 200),
            fn () => Http::response('', 404),
            fn () => Http::response(['STATUS' => '93']),
            fn () => Http::response(['STATUS' => '96']),
        ];
        // Only the Billing question (GET) takes its answer from the list; the «Плати с ePay» one that runs with it is not what is checked here.
        Http::fake(function (Request $request) use (&$answers) {
            return $request->method() === 'GET' ? array_shift($answers)() : Http::response('');
        });

        $result = $this->check();
        $this->assertFalse($result['ok']);
        $this->assertSame('unreachable', $result['result']);
        $this->assertStringContainsString('Could not resolve host', $result['message']);

        foreach (['bad_response', 'bad_response', 'signature', 'error'] as $expected) {
            $result = $this->check();
            $this->assertFalse($result['ok']);
            $this->assertSame($expected, $result['result']);
        }
    }

    public function test_only_who_configures_e_pay_may_run_it_and_only_once_a_merchant_exists(): void
    {
        Http::fake();
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->actingAs($cashier)->post($this->url('/self-test'))->assertForbidden();

        $this->inTenant($this->tenant, fn () => $this->merchant->delete());
        $this->actingAs($this->admin)->post($this->url('/self-test'))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_a_demo_number_is_accepted_as_copied_and_the_page_says_how_demo_differs(): void
    {
        $this->inTenant($this->tenant, fn () => $this->merchant->delete());
        $body = ['display_name' => 'еВход', 'secret' => str_repeat('a', 64), 'active' => false];

        foreach (['D12A', 'DD123', '12345678901234', 'X123'] as $bad) {
            $this->actingAs($this->admin)->put($this->url(), $body + ['merchant_id' => $bad])->assertSessionHasErrors('merchant_id');
        }

        $this->actingAs($this->admin)->put($this->url(), $body + ['merchant_id' => ' d649 965942 '])->assertSessionHasNoErrors();
        $merchant = $this->inTenant($this->tenant, fn () => EpayMerchant::first());
        $this->assertSame('D649965942', $merchant->merchant_id);

        $props = $this->actingAs($this->admin)->get($this->url())->viewData('page')['props'];
        $this->assertTrue($props['merchant']['demo']);

        $this->actingAs($this->admin)->put($this->url(), $body + ['merchant_id' => '1234567890'])->assertSessionHasNoErrors();
        $this->assertFalse($this->actingAs($this->admin)->get($this->url())->viewData('page')['props']['merchant']['demo']);
    }
}
