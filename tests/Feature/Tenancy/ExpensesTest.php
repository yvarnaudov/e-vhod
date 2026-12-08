<?php

namespace Tests\Feature\Tenancy;

use App\Entitlements\Entitlement;
use App\Enums\ExpenseStatus;
use App\Enums\SystemRole;
use App\Models\Building;
use App\Models\Document;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Fund;
use App\Models\FundTransaction;
use App\Models\FundTransfer;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\TenantEntitlementOverride;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class ExpensesTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private Fund $current;

    private Fund $repair;

    private ExpenseCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            $this->current = Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->first();
            $this->repair = Fund::where('building_id', $this->building->id)->where('kind', 'repair')->first();
            $this->category = ExpenseCategory::where('name', 'Ремонт')->first();
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function threshold(?string $minor): void
    {
        $this->tenant->update(['settings' => $minor === null ? [] : ['expense_approval_threshold_minor' => (int) $minor]]);
    }

    private function payload(array $overrides = []): array
    {
        return [
            'building_id' => $this->building->id,
            'fund_id' => $this->current->id,
            'category_id' => $this->category->id,
            'amount' => '100.00',
            'incurred_on' => '2026-03-01',
            'description' => 'Ремонт на вход',
            ...$overrides,
        ];
    }

    private function create(array $overrides = [], ?User $as = null): Expense
    {
        $this->actingAs($as ?? $this->admin)->post($this->url('/expenses'), $this->payload($overrides))->assertRedirect();

        return $this->inTenant($this->tenant, fn () => Expense::latest('created_at')->latest('id')->firstOrFail());
    }

    private function balance(Fund $fund): int
    {
        return $this->inTenant($this->tenant, fn () => $fund->fresh()->balanceMinor());
    }

    public function test_new_tenants_get_default_expense_categories(): void
    {
        $names = $this->inTenant($this->tenant, fn () => ExpenseCategory::pluck('name')->all());

        $this->assertCount(count(ExpenseCategory::DEFAULTS), $names);
        $this->assertContains('Асансьор — поддръжка', $names);
    }

    public function test_paid_expense_takes_money_out_of_the_fund(): void
    {
        $this->inTenant($this->tenant, fn () => $this->current->update(['opening_balance_minor' => 50000]));

        $expense = $this->create(['paid_on' => '2026-03-02']);

        $this->assertSame(ExpenseStatus::Paid, $expense->status);
        $this->assertSame(10000, $expense->amount_minor);
        $this->assertSame(40000, $this->balance($this->current));
        $entry = $this->inTenant($this->tenant, fn () => FundTransaction::where('source_id', $expense->id)->firstOrFail());
        $this->assertSame('out', $entry->direction);
        $this->assertSame('expense', $entry->source_type);
        $this->assertSame('2026-03-02', $entry->occurred_on->toDateString());
    }

    public function test_expense_without_payment_date_is_approved_but_does_not_touch_the_fund(): void
    {
        $expense = $this->create();

        $this->assertSame(ExpenseStatus::Approved, $expense->status);
        $this->assertSame(0, $this->balance($this->current));

        $this->actingAs($this->admin)->post($this->url("/expenses/{$expense->id}/pay"), ['paid_on' => '2026-03-05'])->assertSessionHasNoErrors();
        $this->assertSame(ExpenseStatus::Paid, $expense->fresh()->status);
        $this->assertSame(-10000, $this->balance($this->current));

        // Cannot be paid twice.
        $this->actingAs($this->admin)->post($this->url("/expenses/{$expense->id}/pay"), ['paid_on' => '2026-03-06'])->assertSessionHasErrors('expense');
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => FundTransaction::count()));
    }

    public function test_overdrawing_a_fund_is_allowed_but_warned_about(): void
    {
        $this->actingAs($this->admin)->post($this->url('/expenses'), $this->payload(['paid_on' => '2026-03-02']))
            ->assertRedirect()->assertSessionHas('warning');
        $this->assertSame(-10000, $this->balance($this->current));
    }

    public function test_approval_threshold_sends_large_expenses_to_draft_until_approved(): void
    {
        $this->threshold('50000'); // above 500.00 needs approval
        $board = $this->addMember($this->tenant, SystemRole::Board);      // expenses.approve, no expenses.manage
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);  // expenses.manage, no expenses.approve

        $small = $this->create(['amount' => '400.00']);
        $big = $this->create(['amount' => '600.00', 'paid_on' => '2026-03-02'], as: $cashier);

        $this->assertSame(ExpenseStatus::Approved, $small->status);
        $this->assertSame(ExpenseStatus::Draft, $big->status);          // paid_on is ignored while waiting for approval
        $this->assertNull($big->paid_on);
        $this->assertSame(0, $this->balance($this->current));

        $this->actingAs($cashier)->post($this->url("/expenses/{$big->id}/pay"), ['paid_on' => '2026-03-03'])->assertSessionHasErrors('expense');
        $this->actingAs($cashier)->post($this->url("/expenses/{$big->id}/approve"))->assertForbidden();
        $this->actingAs($board)->post($this->url("/expenses/{$big->id}/approve"))->assertSessionHasNoErrors();

        $big->refresh();
        $this->assertSame(ExpenseStatus::Approved, $big->status);
        $this->assertSame($board->id, $big->approved_by);

        $this->actingAs($cashier)->post($this->url("/expenses/{$big->id}/pay"), ['paid_on' => '2026-03-03'])->assertSessionHasNoErrors();
        $this->assertSame(-60000, $this->balance($this->current));
        $this->actingAs($board)->post($this->url("/expenses/{$big->id}/approve"))->assertSessionHasErrors('expense'); // already paid
    }

    public function test_editing_rules(): void
    {
        $this->threshold('50000');
        $expense = $this->create(['amount' => '400.00']);

        // Raising the amount over the threshold sends it back for approval.
        $this->actingAs($this->admin)->put($this->url("/expenses/{$expense->id}"), $this->payload(['amount' => '900.00']))->assertSessionHasNoErrors();
        $this->assertSame(ExpenseStatus::Draft, $expense->fresh()->status);
        $this->assertNull($expense->fresh()->approved_by);

        // Once paid it is locked.
        $this->threshold(null);
        $paid = $this->create(['paid_on' => '2026-03-02']);
        $this->actingAs($this->admin)->get($this->url("/expenses/{$paid->id}/edit"))->assertForbidden();
        $this->actingAs($this->admin)->put($this->url("/expenses/{$paid->id}"), $this->payload(['amount' => '1.00']))->assertForbidden();
        $this->assertSame(10000, $paid->fresh()->amount_minor);
    }

    public function test_voiding_unpaid_and_paid_expenses(): void
    {
        $unpaid = $this->create();
        $paid = $this->create(['paid_on' => '2026-03-02']);
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);

        $this->actingAs($cashier)->post($this->url("/expenses/{$unpaid->id}/void"), ['reason' => 'Дубликат'])->assertSessionHasNoErrors();
        $this->assertSame(ExpenseStatus::Void, $unpaid->fresh()->status);
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => FundTransaction::count())); // nothing was paid, nothing reversed

        $this->actingAs($cashier)->post($this->url("/expenses/{$paid->id}/void"), ['reason' => 'x'])->assertForbidden(); // giving money back is an admin action
        $this->actingAs($this->admin)->post($this->url("/expenses/{$paid->id}/void"), [])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin)->post($this->url("/expenses/{$paid->id}/void"), ['reason' => 'Сгрешен'])->assertSessionHasNoErrors();

        $this->assertSame(0, $this->balance($this->current));
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => FundTransaction::count())); // out + reversing in; history kept
        $this->actingAs($this->admin)->post($this->url("/expenses/{$paid->id}/void"), ['reason' => 'пак'])->assertSessionHasErrors('expense');
    }

    public function test_validation_and_tenant_isolation_of_references(): void
    {
        $other = $this->createTenant();
        [$foreignFund, $foreignCategory, $foreignSupplier] = $this->inTenant($other, function () {
            $b = Building::factory()->create();

            return [Fund::where('building_id', $b->id)->first(), ExpenseCategory::first(), Supplier::factory()->create()];
        });
        $otherBuilding = $this->inTenant($this->tenant, fn () => Building::factory()->create());
        $post = fn (array $o) => $this->actingAs($this->admin)->post($this->url('/expenses'), $this->payload($o));

        $post(['fund_id' => $foreignFund->id])->assertSessionHasErrors('fund_id');
        $post(['category_id' => $foreignCategory->id])->assertSessionHasErrors('category_id');
        $post(['supplier_id' => $foreignSupplier->id])->assertSessionHasErrors('supplier_id');
        $post(['building_id' => $otherBuilding->id])->assertSessionHasErrors('fund_id'); // fund of another building
        $post(['amount' => '0'])->assertSessionHasErrors('amount');
        $post(['amount' => '1.999'])->assertSessionHasErrors('amount');
        $post(['incurred_on' => now()->addDay()->toDateString()])->assertSessionHasErrors('incurred_on');
        $post(['incurred_on' => '2026-03-10', 'paid_on' => '2026-03-01'])->assertSessionHasErrors('paid_on');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Expense::count()));

        $foreign = $this->inTenant($other, function () use ($foreignFund, $foreignCategory) {
            return Expense::create([
                'building_id' => $foreignFund->building_id, 'fund_id' => $foreignFund->id, 'category_id' => $foreignCategory->id,
                'amount_minor' => 100, 'currency' => 'EUR', 'incurred_on' => '2026-01-01', 'status' => ExpenseStatus::Approved,
            ]);
        });
        $this->actingAs($this->admin)->get($this->url("/expenses/{$foreign->id}"))->assertNotFound();
        $this->actingAs($this->admin)->post($this->url("/expenses/{$foreign->id}/void"), ['reason' => 'x'])->assertNotFound();
    }

    public function test_an_invoice_uploaded_with_the_expense_becomes_a_document_attached_to_it(): void
    {
        $this->actingAs($this->admin)->post($this->url('/expenses'), $this->payload([
            'attachment' => UploadedFile::fake()->create('faktura.pdf', 200, 'application/pdf'),
        ]))->assertRedirect();
        $expense = $this->inTenant($this->tenant, fn () => Expense::firstOrFail());
        $document = $this->inTenant($this->tenant, fn () => Document::attachedTo('expense', $expense->id)->firstOrFail());

        $this->assertStringStartsWith("tenants/{$this->tenant->id}/documents/", $document->path);
        $this->assertSame('faktura.pdf', $document->name);
        $this->assertSame('invoice', $document->category->value);
        $this->assertSame('staff', $document->visibility->value);
        $this->assertSame($expense->building_id, $document->building_id);
        Storage::disk('local')->assertExists($document->path);

        $this->actingAs($this->admin)->get($this->url("/expenses/{$expense->id}"))->assertInertia(fn (Assert $p) => $p->has('documents', 1)->where('documents.0.name', 'faktura.pdf'));
        $this->actingAs($this->admin)->get($this->url("/documents/{$document->id}/download"))->assertOk()->assertDownload('faktura.pdf');

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/documents/{$document->id}/download")->assertNotFound();
        $this->actingAs($otherAdmin)->get("/app/t/{$other->slug}/expenses/{$expense->id}")->assertNotFound();

        $post = fn (UploadedFile $f) => $this->actingAs($this->admin)->post($this->url('/expenses'), $this->payload(['attachment' => $f]));
        $post(UploadedFile::fake()->create('virus.exe', 10, 'application/x-msdownload'))->assertSessionHasErrors('attachment');
        $post(UploadedFile::fake()->create('big.pdf', 6000, 'application/pdf'))->assertSessionHasErrors('attachment');
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Expense::count()), 'a rejected file creates no expense');

        // more files can be attached later from the documents form, and editing with a new file adds one
        $this->actingAs($this->admin)->put($this->url("/expenses/{$expense->id}"), $this->payload(['attachment' => UploadedFile::fake()->create('2.pdf', 10, 'application/pdf')]))->assertSessionHasNoErrors();
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => Document::attachedTo('expense', $expense->id)->count()));
    }

    public function test_a_full_storage_plan_rolls_the_expense_back(): void
    {
        TenantEntitlementOverride::create(['tenant_id' => $this->tenant->id, 'key' => Entitlement::STORAGE_MB, 'value' => 1]);

        $this->actingAs($this->admin)->post($this->url('/expenses'), $this->payload(['attachment' => UploadedFile::fake()->create('big.pdf', 2000, 'application/pdf')]))
            ->assertSessionHasErrors('file');

        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Expense::count()));
    }

    public function test_the_expense_page_offers_documents_to_those_who_may_see_the_library(): void
    {
        $expense = $this->create();
        $this->actingAs($this->admin)->get($this->url("/expenses/{$expense->id}"))->assertInertia(fn (Assert $p) => $p->where('can_documents.manage', true));
    }

    public function test_expense_list_filters_and_totals(): void
    {
        $this->create(['amount' => '100.00']);
        $this->create(['amount' => '50.00', 'category_id' => $this->inTenant($this->tenant, fn () => ExpenseCategory::where('name', 'Почистване')->value('id'))]);
        $voided = $this->create(['amount' => '999.00']);
        $this->actingAs($this->admin)->post($this->url("/expenses/{$voided->id}/void"), ['reason' => 'x']);

        $this->actingAs($this->admin)->get($this->url('/expenses'))->assertInertia(fn (Assert $p) => $p->has('expenses.data', 3)->where('total', '150.00'));
        $this->actingAs($this->admin)->get($this->url('/expenses?category='.$this->category->id))->assertInertia(fn (Assert $p) => $p->has('expenses.data', 2));
        $this->actingAs($this->admin)->get($this->url('/expenses?status=void'))->assertInertia(fn (Assert $p) => $p->has('expenses.data', 1));
    }

    public function test_suppliers_and_categories(): void
    {
        $suppliers = fn (array $rows, array $removed = []) => $this->actingAs($this->admin)->put($this->url('/suppliers'), ['suppliers' => $rows, 'removed' => ['suppliers' => $removed]]);
        $suppliers([['name' => 'Асансьори ЕООД', 'eik' => '123456789', 'email' => 'bad']])->assertSessionHasErrors('suppliers.0.email');
        $suppliers([['name' => 'Асансьори ЕООД', 'eik' => '123456789']])->assertRedirect();
        $supplier = $this->inTenant($this->tenant, fn () => Supplier::firstOrFail());

        $expense = $this->create(['supplier_id' => $supplier->id]);
        $suppliers([['id' => $supplier->id, 'name' => 'Асансьори и сервиз ЕООД', 'phone' => '0888 123 456']])->assertSessionHasNoErrors();
        // The expense form carries every supplier with the fields to edit in its window, and says whether the user may manage them.
        $this->actingAs($this->admin)->get($this->url('/expenses/create'))->assertInertia(fn (Assert $p) => $p->where('can.suppliers', true)->where('suppliers.0.name', 'Асансьори и сервиз ЕООД')->where('suppliers.0.phone', '0888 123 456'));
        $suppliers([], [$supplier->id])->assertRedirect();
        $this->assertSoftDeleted('suppliers', ['id' => $supplier->id]);
        $this->actingAs($this->admin)->get($this->url("/expenses/{$expense->id}"))->assertInertia(fn (Assert $p) => $p->where('expense.supplier', 'Асансьори и сервиз ЕООД'));

        $categories = fn (array $rows, array $removed = []) => $this->actingAs($this->admin)->put($this->url('/expense-categories'), ['categories' => $rows, 'removed' => ['categories' => $removed]]);
        $categories([['name' => 'ремонт']])->assertSessionHasErrors('categories.0.name'); // already exists (the list sent need not hold it)
        $categories([['name' => 'Дезинсекция']])->assertSessionHasNoErrors();
        $categories([], [$this->category->id])->assertSessionHasErrors('categories'); // in use
        $this->assertModelExists($this->category);

        // The expense form carries the categories with their use, for its "manage categories" window; unused ones can be deleted.
        $spare = $this->inTenant($this->tenant, fn () => ExpenseCategory::where('name', 'Дезинсекция')->firstOrFail());
        $this->actingAs($this->admin)->get($this->url('/expenses/create'))->assertInertia(fn (Assert $p) => $p
            ->where('categories', fn ($rows) => collect($rows)->firstWhere('id', $this->category->id)['used'] === 1 && collect($rows)->firstWhere('id', $spare->id)['used'] === 0));
        $categories([['id' => $spare->id, 'name' => 'Дезинфекция']])->assertSessionHasNoErrors();
        $this->assertSame('Дезинфекция', $spare->fresh()->name);
        $categories([], [$spare->id])->assertSessionHasNoErrors();
        $this->assertModelMissing($spare);
    }

    public function test_suppliers_and_categories_need_their_rights_and_stay_in_their_organization(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $theirs = $this->inTenant($other, fn () => Supplier::create(['name' => 'Чужд ЕООД']));
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);

        $this->actingAs($cashier)->put($this->url('/suppliers'), ['suppliers' => [['name' => 'X']]])->assertForbidden();
        $this->actingAs($this->admin)->put($this->url('/suppliers'), ['suppliers' => [['id' => $theirs->id, 'name' => 'Мой']]])->assertSessionHasErrors('suppliers.0.id');
        $this->actingAs($this->admin)->put($this->url('/suppliers'), ['suppliers' => [], 'removed' => ['suppliers' => [$theirs->id]]])->assertSessionHasErrors('removed.suppliers');
        $this->assertSame('Чужд ЕООД', $this->inTenant($other, fn () => Supplier::findOrFail($theirs->id)->name));
    }

    public function test_fund_ledger_shows_a_running_balance_and_opening_balance_can_be_set(): void
    {
        $this->actingAs($this->admin)->put($this->url("/funds/{$this->current->id}/opening"), ['opening' => '1000,00'])->assertSessionHasNoErrors();
        $this->create(['amount' => '100.00', 'paid_on' => '2026-03-02']);
        $this->create(['amount' => '50.00', 'paid_on' => '2026-03-05']);

        $this->actingAs($this->admin)->get($this->url("/funds/{$this->current->id}"))->assertInertia(fn (Assert $p) => $p
            ->where('fund.balance', '850.00')->where('fund.opening', '1000.00')
            ->has('rows', 2)
            ->where('rows.0.balance', '850.00')->where('rows.0.out', '50.00')   // newest first
            ->where('rows.1.balance', '900.00'));
    }

    public function test_transfers_between_funds(): void
    {
        $this->inTenant($this->tenant, fn () => $this->current->update(['opening_balance_minor' => 30000]));
        $url = $this->url("/funds/{$this->current->id}/transfer");
        $body = fn (array $o = []) => ['to_fund_id' => $this->repair->id, 'amount' => '120.00', 'occurred_on' => '2026-03-10', 'reason' => 'Решение на ОС', ...$o];

        $this->actingAs($this->admin)->post($url, $body())->assertSessionHasNoErrors();

        $this->assertSame(18000, $this->balance($this->current));
        $this->assertSame(12000, $this->balance($this->repair));
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => FundTransfer::count()));
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => FundTransaction::where('source_type', 'transfer')->count()));

        $this->actingAs($this->admin)->post($url, $body(['amount' => '500.00']))->assertSessionHasErrors('amount');             // not enough money
        $this->actingAs($this->admin)->post($url, $body(['to_fund_id' => $this->current->id]))->assertSessionHasErrors('to_fund_id'); // same fund
        $this->actingAs($this->admin)->post($url, $body(['reason' => '']))->assertSessionHasErrors('reason');

        $otherBuildingFund = $this->inTenant($this->tenant, fn () => Fund::where('building_id', Building::factory()->create()->id)->first());
        $this->actingAs($this->admin)->post($url, $body(['to_fund_id' => $otherBuildingFund->id]))->assertSessionHasErrors('to_fund_id');

        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $this->actingAs($cashier)->post($url, $body())->assertForbidden();
        $this->assertSame(18000, $this->balance($this->current));
    }

    public function test_organization_settings(): void
    {
        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Ново име', 'expense_approval_threshold' => '750,50'])->assertSessionHasNoErrors();
        $this->assertSame('Ново име', $this->tenant->fresh()->name);
        $this->assertSame(75050, $this->tenant->fresh()->settings['expense_approval_threshold_minor']);

        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Ново име', 'expense_approval_threshold' => ''])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('expense_approval_threshold_minor', $this->tenant->fresh()->settings);

        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => '', 'expense_approval_threshold' => 'abc'])->assertSessionHasErrors(['name', 'expense_approval_threshold']);

        $manager = $this->addMember($this->tenant, SystemRole::Manager);
        $this->actingAs($manager)->get($this->url('/settings'))->assertForbidden();
    }
}
