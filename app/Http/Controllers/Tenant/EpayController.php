<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Epay\EpayService;
use App\Domain\Epay\SelfTest;
use App\Enums\BankTransactionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\EpayMerchantRequest;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Building;
use App\Models\EpayMerchant;
use App\Models\EpayNotification;
use App\Models\EpaySettlement;
use App\Models\Payment;
use App\Models\Unit;
use App\Support\Iban;
use App\Support\Money;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** ePay.bg for the building the member works in: the setup, the payments nobody could place and the payouts ePay makes to the bank. */
class EpayController extends Controller
{
    public function __construct(private EpayService $epay) {}

    public function index(Request $request): Response
    {
        Gate::authorize('payments.view');

        $building = $this->epay->building();

        if ($building === null) {
            return Inertia::render('Tenant/Epay/Index', ['building' => null]);
        }

        $merchant = $this->epay->merchantOf($building);
        $units = Unit::where('building_id', $building->id)->with(['type:id,name', 'entrance:id,name'])->orderByRaw('CAST(number AS UNSIGNED)')->orderBy('number')->get();
        $accountIds = BankAccount::where('building_id', $building->id)->pluck('id');
        $user = $request->user();
        $inTransit = $this->epay->unsettled($building->id)->with('unit.type:id,name', 'unit.entrance:id,name')->orderBy('received_on')->orderBy('receipt_number')->get()->map(fn (Payment $p) => [
            'id' => $p->id, 'receipt' => $p->receipt_number, 'unit' => $p->unit->label(), 'amount' => Money::format($p->amount_minor), 'amount_minor' => $p->amount_minor, 'received_on' => $p->received_on->toDateString(),
        ])->values();

        return Inertia::render('Tenant/Epay/Index', [
            'building' => ['id' => $building->id, 'name' => $building->name, 'bulstat' => $building->bulstat],
            'merchant' => $merchant ? [
                'merchant_id' => $merchant->merchant_id, 'display_name' => $merchant->display_name, 'bank_account_id' => $merchant->bank_account_id, 'active' => $merchant->active,
                'demo' => $merchant->isDemo(),
            ] : null,
            'self_test' => $request->session()->get('epay_self_test'),
            'stage' => match (true) {
                $merchant === null => 'contract', ! $merchant->active => 'activation', default => 'live'
            },
            'notification_url' => url('/epay'),
            'email' => $merchant ? $this->email($building, $merchant) : null,
            'bank_accounts' => BankAccount::where('building_id', $building->id)->orderByDesc('is_default')->get()
                ->map(fn (BankAccount $a) => ['id' => $a->id, 'label' => $a->bank_name.' · '.Iban::format($a->iban)])->values(),
            'numbers' => $units->map(fn (Unit $u) => ['id' => $u->id, 'label' => $u->label(), 'code' => $u->payment_code])->values(),
            'units' => $units->map(fn (Unit $u) => ['id' => $u->id, 'label' => $u->label()])->values(),
            'unmatched' => EpayNotification::where('building_id', $building->id)->where('status', EpayNotification::UNMATCHED)->orderBy('paid_at')->get()->map(fn (EpayNotification $n) => [
                'id' => $n->id, 'tid' => $n->tid, 'idn' => $n->idn, 'amount' => Money::format($n->amount_minor), 'paid_on' => $n->paid_at->setTimezone('Europe/Sofia')->toDateString(),
            ])->values(),
            'in_transit' => $inTransit,
            'transfers' => $this->transfers($accountIds, $inTransit),
            'settlements' => EpaySettlement::where('building_id', $building->id)->with('transaction:id,booked_on')->withCount('payments')->latest()->limit(10)->get()->map(fn (EpaySettlement $s) => [
                'id' => $s->id, 'booked_on' => $s->transaction->booked_on->toDateString(), 'gross' => Money::format($s->gross_minor), 'fee' => Money::format($s->fee_minor), 'payments' => $s->payments_count,
            ])->values(),
            'currency' => $building->tenant()->value('currency') ?? 'EUR',
            'can' => [
                'configure' => $user->can('tenant.settings.manage'), 'record' => $user->can('payments.record'), 'void' => $user->can('payments.void'),
            ],
        ]);
    }

    public function update(EpayMerchantRequest $request): RedirectResponse
    {
        $building = $this->epay->building() ?? abort(404);
        $data = $request->validated();

        $attributes = [
            'merchant_id' => $data['merchant_id'],
            'display_name' => $data['display_name'] ?? null,
            'bank_account_id' => $data['bank_account_id'] ?? null,
            'active' => (bool) ($data['active'] ?? false),
        ];

        if (filled($data['secret'] ?? null)) {
            $attributes['secret'] = $data['secret'];
        }

        EpayMerchant::updateOrCreate(['building_id' => $building->id], $attributes);

        return redirect()->route('tenant.epay.index')->with('success', __('epay.saved'));
    }

    /** A payment ePay took for a number nobody owns: someone says which unit it was for. */
    public function assign(Request $request, EpayNotification $epayNotification): RedirectResponse
    {
        Gate::authorize('payments.record');

        $data = $request->validate(['unit_id' => ['required', TenantRule::exists('units', true)]]);
        $unit = Unit::findOrFail($data['unit_id']);

        $payment = $this->epay->assign($epayNotification, $unit, $request->user());

        return back()->with('success', __('epay.assigned', ['unit' => $unit->label(), 'receipt' => $payment->receipt_number]));
    }

    /** The transfer ePay made to the bank covers these payments; the rest of what they add up to is ePay's fee. */
    public function settle(Request $request): RedirectResponse
    {
        Gate::authorize('payments.record');

        $data = $request->validate([
            'bank_transaction_id' => ['required', TenantRule::exists('bank_transactions')],
            'payment_ids' => ['required', 'array', 'min:1'],
            'payment_ids.*' => ['string', TenantRule::exists('payments')],
        ], ['payment_ids.required' => __('epay.errors.no_payments'), 'payment_ids.min' => __('epay.errors.no_payments')]);

        $settlement = $this->epay->settle(BankTransaction::findOrFail($data['bank_transaction_id']), $data['payment_ids'], $request->user());

        return back()->with('success', __('epay.settled', ['fee' => Money::format($settlement->fee_minor)]));
    }

    public function undo(EpaySettlement $epaySettlement): RedirectResponse
    {
        Gate::authorize('payments.void');

        $this->epay->undo($epaySettlement);

        return back()->with('success', __('epay.undone'));
    }

    /**
     * The incoming bank rows nobody has placed yet, those that look like ePay's payout first (all of them, however old), then the
     * 30 most recent others: a payout from ePay is sometimes written in a way we do not recognise, so it must still be choosable.
     *
     * One that looks like ePay's also carries the payments it most likely covers (EpayService::suggest), ticked when it is chosen.
     *
     * @param  Collection<int, string>  $accountIds
     * @param  Collection<int, array<string, mixed>>  $inTransit
     * @return list<array<string, mixed>>
     */
    private function transfers($accountIds, $inTransit): array
    {
        $rows = BankTransaction::whereIn('bank_account_id', $accountIds)->where('status', BankTransactionStatus::Unmatched)->where('amount_minor', '>', 0)
            ->orderByDesc('booked_on')->orderByDesc('created_at')->limit(500)->get()
            ->map(fn (BankTransaction $t) => [
                'id' => $t->id, 'booked_on' => $t->booked_on->toDateString(), 'amount' => Money::format($t->amount_minor), 'amount_minor' => $t->amount_minor,
                'counterparty' => $t->counterparty_name, 'reference' => $t->reference,
                'from_epay' => $epay = EpayService::looksLikePayout($t->counterparty_name, $t->reference),
                'suggested' => $epay ? EpayService::suggest($inTransit, $t->amount_minor, $t->booked_on->toDateString()) : null,
            ]);

        return $rows->where('from_epay', true)->concat($rows->where('from_epay', false)->take(30))->values()->all();
    }

    /** Asks our own public address what ePay would ask (Billing and «Плати с ePay»), for the unit chosen, and shows what came back. */
    public function selfTest(Request $request, SelfTest $test): RedirectResponse
    {
        Gate::authorize('tenant.settings.manage');

        $building = $this->epay->building();
        $merchant = $building ? $this->epay->merchantOf($building) : null;
        abort_if($merchant === null, 404);

        $data = $request->validate(['unit_id' => ['nullable', TenantRule::exists('units', true)]]);
        $unit = $test->unit($building, filled($data['unit_id'] ?? null) ? Unit::find($data['unit_id']) : null);

        return back()->with('epay_self_test', [
            'unit' => $unit?->label(),
            'billing' => $test->run($building, $merchant, $unit),
            'web' => $test->runWeb($building, $merchant, $unit, $request->user()),
            'at' => now('Europe/Sofia')->format('H:i:s'),
        ]);
    }

    /** The e-mail the person sends to ePay once the contract is signed: it asks them to set the address we answer on. @return array{to: string, subject: string, body: string} */
    private function email(Building $building, EpayMerchant $merchant): array
    {
        return [
            'to' => 'merchant@epay.bg',
            'subject' => __('epay.email.subject', ['kin' => $merchant->merchant_id]),
            'body' => __('epay.email.body', ['kin' => $merchant->merchant_id, 'name' => $merchant->display_name ?: $building->name, 'url' => url('/epay'),
                'bulstat' => $building->bulstat ? __('epay.email.bulstat', ['bulstat' => $building->bulstat]) : '']),
        ];
    }
}
