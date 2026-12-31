<?php

declare(strict_types=1);

namespace App\Reports;

final readonly class YearlyCategory
{
    public function __construct(
        public CategoryAmount $total,
        public ?int $monthlyAverage,
        public TrendPoint $peakMonth,
        public int $peakAmount,
    ) {}
}
