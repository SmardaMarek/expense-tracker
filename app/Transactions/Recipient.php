<?php

declare(strict_types=1);

namespace App\Transactions;

use App\Categorization\MerchantName;
use App\Models\Transaction;
use App\Text\SearchableText;
use Illuminate\Support\Collection;

final class Recipient
{
    public static function key(Transaction $transaction): string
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
    public static function label(Collection $latestFirst): string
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
