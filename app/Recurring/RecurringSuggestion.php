<?php

declare(strict_types=1);

namespace App\Recurring;

use App\Enums\PaymentFrequency;
use App\Models\Transaction;

final readonly class RecurringSuggestion
{
    public function __construct(
        public string $key,
        public string $name,
        public PaymentFrequency $frequency,
        public int $dueDay,
        public int $payments,
        public Transaction $latest,
        public ?string $matchText,
    ) {}

    public function amount(): int
    {
        return abs($this->latest->amount);
    }
}
