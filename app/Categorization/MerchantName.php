<?php

declare(strict_types=1);

namespace App\Categorization;

use App\Text\SearchableText;

final class MerchantName
{
    public static function simplify(string $name): string
    {
        $normalized = SearchableText::normalize($name);
        $words = preg_split('/[\s*]+/', $normalized, flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_filter($words, fn (string $word): bool => preg_match('/\d/', $word) !== 1));
    }
}
