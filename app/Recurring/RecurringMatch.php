<?php

declare(strict_types=1);

namespace App\Recurring;

use App\Models\RecurringPayment;
use Carbon\CarbonImmutable;

final readonly class RecurringMatch
{
    public function __construct(
        public PaymentCandidate $candidate,
        public RecurringPayment $payment,
        public CarbonImmutable $period,
        public int $amountDifference,
    ) {}

    public function slot(): string
    {
        return self::slotOf($this->payment, $this->period);
    }

    public static function slotOf(RecurringPayment $payment, CarbonImmutable $period): string
    {
        return $payment->id.'|'.$period->format('Y-m-d');
    }
}
