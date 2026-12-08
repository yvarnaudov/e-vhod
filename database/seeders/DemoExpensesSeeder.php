<?php

namespace Database\Seeders;

use App\Domain\Expenses\ExpenseService;
use App\Models\Building;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Fund;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/** Suppliers and three months of expenses for the demo tenant "vitosha". Idempotent; run after DemoPaymentsSeeder. */
class DemoExpensesSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoExpensesSeeder must not run in production.');
        }

        $tenant = Tenant::where('slug', 'vitosha')->first();
        if (! $tenant) {
            $this->command?->warn('Demo tenant "vitosha" not found; run DemoSeeder first.');

            return;
        }

        app(CurrentTenant::class)->run($tenant, function () use ($tenant) {
            if (Expense::exists()) {
                $this->command?->warn('Demo expenses already present, skipping.');

                return;
            }

            $service = app(ExpenseService::class);
            $cashier = User::where('email', 'cashier@example.com')->first();
            $admin = User::where('email', 'admin@example.com')->first();
            $board = User::where('email', 'board@example.com')->first();

            // Approval needed above 500.00.
            $tenant->update(['settings' => ['expense_approval_threshold_minor' => 50000]]);

            $supplier = fn (string $name, string $eik) => Supplier::create(['name' => $name, 'eik' => $eik, 'phone' => '02 9'.mt_rand(100, 999).' '.mt_rand(100, 999), 'email' => 'office@'.mb_strtolower(preg_replace('/\W/u', '', $eik)).'.example']);
            $lift = $supplier('Асансьори Сервиз ЕООД', '200100200');
            $power = $supplier('Електроснабдяване АД', '175400000');
            $clean = $supplier('Чисто и Лъскаво ЕТ', '130300300');
            $builder = $supplier('Строй Ремонт ООД', '204040404');

            $block = Building::where('name', 'Блок 12')->firstOrFail();
            $house = Building::where('name', 'Къща Опълченска 5')->firstOrFail();
            $fund = fn (Building $b, string $kind) => Fund::where('building_id', $b->id)->where('kind', $kind)->firstOrFail();
            $category = fn (string $name) => ExpenseCategory::where('name', $name)->firstOrFail()->id;

            // Opening balances carried over from the previous administrator.
            $fund($block, 'maintenance')->update(['opening_balance_minor' => Money::parse('350')]);
            $fund($block, 'repair')->update(['opening_balance_minor' => Money::parse('1200')]);

            $add = fn (Building $b, string $kind, string $cat, ?Supplier $s, string $amount, CarbonImmutable $on, ?string $desc = null, bool $paid = true) => $service->create([
                'building_id' => $b->id, 'fund_id' => $fund($b, $kind)->id, 'category_id' => $category($cat), 'supplier_id' => $s?->id,
                'amount_minor' => Money::parse($amount), 'incurred_on' => $on, 'description' => $desc, 'document_number' => 'ФВ-'.mt_rand(1000, 9999),
            ], $cashier, $paid ? $on->addDays(2)->min(CarbonImmutable::now())->toDateString() : null);

            mt_srand(7);
            foreach ([2, 1, 0] as $ago) {
                $m = CarbonImmutable::now()->subMonths($ago)->startOfMonth();
                if ($m->isFuture()) {
                    continue;
                }
                $on = fn (int $day) => $m->day($day)->min(CarbonImmutable::now()->subDay());

                $add($block, 'maintenance', 'Асансьор — поддръжка', $lift, '120.00', $on(5), 'Месечно обслужване на асансьори');
                $add($block, 'maintenance', 'Ток за общи части', $power, (string) (70 + mt_rand(0, 4000) / 100), $on(12), 'Ток общи части');
                $add($block, 'maintenance', 'Почистване', $clean, '150.00', $on(15), 'Почистване на входове');
                $add($house, 'maintenance', 'Ток за общи части', $power, (string) (15 + mt_rand(0, 1000) / 100), $on(12));
            }

            // A repair paid from the repair fund (above the threshold -> waits for approval), and a smaller one that is already paid.
            $add($block, 'repair', 'Ремонт', $builder, '1500.00', CarbonImmutable::now()->subDays(20), 'Саниране на покрив — авансово плащане', paid: false);
            $add($block, 'repair', 'Ремонт', $builder, '180.00', CarbonImmutable::now()->subDays(9), 'Ремонт на входна врата, вх. Б');

            // The board approves the big one; it is then paid.
            $big = Expense::where('amount_minor', Money::parse('1500'))->firstOrFail();
            $service->approve($big, $board);
            $service->pay($big, CarbonImmutable::now()->subDays(6));

            // One more large expense is left waiting for approval, and one was entered by mistake and cancelled.
            $add($block, 'maintenance', 'Застраховка', null, '780.00', CarbonImmutable::now()->subDays(3), 'Годишна застраховка на сградата', paid: false);
            $wrong = $add($block, 'maintenance', 'Други', null, '35.00', CarbonImmutable::now()->subDays(4), 'Въведен по грешка');
            $service->void($wrong, 'Дублиран разход');

            // The assembly decided to move some money to the repair fund.
            $service->transfer($fund($block, 'maintenance'), $fund($block, 'repair'), Money::parse('200'), CarbonImmutable::now()->subDays(5), 'Решение на ОС от м. '.CarbonImmutable::now()->subMonth()->format('m.Y'), $admin);
        });

        $this->command?->info('Demo expenses created.');
    }
}
