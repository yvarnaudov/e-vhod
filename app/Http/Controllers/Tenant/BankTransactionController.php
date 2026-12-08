<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Banking\BankMatcher;
use App\Domain\Banking\BankService;
use App\Enums\BankTransactionStatus;
use App\Enums\ExpenseStatus;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Fund;
use App\Models\Supplier;
use App\Models\Unit;
use App\Support\Iban;
use App\Support\Money;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class BankTransactionController extends Controller
{
    public function __construct(private BankService $bank) {}

    public function index(Request $request, BankAccount $bankAccount): Response
    {
        Gate::authorize('payments.view');

        $status = $request->query('status', 'unmatched');
        $matcher = new BankMatcher($bankAccount);

        $units = Unit::where('building_id', $bankAccount->building_id)->with(['type:id,name', 'entrance:id,name'])
            ->orderByRaw('CAST(number AS UNSIGNED)')->get()->mapWithKeys(fn (Unit $u) => [$u->id => $u->label()]);

        $transactions = BankTransaction::where('bank_account_id', $bankAccount->id)
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($request->query('from'), fn ($q, $d) => $q->whereDate('booked_on', '>=', $d))
            ->when($request->query('to'), fn ($q, $d) => $q->whereDate('booked_on', '<=', $d))
            ->when($request->query('q'), fn ($q, $t) => $q->where(fn ($q) => $q->where('reference', 'like', "%{$t}%")->orWhere('counterparty_name', 'like', "%{$t}%")))
            ->orderByDesc('booked_on')->orderByDesc('created_at')
            ->paginate(50)->withQueryString();

        // Outgoing rows: unlinked expenses of the same amount are the candidates.
        $amounts = $transactions->getCollection()->filter(fn ($t) => $t->amount_minor < 0)->map(fn ($t) => -$t->amount_minor)->unique()->values();
        $linked = BankTransaction::whereNotNull('matched_expense_id')->pluck('matched_expense_id')->all();
        $candidates = Expense::where('building_id', $bankAccount->building_id)->whereIn('amount_minor', $amounts)->whereIn('status', [ExpenseStatus::Approved, ExpenseStatus::Paid])
            ->whereNotIn('id', $linked)->with('category:id,name', 'supplier:id,name')->get()->groupBy('amount_minor');

        return Inertia::render('Tenant/Bank/Transactions', [
            'account' => [
                'id' => $bankAccount->id, 'bank_name' => $bankAccount->bank_name, 'iban' => Iban::format($bankAccount->iban), 'currency' => $bankAccount->currency,
                'balance' => Money::format($bankAccount->balanceMinor()), 'building' => $bankAccount->building()->value('name'),
            ],
            'transactions' => $transactions->through(function (BankTransaction $t) use ($matcher, $units, $candidates) {
                $s = $matcher->suggest($t);
                $t->setRelation('account', null);

                return [
                    'id' => $t->id,
                    'booked_on' => $t->booked_on->toDateString(),
                    'amount' => Money::format($t->amount_minor),
                    'incoming' => $t->isIncoming(),
                    'counterparty' => $t->counterparty_name,
                    'iban' => $t->counterparty_iban ? Iban::format($t->counterparty_iban) : null,
                    'reference' => $t->reference,
                    'status' => $t->status->value,
                    'status_label' => $t->status->label(),
                    'matched_payment_id' => $t->matched_payment_id,
                    'matched_expense_id' => $t->matched_expense_id,
                    'suggestion' => $s ? [
                        'unit_id' => $s->unitId, 'unit' => $units[$s->unitId] ?? '', 'confidence' => $s->confidence,
                        'confidence_label' => __('bank.confidence.'.$s->confidence), 'reasons' => array_map(fn ($r) => __('bank.reasons.'.$r), $s->reasons),
                    ] : null,
                    'expense_candidates' => $t->isIncoming() ? [] : ($candidates[-$t->amount_minor] ?? collect())->map(fn (Expense $e) => [
                        'id' => $e->id, 'label' => trim($e->category->name.' · '.($e->supplier?->name ?? '').' · '.$e->incurred_on->toDateString(), ' ·'),
                    ])->values(),
                ];
            }),
            'filters' => ['status' => $status, 'from' => $request->query('from'), 'to' => $request->query('to'), 'q' => $request->query('q')],
            'units' => $units->map(fn ($label, $id) => ['id' => $id, 'label' => $label])->values(),
            'funds' => Fund::where('building_id', $bankAccount->building_id)->get(['id', 'name']),
            'categories' => ExpenseCategory::orderBy('name')->get(['id', 'name']),
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'statuses' => collect(BankTransactionStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
            'can' => ['match' => $request->user()->can('payments.record'), 'expense' => $request->user()->can('expenses.manage')],
        ]);
    }

    public function match(Request $request, BankTransaction $bankTransaction): RedirectResponse
    {
        Gate::authorize('payments.record');

        $data = $request->validate(['unit_id' => ['required', TenantRule::exists('units', true)]]);
        $bankTransaction->load('account');

        $payment = $this->bank->confirmIncoming($bankTransaction, Unit::findOrFail($data['unit_id']), $request->user());

        return back()->with('success', __('payments.recorded', ['number' => $payment->receipt_number]));
    }

    public function linkExpense(Request $request, BankTransaction $bankTransaction): RedirectResponse
    {
        Gate::authorize('expenses.manage');

        $data = $request->validate(['expense_id' => ['required', TenantRule::exists('expenses')]]);
        $bankTransaction->load('account');

        $this->bank->linkExpense($bankTransaction, Expense::findOrFail($data['expense_id']));

        return back()->with('success', __('bank.expense_linked'));
    }

    public function createExpense(Request $request, BankTransaction $bankTransaction): RedirectResponse
    {
        Gate::authorize('expenses.manage');

        $data = $request->validate([
            'fund_id' => ['required', TenantRule::exists('funds')],
            'category_id' => ['required', TenantRule::exists('expense_categories')],
            'supplier_id' => ['nullable', TenantRule::exists('suppliers', true)],
            'description' => ['nullable', 'string', 'max:2000'],
            'document_number' => ['nullable', 'string', 'max:100'],
        ]);
        $bankTransaction->load('account');

        abort_unless(Fund::where('id', $data['fund_id'])->where('building_id', $bankTransaction->account->building_id)->exists(), 422);

        $this->bank->createExpense($bankTransaction, $data, $request->user());

        return back()->with('success', __('bank.expense_created'));
    }

    public function ignore(BankTransaction $bankTransaction): RedirectResponse
    {
        Gate::authorize('payments.record');

        $this->bank->ignore($bankTransaction);

        return back()->with('success', __('bank.ignored'));
    }

    public function restore(BankTransaction $bankTransaction): RedirectResponse
    {
        Gate::authorize('payments.record');

        $this->bank->restore($bankTransaction);

        return back();
    }
}
