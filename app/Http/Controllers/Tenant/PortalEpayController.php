<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Epay\EpayWeb;
use App\Domain\Portal\PortalAccess;
use App\Http\Controllers\Controller;
use App\Models\EpayInvoice;
use App\Models\EpayMerchant;
use App\Models\Unit;
use App\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * «Плати с ePay» in the portal: an owner pays what the unit owes online. We make the bill and send the browser to ePay with it;
 * the payment itself is recorded only when ePay's notification says it was paid (EpayWeb::notify), never on the way back.
 */
class PortalEpayController extends Controller
{
    public function __construct(private EpayWeb $web) {}

    public function start(Request $request, Unit $unit): Response
    {
        abort_unless(PortalAccess::for($request->user())->ownsUnit($unit->id), 404);

        $merchant = EpayMerchant::where('building_id', $unit->building_id)->where('active', true)->first();
        abort_if($merchant === null, 404);

        $invoice = $this->web->bill($unit, $merchant, $request->user());

        if ($invoice === null) {
            return back()->with('warning', __('epay.web.nothing_owed'));
        }

        // A full page visit: the next page posts a form to ePay, which an Inertia request cannot follow.
        return Inertia::location(route('tenant.portal.epay.go', ['epayInvoice' => $invoice->id]));
    }

    /** The page that takes the browser to ePay: a signed form, sent at once (with a button when scripts are off). */
    public function go(Request $request, EpayInvoice $epayInvoice): View|RedirectResponse
    {
        abort_unless(PortalAccess::for($request->user())->ownsUnit($epayInvoice->unit_id), 404);

        if ($epayInvoice->status !== EpayInvoice::PENDING || $epayInvoice->expires_at->isPast()) {
            return redirect()->route('tenant.portal.home')->with('warning', __('epay.web.not_open'));
        }

        $form = $this->web->form(
            $epayInvoice->load('merchant'),
            route('tenant.portal.epay.back', ['epayInvoice' => $epayInvoice->id, 'result' => 'ok']),
            route('tenant.portal.epay.back', ['epayInvoice' => $epayInvoice->id, 'result' => 'cancel']),
        );

        return view('epay.redirect', ['form' => $form, 'amount' => Money::format($epayInvoice->amount_minor).' '.$epayInvoice->currency]);
    }

    /** Back from ePay. It proves nothing (ePay says so itself): the payment shows once ePay's notification arrives. */
    public function back(Request $request, EpayInvoice $epayInvoice, string $result): RedirectResponse
    {
        abort_unless(PortalAccess::for($request->user())->ownsUnit($epayInvoice->unit_id), 404);

        return $result === 'ok'
            ? redirect()->route('tenant.portal.home')->with('success', $epayInvoice->status === EpayInvoice::PAID ? __('epay.web.back_paid') : __('epay.web.back_ok'))
            : redirect()->route('tenant.portal.home')->with('warning', __('epay.web.back_cancel'));
    }
}
