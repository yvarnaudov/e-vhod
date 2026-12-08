<?php

namespace Database\Seeders;

use App\Domain\Banking\ImportOutcome;
use App\Domain\Banking\StatementImporter;
use App\Enums\ChargeStatus;
use App\Models\BankAccount;
use App\Models\Building;
use App\Models\Charge;
use App\Models\Expense;
use App\Models\Fund;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Support\Iban;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Bank accounts for the demo tenant "vitosha" and one imported statement with a realistic mix of transfers:
 * clear references (high confidence), name-only payers, unknown payers, outgoing transfers and a bank fee.
 * The opening balances make the books and the bank agree, so the reconciliation view is balanced until you
 * confirm or ignore transfers. Idempotent; run after DemoExpensesSeeder.
 */
class DemoBankSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoBankSeeder must not run in production.');
        }

        $tenant = Tenant::where('slug', 'vitosha')->first();
        if (! $tenant) {
            $this->command?->warn('Demo tenant "vitosha" not found; run DemoSeeder first.');

            return;
        }

        app(CurrentTenant::class)->run($tenant, function () {
            if (BankAccount::exists()) {
                $this->command?->warn('Demo bank accounts already present, skipping.');

                return;
            }

            $accounts = [];
            foreach ([['Блок 12', 'Банка ДСК', 'DSKB9174', 'ЕС Блок 12, ж.к. Лозенец'], ['Къща Опълченска 5', 'УниКредит Булбанк', 'UNCR7000', 'ЕС ул. Опълченска 5']] as $i => [$name, $bank, $code, $holder]) {
                $building = Building::where('name', $name)->firstOrFail();
                // Books and bank agree at the start: bank money = what the funds hold + advances held for owners.
                $books = Fund::where('building_id', $building->id)->get()->sum(fn (Fund $f) => $f->balanceMinor())
                    + (int) Payment::where('building_id', $building->id)->whereNull('voided_at')->sum('unallocated_minor');

                $accounts[$name] = BankAccount::create([
                    'building_id' => $building->id, 'bank_name' => $bank, 'iban' => Iban::make('BG', $code.'10'.str_pad((string) (1000000 + $i * 111111), 8, '0', STR_PAD_LEFT)),
                    'account_holder' => $holder, 'currency' => 'EUR', 'is_default' => true, 'opening_balance_minor' => (int) $books,
                    'opening_balance_on' => CarbonImmutable::now()->subMonths(3)->startOfMonth(),
                ]);
            }

            $outcome = $this->importStatement($accounts['Блок 12']);
            $this->command?->info("Statement: {$outcome->new} new rows, {$outcome->duplicates} duplicates, ".count($outcome->parsed->errors).' errors'.($outcome->parsed->fileError ? ' — '.$outcome->parsed->fileError : '').'.');
            foreach ($outcome->parsed->errors as $error) {
                $this->command?->warn("  line {$error['line']}: {$error['message']}");
            }
        });

        $this->command?->info('Demo bank accounts and statement created.');
    }

    private function importStatement(BankAccount $account): ImportOutcome
    {
        $day = fn (int $ago) => CarbonImmutable::now()->subDays($ago)->format('d.m.Y');
        $cash = fn (int $minor) => number_format($minor / 100, 2, ',', '');

        // Units of the building that still owe money and have a named owner.
        $debtors = Unit::where('building_id', $account->building_id)->with(['entrance:id,name', 'type:id,name', 'ownerships.person:id,name'])->get()
            ->filter(fn (Unit $u) => $u->ownerships->isNotEmpty() && $u->type?->name === 'Апартамент'
                && Charge::where('unit_id', $u->id)->whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial])->exists())
            ->values();

        $rows = [];
        $n = 0;
        $owed = fn (Unit $u) => (int) Charge::where('unit_id', $u->id)->whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial])->get()->sum(fn (Charge $c) => $c->outstandingMinor());

        foreach ($debtors->take(8) as $i => $unit) {
            $owner = $unit->ownerships->first()->person->name;
            $entrance = $unit->entrance ? " вх. {$unit->entrance->name}" : '';
            $amount = $owed($unit);
            [$counterparty, $reference, $minor] = match (true) {
                $i < 4 => [$owner, "Ап. {$unit->number}{$entrance} такса", $amount],                                   // reference + name: high
                $i === 4 => [$owner, 'Месечна вноска', $amount],                                                         // name only: low
                $i === 5 => ['Фирма Наемател ЕООД', "Ап. {$unit->number}{$entrance} наем и такса", max(500, intdiv($amount, 2))], // reference only: high, part payment
                $i === 6 => [$owner, "Ап. {$unit->number}{$entrance}", $amount + 2000],                                  // overpayment -> advance
                default => ['Непознат платец', 'вноска за сграда', 1500],                                                // unknown
            };
            $rows[] = [$day(10 - $i), $cash($minor), 'EUR', $counterparty, '', $reference, 'DEMO-'.++$n];
        }

        // Outgoing transfers that match the paid expenses of the same amount, and a bank fee.
        foreach (Expense::where('building_id', $account->building_id)->where('status', 'paid')->orderBy('incurred_on')->limit(3)->get() as $expense) {
            $rows[] = [$day(4), '-'.$cash($expense->amount_minor), 'EUR', 'Доставчик', '', 'Плащане по фактура '.$expense->document_number, 'DEMO-'.++$n];
        }
        $rows[] = [$day(1), '-1,20', 'EUR', 'Банка ДСК', '', 'Такса за обслужване на сметка', 'DEMO-'.++$n];

        $csv = "date;amount;currency;counterparty;counterparty_iban;reference;external_id\n".implode("\n", array_map(fn ($r) => implode(';', $r), $rows))."\n";

        return app(StatementImporter::class)->import($account, $csv, 'demo-statement.csv', User::where('email', 'cashier@example.com')->first());
    }
}
