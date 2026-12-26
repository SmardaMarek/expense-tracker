<?php

declare(strict_types=1);

namespace App\Reports;

final readonly class MerchantAmount
{
    public function __construct(
        public string $name,
        public int $payments,
        public int $amount,
    ) {}
}
