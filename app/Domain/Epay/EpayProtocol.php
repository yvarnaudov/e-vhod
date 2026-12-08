<?php

namespace App\Domain\Epay;

use App\Domain\Payments\PaymentService;
use App\Enums\PaymentMethod;
use App\Models\Charge;
use App\Models\EpayMerchant;
use App\Models\EpayNotification;
use App\Models\Tenant;
use App\Models\Unit;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The merchant side of ePay Billing (https://kb.epay.bg/bg/billing/protocol/): ePay asks "how much is owed on number N?"
 * (pay/init) and then tells us "N paid X" (pay/confirm). Both are signed with the building's secret (see Checksum).
 * The merchant is told apart by MERCHANTID alone, so one URL serves every building.
 *
 * Both methods return what goes into the JSON answer; anything but STATUS 00 makes ePay ignore the other fields.
 */
final class EpayProtocol
{
    /** More invoices than this are offered as one combined obligation: the INVOICES list of a notification is limited to 490 characters. */
    public const MAX_INVOICES = 20;

    public function __construct(private PaymentService $payments, private CurrentTenant $current) {}

    /** pay/init: what is owed on the number. @param array<string, mixed> $query @return array<string, mixed> */
    public function check(array $query): array
    {
        $merchant = $this->authenticate($query);

        if ($merchant === null) {
            return $this->status('93');
        }

        $type = $query['TYPE'] ?? null;

        if (! $merchant->active) {
            return $this->status('80');
        }
        if (! in_array($type, ['CHECK', 'BILLING', 'DEPOSIT'], true)) {
            return $this->status('96');
        }

        return $this->current->run($this->tenantOf($merchant), function () use ($merchant, $query, $type) {
            $unit = $this->unit($merchant, $query['IDN'] ?? null);

            if ($unit === null) {
                return $this->status('14');
            }

            if ($type === 'DEPOSIT') {
                return $this->amount($query['TOTAL'] ?? null) === null
                    ? $this->status('13')
                    : ['STATUS' => '00', 'SHORTDESC' => $this->short($unit), 'LONGDESC' => __('epay.deposit', ['unit' => $unit->label()])];
            }

            $charges = $this->payments->outstandingCharges($unit);

            return $charges->isEmpty() ? $this->status('62') : $this->obligation($unit, $charges);
        });
    }

    /**
     * pay/confirm: the number paid. It cannot be refused and comes again until we answer 00 or 94, so it is always recorded
     * (as an unmatched row if the number belongs to nobody) and a repeat of the same TID only gets 94.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function confirm(array $query): array
    {
        $merchant = $this->authenticate($query);

        if ($merchant === null) {
            return $this->status('93');
        }

        $type = $query['TYPE'] ?? null;
        $tid = $query['TID'] ?? null;
        $total = $this->amount($query['TOTAL'] ?? null);

        if (! in_array($type, ['BILLING', 'PARTIAL', 'DEPOSIT'], true) || ! is_string($tid) || $tid === '' || strlen($tid) > 40
            || ! is_string($query['IDN'] ?? null) || $total === null) {
            return $this->status('96');
        }

        try {
            return $this->current->run($this->tenantOf($merchant), fn () => DB::transaction(function () use ($merchant, $query, $type, $tid, $total) {
                $this->receive($merchant, $query, $type, $tid, $total);

                return $this->status('00');
            }));
        } catch (UniqueConstraintViolationException $e) {
            // Only "this TID again" is a repeat; any other unique violation is a real fault and ePay will retry.
            $seen = $this->current->withoutTenancy(fn () => EpayNotification::withoutGlobalScopes()->where('epay_merchant_id', $merchant->id)->where('tid', $tid)->exists());

            if (! $seen) {
                throw $e;
            }

            return $this->status('94');
        }
    }

    /** @param array<string, mixed> $query */
    private function receive(EpayMerchant $merchant, array $query, string $type, string $tid, int $total): void
    {
        $unit = $this->unit($merchant, $query['IDN']);
        $paidAt = $this->date($query['DATE'] ?? null);
        $invoices = is_string($query['INVOICES'] ?? null) ? $query['INVOICES'] : null;

        $notification = EpayNotification::create([
            'building_id' => $merchant->building_id,
            'epay_merchant_id' => $merchant->id,
            'tid' => $tid,
            'type' => $type,
            'idn' => $query['IDN'],
            'amount_minor' => $total,
            'paid_at' => $paidAt->setTimezone(config('app.timezone')),
            'invoices' => $invoices !== null ? Str::limit($invoices, 490, '') : null,
            'status' => $unit ? EpayNotification::APPLIED : EpayNotification::UNMATCHED,
            'unit_id' => $unit?->id,
            'payload' => Arr::except($query, ['CHECKSUM']),
        ]);

        if ($unit === null) {
            return;
        }

        $payment = $this->payments->record(
            $unit, $total, PaymentMethod::Epay, CarbonImmutable::parse($paidAt->setTimezone('Europe/Sofia')->toDateString()), null,
            ['reference' => __('epay.reference', ['tid' => $tid]), 'note' => self::noteFor($tid)],
            $invoices !== null ? $this->invoiceAllocations($unit, $invoices, $total) : null,
        );

        $notification->update(['payment_id' => $payment->id]);
    }

    /** What the payer chose to pay (IDN.INVOICE,IDN.INVOICE): exactly those charges, in the order given; the rest, if any, stays an advance. */
    private function invoiceAllocations(Unit $unit, string $invoices, int $total): ?array
    {
        $keys = collect(explode(',', $invoices))->map(fn ($part) => Str::after(trim($part), '.'))->filter()->all();
        $remaining = $total;
        $allocations = [];

        foreach ($this->payments->outstandingCharges($unit) as $charge) {
            if (! in_array($this->invoiceKey($charge), $keys, true)) {
                continue;
            }

            $take = min($remaining, $charge->outstandingMinor());

            if ($take > 0) {
                $allocations[$charge->id] = $take;
                $remaining -= $take;
            }
        }

        // Charges paid in the meantime: fall back to the usual oldest-first allocation instead of parking the money.
        return $allocations ?: null;
    }

    /** @param Collection<int, Charge> $charges @return array<string, mixed> */
    private function obligation(Unit $unit, Collection $charges): array
    {
        $idn = $unit->payment_code;
        $validTo = fn (Charge $c) => max($c->due_date->copy()->startOfDay(), today())->format('Ymd');

        $answer = [
            'STATUS' => '00',
            'IDN' => $idn,
            'SHORTDESC' => $this->short($unit),
            'LONGDESC' => Str::limit($charges->map(fn (Charge $c) => $this->describe($c))->prepend($this->building($unit))->implode("\n"), 4000, ''),
            'AMOUNT' => (string) $charges->sum(fn (Charge $c) => $c->outstandingMinor()),
            'VALIDTO' => $validTo($charges->sortByDesc('due_date')->first()),
        ];

        // Several obligations: the payer may pick which to pay now. Too many, and it is one combined sum.
        if ($charges->count() > 1 && $charges->count() <= self::MAX_INVOICES) {
            $answer['INVOICES'] = $charges->map(fn (Charge $c) => [
                'IDN' => $idn.'.'.$this->invoiceKey($c),
                'SHORTDESC' => Str::limit($this->title($c), 40, ''),
                'LONGDESC' => $this->describe($c),
                'AMOUNT' => (string) $c->outstandingMinor(),
                'VALIDTO' => $validTo($c),
            ])->values()->all();
        }

        return $answer;
    }

    /** The private "invoice number" of a charge: the random tail of its id, short and stable. */
    private function invoiceKey(Charge $charge): string
    {
        return substr(str_replace('-', '', $charge->id), -12);
    }

    private function title(Charge $charge): string
    {
        return $charge->description ?: $charge->period;
    }

    private function describe(Charge $charge): string
    {
        return $this->title($charge).' · '.number_format($charge->outstandingMinor() / 100, 2, '.', '').' · '.$charge->due_date->format('d.m.Y');
    }

    private function building(Unit $unit): string
    {
        return __('epay.building_line', ['building' => $unit->building->name, 'unit' => $unit->label()]);
    }

    /** What the payer reads on the desk to be sure it is the right flat: the unit, never the owner's name. */
    private function short(Unit $unit): string
    {
        return Str::limit($unit->label(), 40, '');
    }

    public static function noteFor(string $tid): string
    {
        // TID = DATE(14) + STAN(6) + AID(6): the last six say where the money was paid (70002x / 7001xx = an EasyPay cash desk).
        $source = strlen($tid) === 26 ? substr($tid, 20) : '';
        $desk = str_starts_with($source, '70002') || str_starts_with($source, '7001');

        return __('epay.payment_note', ['channel' => __($desk ? 'epay.channel_desk' : 'epay.channel_online')]);
    }

    private function unit(EpayMerchant $merchant, mixed $idn): ?Unit
    {
        if (! is_string($idn) || ! PaymentCode::isValid($idn)) {
            return null;
        }

        return Unit::where('building_id', $merchant->building_id)->where('payment_code', $idn)->with(['type:id,name', 'entrance:id,name', 'building:id,name'])->first();
    }

    /** The merchant, but only if the request is signed with its secret. An unknown merchant and a wrong signature are indistinguishable. */
    private function authenticate(array $query): ?EpayMerchant
    {
        $id = $query['MERCHANTID'] ?? null;

        if (! is_string($id) || $id === '') {
            return null;
        }

        $merchant = $this->current->withoutTenancy(fn () => EpayMerchant::withoutGlobalScopes()->where('merchant_id', $id)->first());

        return $merchant && Checksum::isValid($query, $merchant->secret) && ! $this->tenantOf($merchant)->trashed() ? $merchant : null;
    }

    private function tenantOf(EpayMerchant $merchant): Tenant
    {
        return $this->current->withoutTenancy(fn () => Tenant::withTrashed()->findOrFail($merchant->tenant_id));
    }

    /** ePay's amounts are whole стотинки / cents: digits only, more than zero. */
    private function amount(mixed $value): ?int
    {
        return is_string($value) && preg_match('/^\d{1,10}$/', $value) === 1 && (int) $value > 0 ? (int) $value : null;
    }

    /** DATE is YYYYMMDDhhmmss in Bulgarian time; a missing or odd one falls back to now rather than refusing money. */
    private function date(mixed $value): CarbonImmutable
    {
        try {
            return is_string($value) ? CarbonImmutable::createFromFormat('!YmdHis', $value, 'Europe/Sofia') : CarbonImmutable::now('Europe/Sofia');
        } catch (\Throwable) {
            return CarbonImmutable::now('Europe/Sofia');
        }
    }

    /** @return array{STATUS: string} */
    private function status(string $code): array
    {
        return ['STATUS' => $code];
    }
}
