<?php

namespace App\Support;

use RuntimeException;

class Mp4EmbeddedCoverExtractor
{
    private const MAX_COVER_SIZE_BYTES = 10 * 1024 * 1024;

    /**
     * @return array{extension: 'jpg'|'png'|'webp', contents: string}|null
     */
    public function extract(string $videoPath): ?array
    {
        $handle = fopen($videoPath, 'rb');

        if (! is_resource($handle)) {
            throw new RuntimeException('Unable to open the MP4 file to read its embedded cover.');
        }

        try {
            $file = fstat($handle);

            if ($file === false) {
                throw new RuntimeException('Unable to inspect the MP4 file for embedded cover art.');
            }

            return $this->findCover($handle, 0, (int) $file['size'], 0);
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     * @return array{extension: 'jpg'|'png'|'webp', contents: string}|null
     */
    private function findCover(mixed $handle, int $start, int $end, int $depth): ?array
    {
        if ($depth > 12) {
            return null;
        }

        $offset = $start;

        while ($offset + 8 <= $end) {
            $box = $this->readBox($handle, $offset, $end);

            if ($box === null) {
                return null;
            }

            if ($box['type'] === 'covr') {
                $cover = $this->readCoverData($handle, $box['payload_start'], $box['end']);

                if ($cover !== null) {
                    return $cover;
                }
            } elseif (in_array($box['type'], ['moov', 'udta', 'meta', 'ilst'], true)) {
                $childStart = $box['payload_start'] + ($box['type'] === 'meta' ? 4 : 0);
                $cover = $this->findCover($handle, $childStart, $box['end'], $depth + 1);

                if ($cover !== null) {
                    return $cover;
                }
            }

            $offset = $box['end'];
        }

        return null;
    }

    /**
     * @param  resource  $handle
     * @return array{extension: 'jpg'|'png'|'webp', contents: string}|null
     */
    private function readCoverData(mixed $handle, int $start, int $end): ?array
    {
        $offset = $start;

        while ($offset + 8 <= $end) {
            $box = $this->readBox($handle, $offset, $end);

            if ($box === null) {
                return null;
            }

            $payloadLength = $box['end'] - $box['payload_start'];

            if ($box['type'] === 'data' && $payloadLength > 8 && $payloadLength <= self::MAX_COVER_SIZE_BYTES + 8) {
                $this->seek($handle, $box['payload_start']);
                $metadata = fread($handle, 8);

                if (is_string($metadata) && strlen($metadata) === 8) {
                    $imageContents = fread($handle, $payloadLength - 8);

                    if (is_string($imageContents) && strlen($imageContents) === $payloadLength - 8) {
                        $mimeType = WebpImageValidator::isValidContents($imageContents)
                            ? 'image/webp'
                            : (new \finfo(FILEINFO_MIME_TYPE))->buffer($imageContents);
                        $extension = match ($mimeType) {
                            'image/jpeg' => 'jpg',
                            'image/png' => 'png',
                            'image/webp' => 'webp',
                            default => null,
                        };

                        if ($extension !== null) {
                            return [
                                'extension' => $extension,
                                'contents' => $imageContents,
                            ];
                        }
                    }
                }
            }

            $offset = $box['end'];
        }

        return null;
    }

    /**
     * @param  resource  $handle
     * @return array{type: string, payload_start: int, end: int}|null
     */
    private function readBox(mixed $handle, int $offset, int $parentEnd): ?array
    {
        if ($parentEnd - $offset < 8) {
            return null;
        }

        $this->seek($handle, $offset);
        $header = fread($handle, 8);

        if (! is_string($header) || strlen($header) !== 8) {
            return null;
        }

        $unpackedSize = unpack('Nsize', substr($header, 0, 4));

        if ($unpackedSize === false) {
            return null;
        }

        $size = $unpackedSize['size'];
        $type = substr($header, 4, 4);
        $headerSize = 8;

        if ($size === 1) {
            $extendedSize = fread($handle, 8);

            if (! is_string($extendedSize) || strlen($extendedSize) !== 8) {
                return null;
            }

            $parts = unpack('Nhigh/Nlow', $extendedSize);

            if ($parts === false) {
                return null;
            }

            $maximumHigh = intdiv(PHP_INT_MAX - $parts['low'], 4_294_967_296);

            if ($parts['high'] > $maximumHigh) {
                return null;
            }

            $size = ($parts['high'] * 4_294_967_296) + $parts['low'];
            $headerSize = 16;
        } elseif ($size === 0) {
            $size = $parentEnd - $offset;
        }

        if ($size < $headerSize || $size > $parentEnd - $offset) {
            return null;
        }

        return [
            'type' => $type,
            'payload_start' => $offset + $headerSize,
            'end' => $offset + $size,
        ];
    }

    /**
     * @param  resource  $handle
     */
    private function seek(mixed $handle, int $offset): void
    {
        if (fseek($handle, $offset) !== 0) {
            throw new RuntimeException('Unable to seek within the MP4 file while reading its embedded cover.');
        }
    }
}
