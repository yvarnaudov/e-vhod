<?php

namespace Database\Seeders;

use App\Domain\Payments\PaymentService;
use App\Enums\ChargeStatus;
use App\Enums\PaymentMethod;
use App\Models\Charge;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;

/**
 * Plausible payments for the demo tenant "vitosha": most units pay on time, some partially, some not at all,
 * a few pay in advance, one payment is voided. Run after DemoFinanceSeeder; idempotent.
 */
class DemoPaymentsSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('DemoPaymentsSeeder must not run in production.');
        }

        $tenant = Tenant::where('slug', 'vitosha')->first();
        if (! $tenant) {
            $this->command?->warn('Demo tenant "vitosha" not found; run DemoSeeder first.');

            return;
        }

        app(CurrentTenant::class)->run($tenant, function () {
            if (Payment::exists() || ! Charge::exists()) {
                $this->command?->warn('Demo payments already present (or no charges yet), skipping.');

                return;
            }

            mt_srand(2026);
            $service = app(PaymentService::class);
            $cashier = User::where('email', 'cashier@example.com')->first();
            $periods = Charge::select('period')->distinct()->orderBy('period')->pluck('period')->all();
            // Share of units that pay each period in full / partially; the latest period is mostly still open.
            $profile = [0 => [75, 10], 1 => [60, 10]];
            $first = null;

            foreach (Unit::with(['ownerships:id,unit_id,person_id,is_primary_contact', 'type:id,name', 'entrance:id,name'])->get() as $unit) {
                foreach ($periods as $i => $period) {
                    $charges = Charge::where('unit_id', $unit->id)->where('period', $period)->where('status', ChargeStatus::Open)->get();
                    if ($charges->isEmpty()) {
                        continue;
                    }

                    $roll = mt_rand(1, 100);
                    [$full, $partial] = $profile[$i] ?? [20, 0];
                    if ($roll > $full + $partial) {
                        continue;
                    }

                    $due = $charges->min('due_date');
                    $on = CarbonImmutable::parse($due)->subDays(mt_rand(0, 8));
                    $on = $on->isFuture() ? CarbonImmutable::now()->subDays(mt_rand(0, 3)) : $on;
                    $payer = $unit->ownerships->firstWhere('is_primary_contact', true)?->person_id ?? $unit->ownerships->first()?->person_id;

                    $allocations = $charges->mapWithKeys(fn (Charge $c) => [$c->id => $roll <= $full ? $c->outstandingMinor() : intdiv($c->outstandingMinor(), 2)])->all();

                    $payment = $service->record(
                        $unit,
                        array_sum($allocations),
                        mt_rand(1, 10) <= 7 ? PaymentMethod::BankTransfer : PaymentMethod::Cash,
                        $on,
                        $cashier,
                        ['payer_person_id' => $payer, 'reference' => "{$unit->label()} такса {$period}"],
                        $allocations,
                    );
                    $first ??= $payment;
                }
            }

            // A few advance payments (аванс) on top of everything else.
            foreach (Unit::inRandomOrder()->limit(3)->get() as $unit) {
                $service->record($unit, 2000, PaymentMethod::BankTransfer, CarbonImmutable::now()->subDays(2), $cashier, ['reference' => 'Аванс']);
            }

            // One mistaken payment that was cancelled.
            $mistake = $service->record(Unit::first(), 500, PaymentMethod::Cash, CarbonImmutable::now()->subDay(), $cashier, ['reference' => 'Сгрешена сума']);
            $service->void($mistake, 'Въведена сгрешена сума', User::where('email', 'admin@example.com')->first());
        });

        $this->command?->info('Demo payments created.');
    }
}
