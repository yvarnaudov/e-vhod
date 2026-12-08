<?php

namespace App\Http\Controllers;

use App\Domain\Epay\EpayProtocol;
use App\Domain\Epay\EpayWeb;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The addresses ePay.bg calls: GET pay/init and pay/confirm (Billing API) and POST on the base address (WEB API notifications). Public by nature: ePay is no user of ours. Every request proves itself
 * with an HMAC of the building's secret (Checksum), there is no session, cookie or CSRF here (routes/epay.php).
 */
class EpayController extends Controller
{
    public function init(Request $request, EpayProtocol $protocol): JsonResponse
    {
        return $this->answer(fn () => $protocol->check($request->query()));
    }

    public function confirm(Request $request, EpayProtocol $protocol): JsonResponse
    {
        return $this->answer(fn () => $protocol->confirm($request->query()));
    }

    /** WEB API: ePay POSTs here which bills of «Плати с ePay» were paid. The answer is plain text, one line per bill. */
    public function notify(Request $request, EpayWeb $web): Response
    {
        // The documentation writes ENCODED / CHECKSUM, ePay's own sample (and demo.epay.bg) posts encoded / checksum.
        $fields = array_change_key_case($request->post(), CASE_UPPER);

        try {
            $answer = $web->notify($fields['ENCODED'] ?? null, $fields['CHECKSUM'] ?? null);
        } catch (Throwable $e) {
            report($e);
            $answer = "ERR=Temporary failure\n";
        }

        // What came and what we said: the only trace of a notification that was not taken (ePay keeps retrying it).
        Log::info('ePay notification', ['fields' => array_keys($request->post()), 'answer' => trim($answer)]);

        return response($answer, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    /** A fault is STATUS 96 ("general error"): ePay repeats a notification until it gets a proper answer, so nothing is lost. */
    private function answer(callable $handle): JsonResponse
    {
        try {
            $answer = $handle();
        } catch (Throwable $e) {
            report($e);
            $answer = ['STATUS' => '96'];
        }

        return response()->json($answer, 200, ['Cache-Control' => 'no-store'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
