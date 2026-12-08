<?php

namespace Tests\Feature\Tenancy;

use App\Domain\Banking\BankMatcher;
use App\Enums\BankTransactionStatus;
use App\Enums\ChargeStatus;
use App\Enums\ExpenseStatus;
use App\Enums\SystemRole;
use App\Models\BankAccount;
use App\Models\BankImportBatch;
use App\Models\BankTransaction;
use App\Models\Building;
use App\Models\Charge;
use App\Models\Entrance;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Fund;
use App\Models\Ownership;
use App\Models\Payment;
use App\Models\Person;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\UnitType;
use App\Models\User;
use App\Support\Iban;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesTenants;
use Tests\TestCase;

class BankTest extends TestCase
{
    use CreatesTenants, RefreshDatabase;

    private Tenant $tenant;

    private User $admin;

    private Building $building;

    private BankAccount $account;

    private Unit $ap12A;

    private Unit $ap12B;

    private Unit $garage3;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = $this->createTenant($this->admin = User::factory()->create());
        $this->inTenant($this->tenant, function () {
            $this->building = Building::factory()->create();
            $this->account = BankAccount::factory()->create(['building_id' => $this->building->id]);

            $a = Entrance::factory()->create(['building_id' => $this->building->id, 'name' => 'А']);
            $b = Entrance::factory()->create(['building_id' => $this->building->id, 'name' => 'Б']);
            $apartment = UnitType::where('code', 'apartment')->value('id');
            $garage = UnitType::where('code', 'garage')->value('id');

            $this->ap12A = Unit::factory()->create(['building_id' => $this->building->id, 'entrance_id' => $a->id, 'unit_type_id' => $apartment, 'number' => '12']);
            $this->ap12B = Unit::factory()->create(['building_id' => $this->building->id, 'entrance_id' => $b->id, 'unit_type_id' => $apartment, 'number' => '12']);
            $this->garage3 = Unit::factory()->create(['building_id' => $this->building->id, 'unit_type_id' => $garage, 'number' => '3']);

            $owner = Person::factory()->create(['name' => 'Иван Петров']);
            Ownership::create(['unit_id' => $this->ap12A->id, 'person_id' => $owner->id, 'share_numerator' => 1, 'share_denominator' => 1]);
        });
    }

    private function url(string $path = ''): string
    {
        return "/app/t/{$this->tenant->slug}{$path}";
    }

    private function csv(array $rows): string
    {
        $out = "date;amount;currency;counterparty;counterparty_iban;reference;external_id\n";
        foreach ($rows as $r) {
            $out .= implode(';', $r)."\n";
        }

        return $out;
    }

    private function import(string $content, ?BankAccount $account = null, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->admin)->post($this->url('/bank/import'), [
            'bank_account_id' => ($account ?? $this->account)->id,
            'file' => UploadedFile::fake()->createWithContent('statement.csv', $content),
        ]);
    }

    private function tx(string $reference, int $amount = 2500, array $extra = []): BankTransaction
    {
        return $this->inTenant($this->tenant, fn () => BankTransaction::create($extra + [
            'bank_account_id' => $this->account->id, 'booked_on' => '2026-03-05', 'amount_minor' => $amount, 'currency' => 'EUR',
            'reference' => $reference, 'fingerprint' => hash('sha256', $reference.microtime().random_int(0, PHP_INT_MAX)), 'status' => 'unmatched',
        ]));
    }

    private function charge(Unit $unit, int $minor, string $period = '2026-03'): Charge
    {
        return $this->inTenant($this->tenant, fn () => Charge::create([
            'building_id' => $this->building->id, 'unit_id' => $unit->id, 'period' => $period, 'description' => "Такса $period",
            'amount_minor' => $minor, 'currency' => 'EUR', 'due_date' => "$period-10", 'status' => ChargeStatus::Open, 'generated_at' => now(),
        ]));
    }

    private function suggest(BankTransaction $tx)
    {
        return $this->inTenant($this->tenant, fn () => (new BankMatcher($this->account))->suggest($tx->fresh()));
    }

    // ---- accounts ---------------------------------------------------------------------------------------------

    public function test_account_crud_validates_the_iban_and_keeps_one_default_per_building(): void
    {
        $body = fn (array $o = []) => ['building_id' => $this->building->id, 'bank_name' => 'Тест Банк', 'iban' => 'BG80 BNBG 9661 1020 3456 78', 'account_holder' => 'ЕС Блок', 'parser_key' => 'generic_csv', 'is_default' => true, ...$o];

        $this->actingAs($this->admin)->post($this->url('/bank-accounts'), $body(['iban' => 'BG80BNBG96611020345679']))->assertSessionHasErrors('iban');
        $this->actingAs($this->admin)->post($this->url('/bank-accounts'), $body(['parser_key' => 'nope']))->assertSessionHasErrors('parser_key');
        $this->actingAs($this->admin)->post($this->url('/bank-accounts'), $body())->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url('/bank-accounts'), $body())->assertSessionHasErrors('iban'); // duplicate

        $new = $this->inTenant($this->tenant, fn () => BankAccount::where('iban', 'BG80BNBG96611020345678')->firstOrFail());
        $this->assertSame('EUR', $new->currency);
        $this->assertTrue($new->is_default);
        $this->assertFalse($this->account->fresh()->is_default); // only one default per building
    }

    public function test_account_cannot_use_another_tenants_building_and_deletion_rules(): void
    {
        $other = $this->createTenant();
        $foreign = $this->inTenant($other, fn () => Building::factory()->create());

        $this->actingAs($this->admin)->post($this->url('/bank-accounts'), [
            'building_id' => $foreign->id, 'bank_name' => 'X', 'iban' => Iban::make('BG', 'TEST915500'.'99999999'), 'account_holder' => 'Y', 'parser_key' => 'generic_csv',
        ])->assertSessionHasErrors('building_id');

        $this->tx('x');
        $this->actingAs($this->admin)->delete($this->url("/bank-accounts/{$this->account->id}"))->assertSessionHas('error');
        $this->assertModelExists($this->account);

        $empty = $this->inTenant($this->tenant, fn () => BankAccount::factory()->create(['building_id' => $this->building->id, 'is_default' => false]));
        $this->actingAs($this->admin)->delete($this->url("/bank-accounts/{$empty->id}"))->assertRedirect();
        $this->assertModelMissing($empty);
    }

    public function test_permissions(): void
    {
        $cashier = $this->addMember($this->tenant, SystemRole::Cashier);
        $board = $this->addMember($this->tenant, SystemRole::Board);

        $this->actingAs($cashier)->get($this->url('/bank-accounts'))->assertOk();
        $this->actingAs($cashier)->get($this->url('/bank-accounts/create'))->assertForbidden();   // managing accounts needs fees.manage
        $this->actingAs($cashier)->get($this->url('/bank/import'))->assertOk();                   // importing needs payments.record
        $this->actingAs($board)->get($this->url('/bank/import'))->assertForbidden();
        $this->actingAs($board)->get($this->url("/bank-accounts/{$this->account->id}/transactions"))->assertOk(); // view only
    }

    public function test_auto_confirm_can_be_switched_on_in_the_settings(): void
    {
        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Орг', 'bank_auto_confirm_high' => true])->assertSessionHasNoErrors();
        $this->assertTrue($this->tenant->fresh()->settings['bank_auto_confirm_high']);

        $this->actingAs($this->admin)->put($this->url('/settings'), ['name' => 'Орг'])->assertSessionHasNoErrors();
        $this->assertFalse($this->tenant->fresh()->settings['bank_auto_confirm_high']);
    }

    // ---- import -----------------------------------------------------------------------------------------------

    public function test_import_stores_rows_and_skips_duplicates_on_reimport(): void
    {
        $file = $this->csv([
            ['05.03.2026', '25,00', 'EUR', 'Иван Петров', '', 'Ап. 12 вх. А', 'TX-1'],
            ['06.03.2026', '-180,00', 'EUR', 'Асансьори', '', 'Поддръжка', 'TX-2'],
            ['bad', '1', 'EUR', '', '', 'x', 'TX-3'],
        ]);

        $this->import($file)->assertRedirect($this->url("/bank-accounts/{$this->account->id}/transactions"))->assertSessionHas('success')->assertSessionHas('warning');
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => BankTransaction::count()));

        $this->import($file)->assertSessionHas('success');
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => BankTransaction::count()));

        $batch = $this->inTenant($this->tenant, fn () => BankImportBatch::latest('created_at')->latest('id')->first());
        $this->assertSame(0, $batch->rows_new);
        $this->assertSame(2, $batch->rows_duplicate);
        $this->assertSame(1, $batch->rows_error);
    }

    public function test_identical_rows_in_one_file_are_both_kept_but_not_reimported(): void
    {
        $row = ['05.03.2026', '10,00', 'EUR', 'Мария', '', 'Ап. 3 вноска', ''];
        $file = $this->csv([$row, $row]);

        $this->import($file);
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => BankTransaction::count()));

        $this->import($file);
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => BankTransaction::count()));
    }

    public function test_the_same_row_can_exist_in_two_accounts(): void
    {
        $second = $this->inTenant($this->tenant, fn () => BankAccount::factory()->create(['building_id' => $this->building->id, 'is_default' => false]));
        $file = $this->csv([['05.03.2026', '25,00', 'EUR', 'Иван', '', 'Ап. 12', 'TX-1']]);

        $this->import($file, $this->account);
        $this->import($file, $second);

        $this->assertSame(2, $this->inTenant($this->tenant, fn () => BankTransaction::count()));
    }

    public function test_import_rejects_bad_files_and_foreign_accounts(): void
    {
        $this->import("date;amount\n05.03.2026;5\n")->assertSessionHasErrors('file');
        $this->import('')->assertSessionHasErrors('file');

        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $foreign = $this->inTenant($other, fn () => BankAccount::factory()->create(['building_id' => Building::factory()->create()->id]));
        $this->import($this->csv([['05.03.2026', '5', 'EUR', '', '', 'x', '']]), $foreign)->assertSessionHasErrors('bank_account_id');

        $this->actingAs($this->admin)->post($this->url('/bank/import'), ['bank_account_id' => $this->account->id, 'file' => UploadedFile::fake()->create('x.exe', 5)])
            ->assertSessionHasErrors('file');
    }

    public function test_the_documented_example_file_imports(): void
    {
        $this->actingAs($this->admin)->get($this->url('/bank/import/template'))->assertOk()->assertDownload('bank-statement-example.csv');

        $this->import((string) file_get_contents(database_path('samples/bank-statement-example.csv')))->assertSessionHas('success')->assertSessionMissing('warning');
        $this->assertSame(3, $this->inTenant($this->tenant, fn () => BankTransaction::count()));
        $this->assertSame(123450 - 18000 + 2500, $this->inTenant($this->tenant, fn () => $this->account->fresh()->balanceMinor()));
    }

    // ---- matching ---------------------------------------------------------------------------------------------

    public function test_reference_names_the_unit_with_entrance_and_type_markers(): void
    {
        $s = $this->suggest($this->tx('Ап. 12 вх. А такса март'));
        $this->assertSame($this->ap12A->id, $s->unitId);
        $this->assertSame('high', $s->confidence);

        $this->assertSame($this->ap12B->id, $this->suggest($this->tx('апартамент 12 вх.Б'))->unitId);
        $this->assertSame($this->garage3->id, $this->suggest($this->tx('гараж 3 месечна такса'))->unitId);
        $this->assertSame($this->garage3->id, $this->suggest($this->tx('ГАР.3'))->unitId);

        // "ап. 12" without an entrance is ambiguous; "ап. 3" is a garage number, not an apartment.
        $this->assertNull($this->suggest($this->tx('ап. 12 такса')));
        $this->assertNull($this->suggest($this->tx('ап. 3 такса')));
        $this->assertNull($this->suggest($this->tx('дарение')));
        $this->assertNull($this->suggest($this->tx('ап. 12', -2500)), 'outgoing transfers get no unit suggestion');
    }

    public function test_name_and_iban_history_suggestions_and_conflicts(): void
    {
        // Only the name matches: Latin spelling of an owner -> low.
        $byName = $this->suggest($this->tx('вноска', extra: ['counterparty_name' => 'IVAN PETROV']));
        $this->assertSame($this->ap12A->id, $byName->unitId);
        $this->assertSame('low', $byName->confidence);

        // Reference and name agree -> high with both reasons.
        $both = $this->suggest($this->tx('Ап. 12 вх. А', extra: ['counterparty_name' => 'Иван Петров']));
        $this->assertSame('high', $both->confidence);
        $this->assertContains('name', $both->reasons);

        // Reference says apartment 12 in B, but the payer is the owner of 12 in A -> medium, flagged.
        $conflict = $this->suggest($this->tx('Ап. 12 вх. Б', extra: ['counterparty_name' => 'Иван Петров']));
        $this->assertSame($this->ap12B->id, $conflict->unitId);
        $this->assertSame('medium', $conflict->confidence);
        $this->assertContains('conflict', $conflict->reasons);

        // IBAN seen on an earlier confirmed payment -> medium.
        $first = $this->tx('Ап. 12 вх. Б', extra: ['counterparty_iban' => 'BG80BNBG96611020345678']);
        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$first->id}/match"), ['unit_id' => $this->ap12B->id])->assertSessionHasNoErrors();
        $again = $this->suggest($this->tx('вноска без обект', extra: ['counterparty_iban' => 'BG80BNBG96611020345678']));
        $this->assertSame($this->ap12B->id, $again->unitId);
        $this->assertSame('medium', $again->confidence);
    }

    // ---- confirming -------------------------------------------------------------------------------------------

    public function test_confirming_an_incoming_transfer_creates_an_allocated_payment(): void
    {
        $charge = $this->charge($this->ap12A, 2000);
        $tx = $this->tx('Ап. 12 вх. А', 2500, ['counterparty_name' => 'Иван Петров']);

        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$tx->id}/match"), ['unit_id' => $this->ap12A->id])->assertSessionHasNoErrors()->assertSessionHas('success');

        $payment = $this->inTenant($this->tenant, fn () => Payment::firstOrFail());
        $this->assertSame(2500, $payment->amount_minor);
        $this->assertSame('bank_transfer', $payment->method->value);
        $this->assertSame($tx->id, $payment->bank_transaction_id);
        $this->assertSame($this->account->id, $payment->bank_account_id);
        $this->assertSame('2026-03-05', $payment->received_on->toDateString());
        $this->assertSame(500, $payment->unallocated_minor);            // 5.00 advance
        $this->assertSame(ChargeStatus::Paid, $charge->fresh()->status);

        $tx->refresh();
        $this->assertSame(BankTransactionStatus::Matched, $tx->status);
        $this->assertSame($payment->id, $tx->matched_payment_id);

        // Cannot be processed twice.
        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$tx->id}/match"), ['unit_id' => $this->ap12A->id])->assertSessionHasErrors('transaction');
        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Payment::count()));
    }

    public function test_confirm_validation(): void
    {
        $tx = $this->tx('x');
        $other = $this->createTenant();
        $foreignUnit = $this->inTenant($other, fn () => Unit::factory()->create(['building_id' => Building::factory()->create()->id, 'unit_type_id' => UnitType::first()->id]));
        $otherBuildingUnit = $this->inTenant($this->tenant, fn () => Unit::factory()->create(['building_id' => Building::factory()->create()->id]));

        $post = fn ($unit, ?BankTransaction $t = null) => $this->actingAs($this->admin)->post($this->url('/bank-transactions/'.($t ?? $tx)->id.'/match'), ['unit_id' => $unit]);

        $post($foreignUnit->id)->assertSessionHasErrors('unit_id');
        $post($otherBuildingUnit->id)->assertSessionHasErrors('unit_id'); // belongs to another building than the account
        $post($this->ap12A->id, $this->tx('out', -500))->assertSessionHasErrors('transaction');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Payment::count()));
    }

    public function test_voiding_the_payment_returns_the_transaction_to_review(): void
    {
        $this->charge($this->ap12A, 2000);
        $tx = $this->tx('Ап. 12 вх. А', 2000);
        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$tx->id}/match"), ['unit_id' => $this->ap12A->id]);
        $payment = $this->inTenant($this->tenant, fn () => Payment::firstOrFail());

        $this->actingAs($this->admin)->post($this->url("/payments/{$payment->id}/void"), ['reason' => 'Грешен обект'])->assertSessionHas('success');

        $tx->refresh();
        $this->assertSame(BankTransactionStatus::Unmatched, $tx->status);
        $this->assertNull($tx->matched_payment_id);

        // It can now be matched to the right unit.
        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$tx->id}/match"), ['unit_id' => $this->ap12B->id])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => Payment::count()));
    }

    public function test_auto_confirm_applies_only_to_high_confidence_matches_and_only_when_enabled(): void
    {
        $file = $this->csv([
            ['05.03.2026', '25,00', 'EUR', 'Някой', '', 'Ап. 12 вх. А такса', 'A1'],   // high
            ['05.03.2026', '30,00', 'EUR', 'IVAN PETROV', '', 'вноска', 'A2'],          // low (name only)
            ['05.03.2026', '15,00', 'EUR', 'Неизвестен', '', 'дарение', 'A3'],          // nothing
        ]);

        $this->import($file);
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => Payment::count()), 'off by default');

        $this->tenant->update(['settings' => ['bank_auto_confirm_high' => true]]);
        $this->inTenant($this->tenant, fn () => BankTransaction::query()->delete());
        $this->import($file)->assertSessionHas('success');

        $this->assertSame(1, $this->inTenant($this->tenant, fn () => Payment::count()));
        $this->assertSame(['matched', 'unmatched', 'unmatched'], $this->inTenant($this->tenant, fn () => BankTransaction::orderBy('external_id')->pluck('status')->map->value->all()));
    }

    // ---- outgoing ---------------------------------------------------------------------------------------------

    private function expense(int $minor, ExpenseStatus $status = ExpenseStatus::Approved): Expense
    {
        return $this->inTenant($this->tenant, fn () => Expense::create([
            'building_id' => $this->building->id, 'fund_id' => Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->value('id'),
            'category_id' => ExpenseCategory::first()->id, 'amount_minor' => $minor, 'currency' => 'EUR', 'incurred_on' => '2026-03-01', 'status' => $status,
            'paid_on' => $status === ExpenseStatus::Paid ? '2026-03-02' : null,
        ]));
    }

    public function test_outgoing_transfer_pays_an_approved_expense_or_links_a_paid_one(): void
    {
        $approved = $this->expense(18000);
        $paid = $this->expense(5000, ExpenseStatus::Paid);
        $out = $this->tx('Поддръжка', -18000);
        $outPaid = $this->tx('Друго', -5000);

        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$out->id}/link-expense"), ['expense_id' => $approved->id])->assertSessionHasNoErrors();
        $this->assertSame(ExpenseStatus::Paid, $approved->fresh()->status);
        $this->assertSame('2026-03-05', $approved->fresh()->paid_on->toDateString());

        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$outPaid->id}/link-expense"), ['expense_id' => $paid->id])->assertSessionHasNoErrors();
        $this->assertSame(BankTransactionStatus::Matched, $outPaid->fresh()->status);

        // A linked expense cannot be linked to a second transaction; amounts must match.
        $second = $this->tx('Друго', -5000);
        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$second->id}/link-expense"), ['expense_id' => $paid->id])->assertSessionHasErrors('expense_id');
        $mismatch = $this->tx('Друго', -999);
        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$mismatch->id}/link-expense"), ['expense_id' => $paid->id])->assertSessionHasErrors('expense_id');

        // Voiding the expense sends its bank transaction back to review.
        $this->actingAs($this->admin)->post($this->url("/expenses/{$approved->id}/void"), ['reason' => 'x']);
        $this->assertSame(BankTransactionStatus::Unmatched, $out->fresh()->status);
    }

    public function test_creating_an_expense_from_an_outgoing_transfer(): void
    {
        $out = $this->tx('Хонорар домоуправител', -12000);
        $fund = $this->inTenant($this->tenant, fn () => Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->first());
        $body = ['fund_id' => $fund->id, 'category_id' => $this->inTenant($this->tenant, fn () => ExpenseCategory::first()->id)];

        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$out->id}/create-expense"), $body)->assertSessionHasNoErrors();

        $expense = $this->inTenant($this->tenant, fn () => Expense::firstOrFail());
        $this->assertSame(12000, $expense->amount_minor);
        $this->assertSame(ExpenseStatus::Paid, $expense->status);
        $this->assertSame('2026-03-05', $expense->paid_on->toDateString());
        $this->assertSame('Хонорар домоуправител', $expense->description);
        $this->assertSame($expense->id, $out->fresh()->matched_expense_id);

        // Over the approval threshold the expense must go through the normal approval flow.
        $this->tenant->update(['settings' => ['expense_approval_threshold_minor' => 5000]]);
        $big = $this->tx('Голям разход', -90000);
        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$big->id}/create-expense"), $body)->assertSessionHasErrors('transaction');

        // Incoming transfers cannot become expenses.
        $in = $this->tx('вноска', 100);
        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$in->id}/create-expense"), $body)->assertSessionHasErrors('transaction');
    }

    public function test_ignore_and_restore(): void
    {
        $tx = $this->tx('такса банка', -100);

        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$tx->id}/ignore"))->assertSessionHas('success');
        $this->assertSame(BankTransactionStatus::Ignored, $tx->fresh()->status);

        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$tx->id}/restore"))->assertRedirect();
        $this->assertSame(BankTransactionStatus::Unmatched, $tx->fresh()->status);
    }

    // ---- listing and reconciliation ---------------------------------------------------------------------------

    public function test_transaction_list_carries_suggestions_and_filters(): void
    {
        $this->tx('Ап. 12 вх. А');
        $this->tx('нещо', 100, ['status' => 'ignored']);

        $this->actingAs($this->admin)->get($this->url("/bank-accounts/{$this->account->id}/transactions"))->assertInertia(fn (Assert $p) => $p
            ->has('transactions.data', 1)
            ->where('transactions.data.0.suggestion.confidence', 'high')
            ->where('transactions.data.0.suggestion.unit_id', $this->ap12A->id));

        $this->actingAs($this->admin)->get($this->url("/bank-accounts/{$this->account->id}/transactions?status=all"))->assertInertia(fn (Assert $p) => $p->has('transactions.data', 2));
        $this->actingAs($this->admin)->get($this->url("/bank-accounts/{$this->account->id}/transactions?status=ignored&q=нещо"))->assertInertia(fn (Assert $p) => $p->has('transactions.data', 1));
    }

    public function test_foreign_accounts_and_transactions_are_invisible(): void
    {
        $other = $this->createTenant($otherAdmin = User::factory()->create());
        $foreign = $this->inTenant($other, function () {
            $account = BankAccount::factory()->create(['building_id' => Building::factory()->create()->id]);

            return [$account, BankTransaction::create([
                'bank_account_id' => $account->id, 'booked_on' => '2026-03-05', 'amount_minor' => 100, 'currency' => 'EUR', 'fingerprint' => 'f', 'status' => 'unmatched',
            ])];
        });

        $this->actingAs($this->admin)->get($this->url("/bank-accounts/{$foreign[0]->id}/transactions"))->assertNotFound();
        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$foreign[1]->id}/ignore"))->assertNotFound();
        $this->actingAs($this->admin)->delete($this->url("/bank-accounts/{$foreign[0]->id}"))->assertNotFound();
    }

    public function test_reconciliation_explains_the_difference_between_bank_and_books(): void
    {
        $this->inTenant($this->tenant, fn () => $this->account->update(['opening_balance_minor' => 10000]));
        $this->inTenant($this->tenant, fn () => Fund::where('building_id', $this->building->id)->where('kind', 'maintenance')->update(['opening_balance_minor' => 10000]));
        $this->charge($this->ap12A, 2000);

        $paid = $this->tx('Ап. 12 вх. А', 2000);
        $this->actingAs($this->admin)->post($this->url("/bank-transactions/{$paid->id}/match"), ['unit_id' => $this->ap12A->id]);
        $this->tx('необяснен превод', 700);   // money in the bank that is not booked yet
        $this->tx('такса банка', -50);

        $this->actingAs($this->admin)->get($this->url('/bank-accounts'))->assertInertia(fn (Assert $p) => $p
            ->where('reconciliation.0.bank', '126.50')       // 100 opening + 20 + 7 - 0.50
            ->where('reconciliation.0.funds', '120.00')      // 100 opening + 20 paid charge
            ->where('reconciliation.0.unmatched_in', '7.00')
            ->where('reconciliation.0.unmatched_out', '-0.50')
            ->where('reconciliation.0.difference', '0.00')
            ->where('reconciliation.0.balanced', true));
    }

    /** @return array<string, array{string, string, string}> name => [parser key, sample file, upload name] */
    public static function formats(): array
    {
        return ['mt940' => ['mt940', 'bank-statement-example.mt940', 'statement.sta'], 'camt053' => ['camt053', 'bank-statement-example.camt053.xml', 'statement.xml']];
    }

    #[DataProvider('formats')]
    public function test_mt940_and_camt053_statements_import_dedupe_and_match(string $parser, string $sample, string $upload): void
    {
        $this->inTenant($this->tenant, fn () => $this->account->update(['parser_key' => $parser]));
        $content = (string) file_get_contents(database_path("samples/{$sample}"));
        $post = fn () => $this->actingAs($this->admin)->post($this->url('/bank/import'), [
            'bank_account_id' => $this->account->id, 'file' => UploadedFile::fake()->createWithContent($upload, $content),
        ]);

        $post()->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => BankTransaction::count()));
        $incoming = $this->inTenant($this->tenant, fn () => BankTransaction::where('amount_minor', 2500)->firstOrFail());
        $this->assertSame('TX-100231', $incoming->external_id);
        $this->assertSame('Иван Петров', $incoming->counterparty_name);

        $post()->assertSessionHasNoErrors();                                   // the same statement again adds nothing
        $this->assertSame(2, $this->inTenant($this->tenant, fn () => BankTransaction::count()));

        // the reference "Ап. 12 вх. А такса 2026-03" is recognised exactly like a CSV row
        $suggestion = $this->suggest($incoming);
        $this->assertSame($this->ap12A->id, $suggestion?->unitId);
    }

    public function test_a_file_of_the_wrong_format_is_reported_not_imported(): void
    {
        $this->inTenant($this->tenant, fn () => $this->account->update(['parser_key' => 'mt940']));

        $this->actingAs($this->admin)->post($this->url('/bank/import'), [
            'bank_account_id' => $this->account->id, 'file' => UploadedFile::fake()->createWithContent('statement.csv', $this->csv([['05.03.2026', '25,00', 'EUR', 'x', '', 'y', 'T1']])),
        ])->assertSessionHasErrors('file');
        $this->assertSame(0, $this->inTenant($this->tenant, fn () => BankTransaction::count()));
    }
}
