<?php

declare(strict_types=1);

namespace App\Reports;

final readonly class YearlyRecurringCost
{
    public function __construct(
        public string $name,
        public string $frequency,
        public int $payments,
        public int $paid,
        public int $fullYear,
    ) {}
}
