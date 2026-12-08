<?php

namespace App\Domain\Banking;

use App\Models\BankAccount;
use App\Models\BankImportBatch;
use App\Models\BankTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class StatementImporter
{
    /**
     * Stores the new rows of a statement. Rows already imported before (same bank id, or same
     * date/amount/counterparty/reference) are skipped, so re-uploading a file is harmless.
     */
    public function import(BankAccount $account, string $contents, string $filename, ?User $by = null): ImportOutcome
    {
        $parsed = ParserRegistry::make($account->parser_key)->parse($contents, $account->currency);

        if ($parsed->fileError !== null) {
            return new ImportOutcome(batch: null, parsed: $parsed, new: 0, duplicates: 0);
        }

        return DB::transaction(function () use ($account, $parsed, $filename, $by) {
            $existing = BankTransaction::where('bank_account_id', $account->id)->pluck('fingerprint')->flip();
            $seenInFile = [];
            $new = $duplicates = 0;
            $rows = [];

            foreach ($parsed->rows as $row) {
                $fingerprint = $this->fingerprint($row, $seenInFile);

                if (isset($existing[$fingerprint])) {
                    $duplicates++;

                    continue;
                }

                $existing[$fingerprint] = true;
                $rows[] = [$row, $fingerprint];
                $new++;
            }

            $batch = BankImportBatch::create([
                'bank_account_id' => $account->id, 'filename' => $filename, 'format' => $account->parser_key, 'imported_by' => $by?->getKey(),
                'rows_total' => count($parsed->rows) + count($parsed->errors), 'rows_new' => $new,
                'rows_duplicate' => $duplicates, 'rows_error' => count($parsed->errors),
            ]);

            foreach ($rows as [$row, $fingerprint]) {
                BankTransaction::create([
                    'bank_account_id' => $account->id, 'import_batch_id' => $batch->id, 'booked_on' => $row->date, 'amount_minor' => $row->amountMinor,
                    'currency' => $account->currency, 'counterparty_name' => $row->counterparty, 'counterparty_iban' => $row->counterpartyIban,
                    'reference' => $row->reference, 'external_id' => $row->externalId, 'fingerprint' => $fingerprint, 'status' => 'unmatched',
                ]);
            }

            return new ImportOutcome($batch, $parsed, $new, $duplicates);
        });
    }

    /**
     * Bank id when there is one; otherwise a hash of the row's content. Identical rows inside ONE file get an
     * occurrence number, so two genuine identical transfers are both kept, while re-importing the file adds nothing.
     *
     * @param  array<string, int>  $seen
     */
    private function fingerprint(ParsedTransaction $row, array &$seen): string
    {
        if ($row->externalId !== null) {
            $base = 'id|'.$row->externalId;
        } else {
            $base = implode('|', [$row->date->toDateString(), $row->amountMinor, $row->counterpartyIban, mb_strtolower($row->counterparty ?? ''), mb_strtolower($row->reference)]);
        }

        $seen[$base] = ($seen[$base] ?? 0) + 1;

        return hash('sha256', $base.'|#'.$seen[$base]);
    }
}
