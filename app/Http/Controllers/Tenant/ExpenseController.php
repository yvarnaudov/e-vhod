<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Documents\DocumentService;
use App\Domain\Expenses\ExpenseService;
use App\Enums\DocumentCategory;
use App\Enums\DocumentVisibility;
use App\Enums\ExpenseStatus;
use App\Enums\FundKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\ExpenseRequest;
use App\Models\Building;
use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Fund;
use App\Models\Supplier;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ExpenseController extends Controller
{
    public function __construct(private ExpenseService $expenses) {}

    public function index(Request $request): Response
    {
        Gate::authorize('expenses.view');

        $query = Expense::query()
            ->with(['building:id,name', 'category:id,name', 'supplier:id,name', 'fund:id,name,kind'])
            ->when($request->query('category'), fn ($q, $id) => $q->where('category_id', $id))
            ->when($request->query('supplier'), fn ($q, $id) => $q->where('supplier_id', $id))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('from'), fn ($q, $d) => $q->whereDate('incurred_on', '>=', $d))
            ->when($request->query('to'), fn ($q, $d) => $q->whereDate('incurred_on', '<=', $d))
            ->orderByDesc('incurred_on')->orderByDesc('created_at');

        $total = (int) (clone $query)->reorder()->where('status', '!=', ExpenseStatus::Void)->sum('amount_minor');

        return Inertia::render('Tenant/Expenses/Index', [
            'expenses' => $query->paginate(50)->withQueryString()->through(fn (Expense $e) => $this->present($e)),
            'filters' => $request->only(['category', 'supplier', 'status', 'from', 'to']),
            'categories' => ExpenseCategory::orderBy('name')->get(['id', 'name']),
            'suppliers' => Supplier::orderBy('name')->get(['id', 'name']),
            'statuses' => collect(ExpenseStatus::cases())->map(fn ($s) => ['value' => $s->value, 'label' => $s->label()]),
            'total' => Money::format($total),
            'pending' => Expense::where('status', ExpenseStatus::Draft)->count(),
            'can' => ['manage' => $request->user()->can('expenses.manage')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('expenses.manage');

        return Inertia::render('Tenant/Expenses/Form', ['expense' => null, ...$this->formOptions(), 'defaults' => $request->only('building')]);
    }

    public function store(ExpenseRequest $request): RedirectResponse
    {
        // The expense and its invoice go in together: a full storage plan must not leave an expense without its file.
        $expense = DB::transaction(function () use ($request) {
            $expense = $this->expenses->create($request->attributesForModel(), $request->user(), $request->input('paid_on'));
            $this->attachInvoice($request, $expense);

            return $expense;
        });

        $redirect = redirect()->route('tenant.expenses.show', ['expense' => $expense->id])->with('success', __('expenses.created'));

        return $expense->status === ExpenseStatus::Draft ? $redirect->with('warning', __('expenses.needs_approval')) : $this->warnIfOverdrawn($redirect, $expense);
    }

    public function show(Request $request, Expense $expense): Response
    {
        Gate::authorize('expenses.view');

        $expense->load(['building:id,name', 'category:id,name', 'supplier:id,name', 'fund', 'creator:id,name', 'approver:id,name']);

        return Inertia::render('Tenant/Expenses/Show', [
            'expense' => $this->present($expense) + [
                'description' => $expense->description,
                'created_by' => $expense->creator?->name,
                'approved_by' => $expense->approver?->name,
                'approved_at' => $expense->approved_at?->toDateString(),
                'void_reason' => $expense->void_reason,
                'fund_balance' => Money::format($expense->fund->balanceMinor()),
                'editable' => $expense->isEditable(),
            ],
            'can' => [
                'manage' => $request->user()->can('expenses.manage'),
                'approve' => $request->user()->can('expenses.approve'),
                'void_paid' => $request->user()->can('payments.void'),
            ],
            'documents' => Document::attachedTo('expense', $expense->id)->latest()->get()->map(fn (Document $d) => [
                'id' => $d->id, 'name' => $d->name, 'category_label' => $d->category->label(), 'size' => $d->sizeLabel(), 'created_at' => $d->created_at->format('Y-m-d'),
            ])->values(),
            'can_documents' => ['view' => $request->user()->can('documents.view'), 'manage' => $request->user()->can('documents.manage')],
            'today' => now()->toDateString(),
        ]);
    }

    public function edit(Expense $expense): Response
    {
        Gate::authorize('expenses.manage');
        abort_unless($expense->isEditable(), 403);

        return Inertia::render('Tenant/Expenses/Form', [
            'expense' => $this->present($expense) + ['description' => $expense->description],
            ...$this->formOptions(),
            'defaults' => [],
        ]);
    }

    public function update(ExpenseRequest $request, Expense $expense): RedirectResponse
    {
        abort_unless($expense->isEditable(), 403);

        $data = $request->attributesForModel();

        // A larger amount may need approval again.
        if ($expense->status === ExpenseStatus::Approved && $this->expenses->needsApproval($data['amount_minor'])) {
            $data += ['status' => ExpenseStatus::Draft, 'approved_by' => null, 'approved_at' => null];
        }

        DB::transaction(function () use ($expense, $data, $request) {
            $expense->update($data);
            $this->attachInvoice($request, $expense);
        });

        return redirect()->route('tenant.expenses.show', ['expense' => $expense->id])->with('success', __('expenses.updated'));
    }

    public function approve(Request $request, Expense $expense): RedirectResponse
    {
        Gate::authorize('expenses.approve');

        $this->expenses->approve($expense, $request->user());

        return back()->with('success', __('expenses.approved'));
    }

    public function pay(Request $request, Expense $expense): RedirectResponse
    {
        Gate::authorize('expenses.manage');

        $data = $request->validate(['paid_on' => ['required', 'date', 'before_or_equal:today', 'after_or_equal:'.$expense->incurred_on->toDateString()]]);

        $this->expenses->pay($expense, CarbonImmutable::parse($data['paid_on']));

        return $this->warnIfOverdrawn(back()->with('success', __('expenses.paid')), $expense);
    }

    public function void(Request $request, Expense $expense): RedirectResponse
    {
        Gate::authorize('expenses.manage');
        if ($expense->status === ExpenseStatus::Paid) {
            Gate::authorize('payments.void'); // taking money back into a fund is an admin action
        }

        $data = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        $this->expenses->void($expense, $data['reason']);

        return back()->with('success', __('expenses.voided'));
    }

    /** An invoice uploaded with the form becomes a library document attached to the expense (more can be added from its page). */
    private function attachInvoice(Request $request, Expense $expense): void
    {
        if (! $request->hasFile('attachment')) {
            return;
        }

        $file = $request->file('attachment');
        app(DocumentService::class)->store($file, [
            'name' => $file->getClientOriginalName(), 'category' => DocumentCategory::Invoice->value, 'visibility' => DocumentVisibility::Staff->value,
            'building_id' => $expense->building_id, 'documentable_type' => 'expense', 'documentable_id' => $expense->id,
        ], $request->user());
    }

    private function warnIfOverdrawn(RedirectResponse $response, Expense $expense): RedirectResponse
    {
        $fund = Fund::find($expense->fund_id);

        return $fund && $fund->balanceMinor() < 0
            ? $response->with('warning', __('expenses.overdrawn', ['fund' => $fund->name, 'balance' => Money::format($fund->balanceMinor())]))
            : $response;
    }

    /** @return array<string, mixed> */
    private function present(Expense $e): array
    {
        return [
            'id' => $e->id,
            'building_id' => $e->building_id,
            'building' => $e->building->name,
            'fund_id' => $e->fund_id,
            'fund' => $e->fund?->name,
            'category_id' => $e->category_id,
            'category' => $e->category->name,
            'supplier_id' => $e->supplier_id,
            'supplier' => $e->supplier?->name,
            'amount' => Money::format($e->amount_minor),
            'currency' => $e->currency,
            'incurred_on' => $e->incurred_on->toDateString(),
            'paid_on' => $e->paid_on?->toDateString(),
            'document_number' => $e->document_number,
            'status' => $e->status->value,
            'status_label' => $e->status->label(),
            'decision_ref' => $e->decision_ref,
            'urgent_repair' => $e->urgent_repair,
            // Money of the repair fund with no decision of the assembly behind it and not an urgent repair (чл. 50, ал. 5): to be put right.
            'missing_decision' => $e->fund?->kind === FundKind::Repair && blank($e->decision_ref) && ! $e->urgent_repair,
        ];
    }

    /** @return array<string, mixed> */
    private function formOptions(): array
    {
        return [
            'buildings' => Building::orderBy('name')->get(['id', 'name']),
            'funds' => Fund::orderBy('name')->get(['id', 'name', 'building_id', 'kind']),
            // `used` lets the form's "manage categories" window tell which ones can still be deleted.
            'categories' => ExpenseCategory::orderBy('name')->withCount('expenses as used')->get(['id', 'name']),
            'suppliers' => Supplier::options(),
            'can' => ['suppliers' => request()->user()->can('suppliers.manage')],
            'today' => now()->toDateString(),
        ];
    }
}
