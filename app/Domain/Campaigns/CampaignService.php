<?php

namespace App\Domain\Campaigns;

use App\Domain\Fees\ChargeDigest;
use App\Domain\Fees\ChargeGenerator;
use App\Domain\Payments\PaymentService;
use App\Enums\AppliesTo;
use App\Enums\CampaignStatus;
use App\Enums\ChargeStatus;
use App\Models\Campaign;
use App\Models\Charge;
use App\Models\FeeSchedule;
use App\Models\Unit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Extraordinary collections. A campaign splits a target total over every unit of a building with one of the
 * "split" fee methods (exact to the cent, see FeeCalculator) and creates one one-off charge per unit.
 * The per-unit amount is a snapshot, like every charge; payments go to the campaign's own fund.
 */
class CampaignService
{
    public function __construct(private ChargeGenerator $generator, private PaymentService $payments) {}

    /**
     * Per-unit amounts for a (saved or unsaved) campaign, without writing anything. The calculation is the
     * fee-schedule one, so the preview and the later charges can never disagree.
     *
     * @return list<array{unit: Unit, residents: int, amount_minor: int}>
     */
    public function preview(Campaign $campaign): array
    {
        $schedule = new FeeSchedule([
            'building_id' => $campaign->building_id,
            'calc_method' => $campaign->calc_method,
            'amount_minor' => $campaign->target_minor,
            'applies_to' => $campaign->applies_to ?? AppliesTo::AllUnits,
            'target_ids' => $campaign->target_ids,
        ]);

        return $this->generator->preview($schedule, $campaign->due_date->format('Y-m'));
    }

    /** Creates the charges (once) and starts collecting. @return array{created: int, zero: int} */
    public function launch(Campaign $campaign): array
    {
        $result = DB::transaction(function () use ($campaign) {
            $campaign = Campaign::whereKey($campaign->getKey())->lockForUpdate()->firstOrFail();

            if (! $campaign->isDraft()) {
                throw ValidationException::withMessages(['campaign' => __('campaigns.already_launched')]);
            }

            $rows = $this->preview($campaign);
            if (array_sum(array_column($rows, 'amount_minor')) === 0) {
                throw ValidationException::withMessages(['campaign' => __('campaigns.nothing_to_split')]);
            }

            $period = $campaign->due_date->format('Y-m');
            $created = $zero = 0;
            $units = [];

            foreach ($rows as $row) {
                if ($row['amount_minor'] === 0) {
                    $zero++;

                    continue;
                }

                Charge::create([
                    'building_id' => $campaign->building_id,
                    'unit_id' => $row['unit']->id,
                    'campaign_id' => $campaign->id,
                    'period' => $period,
                    'description' => $campaign->name,
                    'amount_minor' => $row['amount_minor'],
                    'currency' => $campaign->currency,
                    'due_date' => $campaign->due_date,
                    'status' => ChargeStatus::Open,
                    'generated_at' => now(),
                ]);
                $units[] = $row['unit'];
                $created++;
            }

            foreach ($units as $unit) {
                $this->payments->applyCredit($unit); // advances already on the unit pay the new charge
            }

            $campaign->update(['status' => CampaignStatus::Active, 'launched_at' => now()]);

            return compact('created', 'zero');
        });

        app(ChargeDigest::class)->send();   // the owners' accounts hear about their share

        return $result;
    }

    /** Collection is finished; what is still unpaid stays collectible. */
    public function close(Campaign $campaign): void
    {
        if ($campaign->status !== CampaignStatus::Active) {
            throw ValidationException::withMessages(['campaign' => __('campaigns.not_active')]);
        }

        $campaign->update(['status' => CampaignStatus::Closed, 'closed_at' => now()]);
    }

    /** Voids every charge. Refused while anything has been paid: void those payments first. */
    public function cancel(Campaign $campaign, string $reason): void
    {
        DB::transaction(function () use ($campaign, $reason) {
            if ($campaign->status !== CampaignStatus::Active) {
                throw ValidationException::withMessages(['campaign' => __('campaigns.not_active')]);
            }

            if ($campaign->charges()->where('paid_minor', '>', 0)->exists()) {
                throw ValidationException::withMessages(['campaign' => __('campaigns.cannot_cancel_paid')]);
            }

            foreach ($campaign->charges()->where('status', '!=', ChargeStatus::Void->value)->get() as $charge) {
                $charge->update(['status' => ChargeStatus::Void, 'void_reason' => $reason]);
            }

            $campaign->update(['status' => CampaignStatus::Cancelled, 'closed_at' => now(), 'cancel_reason' => $reason]);
        });
    }

    /** @return array{charged: int, collected: int, outstanding: int, units: int, paid_units: int, percent: float} */
    public function progress(Campaign $campaign): array
    {
        $row = $campaign->charges()->where('status', '!=', ChargeStatus::Void->value)
            ->selectRaw('count(*) as units, coalesce(sum(amount_minor), 0) as charged, coalesce(sum(paid_minor), 0) as collected')
            ->selectRaw('coalesce(sum(case when status = ? then 1 else 0 end), 0) as paid_units', [ChargeStatus::Paid->value])
            ->first();

        $charged = (int) $row->charged;
        $collected = (int) $row->collected;

        return [
            'charged' => $charged,
            'collected' => $collected,
            'outstanding' => $charged - $collected,
            'units' => (int) $row->units,
            'paid_units' => (int) $row->paid_units,
            'percent' => $charged > 0 ? round($collected * 100 / $charged, 1) : 0.0,
        ];
    }
}
