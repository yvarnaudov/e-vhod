<?php

namespace App\Domain\Epay;

use App\Domain\Payments\PaymentService;
use App\Enums\PaymentMethod;
use App\Models\EpayInvoice;
use App\Models\EpayMerchant;
use App\Models\Tenant;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use App\Tenancy\CurrentTenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Плати с ePay» (ePay WEB API, https://kb.epay.bg/bg/web/web/ and /web/notify/): the owner is sent to ePay with a signed bill
 * for what the unit owes; ePay later POSTs to our notification address which bills were paid, denied or expired.
 *
 * Unlike Billing, the bill is made by us. ENCODED = base64 (no line breaks) of "KEY=value" lines joined by "\n";
 * CHECKSUM = HMAC-SHA1 hex of ENCODED with the merchant's secret. The notification is signed the same way; it names the bills
 * (INVOICE) but not the merchant, which is why bill numbers are unique across the whole system.
 */
final class EpayWeb
{
    public const LIVE_URL = 'https://www.epay.bg/';

    public const DEMO_URL = 'https://demo.epay.bg/';

    /** How long the bill can be paid. Paying at an EasyPay desk with ePay's 10-digit code takes the longest, so a few days. */
    private const VALID_DAYS = 3;

    public function __construct(private PaymentService $payments, private CurrentTenant $current) {}

    /** What the unit owes now, in minor units. */
    public function owed(Unit $unit): int
    {
        return (int) $this->payments->outstandingCharges($unit)->sum(fn ($c) => $c->outstandingMinor());
    }

    /**
     * The bill for what the unit owes now. A bill still waiting for the same sum is used again, so pressing twice
     * (or coming back from ePay without paying) does not leave several bills open for one debt.
     */
    public function bill(Unit $unit, EpayMerchant $merchant, User $user): ?EpayInvoice
    {
        $amount = $this->owed($unit);

        if ($amount <= 0) {
            return null;
        }

        $open = EpayInvoice::where('unit_id', $unit->id)->where('epay_merchant_id', $merchant->id)->where('status', EpayInvoice::PENDING)
            ->where('amount_minor', $amount)->where('expires_at', '>', now()->addHour())->latest()->first();

        if ($open) {
            return $open;
        }

        $unit->loadMissing('building:id,name');

        return EpayInvoice::create([
            'building_id' => $unit->building_id, 'epay_merchant_id' => $merchant->id, 'unit_id' => $unit->id, 'user_id' => $user->getKey(),
            'number' => $this->freeNumber(), 'amount_minor' => $amount, 'currency' => $this->current->get()->currency,
            'description' => Str::limit(__('epay.web.description', ['building' => $unit->building->name, 'unit' => $unit->label()]), 100, ''),
            // End of the day in Sofia, stored in the app's zone: Eloquent writes a date as it is, without converting its zone.
            'expires_at' => now('Europe/Sofia')->addDays(self::VALID_DAYS)->endOfDay()->setTimezone(config('app.timezone')),
        ]);
    }

    /**
     * A bill made only for the connection check (SelfTest): the same as a real one, for the sum the unit owes now (1 if nothing),
     * but short-lived. The caller deletes it again; it is never offered to anyone.
     */
    public function probe(Unit $unit, EpayMerchant $merchant, User $user): EpayInvoice
    {
        $unit->loadMissing('building:id,name');

        return EpayInvoice::create([
            'building_id' => $unit->building_id, 'epay_merchant_id' => $merchant->id, 'unit_id' => $unit->id, 'user_id' => $user->getKey(),
            'number' => $this->freeNumber(), 'amount_minor' => max($this->owed($unit), 1), 'currency' => $this->current->get()->currency,
            'description' => Str::limit(__('epay.web.description', ['building' => $unit->building->name, 'unit' => $unit->label()]), 100, ''),
            'expires_at' => now()->addHour(),
        ]);
    }

    /**
     * The form that takes the payer to ePay: where it goes and its fields (PAGE paylogin: an ePay account, a card, or a code
     * for an EasyPay desk or an ATM — the payer chooses there).
     *
     * @return array{action: string, fields: array<string, string>}
     */
    public function form(EpayInvoice $invoice, string $okUrl, string $cancelUrl): array
    {
        $merchant = $invoice->merchant;
        $encoded = self::encode([
            'MIN' => $merchant->merchant_id,
            'INVOICE' => (string) $invoice->number,
            'AMOUNT' => Money::format($invoice->amount_minor),
            'CURRENCY' => $invoice->currency,
            'EXP_TIME' => $invoice->expires_at->setTimezone('Europe/Sofia')->format('d.m.Y H:i'),
            'DESCR' => $invoice->description,
            'ENCODING' => 'utf-8',
        ]);

        return [
            'action' => $merchant->isDemo() ? self::DEMO_URL : self::LIVE_URL,
            'fields' => [
                'PAGE' => 'paylogin', 'LANG' => 'bg', 'ENCODED' => $encoded, 'CHECKSUM' => self::sign($encoded, $merchant->secret),
                'URL_OK' => $okUrl, 'URL_CANCEL' => $cancelUrl,
            ],
        ];
    }

    /** @param array<string, string> $lines */
    public static function encode(array $lines): string
    {
        return base64_encode(collect($lines)->map(fn ($value, $key) => "{$key}={$value}")->implode("\n"));
    }

    public static function sign(string $encoded, string $secret): string
    {
        return hash_hmac('sha1', $encoded, $secret);
    }

    /**
     * ePay's notification: which bills were paid, denied or expired. The answer is one line per bill — OK (taken, stop sending),
     * NO (no such bill, stop sending) or ERR (try again later) — or a single ERR= line when the whole message is not to be trusted.
     */
    public function notify(mixed $encoded, mixed $checksum): string
    {
        if (! is_string($encoded) || ! is_string($checksum) || $encoded === '' || $checksum === '') {
            return "ERR=Missing ENCODED or CHECKSUM\n";
        }

        $lines = $this->lines($encoded);

        if ($lines->isEmpty()) {
            return "ERR=Not valid ENCODED\n";
        }

        $invoices = $this->current->withoutTenancy(fn () => EpayInvoice::withoutGlobalScopes()->with('merchant')
            ->whereIn('number', $lines->pluck('INVOICE')->filter(fn ($n) => ctype_digit((string) $n))->all())->get()->keyBy('number'));
        $merchant = $invoices->first()?->merchant;

        // With no bill of ours there is no secret to check against: every line gets NO below and ePay stops sending them.
        if ($merchant !== null && ! hash_equals(self::sign($encoded, $merchant->secret), strtolower($checksum))) {
            return "ERR=Not valid CHECKSUM\n";
        }

        return $lines->map(function (array $line) use ($invoices, $merchant) {
            $number = (string) ($line['INVOICE'] ?? '');
            $invoice = ctype_digit($number) ? $invoices->get((int) $number) : null;

            if ($invoice === null || $invoice->epay_merchant_id !== $merchant?->id) {
                return "INVOICE={$number}:STATUS=NO";
            }
            if (! in_array($line['STATUS'] ?? null, ['PAID', 'DENIED', 'EXPIRED'], true)) {
                return "INVOICE={$number}:STATUS=ERR";   // news we do not understand: ePay keeps it and asks again
            }

            try {
                $this->apply($invoice, $line);

                return "INVOICE={$number}:STATUS=OK";
            } catch (Throwable $e) {
                report($e);

                return "INVOICE={$number}:STATUS=ERR";
            }
        })->implode("\n")."\n";
    }

    /** @param array<string, string> $line */
    private function apply(EpayInvoice $invoice, array $line): void
    {
        $tenant = $this->current->withoutTenancy(fn () => Tenant::withTrashed()->findOrFail($invoice->tenant_id));

        $this->current->run($tenant, fn () => DB::transaction(function () use ($invoice, $line) {
            $invoice = EpayInvoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();

            if ($invoice->status === EpayInvoice::PAID) {
                return; // the same news again: it was taken the first time
            }

            match ($line['STATUS'] ?? null) {
                'PAID' => $this->paid($invoice, $line),
                'DENIED' => $invoice->update(['status' => EpayInvoice::DENIED]),
                default => $invoice->update(['status' => EpayInvoice::EXPIRED]),
            };
        }));
    }

    /**
     * Money that came is recorded even for a bill we had already seen denied or expired: ePay says it was paid. It pays the unit's
     * oldest charges first, like any payment; what the debt no longer needs stays as an advance.
     *
     * @param  array<string, string>  $line
     */
    private function paid(EpayInvoice $invoice, array $line): void
    {
        $paidAt = $this->time($line['PAY_TIME'] ?? null);
        $stan = isset($line['STAN']) ? substr($line['STAN'], 0, 6) : null;

        $payment = $this->payments->record(
            Unit::findOrFail($invoice->unit_id), $invoice->amount_minor, PaymentMethod::Epay, CarbonImmutable::parse($paidAt->toDateString()), null,
            ['reference' => __('epay.web.reference', ['number' => $invoice->number]), 'note' => __('epay.web.note', ['number' => $invoice->number, 'stan' => $stan ?? '—'])],
        );

        $invoice->update([
            'status' => EpayInvoice::PAID, 'paid_at' => $paidAt->utc(), 'stan' => $stan,
            'bcode' => isset($line['BCODE']) ? substr($line['BCODE'], 0, 6) : null, 'payment_id' => $payment->id,
        ]);
    }

    /**
     * "INVOICE=1:STATUS=PAID:PAY_TIME=…\nINVOICE=2:STATUS=DENIED" → one array per bill.
     *
     * @return Collection<int, array<string, string>>
     */
    private function lines(string $encoded): Collection
    {
        $text = base64_decode($encoded, true);

        if ($text === false) {
            return collect();
        }

        return collect(preg_split('/\s+/', trim($text)) ?: [])->filter()->map(function (string $line) {
            $fields = [];
            foreach (explode(':', $line) as $pair) {
                [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
                $fields[strtoupper(trim($key))] = trim($value);
            }

            return $fields;
        })->filter(fn (array $f) => isset($f['INVOICE']))->values();
    }

    private function time(?string $value): CarbonImmutable
    {
        try {
            $time = $value ? CarbonImmutable::createFromFormat('YmdHis', $value, 'Europe/Sofia') : null;
        } catch (Throwable) {
            $time = null;
        }

        return $time ?: CarbonImmutable::now('Europe/Sofia');
    }

    private function freeNumber(): int
    {
        do {
            $number = random_int(100_000_000, 999_999_999);
        } while ($this->current->withoutTenancy(fn () => EpayInvoice::withoutGlobalScopes()->where('number', $number)->exists()));

        return $number;
    }
}
