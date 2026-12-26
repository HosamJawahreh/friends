<?php

namespace App\Support;

class SubtitleText
{
    public static function toUtf8(string $contents, ?string $languageCode = 'ar'): ?string
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }
        if (mb_check_encoding($contents, 'UTF-8')) {
            return $contents;
        }

        $encoding = match (strtolower((string) $languageCode)) {
            'ar' => 'CP1256',
            'ru', 'uk', 'bg', 'sr' => 'CP1251',
            'tr' => 'CP1254',
            'el' => 'CP1253',
            'he' => 'CP1255',
            'zh' => 'GB18030',
            'ja' => 'CP932',
            'ko' => 'CP949',
            default => 'CP1252',
        };
        $converted = iconv($encoding, 'UTF-8', $contents);

        return is_string($converted) && mb_check_encoding($converted, 'UTF-8')
            ? $converted
            : null;
    }

    public static function containsArabic(string $contents): bool
    {
        return preg_match('/\p{Arabic}/u', $contents) === 1;
    }
}
