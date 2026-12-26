<?php

declare(strict_types=1);

namespace App\Recurring;

use App\Enums\TransactionType;
use Carbon\CarbonImmutable;

final readonly class PaymentCandidate
{
    public function __construct(
        public string $key,
        public CarbonImmutable $date,
        public int $amount,
        public TransactionType $type,
        public ?string $counterpartyAccount,
        public string $text,
    ) {}
}
