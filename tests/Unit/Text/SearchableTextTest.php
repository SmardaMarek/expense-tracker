<?php

declare(strict_types=1);

namespace Tests\Unit\Text;

use App\Text\SearchableText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SearchableTextTest extends TestCase
{
    #[DataProvider('phrases')]
    public function test_it_finds_phrases_ignoring_case_and_diacritics(string $text, string $phrase, bool $expected): void
    {
        $this->assertSame($expected, SearchableText::containsPhrase($text, $phrase));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function phrases(): array
    {
        return [
            'diacritics and case' => ['Najem zari', 'Nájem', true],
            'merchant with a suffix' => ['NETFLIX.COM*123', 'Netflix', true],
            'beginning of a longer word' => ['Plynárenská a.s.', 'plyn', true],
            'middle of a word' => ['Pronájem', 'nájem', false],
            'whole number' => ['Firma 123456 zpráva', '123456', true],
            'part of a longer number' => ['Firma 12345678', '123456', false],
            'special characters' => ['Platba (SIPO)', '(SIPO)', true],
            'empty phrase' => ['Cokoliv', ' ', false],
        ];
    }
}
