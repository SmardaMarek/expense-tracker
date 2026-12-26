<?php

declare(strict_types=1);

namespace App\Text;

use Illuminate\Support\Str;

final class SearchableText
{
    public static function normalize(string $text): string
    {
        return Str::lower(Str::ascii(trim($text)));
    }

    public static function containsPhrase(string $text, string $phrase): bool
    {
        $needle = self::normalize($phrase);

        if ($needle === '') {
            return false;
        }

        $startsAtWord = ctype_alnum($needle[0]) ? '(?<![a-z0-9])' : '';
        $endsWithWholeNumber = ctype_digit($needle[-1]) ? '(?![0-9])' : '';

        return preg_match('/'.$startsAtWord.preg_quote($needle, '/').$endsWithWholeNumber.'/', self::normalize($text)) === 1;
    }
}
