<?php

declare(strict_types=1);

namespace App\Reports;

use App\Enums\TransactionType;
use App\Models\Transaction;
use Illuminate\Support\Collection;

final readonly class CategoryAmount
{
    public function __construct(
        public ?int $categoryId,
        public string $name,
        public int $amount,
        public float $share,
    ) {}

    /**
     * @param  Collection<int, Transaction>  $transactions
     * @return list<self>
     */
    public static function listOf(Collection $transactions, TransactionType $type): array
    {
        $ofType = $transactions->filter(fn (Transaction $transaction): bool => $transaction->type === $type);
        $total = abs((int) $ofType->sum('amount'));

        return $ofType
            ->groupBy(fn (Transaction $transaction): int => $transaction->category_id ?? 0)
            ->map(function (Collection $group) use ($total): self {
                $first = $group->first();
                $amount = abs((int) $group->sum('amount'));

                return new self(
                    $first?->category_id,
                    $first?->category->name ?? __('Uncategorized'),
                    $amount,
                    $total > 0 ? $amount / $total : 0.0,
                );
            })
            ->sortByDesc(fn (self $row): int => $row->amount)
            ->values()
            ->all();
    }
}
