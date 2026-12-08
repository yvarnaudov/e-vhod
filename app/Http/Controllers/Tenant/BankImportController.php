<?php

namespace App\Http\Controllers\Tenant;

use App\Domain\Banking\BankMatcher;
use App\Domain\Banking\BankService;
use App\Domain\Banking\ParserRegistry;
use App\Domain\Banking\StatementImporter;
use App\Domain\Epay\EpayService;
use App\Enums\BankTransactionStatus;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\Unit;
use App\Tenancy\CurrentTenant;
use App\Tenancy\TenantRule;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class BankImportController extends Controller
{
    public function create(Request $request): Response
    {
        Gate::authorize('payments.record');

        return Inertia::render('Tenant/Bank/Import', [
            'accounts' => BankAccount::with('building:id,name')->orderBy('building_id')->get()->map(fn ($a) => ['id' => $a->id, 'label' => $a->building->name.' · '.$a->bank_name, 'parser' => $a->parser_key, 'parser_label' => ParserRegistry::options()[$a->parser_key] ?? $a->parser_key]),
            'account_id' => $request->query('account'),
        ]);
    }

    public function template(): StreamedResponse
    {
        Gate::authorize('payments.record');

        $content = "\xEF\xBB\xBF".str_replace("\n", "\r\n", (string) file_get_contents(database_path('samples/bank-statement-example.csv')));

        return response()->streamDownload(fn () => print ($content), 'bank-statement-example.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function store(Request $request, StatementImporter $importer, BankService $bank, EpayService $epay, CurrentTenant $current): RedirectResponse
    {
        Gate::authorize('payments.record');

        $data = $request->validate([
            'bank_account_id' => ['required', TenantRule::exists('bank_accounts')],
            'file' => ['required', 'file', 'max:4096', 'extensions:csv,txt,sta,mt940,940,xml'],
        ]);

        $account = BankAccount::findOrFail($data['bank_account_id']);
        $file = $request->file('file');

        $outcome = $importer->import($account, (string) file_get_contents($file->getRealPath()), $file->getClientOriginalName(), $request->user());

        if ($outcome->parsed->fileError !== null) {
            throw ValidationException::withMessages(['file' => $outcome->parsed->fileError]);
        }

        // ePay's payouts first: one that names a unit in its reason must not become that unit's payment.
        $settled = $this->settleEpay($outcome->batch->id, $account, $epay, $request);
        $auto = $this->autoConfirm($outcome->batch->id, $account, $bank, $request, $current);

        $message = __('bank.imported', ['new' => $outcome->new, 'duplicates' => $outcome->duplicates, 'errors' => count($outcome->parsed->errors)]);
        if ($settled > 0) {
            $message .= ' '.__('bank.epay_settled', ['count' => $settled]);
        }
        if ($auto > 0) {
            $message .= ' '.__('bank.auto_confirmed', ['count' => $auto]);
        }

        $redirect = redirect()->route('tenant.bank-transactions.index', ['bankAccount' => $account->id])->with('success', $message);

        return $outcome->parsed->errors === []
            ? $redirect
            : $redirect->with('warning', __('bank.rows_skipped').' '.collect($outcome->parsed->errors)->take(5)->map(fn ($e) => "#{$e['line']}: {$e['message']}")->implode('; '));
    }

    /** ePay's payouts that add up exactly to the payments on their way are tied to them at once (EpayService::settleExact), oldest first. */
    private function settleEpay(string $batchId, BankAccount $account, EpayService $epay, Request $request): int
    {
        return BankTransaction::where('import_batch_id', $batchId)->where('status', BankTransactionStatus::Unmatched)->where('amount_minor', '>', 0)
            ->orderBy('booked_on')->orderBy('created_at')->get()
            ->filter(fn (BankTransaction $tx) => $epay->settleExact($tx->setRelation('account', $account), $request->user()) !== null)
            ->count();
    }

    /** If the organization enabled it, high-confidence matches become payments right away. */
    private function autoConfirm(string $batchId, BankAccount $account, BankService $bank, Request $request, CurrentTenant $current): int
    {
        if (! ($current->get()->settings['bank_auto_confirm_high'] ?? false)) {
            return 0;
        }

        $matcher = new BankMatcher($account);
        $confirmed = 0;

        foreach (BankTransaction::where('import_batch_id', $batchId)->where('status', BankTransactionStatus::Unmatched)->where('amount_minor', '>', 0)->get() as $tx) {
            $suggestion = $matcher->suggest($tx);

            if ($suggestion?->confidence === BankMatcher::HIGH) {
                try {
                    $bank->confirmIncoming($tx->setRelation('account', $account), Unit::findOrFail($suggestion->unitId), $request->user());
                    $confirmed++;
                } catch (ValidationException) {
                    // leave it for manual review
                }
            }
        }

        return $confirmed;
    }
}
