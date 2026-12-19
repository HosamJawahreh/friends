<?php

namespace Tests\Unit\Support;

use App\Support\EpisodePosterGenerator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class EpisodePosterGeneratorTest extends TestCase
{
    private array $temporaryDirectories = [];

    public function test_it_saves_a_cover_generated_by_ffmpeg(): void
    {
        $directory = $this->createTemporaryDirectory();
        $ffmpegBinary = $this->createFakeFfmpeg($directory, "file_put_contents(end(\$argv), 'cover-frame');");
        $posterPath = $directory.'/episode.poster.webp';

        $error = (new EpisodePosterGenerator)->generate($ffmpegBinary, $directory.'/episode.mp4', $posterPath);

        self::assertNull($error);
        self::assertSame('cover-frame', file_get_contents($posterPath));
    }

    public function test_it_reports_ffmpeg_errors_without_leaving_a_partial_cover(): void
    {
        $directory = $this->createTemporaryDirectory();
        $ffmpegBinary = $this->createFakeFfmpeg($directory, "fwrite(STDERR, 'frame extraction failed'); exit(1);");
        $posterPath = $directory.'/episode.poster.webp';

        $error = (new EpisodePosterGenerator)->generate($ffmpegBinary, $directory.'/episode.mp4', $posterPath);

        self::assertSame('frame extraction failed', $error);
        self::assertFileDoesNotExist($posterPath);
        self::assertSame([], glob($directory.'/.friends-poster-*') ?: []);
    }

    public function test_it_does_not_replace_an_existing_cover(): void
    {
        $directory = $this->createTemporaryDirectory();
        $posterPath = $directory.'/episode.poster.webp';
        file_put_contents($posterPath, 'existing cover');

        $error = (new EpisodePosterGenerator)->generate(
            $directory.'/missing-ffmpeg',
            $directory.'/episode.mp4',
            $posterPath,
        );

        self::assertNull($error);
        self::assertSame('existing cover', file_get_contents($posterPath));
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            foreach (array_merge(glob($directory.'/*') ?: [], glob($directory.'/.*') ?: []) as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }

            rmdir($directory);
        }

        parent::tearDown();
    }

    private function createTemporaryDirectory(): string
    {
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'friends-poster-'.bin2hex(random_bytes(6));

        if (! mkdir($directory, 0700, true)) {
            throw new RuntimeException('Unable to create the episode-poster test directory.');
        }

        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    private function createFakeFfmpeg(string $directory, string $script): string
    {
        $binary = $directory.'/ffmpeg';
        $contents = "#!/usr/bin/env php\n<?php\n{$script}\n";

        if (file_put_contents($binary, $contents) === false || ! chmod($binary, 0700)) {
            throw new RuntimeException('Unable to create the fake FFmpeg executable.');
        }

        return $binary;
    }
}
