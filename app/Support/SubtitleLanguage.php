<?php

namespace App\Support;

class SubtitleLanguage
{
    public const LANGUAGE_NAMES = [
        'ar' => 'Arabic',
        'en' => 'English',
        'fr' => 'French',
        'de' => 'German',
        'es' => 'Spanish',
        'it' => 'Italian',
        'pt' => 'Portuguese',
        'ru' => 'Russian',
        'tr' => 'Turkish',
        'hi' => 'Hindi',
        'ja' => 'Japanese',
        'ko' => 'Korean',
        'zh' => 'Chinese',
        'nl' => 'Dutch',
        'sv' => 'Swedish',
        'pl' => 'Polish',
        'he' => 'Hebrew',
        'el' => 'Greek',
        'id' => 'Indonesian',
        'th' => 'Thai',
        'uk' => 'Ukrainian',
        'fa' => 'Persian',
        'ro' => 'Romanian',
        'cs' => 'Czech',
        'hu' => 'Hungarian',
        'da' => 'Danish',
        'fi' => 'Finnish',
        'no' => 'Norwegian',
        'sr' => 'Serbian',
        'hr' => 'Croatian',
        'bn' => 'Bengali',
        'ur' => 'Urdu',
        'vi' => 'Vietnamese',
        'ms' => 'Malay',
    ];

    private const LANGUAGE_TAGS = [
        'ar' => 'ara',
        'en' => 'eng',
        'fr' => 'fra',
        'de' => 'deu',
        'es' => 'spa',
        'it' => 'ita',
        'pt' => 'por',
        'ru' => 'rus',
        'tr' => 'tur',
        'hi' => 'hin',
        'ja' => 'jpn',
        'ko' => 'kor',
        'zh' => 'zho',
        'nl' => 'nld',
        'sv' => 'swe',
        'pl' => 'pol',
        'he' => 'heb',
        'el' => 'ell',
        'id' => 'ind',
        'th' => 'tha',
        'uk' => 'ukr',
        'fa' => 'fas',
        'ro' => 'ron',
        'cs' => 'ces',
        'hu' => 'hun',
        'da' => 'dan',
        'fi' => 'fin',
        'no' => 'nor',
        'sr' => 'srp',
        'hr' => 'hrv',
        'bn' => 'ben',
        'ur' => 'urd',
        'vi' => 'vie',
        'ms' => 'msa',
    ];

    private const LANGUAGE_ALIASES = [
        'cze' => 'cs',
        'chi' => 'zh',
        'dut' => 'nl',
        'fre' => 'fr',
        'ger' => 'de',
        'gre' => 'el',
        'may' => 'ms',
        'per' => 'fa',
        'rum' => 'ro',
    ];

    public static function normalize(?string $language): ?string
    {
        $language = strtolower(trim((string) $language));
        $language = explode('-', str_replace('_', '-', $language), 2)[0];

        if (array_key_exists($language, self::LANGUAGE_NAMES)) {
            return $language;
        }

        if (isset(self::LANGUAGE_ALIASES[$language])) {
            return self::LANGUAGE_ALIASES[$language];
        }

        $languageCode = array_search($language, self::LANGUAGE_TAGS, true);

        return is_string($languageCode) ? $languageCode : null;
    }

    public static function iso639Tag(?string $language): ?string
    {
        $languageCode = self::normalize($language);

        return $languageCode === null ? null : self::LANGUAGE_TAGS[$languageCode];
    }
}
