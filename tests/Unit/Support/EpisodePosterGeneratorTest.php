<?php

namespace Tests\Unit\Support;

use App\Support\EpisodePosterGenerator;
use App\Support\WebpImageValidator;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class EpisodePosterGeneratorTest extends TestCase
{
    private array $temporaryDirectories = [];

    public function test_frame_generation_writes_valid_webp_without_shell_interpolation(): void
    {
        $directory = $this->createTemporaryDirectory();
        $binary = $this->createFakeFfmpeg(
            $directory,
            "file_put_contents(end(\$argv), base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/v89WAAAAA=='));",
        );
        $posterPath = $directory.'/episode poster.webp';

        $error = (new EpisodePosterGenerator)->generate($binary, $directory.'/episode file.mp4', $posterPath);

        self::assertNull($error);
        self::assertTrue(WebpImageValidator::isValidFile($posterPath));
    }

    public function test_ffmpeg_failures_are_reported_and_temporary_files_are_removed(): void
    {
        $directory = $this->createTemporaryDirectory();
        $binary = $this->createFakeFfmpeg($directory, "fwrite(STDERR, 'frame extraction failed'); exit(1);");
        $posterPath = $directory.'/episode.poster.webp';

        $error = (new EpisodePosterGenerator)->generate($binary, $directory.'/episode.mp4', $posterPath);

        self::assertSame('frame extraction failed', $error);
        self::assertFileDoesNotExist($posterPath);
        self::assertSame([], glob($directory.'/.friends-poster-*') ?: []);
    }

    public function test_existing_webp_posters_are_not_replaced(): void
    {
        $directory = $this->createTemporaryDirectory();
        $posterPath = $directory.'/episode.poster.webp';
        $existingPoster = base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/v89WAAAAA==', true);
        file_put_contents($posterPath, $existingPoster);

        $error = (new EpisodePosterGenerator)->generate(
            $directory.'/missing-ffmpeg',
            $directory.'/episode.mp4',
            $posterPath,
        );

        self::assertNull($error);
        self::assertSame($existingPoster, file_get_contents($posterPath));
    }

    public function test_force_refresh_replaces_an_existing_webp_poster(): void
    {
        $directory = $this->createTemporaryDirectory();
        $binary = $this->createFakeFfmpeg(
            $directory,
            '$poster = end($argv); $image = imagecreatetruecolor(12, 12); $color = imagecolorallocate($image, 0, 255, 0); imagefill($image, 0, 0, $color); imagewebp($image, $poster); imagedestroy($image);',
        );
        $posterPath = $directory.'/episode.poster.webp';
        $existingPoster = base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/v89WAAAAA==', true);
        file_put_contents($posterPath, $existingPoster);

        $error = (new EpisodePosterGenerator)->generate(
            $binary,
            $directory.'/episode.mp4',
            $posterPath,
            true,
        );

        self::assertNull($error);
        self::assertTrue(WebpImageValidator::isValidFile($posterPath));
        self::assertNotSame($existingPoster, file_get_contents($posterPath));
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryDirectories as $directory) {
            foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $file) {
                if ($file->isFile()) {
                    unlink($file->getPathname());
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
            throw new RuntimeException('Unable to create the poster-generator test directory.');
        }

        $this->temporaryDirectories[] = $directory;

        return $directory;
    }

    private function createFakeFfmpeg(string $directory, string $script): string
    {
        $binary = $directory.'/fake ffmpeg';
        $contents = "#!/usr/bin/env php\n<?php\n{$script}\n";

        if (file_put_contents($binary, $contents) === false || ! chmod($binary, 0700)) {
            throw new RuntimeException('Unable to create the fake FFmpeg executable.');
        }

        return $binary;
    }
}
