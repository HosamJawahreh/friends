<?php

namespace App\Support;

use ErrorException;
use GdImage;
use RuntimeException;
use ValueError;

class PosterArtworkGenerator
{
    private const WIDTH = 1280;

    private const HEIGHT = 720;

    private const MAX_IMAGE_PIXELS = 40_000_000;

    /**
     * @return array{extension: 'jpg'|'png'|'webp', contents: string}
     */
    public function convertToWebp(string $contents): array
    {
        $this->ensureWebpSupport();

        $imageInfo = getimagesizefromstring($contents);

        if ($imageInfo === false || $imageInfo[0] * $imageInfo[1] > self::MAX_IMAGE_PIXELS) {
            throw new RuntimeException('The embedded cover is not a supported image or exceeds the safe image size.');
        }

        try {
            $image = imagecreatefromstring($contents);
        } catch (ErrorException|ValueError $exception) {
            throw new RuntimeException('Unable to decode the embedded cover image.', previous: $exception);
        }

        if ($image === false) {
            throw new RuntimeException('Unable to decode the embedded cover image.');
        }

        try {
            $width = imagesx($image);
            $height = imagesy($image);
            $scale = min(1, 1600 / max($width, $height));

            if ($scale < 1) {
                $resized = imagecreatetruecolor(
                    max(1, (int) round($width * $scale)),
                    max(1, (int) round($height * $scale)),
                );

                if ($resized === false) {
                    throw new RuntimeException('Unable to resize the embedded cover image.');
                }

                imagealphablending($resized, false);
                imagesavealpha($resized, true);
                imagecopyresampled(
                    $resized,
                    $image,
                    0,
                    0,
                    0,
                    0,
                    imagesx($resized),
                    imagesy($resized),
                    $width,
                    $height,
                );
                imagedestroy($image);
                $image = $resized;
            }

            $mimeType = WebpImageValidator::isValidContents($contents)
                ? 'image/webp'
                : (new \finfo(FILEINFO_MIME_TYPE))->buffer($contents);
            $extension = match ($mimeType) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                default => throw new RuntimeException('The embedded cover uses an unsupported image format.'),
            };

            return [
                'extension' => $extension,
                'contents' => $this->encodeWebp($image),
            ];
        } finally {
            imagedestroy($image);
        }
    }

    /**
     * @param  array{type: 'episode'|'movie', title: string, season_number?: int, episode_number?: int}  $details
     */
    public function generateBranded(string $posterPath, array $details): ?string
    {
        try {
            $this->ensureWebpSupport();
        } catch (RuntimeException $exception) {
            return $exception->getMessage();
        }

        $width = self::WIDTH;
        $height = self::HEIGHT;
        $canvas = imagecreatetruecolor($width, $height);

        if ($canvas === false) {
            return 'Unable to create a poster canvas.';
        }

        try {
            $this->drawBackground($canvas, $details['type'], $width, $height);
            $this->drawOverlay($canvas, $details['type'], $width, $height);
            $this->drawBranding($canvas);

            if ($details['type'] === 'episode') {
                $this->drawSeasonArtwork($canvas, $details['season_number'] ?? 1);
                $eyebrow = sprintf(
                    'SEASON %02d  ·  EPISODE %02d',
                    $details['season_number'] ?? 1,
                    $details['episode_number'] ?? 1,
                );
                $footer = 'FRIENDS TV  ·  YOUR PRIVATE LIBRARY';
            } else {
                $eyebrow = 'MOVIE NIGHT  ·  PRIVATE COLLECTION';
                $footer = 'FRIENDS TV  ·  YOUR PRIVATE LIBRARY';
            }

            $gold = imagecolorallocate($canvas, 247, 201, 72);
            $white = imagecolorallocate($canvas, 249, 246, 239);
            $muted = imagecolorallocate($canvas, 211, 205, 196);
            if ($details['type'] === 'movie') {
                $this->drawText($canvas, $eyebrow, 76, 420, 18, $gold, false);
                $this->drawMovieTitle($canvas, $details['title'], $white);
                $this->drawText($canvas, $footer, 76, 650, 14, $muted, false);
            } else {
                $this->drawText($canvas, $eyebrow, 76, 338, 19, $gold, false);
                $this->drawTitle($canvas, $details['title'], $white);
                $this->drawText($canvas, $footer, 76, 650, 14, $muted, false);
            }

            return $this->saveWebp($canvas, $posterPath);
        } finally {
            imagedestroy($canvas);
        }
    }

    public function convertToPortraitWebp(string $contents, int $width = 800, int $height = 1200): array
    {
        $this->ensureWebpSupport();
        $imageInfo = getimagesizefromstring($contents);

        if ($imageInfo === false || $imageInfo[0] * $imageInfo[1] > self::MAX_IMAGE_PIXELS) {
            throw new RuntimeException('The cover is not a supported image or exceeds the safe image size.');
        }

        $source = imagecreatefromstring($contents);

        if ($source === false) {
            throw new RuntimeException('Unable to decode the cover image.');
        }

        try {
            $sourceWidth = imagesx($source);
            $sourceHeight = imagesy($source);
            $targetRatio = $width / $height;
            $sourceRatio = $sourceWidth / $sourceHeight;

            if ($sourceRatio > $targetRatio) {
                $cropWidth = (int) round($sourceHeight * $targetRatio);
                $cropX = (int) round(($sourceWidth - $cropWidth) / 2);
                $cropY = 0;
            } else {
                $cropHeight = (int) round($sourceWidth / $targetRatio);
                $cropX = 0;
                $cropY = (int) round(($sourceHeight - $cropHeight) / 2);
                $cropWidth = $sourceWidth;
            }

            $canvas = imagecreatetruecolor($width, $height);

            if ($canvas === false) {
                throw new RuntimeException('Unable to create the portrait poster canvas.');
            }

            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagecopyresampled(
                $canvas,
                $source,
                0,
                0,
                $cropX,
                $cropY,
                $width,
                $height,
                $sourceRatio > $targetRatio ? $cropWidth : $sourceWidth,
                $sourceRatio > $targetRatio ? $sourceHeight : $cropHeight,
            );

            $encoded = $this->encodeWebp($canvas);
            imagedestroy($canvas);

            return [
                'extension' => 'webp',
                'contents' => $encoded,
            ];
        } finally {
            imagedestroy($source);
        }
    }

    private function ensureWebpSupport(): void
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagewebp')) {
            throw new RuntimeException('PHP GD with WebP support is required to generate private posters.');
        }
    }

    private function encodeWebp(GdImage $image): string
    {
        ob_start();

        try {
            if (! imagewebp($image, null, 86)) {
                throw new RuntimeException('Unable to encode the embedded cover as WebP.');
            }

            $contents = ob_get_contents();

            if (! is_string($contents) || $contents === '') {
                throw new RuntimeException('WebP encoding produced an empty embedded cover.');
            }

            return $contents;
        } finally {
            ob_end_clean();
        }
    }

    private function drawBackground(GdImage $canvas, string $type, int $width, int $height): void
    {
        $backgroundPath = public_path(
            $type === 'episode'
                ? 'images/hero/central-perk-living-room.webp'
                : 'images/backgrounds/new-york-city.webp',
        );
        $background = $this->loadImage($backgroundPath);

        if ($background === null) {
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 24, 21, 20));

            return;
        }

        $sourceWidth = imagesx($background);
        $sourceHeight = imagesy($background);
        $sourceRatio = $sourceWidth / $sourceHeight;
        $targetRatio = $width / $height;

        if ($sourceRatio > $targetRatio) {
            $cropWidth = (int) round($sourceHeight * $targetRatio);
            $sourceX = (int) round(($sourceWidth - $cropWidth) / 2);
            $sourceY = 0;
        } else {
            $cropHeight = (int) round($sourceWidth / $targetRatio);
            $sourceX = 0;
            $sourceY = (int) round(($sourceHeight - $cropHeight) / 2);
            $sourceHeight = $cropHeight;
        }

        imagecopyresampled(
            $canvas,
            $background,
            0,
            0,
            $sourceX,
            $sourceY,
            $width,
            $height,
            $sourceRatio > $targetRatio ? $cropWidth : $sourceWidth,
            $sourceHeight,
        );
        imagedestroy($background);
    }

    private function drawOverlay(GdImage $canvas, string $type, int $width, int $height): void
    {
        for ($x = 0; $x < $width; $x += 8) {
            $alpha = (int) round(30 + ($x / $width * 75));
            $color = imagecolorallocatealpha($canvas, 8, 8, 10, $alpha);
            imagefilledrectangle($canvas, $x, 0, min($width, $x + 7), $height, $color);
        }

        $bottomShade = imagecolorallocatealpha($canvas, 5, 5, 6, 48);
        $bottomStart = (int) round($height * ($height === 1200 ? .58 : .82));
        imagefilledrectangle($canvas, 0, $bottomStart, $width, $height, $bottomShade);
        $accent = imagecolorallocate($canvas, 247, 201, 72);
        if ($type === 'movie') {
            imagefilledrectangle($canvas, 76, 448, 82, 598, $accent);
        } else {
            imagefilledrectangle($canvas, 76, 366, 82, 502, $accent);
        }
    }

    private function drawBranding(GdImage $canvas): void
    {
        $logo = $this->loadImage(public_path('images/branding/friends-tv-logo-compact.webp'));

        if ($logo !== null) {
            $targetWidth = 250;
            $targetHeight = (int) round($targetWidth * imagesy($logo) / imagesx($logo));
            imagealphablending($canvas, true);
            imagecopyresampled($canvas, $logo, 76, 68, 0, 0, $targetWidth, $targetHeight, imagesx($logo), imagesy($logo));
            imagedestroy($logo);

            return;
        }

        $white = imagecolorallocate($canvas, 249, 246, 239);
        $this->drawText($canvas, 'FRIENDS TV', 76, 105, 28, $white, true);
    }

    private function drawSeasonArtwork(GdImage $canvas, int $seasonNumber): void
    {
        $seasonNumber = max(1, min(10, $seasonNumber));
        $seasonPath = public_path(sprintf('images/seasons/season-%02d.jpg', $seasonNumber));
        $artwork = $this->loadImage($seasonPath);

        if ($artwork === null) {
            return;
        }

        $x = 946;
        $y = 120;
        $width = 256;
        $height = 384;
        $shadow = imagecolorallocatealpha($canvas, 0, 0, 0, 28);
        $border = imagecolorallocatealpha($canvas, 255, 255, 255, 90);
        imagefilledrectangle($canvas, $x - 11, $y - 11, $x + $width + 11, $y + $height + 11, $shadow);
        imagecopyresampled($canvas, $artwork, $x, $y, 0, 0, $width, $height, imagesx($artwork), imagesy($artwork));
        imagerectangle($canvas, $x - 1, $y - 1, $x + $width, $y + $height, $border);
        imagedestroy($artwork);
    }

    private function drawTitle(GdImage $canvas, string $title, int $color): void
    {
        $title = mb_substr(trim($title) !== '' ? trim($title) : 'A favorite moment', 0, 72);
        $lines = array_slice(explode("\n", wordwrap($title, 26, "\n", true)), 0, 3);
        $fontPath = $this->fontPath(true);

        foreach ($lines as $index => $line) {
            $this->drawText($canvas, $line, 105, 414 + ($index * 62), 48, $color, true, $fontPath);
        }
    }

    private function drawMovieTitle(GdImage $canvas, string $title, int $color): void
    {
        $title = mb_substr(trim($title) !== '' ? trim($title) : 'Movie night', 0, 72);
        $lines = array_slice(explode("\n", wordwrap($title, 26, "\n", true)), 0, 3);
        $fontPath = $this->fontPath(true);

        foreach ($lines as $index => $line) {
            $this->drawText($canvas, $line, 105, 474 + ($index * 58), 44, $color, true, $fontPath);
        }
    }

    private function drawText(
        GdImage $canvas,
        string $text,
        int $x,
        int $y,
        int $size,
        int $color,
        bool $serif,
        ?string $fontPath = null,
    ): void {
        $fontPath ??= $this->fontPath($serif);

        if ($fontPath !== null && function_exists('imagettftext')) {
            imagettftext($canvas, $size, 0, $x, $y, $color, $fontPath, $text);

            return;
        }

        imagestring($canvas, 5, $x, $y - 15, mb_convert_encoding($text, 'ISO-8859-1', 'UTF-8'), $color);
    }

    private function fontPath(bool $serif): ?string
    {
        $candidates = $serif
            ? [
                '/usr/share/fonts/truetype/dejavu/DejaVuSerif.ttf',
                '/usr/share/fonts/truetype/liberation2/LiberationSerif-Regular.ttf',
                '/usr/share/fonts/truetype/noto/NotoSerif-Regular.ttf',
            ]
            : [
                '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
                '/usr/share/fonts/truetype/liberation2/LiberationSans-Regular.ttf',
                '/usr/share/fonts/truetype/noto/NotoSans-Regular.ttf',
            ];

        foreach ($candidates as $fontPath) {
            try {
                if (is_file($fontPath) && is_readable($fontPath)) {
                    return $fontPath;
                }
            } catch (ErrorException) {
                continue;
            }
        }

        return null;
    }

    private function loadImage(string $path): ?GdImage
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        if (! is_string($contents)) {
            return null;
        }

        $imageInfo = getimagesizefromstring($contents);

        if ($imageInfo === false || $imageInfo[0] * $imageInfo[1] > self::MAX_IMAGE_PIXELS) {
            return null;
        }

        try {
            $image = imagecreatefromstring($contents);
        } catch (ErrorException|ValueError) {
            return null;
        }

        return $image === false ? null : $image;
    }

    private function saveWebp(GdImage $image, string $posterPath): ?string
    {
        $posterDirectory = dirname($posterPath);

        if (! is_dir($posterDirectory) && ! mkdir($posterDirectory, 0755, true) && ! is_dir($posterDirectory)) {
            return 'Unable to create the branded poster directory.';
        }

        $temporaryPath = tempnam($posterDirectory, '.friends-branded-poster-');

        if ($temporaryPath === false) {
            return 'Unable to create a temporary branded poster.';
        }

        if (! imagewebp($image, $temporaryPath, 86)) {
            $cleanupError = $this->discardTemporaryFile($temporaryPath);

            return 'Unable to encode the branded poster as WebP.'.($cleanupError === null ? '' : ' '.$cleanupError);
        }

        if (! WebpImageValidator::isValidFile($temporaryPath)) {
            $cleanupError = $this->discardTemporaryFile($temporaryPath);

            return 'GD reported success but the branded poster does not have a valid WebP signature.'.
                ($cleanupError === null ? '' : ' '.$cleanupError);
        }

        if (! rename($temporaryPath, $posterPath)) {
            $cleanupError = $this->discardTemporaryFile($temporaryPath);

            return 'Unable to save the generated branded poster.'.($cleanupError === null ? '' : ' '.$cleanupError);
        }

        return null;
    }

    private function discardTemporaryFile(string $path): ?string
    {
        if (is_file($path) && ! unlink($path)) {
            return 'Unable to remove the temporary branded poster image.';
        }

        return null;
    }
}
