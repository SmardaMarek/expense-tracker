<?php

declare(strict_types=1);

namespace App\Categorization;

use App\Enums\CategoryType;
use App\Enums\TransactionType;
use App\Models\Category;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final readonly class TransactionCategorizer
{
    public function __construct(private Gemini $gemini) {}

    /**
     * @param  Builder<Transaction>  $query
     */
    public function categorize(Builder $query): CategorizationResult
    {
        $transactions = $query->whereNull('category_id')->where('is_hidden', false)->get();
        $remembered = $this->applyRemembered($transactions);
        $byAi = 0;
        $failure = null;

        try {
            $byAi = $this->applyAi($transactions->whereNull('category_id'));
        } catch (AiException $exception) {
            $failure = $exception->getMessage();
        }

        return new CategorizationResult($remembered, $byAi, $transactions->whereNull('category_id')->count(), $failure);
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     */
    private function applyRemembered(Collection $transactions): int
    {
        if ($transactions->isEmpty()) {
            return 0;
        }

        $known = Transaction::query()
            ->where('is_hidden', false)
            ->whereHas('category', fn (Builder $category) => $category->whereNull('archived_at'))
            ->orderBy('updated_at')
            ->orderBy('id')
            ->get()
            ->filter(fn (Transaction $transaction): bool => $this->recipientKey($transaction) !== null)
            ->keyBy(fn (Transaction $transaction): string => (string) $this->recipientKey($transaction));

        return $transactions
            ->filter(function (Transaction $transaction) use ($known): bool {
                $example = $known->get((string) $this->recipientKey($transaction));

                return $example !== null && $transaction->update([
                    'category_id' => $example->category_id,
                    'is_ai_categorized' => $example->is_ai_categorized,
                ]);
            })
            ->count();
    }

    /**
     * @param  Collection<int, Transaction>  $transactions
     */
    private function applyAi(Collection $transactions): int
    {
        $byMerchant = $transactions
            ->filter(fn (Transaction $transaction): bool => $transaction->is_card_payment && $transaction->type === TransactionType::Expense)
            ->groupBy(fn (Transaction $transaction): string => MerchantName::simplify((string) $transaction->counterparty_name))
            ->forget('');
        $categories = Category::query()->active()->ofType(CategoryType::Expense)->pluck('id', 'name');

        if ($byMerchant->isEmpty() || $categories->isEmpty()) {
            return 0;
        }

        $suggestions = $this->gemini->categorize(
            $byMerchant->keys()->map(strval(...))->all(),
            $categories->keys()->map(strval(...))->all(),
        );
        $count = 0;

        foreach ($suggestions as $merchant => $category) {
            foreach ($byMerchant->get($merchant) as $transaction) {
                $transaction->update(['category_id' => $categories->get($category), 'is_ai_categorized' => true]);
                $count++;
            }
        }

        return $count;
    }

    private function recipientKey(Transaction $transaction): ?string
    {
        $recipient = $transaction->is_card_payment
            ? MerchantName::simplify((string) $transaction->counterparty_name)
            : (string) $transaction->counterparty_account;

        return $recipient === '' ? null : $transaction->kind()->value.'|'.$recipient;
    }
}
