<?php

namespace Tests\Unit\Support;

use App\Support\WebpImageValidator;
use PHPUnit\Framework\TestCase;

class WebpImageValidatorTest extends TestCase
{
    public function test_riff_webp_signature_is_recognized_without_mime_lookup(): void
    {
        $webpHeader = 'RIFF'.pack('V', 4).'WEBP';

        self::assertTrue(WebpImageValidator::isValidContents($webpHeader));
        self::assertFalse(WebpImageValidator::isValidContents('RIFF'.pack('V', 4).'PNG '));
        self::assertFalse(WebpImageValidator::isValidContents('WEBP'));
    }
}
