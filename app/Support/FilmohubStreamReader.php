<?php

namespace App\Support;

use Psr\Http\Message\StreamInterface;
use RuntimeException;

class FilmohubStreamReader
{
    private const MAX_STREAM_SECONDS = 20;

    public function readToEnd(StreamInterface $stream, int $maximumBytes): string
    {
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        $body = '';
        $deadline = hrtime(true) + self::MAX_STREAM_SECONDS * 1_000_000_000;
        while (! $stream->eof()) {
            $remainingBytes = $maximumBytes + 1 - strlen($body);
            if ($remainingBytes <= 0) {
                throw new RuntimeException('Filmohub response exceeded the allowed size.');
            }

            $chunk = $stream->read(min(8192, $remainingBytes));
            if ($chunk === '') {
                if (hrtime(true) >= $deadline) {
                    throw new RuntimeException('Filmohub response did not finish in time.');
                }

                usleep(10_000);

                continue;
            }

            $body .= $chunk;
            if (strlen($body) > $maximumBytes) {
                throw new RuntimeException('Filmohub response exceeded the allowed size.');
            }
        }

        return $body;
    }
}
