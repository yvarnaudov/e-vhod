<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Banking\ParserRegistry;
use App\Domain\Epay\EpayService;
use App\Enums\AccountHolderKind;
use App\Enums\BankTransactionStatus;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Building;
use App\Models\Fund;
use App\Models\Payment;
use App\Support\Iban;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class BankAccountController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('funds.view');

        $accounts = BankAccount::with('building:id,name')->orderBy('building_id')->orderByDesc('is_default')->get();

        return Inertia::render('Tenant/Bank/Accounts', [
            'accounts' => $accounts->map(fn (BankAccount $a) => [
                'id' => $a->id,
                'building_id' => $a->building_id,
                'building' => $a->building->name,
                'bank_name' => $a->bank_name,
                'iban' => Iban::format($a->iban),
                'account_holder' => $a->account_holder,
                'holder_kind' => $a->holder_kind?->value,
                'holder_ok' => $a->holder_kind?->meetsTheLaw() ?? false,
                'shares_building' => $accounts->where('building_id', $a->building_id)->count() === 1,
                'currency' => $a->currency,
                'is_default' => $a->is_default,
                'balance' => Money::format($a->balanceMinor()),
                'unmatched' => $a->transactions()->where('status', BankTransactionStatus::Unmatched)->count(),
            ]),
            'reconciliation' => Building::orderBy('name')->get(['id', 'name'])->map(fn (Building $b) => $this->reconcile($b, $accounts->where('building_id', $b->id)))->filter()->values(),
            'can' => ['manage' => $request->user()->can('fees.manage'), 'import' => $request->user()->can('payments.record')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('fees.manage');

        return Inertia::render('Tenant/Bank/AccountForm', ['account' => null, ...$this->options(), 'defaults' => $request->only('building')]);
    }

    public function store(Request $request, CurrentTenant $current): RedirectResponse
    {
        Gate::authorize('fees.manage');

        $data = $this->validated($request);
        $data['currency'] = $current->get()->currency;

        $account = BankAccount::create($data);
        $this->singleDefault($account);

        return redirect()->route('tenant.bank-accounts.index')->with('success', __('bank.account_saved'));
    }

    public function edit(BankAccount $bankAccount): Response
    {
        Gate::authorize('fees.manage');

        return Inertia::render('Tenant/Bank/AccountForm', [
            'account' => [
                ...$bankAccount->only(['id', 'building_id', 'bank_name', 'bic', 'account_holder', 'is_default', 'parser_key']),
                'holder_kind' => $bankAccount->holder_kind?->value,
                'iban' => Iban::format($bankAccount->iban),
                'opening_balance' => Money::format($bankAccount->opening_balance_minor),
                'opening_balance_on' => $bankAccount->opening_balance_on?->toDateString(),
            ],
            ...$this->options(),
            'defaults' => [],
        ]);
    }

    public function update(Request $request, BankAccount $bankAccount): RedirectResponse
    {
        Gate::authorize('fees.manage');

        $bankAccount->update($this->validated($request, $bankAccount));
        $this->singleDefault($bankAccount);

        return redirect()->route('tenant.bank-accounts.index')->with('success', __('bank.account_saved'));
    }

    public function destroy(BankAccount $bankAccount): RedirectResponse
    {
        Gate::authorize('fees.manage');

        if ($bankAccount->transactions()->exists() || Payment::where('bank_account_id', $bankAccount->id)->exists()) {
            return back()->with('error', __('bank.account_in_use'));
        }

        $bankAccount->delete();

        return redirect()->route('tenant.bank-accounts.index')->with('success', __('bank.account_deleted'));
    }

    /** Bank balance vs. what the books say the building holds. */
    private function reconcile(Building $building, $accounts): ?array
    {
        if ($accounts->isEmpty()) {
            return null;
        }

        $bank = (int) $accounts->sum(fn (BankAccount $a) => $a->balanceMinor());
        $funds = (int) Fund::where('building_id', $building->id)->get()->sum(fn (Fund $f) => $f->balanceMinor());
        $advances = (int) Payment::where('building_id', $building->id)->whereNull('voided_at')->sum('unallocated_minor');

        $open = fn (bool $incoming) => (int) BankTransaction::whereIn('bank_account_id', $accounts->pluck('id'))
            ->where('status', BankTransactionStatus::Unmatched)->where('amount_minor', $incoming ? '>' : '<', 0)->sum('amount_minor');

        $unmatchedIn = $open(true);
        $unmatchedOut = $open(false);

        // Paid through ePay, in the books since that day, but ePay has not transferred it to the bank yet.
        $epayInTransit = app(EpayService::class)->inTransitMinor($building->id);

        // Books: funds + advances held for owners. Bank money that has no payment/expense yet, and ePay money still on its way, explain the rest.
        $difference = $bank - ($funds + $advances) - ($unmatchedIn + $unmatchedOut) + $epayInTransit;

        return [
            'building' => $building->name,
            'bank' => Money::format($bank),
            'funds' => Money::format($funds),
            'advances' => Money::format($advances),
            'unmatched_in' => Money::format($unmatchedIn),
            'unmatched_out' => Money::format($unmatchedOut),
            'epay_in_transit' => $epayInTransit > 0 ? Money::format($epayInTransit) : null,
            'difference' => Money::format($difference),
            'balanced' => $difference === 0,
        ];
    }

    private function singleDefault(BankAccount $account): void
    {
        if ($account->is_default) {
            BankAccount::where('building_id', $account->building_id)->whereKeyNot($account->id)->update(['is_default' => false]);
        }
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        return [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'holder_kinds' => collect(AccountHolderKind::cases())->map(fn ($k) => ['value' => $k->value, 'label' => $k->label()])->values(),
            'parsers' => collect(ParserRegistry::options())->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
        ];
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, ?BankAccount $account = null): array
    {
        $data = $request->validate([
            'building_id' => ['required', TenantRule::exists('buildings', true)],
            'bank_name' => ['required', 'string', 'max:255'],
            'iban' => ['required', 'string', 'max:50', function ($attribute, $value, $fail) use ($account) {
                if (! Iban::isValid($value)) {
                    $fail(__('bank.errors.bad_iban'));
                } elseif (BankAccount::where('iban', Iban::normalize($value))->when($account, fn ($q) => $q->whereKeyNot($account->id))->exists()) {
                    $fail(__('bank.errors.iban_taken'));
                }
            }],
            'bic' => ['nullable', 'string', 'max:11'],
            'account_holder' => ['required', 'string', 'max:255'],
            'holder_kind' => ['nullable', Rule::enum(AccountHolderKind::class)],
            'is_default' => ['boolean'],
            'parser_key' => ['required', Rule::in(array_keys(ParserRegistry::options()))],
            'opening_balance' => ['nullable', fn ($a, $v, $fail) => ($v === null || $v === '' || Money::isValid($v)) ?: $fail(__('fees.invalid_amount'))],
            'opening_balance_on' => ['nullable', 'date'],
        ]);

        $data['opening_balance_minor'] = Money::parse($data['opening_balance'] ?? '');
        unset($data['opening_balance']);
        $data['is_default'] = $data['is_default'] ?? false;

        return $data;
    }
}
