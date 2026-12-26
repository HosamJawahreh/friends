<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SubtitleAwareMediaDownloadTest extends TestCase
{
    use RefreshDatabase;

    public function test_selected_subtitles_are_embedded_without_reencoding_or_storing_duplicate_video_files(): void
    {
        Storage::fake('local');
        [$ffmpeg, $ffprobe] = $this->mediaBinaries();
        config([
            'services.ffmpeg_binary' => $ffmpeg,
            'services.ffprobe_binary' => $ffprobe,
        ]);

        $sourcePath = 'movies/test-movie.mp4';
        $absoluteSourcePath = Storage::disk('local')->path($sourcePath);
        Storage::disk('local')->makeDirectory('movies');
        $this->createSampleVideo($ffmpeg, $absoluteSourcePath);
        $sourceHash = hash_file('sha256', $absoluteSourcePath);
        $originalStreams = $this->probe($ffprobe, $absoluteSourcePath)['streams'];

        $movie = Movie::query()->create([
            'title' => 'Test Movie',
            'filename' => 'test-movie.mp4',
            'disk_path' => $sourcePath,
            'file_size_bytes' => filesize($absoluteSourcePath),
            'subtitle_path' => 'movies/test-movie.ar.srt',
            'subtitle_language' => 'ar',
            'is_available' => true,
        ]);
        $arabicPath = 'movies/test-movie.ar.srt';
        $russianPath = 'user-subtitles/movie/'.$movie->id.'/test-movie.ru.srt';
        Storage::disk('local')->put($arabicPath, "1\n00:00:00,200 --> 00:00:00,800\nمرحبا\n");
        Storage::disk('local')->put($russianPath, "1\n00:00:00,200 --> 00:00:00,800\nПривет\n");
        $russianTrack = $movie->subtitleTracks()->create([
            'language' => 'ru',
            'language_name' => 'Russian',
            'label' => 'Russian subtitles',
            'disk_path' => $russianPath,
            'subtitle_format' => 'srt',
            'validation_status' => 'validated',
            'content_hash' => hash('sha256', "1\n00:00:00,200 --> 00:00:00,800\nПривет\n"),
        ]);
        $user = User::factory()->create();

        foreach ([
            ['choice' => 'legacy', 'language' => 'ara', 'filename' => 'test-movie-ar.mp4'],
            ['choice' => 'track-'.$russianTrack->id, 'language' => 'rus', 'filename' => 'test-movie-ru.mp4'],
        ] as $subtitle) {
            $response = $this->actingAs($user)
                ->get(route('movies.download', $movie).'?subtitle='.$subtitle['choice'])
                ->assertOk()
                ->assertHeader('Content-Type', 'video/mp4')
                ->assertStreamed();
            $this->assertStringContainsString(
                'filename='.$subtitle['filename'],
                (string) $response->headers->get('Content-Disposition'),
            );

            $downloadedBytes = $response->streamedContent();
            $this->assertNotSame('', $downloadedBytes);
            $downloadPath = tempnam(sys_get_temp_dir(), 'friends-test-download-');
            $this->assertNotFalse($downloadPath);
            file_put_contents($downloadPath, $downloadedBytes);

            try {
                $downloadStreams = $this->probe($ffprobe, $downloadPath)['streams'];
            } finally {
                unlink($downloadPath);
            }
            $originalAudioVideoStreams = array_values(array_map(
                static fn (array $stream): array => [
                    'codec_type' => $stream['codec_type'],
                    'codec_name' => $stream['codec_name'],
                ],
                array_filter(
                    $originalStreams,
                    static fn (array $stream): bool => in_array($stream['codec_type'], ['video', 'audio'], true),
                ),
            ));
            $downloadAudioVideoStreams = array_values(array_map(
                static fn (array $stream): array => [
                    'codec_type' => $stream['codec_type'],
                    'codec_name' => $stream['codec_name'],
                ],
                array_filter(
                    $downloadStreams,
                    static fn (array $stream): bool => in_array($stream['codec_type'], ['video', 'audio'], true),
                ),
            ));
            $subtitleStreams = array_values(array_filter(
                $downloadStreams,
                static fn (array $stream): bool => $stream['codec_type'] === 'subtitle',
            ));

            $this->assertSame($originalAudioVideoStreams, $downloadAudioVideoStreams);
            $this->assertCount(1, $subtitleStreams);
            $this->assertSame('mov_text', $subtitleStreams[0]['codec_name']);
            $this->assertSame($subtitle['language'], $subtitleStreams[0]['tags']['language'] ?? null);
            $this->assertSame($sourceHash, hash_file('sha256', $absoluteSourcePath));
        }

        $this->assertEqualsCanonicalizing(
            [$sourcePath, $arabicPath, $russianPath],
            Storage::disk('local')->allFiles(),
        );
        $this->assertDatabaseCount('movies', 1);
    }

    public function test_english_original_subtitles_are_embedded_with_the_correct_language_tag(): void
    {
        Storage::fake('local');
        [$ffmpeg, $ffprobe] = $this->mediaBinaries();
        config([
            'services.ffmpeg_binary' => $ffmpeg,
            'services.ffprobe_binary' => $ffprobe,
        ]);

        $sourcePath = 'movies/test-movie.mp4';
        $absoluteSourcePath = Storage::disk('local')->path($sourcePath);
        Storage::disk('local')->makeDirectory('movies');
        $this->createSampleVideo($ffmpeg, $absoluteSourcePath);
        $sourceHash = hash_file('sha256', $absoluteSourcePath);
        $originalStreams = $this->probe($ffprobe, $absoluteSourcePath)['streams'];
        $subtitlePath = 'movies/test-movie.en.srt';
        Storage::disk('local')->put($subtitlePath, "1\n00:00:00,200 --> 00:00:00,800\nHello\n");
        $movie = Movie::query()->create([
            'title' => 'Test Movie',
            'filename' => 'test-movie.mp4',
            'disk_path' => $sourcePath,
            'file_size_bytes' => filesize($absoluteSourcePath),
            'subtitle_path' => $subtitlePath,
            'subtitle_language' => 'eng',
            'is_available' => true,
        ]);

        $response = $this->actingAs(User::factory()->create())
            ->get(route('movies.download', $movie).'?subtitle=legacy')
            ->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertStreamed();
        $downloadedBytes = $response->streamedContent();
        $downloadPath = tempnam(sys_get_temp_dir(), 'friends-test-download-');
        $this->assertNotFalse($downloadPath);
        file_put_contents($downloadPath, $downloadedBytes);

        try {
            $downloadStreams = $this->probe($ffprobe, $downloadPath)['streams'];
        } finally {
            unlink($downloadPath);
        }

        $originalAudioVideoStreams = array_values(array_map(
            static fn (array $stream): array => [
                'codec_type' => $stream['codec_type'],
                'codec_name' => $stream['codec_name'],
            ],
            array_filter(
                $originalStreams,
                static fn (array $stream): bool => in_array($stream['codec_type'], ['video', 'audio'], true),
            ),
        ));
        $downloadAudioVideoStreams = array_values(array_map(
            static fn (array $stream): array => [
                'codec_type' => $stream['codec_type'],
                'codec_name' => $stream['codec_name'],
            ],
            array_filter(
                $downloadStreams,
                static fn (array $stream): bool => in_array($stream['codec_type'], ['video', 'audio'], true),
            ),
        ));
        $subtitleStreams = array_values(array_filter(
            $downloadStreams,
            static fn (array $stream): bool => $stream['codec_type'] === 'subtitle',
        ));

        $this->assertSame($originalAudioVideoStreams, $downloadAudioVideoStreams);
        $this->assertCount(1, $subtitleStreams);
        $this->assertSame('eng', $subtitleStreams[0]['tags']['language'] ?? null);
        $this->assertSame($sourceHash, hash_file('sha256', $absoluteSourcePath));
        $expectedFiles = [$sourcePath, $subtitlePath];
        $actualFiles = Storage::disk('local')->allFiles();
        sort($expectedFiles);
        sort($actualFiles);
        $this->assertSame($expectedFiles, $actualFiles);
    }

    public function test_downloading_without_subtitles_returns_the_unchanged_master_media(): void
    {
        Storage::fake('local');
        [$ffmpeg, $ffprobe] = $this->mediaBinaries();
        config([
            'services.ffmpeg_binary' => $ffmpeg,
            'services.ffprobe_binary' => $ffprobe,
        ]);

        $sourcePath = 'movies/test-movie.mp4';
        $absoluteSourcePath = Storage::disk('local')->path($sourcePath);
        Storage::disk('local')->makeDirectory('movies');
        $this->createSampleVideo($ffmpeg, $absoluteSourcePath);
        $sourceContents = file_get_contents($absoluteSourcePath);
        $movie = Movie::query()->create([
            'title' => 'Test Movie',
            'filename' => 'test-movie.mp4',
            'disk_path' => $sourcePath,
            'file_size_bytes' => filesize($absoluteSourcePath),
            'is_available' => true,
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.download', $movie).'?subtitle=off')
            ->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertStreamedContent($sourceContents);

        $this->assertSame($sourceContents, file_get_contents($absoluteSourcePath));
        $this->assertSame([$sourcePath], Storage::disk('local')->allFiles());
    }

    public function test_unsupported_container_reports_embedding_failure_without_returning_an_alternate_video(): void
    {
        Storage::fake('local');
        [$ffmpeg, $ffprobe] = $this->mediaBinaries();
        config([
            'services.ffmpeg_binary' => $ffmpeg,
            'services.ffprobe_binary' => $ffprobe,
        ]);

        $sourcePath = 'movies/test-movie.mkv';
        $absoluteSourcePath = Storage::disk('local')->path($sourcePath);
        $this->createSampleVideo($ffmpeg, $absoluteSourcePath);
        $sourceContents = file_get_contents($absoluteSourcePath);
        $movie = Movie::query()->create([
            'title' => 'Test Movie',
            'filename' => 'test-movie.mkv',
            'disk_path' => $sourcePath,
            'file_size_bytes' => filesize($absoluteSourcePath),
            'subtitle_path' => 'movies/test-movie.ar.srt',
            'subtitle_language' => 'ar',
            'is_available' => true,
        ]);
        Storage::disk('local')->put(
            'movies/test-movie.ar.srt',
            "1\n00:00:00,200 --> 00:00:00,800\nمرحبا\n",
        );

        $this->actingAs(User::factory()->create())
            ->get(route('movies.download', $movie).'?subtitle=legacy')
            ->assertRedirect(route('movies.show', $movie))
            ->assertSessionHas(
                'subtitle_download_error',
                'The selected subtitle cannot be safely embedded in this video container. No alternate version was downloaded.',
            );
        $failurePage = $this->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('The selected subtitle cannot be safely embedded in this video container.', false);
        $this->assertSame(1, preg_match('/<option value="legacy"[^>]*selected/', $failurePage->getContent()));

        $this->assertSame($sourceContents, file_get_contents($absoluteSourcePath));
        $this->assertEqualsCanonicalizing(
            [$sourcePath, 'movies/test-movie.ar.srt'],
            Storage::disk('local')->allFiles(),
        );
    }

    public function test_ffmpeg_start_failure_returns_a_friendly_error_without_creating_a_video_copy(): void
    {
        Storage::fake('local');
        [$ffmpeg, $ffprobe] = $this->mediaBinaries();
        config([
            'services.ffmpeg_binary' => '/usr/bin/false',
            'services.ffprobe_binary' => $ffprobe,
        ]);

        $sourcePath = 'movies/test-movie.mp4';
        $absoluteSourcePath = Storage::disk('local')->path($sourcePath);
        Storage::disk('local')->makeDirectory('movies');
        $this->createSampleVideo($ffmpeg, $absoluteSourcePath);
        $sourceHash = hash_file('sha256', $absoluteSourcePath);
        $movie = Movie::query()->create([
            'title' => 'Test Movie',
            'filename' => 'test-movie.mp4',
            'disk_path' => $sourcePath,
            'file_size_bytes' => filesize($absoluteSourcePath),
            'subtitle_path' => 'movies/test-movie.ar.srt',
            'subtitle_language' => 'ar',
            'is_available' => true,
        ]);
        Storage::disk('local')->put(
            'movies/test-movie.ar.srt',
            "1\n00:00:00,200 --> 00:00:00,800\nمرحبا\n",
        );

        $this->actingAs(User::factory()->create())
            ->get(route('movies.download', $movie).'?subtitle=legacy')
            ->assertRedirect(route('movies.show', $movie))
            ->assertSessionHas(
                'subtitle_download_error',
                'The selected subtitle could not be embedded while preserving the original audio and video. No alternate version was downloaded.',
            );

        $this->assertSame($sourceHash, hash_file('sha256', $absoluteSourcePath));
        $this->assertEqualsCanonicalizing(
            [$sourcePath, 'movies/test-movie.ar.srt'],
            Storage::disk('local')->allFiles(),
        );
    }

    public function test_an_invalid_selected_track_returns_not_found_instead_of_a_different_download(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('movies/test-movie.mp4', 'test source');
        $movie = Movie::query()->create([
            'title' => 'Test Movie',
            'filename' => 'test-movie.mp4',
            'disk_path' => 'movies/test-movie.mp4',
            'file_size_bytes' => 11,
            'is_available' => true,
        ]);

        $this->actingAs(User::factory()->create())
            ->get(route('movies.download', $movie).'?subtitle=track-999')
            ->assertNotFound();
    }

    /**
     * @return array{string, string}
     */
    private function mediaBinaries(): array
    {
        $finder = new ExecutableFinder;
        $ffmpeg = $finder->find('ffmpeg');
        $ffprobe = $finder->find('ffprobe');

        if (! is_string($ffmpeg) || ! is_string($ffprobe)) {
            $this->markTestSkipped('FFmpeg and FFprobe are required for remux integration tests.');
        }

        return [$ffmpeg, $ffprobe];
    }

    private function createSampleVideo(string $ffmpeg, string $destination): void
    {
        if (! is_dir(dirname($destination))
            && ! mkdir(dirname($destination), 0755, true)
            && ! is_dir(dirname($destination))) {
            throw new \RuntimeException('Unable to create the FFmpeg download test directory.');
        }

        $process = new Process([
            $ffmpeg,
            '-hide_banner',
            '-loglevel',
            'error',
            '-nostdin',
            '-y',
            '-f',
            'lavfi',
            '-i',
            'color=c=black:s=64x64:r=10:d=1',
            '-f',
            'lavfi',
            '-i',
            'sine=frequency=440:sample_rate=44100:duration=1',
            '-map',
            '0:v:0',
            '-map',
            '1:a:0',
            '-c:v',
            'mpeg4',
            '-q:v',
            '5',
            '-pix_fmt',
            'yuv420p',
            '-c:a',
            'aac',
            '-b:a',
            '64k',
            '-shortest',
            $destination,
        ]);
        $process->setTimeout(30);

        $process->mustRun();
    }

    /**
     * @return array<string, mixed>
     */
    private function probe(string $ffprobe, string $path): array
    {
        $process = new Process([
            $ffprobe,
            '-v',
            'error',
            '-show_entries',
            'format=format_name:stream=codec_type,codec_name:stream_tags=language',
            '-of',
            'json',
            $path,
        ]);
        $process->setTimeout(30);
        $process->mustRun();

        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }
}
