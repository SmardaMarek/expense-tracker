<?php

declare(strict_types=1);

namespace App\Transactions;

use App\Models\Transaction;
use Illuminate\Support\Collection;

final readonly class TransactionListResult
{
    /**
     * @param  Collection<int, Transaction>  $transactions
     */
    public function __construct(
        public Collection $transactions,
        public bool $capped,
    ) {}
}
