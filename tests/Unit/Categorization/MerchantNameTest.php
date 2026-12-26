<?php

declare(strict_types=1);

namespace Tests\Unit\Categorization;

use App\Categorization\MerchantName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MerchantNameTest extends TestCase
{
    #[DataProvider('names')]
    public function test_it_drops_branch_numbers_and_codes(string $name, string $expected): void
    {
        $this->assertSame($expected, MerchantName::simplify($name));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function names(): array
    {
        return [
            'branch number' => ['ALBERT 1234 PRAHA', 'albert praha'],
            'reference code' => ['SPOTIFY.COM*123a456789', 'spotify.com'],
            'payment terminal prefix' => ['SumUp *Kavárna Růžek', 'sumup kavarna ruzek'],
            'only numbers' => ['1234', ''],
        ];
    }
}
