<?php

declare(strict_types=1);

namespace App\Recurring;

use App\Models\RecurringPayment;
use Carbon\CarbonImmutable;

final readonly class RecurringState
{
    public function __construct(
        public RecurringPayment $payment,
        public int $paidAmount,
        public ?CarbonImmutable $paidOn,
        public int $dueCount,
        public int $paidCount,
    ) {}

    public function expectedCost(): int
    {
        return $this->paidAmount + $this->payment->amount * ($this->dueCount - $this->paidCount);
    }

    public function plannedAmount(): int
    {
        return $this->payment->amount * max(1, $this->dueCount);
    }

    public function isDue(): bool
    {
        return $this->dueCount > 0;
    }

    public function isPaid(): bool
    {
        return $this->isDue() && $this->paidCount === $this->dueCount;
    }

    public function isRepeated(): bool
    {
        return $this->dueCount > 1;
    }
}
