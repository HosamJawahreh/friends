<?php

namespace App\Support;

class WebpImageValidator
{
    private const HEADER_LENGTH = 12;

    public static function isValidFile(string $path): bool
    {
        if (! is_file($path) || ! is_readable($path)) {
            return false;
        }

        $size = filesize($path);

        if ($size === false || $size < self::HEADER_LENGTH) {
            return false;
        }

        $header = file_get_contents($path, false, null, 0, self::HEADER_LENGTH);

        return is_string($header) && self::hasValidHeader($header);
    }

    public static function isValidContents(string $contents): bool
    {
        return self::hasValidHeader($contents);
    }

    private static function hasValidHeader(string $contents): bool
    {
        return strlen($contents) >= self::HEADER_LENGTH
            && substr($contents, 0, 4) === 'RIFF'
            && substr($contents, 8, 4) === 'WEBP';
    }
}
