<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Expenses\ExpenseService;
use App\Http\Controllers\Controller;
use App\Models\Fund;
use App\Models\FundTransaction;
use App\Support\Money;
use App\Tenancy\TenantRule;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class FundController extends Controller
{
    public function show(Request $request, Fund $fund): Response
    {
        Gate::authorize('funds.view');

        $fund->load('building:id,name');

        // Running balance needs chronological order; the list is shown newest first.
        $running = $fund->opening_balance_minor;
        $rows = FundTransaction::where('fund_id', $fund->id)->orderBy('occurred_on')->orderBy('created_at')->orderBy('id')->get()
            ->map(function (FundTransaction $t) use (&$running) {
                $running += $t->direction === 'in' ? $t->amount_minor : -$t->amount_minor;

                return [
                    'id' => $t->id,
                    'date' => $t->occurred_on->toDateString(),
                    'type_label' => __('ledger.types.'.$t->source_type),
                    'description' => $t->description,
                    'in' => $t->direction === 'in' ? Money::format($t->amount_minor) : null,
                    'out' => $t->direction === 'out' ? Money::format($t->amount_minor) : null,
                    'balance' => Money::format($running),
                ];
            })->reverse()->values();

        $page = max(1, (int) $request->query('page', 1));
        $perPage = 50;

        return Inertia::render('Tenant/Funds/Show', [
            'fund' => [
                'id' => $fund->id, 'name' => $fund->name, 'building' => $fund->building->name, 'building_id' => $fund->building_id,
                'currency' => $fund->currency, 'opening' => Money::format($fund->opening_balance_minor), 'balance' => Money::format($running),
            ],
            'rows' => $rows->forPage($page, $perPage)->values(),
            'pagination' => ['page' => $page, 'last_page' => max(1, (int) ceil($rows->count() / $perPage))],
            'others' => Fund::where('building_id', $fund->building_id)->whereKeyNot($fund->id)->get(['id', 'name']),
            'can' => ['manage' => $request->user()->can('fees.manage')],
            'today' => now()->toDateString(),
        ]);
    }

    public function updateOpening(Request $request, Fund $fund): RedirectResponse
    {
        Gate::authorize('fees.manage');

        $data = $request->validate(['opening' => ['required', fn ($a, $v, $fail) => Money::isValid($v) ?: $fail(__('fees.invalid_amount'))]]);

        $fund->update(['opening_balance_minor' => Money::parse($data['opening'])]);

        return back()->with('success', __('expenses.opening_saved'));
    }

    public function transfer(Request $request, Fund $fund, ExpenseService $expenses): RedirectResponse
    {
        Gate::authorize('fees.manage');

        $data = $request->validate([
            'to_fund_id' => ['required', TenantRule::exists('funds')],
            'amount' => ['required', fn ($a, $v, $fail) => (Money::isValid($v) && Money::parse($v) > 0) ?: $fail(__('fees.invalid_amount'))],
            'occurred_on' => ['required', 'date', 'before_or_equal:today'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $minor = Money::parse($data['amount']);

        // Unlike expenses, a transfer must be covered by the source fund.
        if ($fund->balanceMinor() < $minor) {
            throw ValidationException::withMessages(['amount' => __('expenses.transfer_insufficient', ['balance' => Money::format($fund->balanceMinor())])]);
        }

        $expenses->transfer($fund, Fund::findOrFail($data['to_fund_id']), $minor, CarbonImmutable::parse($data['occurred_on']), $data['reason'], $request->user());

        return back()->with('success', __('expenses.transferred'));
    }
}
