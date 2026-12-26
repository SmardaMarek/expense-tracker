<?php

declare(strict_types=1);

namespace App\Statements;

use App\Enums\TransactionType;
use App\Models\Category;
use App\Models\RecurringPayment;
use App\Models\Transaction;

final readonly class PreviewRow
{
    public function __construct(
        public ParsedTransaction $transaction,
        public TransactionType $type,
        public string $importKey,
        public bool $duplicate,
        public ?RecurringPayment $recurringPayment = null,
        public ?Transaction $manual = null,
        public ?Transaction $otherSide = null,
        public bool $isHidden = false,
    ) {}

    public function isNew(): bool
    {
        return ! $this->duplicate && $this->manual === null;
    }

    public function category(): ?Category
    {
        if ($this->manual?->category !== null) {
            return $this->manual->category;
        }

        $category = $this->recurringPayment?->category;

        return $category?->archived_at === null ? $category : null;
    }

    public function counterpartyAccount(): ?string
    {
        return $this->manual?->counterparty_account ?? $this->transaction->normalizedCounterpartyAccount();
    }

    public function linkedTo(RecurringPayment $payment): self
    {
        return new self($this->transaction, $payment->kind->type(), $this->importKey, false, $payment);
    }

    public function mergedInto(Transaction $manual): self
    {
        $isUndecided = $manual->category_id === null && $manual->recurring_payment_id === null;
        $type = $isUndecided && $this->type === TransactionType::Transfer ? $this->type : $manual->type;
        $payment = $manual->recurringPayment
            ?? ($this->recurringPayment?->kind->type() === $type ? $this->recurringPayment : null);

        return new self($this->transaction, $type, $this->importKey, false, $payment, $manual, null, $manual->is_hidden);
    }

    public function transferredWith(Transaction $otherSide): self
    {
        return new self(
            $this->transaction,
            TransactionType::Transfer,
            $this->importKey,
            false,
            $this->recurringPayment,
            $this->manual,
            $otherSide,
            $this->isHidden,
        );
    }
}
