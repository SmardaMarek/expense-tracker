<?php

declare(strict_types=1);

namespace App\Enums;

enum PaymentFrequency: string
{
    case Weekly = 'weekly';
    case Monthly = 'monthly';
    case Quarterly = 'quarterly';
    case HalfYearly = 'half_yearly';
    case Yearly = 'yearly';

    public function months(): int
    {
        return match ($this) {
            self::Weekly, self::Monthly => 1,
            self::Quarterly => 3,
            self::HalfYearly => 6,
            self::Yearly => 12,
        };
    }

    public function paymentsPerYear(): int
    {
        return match ($this) {
            self::Weekly => 52,
            self::Monthly => 12,
            self::Quarterly => 4,
            self::HalfYearly => 2,
            self::Yearly => 1,
        };
    }

    public function skipsMonths(): bool
    {
        return $this->months() > 1;
    }

    public function label(): string
    {
        return match ($this) {
            self::Weekly => __('Weekly'),
            self::Monthly => __('Monthly'),
            self::Quarterly => __('Quarterly'),
            self::HalfYearly => __('Half-yearly'),
            self::Yearly => __('Yearly'),
        };
    }
}
