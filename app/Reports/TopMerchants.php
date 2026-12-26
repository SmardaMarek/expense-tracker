<?php

declare(strict_types=1);

namespace App\Reports;

use App\Categorization\MerchantName;
use App\Enums\TransactionType;
use App\Models\Transaction;
use App\Text\SearchableText;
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
            ->groupBy(self::key(...))
            ->map(fn (Collection $group): MerchantAmount => new MerchantAmount(
                self::label($group),
                $group->count(),
                -(int) $group->sum('amount'),
            ))
            ->sortByDesc(fn (MerchantAmount $row): int => $row->amount)
            ->take(self::LIMIT)
            ->values()
            ->all();

        return new self($rows, $hidden->isNotEmpty());
    }

    private static function key(Transaction $transaction): string
    {
        $name = (string) $transaction->counterparty_name;
        $account = (string) $transaction->counterparty_account;

        if (! $transaction->is_card_payment && $account !== '') {
            return 'account:'.$account;
        }

        $merchant = $transaction->is_card_payment ? MerchantName::simplify($name) : '';

        return 'name:'.($merchant !== '' ? $merchant : SearchableText::normalize($name !== '' ? $name : (string) $transaction->message));
    }

    /**
     * @param  Collection<int, Transaction>  $latestFirst
     */
    private static function label(Collection $latestFirst): string
    {
        foreach (['counterparty_name', 'counterparty_account', 'message'] as $field) {
            $value = $latestFirst->pluck($field)->first(fn (?string $value): bool => trim((string) $value) !== '');

            if ($value !== null) {
                return $value;
            }
        }

        return __('No recipient');
    }
}
