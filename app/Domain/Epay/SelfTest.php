<?php

namespace App\Domain\Epay;

use App\Enums\ChargeStatus;
use App\Models\Building;
use App\Models\Charge;
use App\Models\EpayMerchant;
use App\Models\Unit;
use App\Models\User;
use App\Support\Money;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * "Would ePay's call work?": asks our own public address what ePay would ask, through the internet like ePay does, and says in plain
 * words what came back. Two checks, each for one unit: Billing (a signed pay/init, TYPE CHECK) and «Плати с ePay» (a bill like the
 * portal makes, and a signed "denied" notification for it). A test must never record a payment, so neither one pays anything.
 */
final class SelfTest
{
    /** ePay gives up after 60 seconds; an answer slower than this is already a problem worth showing. */
    private const TIMEOUT = 20;

    public function __construct(private EpayWeb $web) {}

    /** The unit the person chose (of this building), else one that owes something, so the answer shows a sum, else any. */
    public function unit(Building $building, ?Unit $chosen = null): ?Unit
    {
        if ($chosen !== null && $chosen->building_id === $building->id) {
            return $chosen;
        }

        $owing = Charge::whereIn('status', [ChargeStatus::Open, ChargeStatus::Partial])->select('unit_id');

        return Unit::where('building_id', $building->id)->whereIn('id', $owing)->orderBy('number')->first()
            ?? Unit::where('building_id', $building->id)->orderBy('number')->first();
    }

    /**
     * Billing: what ePay's pay/init gets for the unit, with each open charge as its own line when ePay is told them apart.
     *
     * @return array{ok: bool, result: string, message: string, url: string, https: bool, ms: int|null, status: string|null, parts: list<array{title: string, amount: string}>}
     */
    public function run(Building $building, EpayMerchant $merchant, ?Unit $unit): array
    {
        $url = url('/epay/pay/init');
        $https = str_starts_with($url, 'https://');

        if ($unit === null) {
            return $this->result(false, 'no_units', $url, $https);
        }

        $query = ['MERCHANTID' => $merchant->merchant_id, 'IDN' => $unit->payment_code, 'TYPE' => 'CHECK'];
        $query['CHECKSUM'] = Checksum::sign($query, $merchant->secret);

        $started = hrtime(true);

        try {
            $response = Http::timeout(self::TIMEOUT)->acceptJson()->withoutRedirecting()->get($url, $query);
        } catch (ConnectionException $e) {
            return $this->result(false, 'unreachable', $url, $https, null, null, ['error' => Str::limit($e->getMessage(), 200)]);
        }

        $ms = $this->since($started);
        $status = $response->json('STATUS');

        if (! $response->ok() || ! is_string($status)) {
            return $this->result(false, 'bad_response', $url, $https, $ms, null, ['code' => $response->status()]);
        }

        $currency = $building->tenant()->value('currency') ?? 'EUR';
        $params = ['unit' => $unit->label(), 'number' => $unit->payment_code];
        $parts = collect($response->json('INVOICES') ?? [])->filter(fn ($i) => is_array($i))->map(fn (array $i) => [
            'title' => (string) ($i['SHORTDESC'] ?? ''), 'amount' => Money::format((int) ($i['AMOUNT'] ?? 0)).' '.$currency,
        ])->values()->all();

        return match ($status) {
            '00' => $this->result(true, 'owed', $url, $https, $ms, $status, $params + ['amount' => Money::format((int) $response->json('AMOUNT')).' '.$currency], $parts),
            '62' => $this->result(true, 'nothing_owed', $url, $https, $ms, $status, $params),
            '80' => $this->result(true, 'not_active', $url, $https, $ms, $status),
            '93' => $this->result(false, 'signature', $url, $https, $ms, $status),
            default => $this->result(false, 'error', $url, $https, $ms, $status),
        };
    }

    /**
     * «Плати с ePay»: makes the bill the portal would make (as a short-lived copy), builds the signed form ePay would get, then sends our
     * own address the notification "this bill was denied", signed the way ePay signs it. Denied, never paid: nothing is recorded, and
     * the copy of the bill is deleted afterwards.
     *
     * @return array{ok: bool, result: string, message: string, url: string, https: bool, ms: int|null, status: string|null, parts: list<array{title: string, amount: string}>}
     */
    public function runWeb(Building $building, EpayMerchant $merchant, ?Unit $unit, User $by): array
    {
        $url = url('/epay');
        $https = str_starts_with($url, 'https://');

        if ($unit === null) {
            return $this->result(false, 'no_units', $url, $https);
        }

        $invoice = $this->web->probe($unit, $merchant, $by)->setRelation('merchant', $merchant);

        try {
            $form = $this->web->form($invoice, $url, $url);
            $notice = base64_encode("INVOICE={$invoice->number}:STATUS=DENIED");
            $started = hrtime(true);

            try {
                $response = Http::timeout(self::TIMEOUT)->asForm()->withoutRedirecting()->post($url, ['ENCODED' => $notice, 'CHECKSUM' => EpayWeb::sign($notice, $merchant->secret)]);
            } catch (ConnectionException $e) {
                return $this->result(false, 'unreachable', $url, $https, null, null, ['error' => Str::limit($e->getMessage(), 200)]);
            }

            $ms = $this->since($started);
            $answer = trim($response->body());

            $params = ['unit' => $unit->label(), 'target' => parse_url($form['action'], PHP_URL_HOST), 'descr' => $invoice->description,
                'amount' => Money::format($invoice->amount_minor).' '.$invoice->currency];

            return match (true) {
                $answer === "INVOICE={$invoice->number}:STATUS=OK" => $this->result(true, 'web_ok', $url, $https, $ms, 'OK', $params),
                str_contains($answer, 'Not valid CHECKSUM') => $this->result(false, 'web_signature', $url, $https, $ms, 'ERR'),
                $answer === "INVOICE={$invoice->number}:STATUS=NO" => $this->result(false, 'web_unknown_bill', $url, $https, $ms, 'NO'),
                ! $response->ok() || ! str_starts_with($answer, 'INVOICE=') && ! str_starts_with($answer, 'ERR') => $this->result(false, 'bad_response', $url, $https, $ms, null, ['code' => $response->status()]),
                default => $this->result(false, 'web_error', $url, $https, $ms, null, ['status' => Str::limit($answer, 60, '')]),
            };
        } finally {
            $invoice->delete();
        }
    }

    private function since(int|float $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }

    /**
     * @param  array<string, mixed>  $params
     * @param  list<array{title: string, amount: string}>  $parts
     */
    private function result(bool $ok, string $result, string $url, bool $https, ?int $ms = null, ?string $status = null, array $params = [], array $parts = []): array
    {
        return [
            'ok' => $ok, 'result' => $result, // ** in a message marks what the page prints bold: a value must not be able to add its own.
            'message' => __("epay.self_test.{$result}", array_map(fn ($v) => is_string($v) ? str_replace('**', '', $v) : $v, $params)),
            'url' => $url, 'https' => $https, 'ms' => $ms, 'status' => $status, 'parts' => $parts,
        ];
    }
}
