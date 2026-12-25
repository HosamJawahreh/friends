<?php

namespace Tests\Feature;

use App\Support\FilmohubStreamReader;
use Psr\Http\Message\StreamInterface;
use RuntimeException;
use Tests\TestCase;

class FilmohubStreamReaderTest extends TestCase
{
    public function test_reader_collects_all_chunks_until_the_stream_is_finished(): void
    {
        $stream = \Mockery::mock(StreamInterface::class);
        $stream->shouldReceive('isSeekable')->once()->andReturn(false);
        $stream->shouldReceive('eof')->times(3)->andReturn(false, false, true);
        $stream->shouldReceive('read')->twice()->andReturn('initial-html', '<h1>Sherlock</h1>');

        $body = app(FilmohubStreamReader::class)->readToEnd($stream, 1000);

        $this->assertSame('initial-html<h1>Sherlock</h1>', $body);
    }

    public function test_reader_rejects_a_stream_that_exceeds_the_size_limit(): void
    {
        $stream = \Mockery::mock(StreamInterface::class);
        $stream->shouldReceive('isSeekable')->once()->andReturn(false);
        $stream->shouldReceive('eof')->once()->andReturn(false);
        $stream->shouldReceive('read')->once()->andReturn('larger than limit');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Filmohub response exceeded the allowed size.');

        app(FilmohubStreamReader::class)->readToEnd($stream, 10);
    }
}
