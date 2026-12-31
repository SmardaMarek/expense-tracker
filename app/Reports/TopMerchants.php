<?php

declare(strict_types=1);

namespace App\Reports;

use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Transactions\Recipient;
use Illuminate\Support\Collection;

final readonly class TopMerchants
{
    public const LIMIT = 10;

    /**
     * @param  list<MerchantAmount>  $rows
     */
    public function __construct(
        public array $rows = [],
        public bool $hiddenLeftOut = false,
    ) {}

    /**
     * @param  Collection<int, Transaction>  $transactions
     */
    public static function of(Collection $transactions): self
    {
        [$hidden, $visible] = $transactions
            ->filter(fn (Transaction $transaction): bool => $transaction->type === TransactionType::Expense)
            ->partition(fn (Transaction $transaction): bool => $transaction->is_hidden);

        $rows = $visible
            ->sortBy([['booked_on', 'desc'], ['id', 'desc']])
            ->groupBy(Recipient::key(...))
            ->map(fn (Collection $group): MerchantAmount => new MerchantAmount(
                Recipient::label($group),
                $group->count(),
                -(int) $group->sum('amount'),
            ))
            ->sortByDesc(fn (MerchantAmount $row): int => $row->amount)
            ->take(self::LIMIT)
            ->values()
            ->all();

        return new self($rows, $hidden->isNotEmpty());
    }
}
