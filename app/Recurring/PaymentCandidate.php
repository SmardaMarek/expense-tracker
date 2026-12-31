<?php

declare(strict_types=1);

namespace App\Recurring;

use App\Enums\TransactionType;
use App\Models\Transaction;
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

    public static function fromTransaction(Transaction $transaction): self
    {
        return new self(
            (string) $transaction->id,
            $transaction->booked_on->toImmutable(),
            $transaction->amount,
            $transaction->type,
            $transaction->counterparty_account,
            implode(' ', array_filter([$transaction->counterparty_name, $transaction->variable_symbol, $transaction->message])),
        );
    }
}
