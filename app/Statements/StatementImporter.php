<?php

declare(strict_types=1);

namespace App\Statements;

use App\Enums\TransactionSource;
use App\Enums\TransactionType;
use App\Models\BankAccount;
use App\Models\RecurringPayment;
use App\Models\StatementImport;
use App\Models\Transaction;
use App\Recurring\PastPayments;
use App\Recurring\PaymentCandidate;
use App\Recurring\RecurringMatcher;
use Illuminate\Support\Facades\DB;

final class StatementImporter
{
    public function __construct(
        private readonly RecurringMatcher $recurringMatcher,
        private readonly ManualPayments $manualPayments,
        private readonly OwnTransfers $ownTransfers,
        private readonly PastPayments $pastPayments,
    ) {}

    public function preview(ParsedStatement $statement): ImportPreview
    {
        $account = BankAccount::query()->where('account_number', $statement->accountNumber)->first();

        if ($account === null) {
            throw StatementException::unknownAccount($statement->accountNumber);
        }

        if ($account->archived_at !== null) {
            throw StatementException::archivedAccount($account->name);
        }

        $ownAccounts = BankAccount::query()->pluck('account_number')->flip();
        $keys = array_map(fn (ParsedTransaction $transaction): string => $this->importKey($statement, $transaction), $statement->transactions);
        $existing = Transaction::query()->whereIn('import_key', $keys)->get(['id', 'import_key', 'type', 'is_hidden'])->keyBy('import_key');

        $rows = array_map(fn (ParsedTransaction $transaction, string $key): PreviewRow => new PreviewRow(
            $transaction,
            $existing->get($key)?->type ?? $this->typeOf($transaction, $ownAccounts->all()),
            $key,
            $existing->has($key),
            isHidden: $existing->get($key)?->is_hidden ?? false,
        ), $statement->transactions, $keys);

        return new ImportPreview($statement, $account, $this->pairTransfers($account, $this->recognize($account, $rows)));
    }

    /**
     * @param  list<string>  $hiddenKeys
     */
    public function import(ParsedStatement $statement, string $fileHash, array $hiddenKeys = []): StatementImport
    {
        $preview = $this->preview($statement);
        $hidden = array_flip($hiddenKeys);

        return DB::transaction(function () use ($preview, $statement, $fileHash, $hidden): StatementImport {
            $import = StatementImport::query()->create([
                'bank_account_id' => $preview->account->id,
                'bank' => $statement->bank,
                'period_from' => $statement->periodFrom->toDateString(),
                'period_to' => $statement->periodTo->toDateString(),
                'opening_balance' => $statement->openingBalance,
                'closing_balance' => $statement->closingBalance,
                'file_hash' => $fileHash,
                'imported_count' => $preview->importedCount(),
                'skipped_count' => $preview->duplicateCount(),
            ]);

            foreach ($preview->rows as $row) {
                if ($row->duplicate) {
                    continue;
                }

                $row->otherSide?->update(['type' => TransactionType::Transfer]);
                $attributes = $this->attributes($row, $import, isset($hidden[$row->importKey]));

                if ($row->manual !== null) {
                    $row->manual->update($attributes);
                } else {
                    Transaction::query()->create($attributes + ['source' => TransactionSource::Import]);
                }
            }

            collect($preview->rows)
                ->reject(fn (PreviewRow $row): bool => $row->duplicate)
                ->map(fn (PreviewRow $row): ?RecurringPayment => $row->recurringPayment)
                ->filter()
                ->unique('id')
                ->each($this->pastPayments->startWithFirstPayment(...));

            return $import;
        });
    }

    public function revert(StatementImport $import): int
    {
        return DB::transaction(function () use ($import): int {
            $import->transactions()->where('source', TransactionSource::Manual)->update([
                'posted_on' => null,
                'bank_reference' => null,
                'import_key' => null,
                'statement_import_id' => null,
                'is_card_payment' => false,
            ]);
            $deleted = $import->transactions()->delete();
            $import->delete();

            return $deleted;
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function attributes(PreviewRow $row, StatementImport $import, bool $hide): array
    {
        $transaction = $row->transaction;
        $manual = $row->manual;
        $name = $manual?->counterparty_name ?? $transaction->counterpartyName;

        return [
            'bank_account_id' => $import->bank_account_id,
            'booked_on' => $transaction->transactedOn->toDateString(),
            'posted_on' => $transaction->postedOn->toDateString(),
            'amount' => $transaction->amount,
            'type' => $row->type,
            'category_id' => $row->category()?->id,
            'recurring_payment_id' => $row->recurringPayment?->id,
            'counterparty_name' => $name,
            'counterparty_account' => $row->counterpartyAccount(),
            'variable_symbol' => $manual?->variable_symbol ?? $transaction->variableSymbol,
            'message' => $manual?->message ?? $transaction->message,
            'is_card_payment' => $transaction->isCardPayment && $name === $transaction->counterpartyName,
            'is_hidden' => $hide || $row->isHidden,
            'bank_reference' => $transaction->reference,
            'import_key' => $row->importKey,
            'statement_import_id' => $import->id,
        ];
    }

    /**
     * @param  list<PreviewRow>  $rows
     * @return list<PreviewRow>
     */
    private function recognize(BankAccount $account, array $rows): array
    {
        $new = array_values(array_filter($rows, fn (PreviewRow $row): bool => ! $row->duplicate));
        $manual = $this->manualPayments->waitingForBank($account, $new);
        $payments = $this->recurringMatcher->match(
            $account,
            array_map($this->candidate(...), $new),
            $manual->where('amount', '<', 0)->modelKeys(),
        );
        $new = array_map(
            fn (PreviewRow $row): PreviewRow => isset($payments[$row->importKey]) ? $row->linkedTo($payments[$row->importKey]) : $row,
            $new,
        );
        $merged = $this->manualPayments->match($manual, $new);
        $recognized = array_column($new, null, 'importKey');

        return array_map(function (PreviewRow $row) use ($recognized, $merged): PreviewRow {
            if ($row->duplicate) {
                return $row;
            }

            $row = $recognized[$row->importKey];

            return isset($merged[$row->importKey]) ? $row->mergedInto($merged[$row->importKey]) : $row;
        }, $rows);
    }

    /**
     * @param  list<PreviewRow>  $rows
     * @return list<PreviewRow>
     */
    private function pairTransfers(BankAccount $account, array $rows): array
    {
        $otherSides = $this->ownTransfers->match($account, $rows);

        return array_map(
            fn (PreviewRow $row): PreviewRow => isset($otherSides[$row->importKey]) ? $row->transferredWith($otherSides[$row->importKey]) : $row,
            $rows,
        );
    }

    private function candidate(PreviewRow $row): PaymentCandidate
    {
        $transaction = $row->transaction;

        return new PaymentCandidate(
            $row->importKey,
            $transaction->transactedOn,
            $transaction->amount,
            $row->type,
            $transaction->normalizedCounterpartyAccount(),
            implode(' ', array_filter([$transaction->counterpartyName, $transaction->variableSymbol, $transaction->message])),
        );
    }

    /**
     * @param  array<string, int>  $ownAccounts
     */
    private function typeOf(ParsedTransaction $transaction, array $ownAccounts): TransactionType
    {
        $counterparty = $transaction->normalizedCounterpartyAccount();

        if ($counterparty !== null && isset($ownAccounts[$counterparty])) {
            return TransactionType::Transfer;
        }

        return $transaction->amount > 0 ? TransactionType::Income : TransactionType::Expense;
    }

    private function importKey(ParsedStatement $statement, ParsedTransaction $transaction): string
    {
        return hash('sha256', implode('|', [
            $statement->bank->value,
            $statement->accountNumber,
            $transaction->postedOn->toDateString(),
            $transaction->reference,
            $transaction->amount,
            $transaction->balanceAfter,
        ]));
    }
}
