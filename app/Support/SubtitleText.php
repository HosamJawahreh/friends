<?php

namespace App\Support;

class SubtitleText
{
    public static function toUtf8(string $contents): ?string
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        if (mb_check_encoding($contents, 'UTF-8')) {
            return $contents;
        }

        $converted = iconv('CP1256', 'UTF-8', $contents);

        return is_string($converted) && mb_check_encoding($converted, 'UTF-8')
            ? $converted
            : null;
    }

    public static function containsArabic(string $contents): bool
    {
        return preg_match('/\p{Arabic}/u', $contents) === 1;
    }
}
