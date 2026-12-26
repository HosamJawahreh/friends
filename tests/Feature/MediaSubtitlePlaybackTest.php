<?php

namespace Tests\Feature;

use App\Models\Movie;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class MediaSubtitlePlaybackTest extends TestCase
{
    use RefreshDatabase;

    public function test_embedded_arabic_and_english_tracks_are_detected_and_only_the_selected_track_is_downloaded(): void
    {
        Storage::fake('local');
        [$ffmpeg, $ffprobe] = $this->mediaBinaries();
        config([
            'services.ffmpeg_binary' => $ffmpeg,
            'services.ffprobe_binary' => $ffprobe,
        ]);

        $sourcePath = 'movies/embedded-movie.mp4';
        $absoluteSourcePath = Storage::disk('local')->path($sourcePath);
        Storage::disk('local')->makeDirectory('movies');
        $this->createVideoWithEmbeddedSubtitles($ffmpeg, $absoluteSourcePath);
        $sourceStreams = $this->probe($ffprobe, $absoluteSourcePath)['streams'];
        $movie = Movie::query()->create([
            'title' => 'Embedded Movie',
            'filename' => 'embedded-movie.mp4',
            'disk_path' => $sourcePath,
            'file_size_bytes' => filesize($absoluteSourcePath),
            'source_metadata' => ['selected_provider' => 'QFilm'],
            'is_available' => true,
        ]);

        $player = $this->actingAs(User::factory()->create())
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('Original (AR)')
            ->assertSee('Original (EN)')
            ->assertSee('No Subtitles');
        $playerHtml = $player->getContent();
        $this->assertSame(1, preg_match('/<option value="embedded-2"[^>]*selected/', $playerHtml));
        $this->assertStringNotContainsString('Burned-in', $playerHtml);

        $arabicTrack = $this->get(route('movies.embedded-subtitles.show', [$movie, 2]))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/vtt; charset=UTF-8')
            ->getContent();
        $this->assertStringContainsString('مرحبا', $arabicTrack);
        $this->assertStringNotContainsString('Hello', $arabicTrack);

        $downloadedEnglish = $this->get(route('movies.download', $movie).'?subtitle=embedded-3')
            ->assertOk()
            ->assertStreamed()
            ->streamedContent();
        $downloadPath = tempnam(sys_get_temp_dir(), 'friends-embedded-subtitle-');
        $this->assertNotFalse($downloadPath);
        file_put_contents($downloadPath, $downloadedEnglish);

        try {
            $downloadStreams = $this->probe($ffprobe, $downloadPath)['streams'];
        } finally {
            unlink($downloadPath);
        }

        $this->assertSame(
            $this->audioVideoStreams($sourceStreams),
            $this->audioVideoStreams($downloadStreams),
        );
        $subtitleStreams = array_values(array_filter(
            $downloadStreams,
            static fn (array $stream): bool => ($stream['codec_type'] ?? null) === 'subtitle',
        ));
        $this->assertCount(1, $subtitleStreams);
        $this->assertSame('eng', $subtitleStreams[0]['tags']['language'] ?? null);

        $withoutSubtitles = $this->get(route('movies.download', $movie).'?subtitle=off')
            ->assertOk()
            ->assertStreamed()
            ->streamedContent();
        $downloadPath = tempnam(sys_get_temp_dir(), 'friends-no-subtitles-');
        $this->assertNotFalse($downloadPath);
        file_put_contents($downloadPath, $withoutSubtitles);

        try {
            $downloadStreams = $this->probe($ffprobe, $downloadPath)['streams'];
        } finally {
            unlink($downloadPath);
        }

        $this->assertSame([], array_values(array_filter(
            $downloadStreams,
            static fn (array $stream): bool => ($stream['codec_type'] ?? null) === 'subtitle',
        )));
        $this->assertEqualsCanonicalizing([$sourcePath], Storage::disk('local')->allFiles());
    }

    public function test_known_qfilm_arabic_subtitles_are_presented_as_burned_in_and_cannot_be_disabled(): void
    {
        Storage::fake('local');
        [$ffmpeg, $ffprobe] = $this->mediaBinaries();
        config([
            'services.ffmpeg_binary' => $ffmpeg,
            'services.ffprobe_binary' => $ffprobe,
        ]);

        $sourcePath = 'movies/qfilm-movie.mp4';
        $absoluteSourcePath = Storage::disk('local')->path($sourcePath);
        Storage::disk('local')->makeDirectory('movies');
        $this->createSampleVideo($ffmpeg, $absoluteSourcePath);
        $sourceContents = file_get_contents($absoluteSourcePath);
        $movie = Movie::query()->create([
            'title' => 'QFilm Movie',
            'filename' => 'qfilm-movie.mp4',
            'disk_path' => $sourcePath,
            'file_size_bytes' => filesize($absoluteSourcePath),
            'source_metadata' => ['selected_provider' => 'QFilm'],
            'is_available' => true,
        ]);

        $player = $this->actingAs(User::factory()->create())
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('Original (AR — Burned-in)');
        $this->assertSame(1, preg_match('/<option value="burned-in"[^>]*selected/', $player->getContent()));
        $this->assertStringNotContainsString('value="off"', $player->getContent());

        $this->get(route('movies.download', $movie).'?subtitle=burned-in')
            ->assertOk()
            ->assertStreamedContent($sourceContents);
        $this->get(route('movies.download', $movie).'?subtitle=off')
            ->assertRedirect(route('movies.show', $movie))
            ->assertSessionHas(
                'subtitle_download_error',
                'Burned-in subtitles are part of the video image and cannot be removed.',
            );
    }

    public function test_audio_language_metadata_does_not_create_an_original_subtitle_track(): void
    {
        Storage::fake('local');
        [$ffmpeg, $ffprobe] = $this->mediaBinaries();
        config(['services.ffprobe_binary' => $ffprobe]);

        $sourcePath = 'movies/arabic-audio.mp4';
        $absoluteSourcePath = Storage::disk('local')->path($sourcePath);
        Storage::disk('local')->makeDirectory('movies');
        $this->createSampleVideo($ffmpeg, $absoluteSourcePath);
        $movie = Movie::query()->create([
            'title' => 'Arabic Audio',
            'filename' => 'arabic-audio.mp4',
            'disk_path' => $sourcePath,
            'file_size_bytes' => filesize($absoluteSourcePath),
            'source_metadata' => ['original_language' => 'ar'],
            'is_available' => true,
        ]);

        $player = $this->actingAs(User::factory()->create())
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('Original (No Subtitle)');
        $this->assertSame(1, preg_match('/<option value="off"[^>]*selected/', $player->getContent()));
        $this->assertStringNotContainsString('Original (AR)', $player->getContent());
    }

    public function test_filmohub_provider_subtitles_are_not_mislabeled_as_original_tracks(): void
    {
        Storage::fake('local');
        [$ffmpeg, $ffprobe] = $this->mediaBinaries();
        config(['services.ffprobe_binary' => $ffprobe]);

        $sourcePath = 'movies/filmohub-movie.mp4';
        $absoluteSourcePath = Storage::disk('local')->path($sourcePath);
        Storage::disk('local')->makeDirectory('movies');
        $this->createSampleVideo($ffmpeg, $absoluteSourcePath);
        Storage::disk('local')->put('movies/filmohub-movie.ar.srt', "1\n00:00:00,200 --> 00:00:00,800\nمرحبا\n");
        $movie = Movie::query()->create([
            'title' => 'Filmohub Movie',
            'filename' => 'filmohub-movie.mp4',
            'disk_path' => $sourcePath,
            'subtitle_path' => 'movies/filmohub-movie.ar.srt',
            'subtitle_language' => 'ar',
            'file_size_bytes' => filesize($absoluteSourcePath),
            'source_metadata' => [
                'selected_provider' => 'Filmohub',
                'subtitle_status' => 'attached',
                'subtitle_metadata' => ['provider' => 'SubSource'],
            ],
            'is_available' => true,
        ]);

        $player = $this->actingAs(User::factory()->create())
            ->get(route('movies.show', $movie))
            ->assertOk()
            ->assertSee('Original (No Subtitle)')
            ->assertSee('Arabic (AR)');
        $this->assertSame(1, preg_match('/<option value="off"[^>]*selected/', $player->getContent()));
        $this->assertStringNotContainsString('Original (AR)', $player->getContent());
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
            $this->markTestSkipped('FFmpeg and FFprobe are required for subtitle playback integration tests.');
        }

        return [$ffmpeg, $ffprobe];
    }

    private function createSampleVideo(string $ffmpeg, string $destination): void
    {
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

    private function createVideoWithEmbeddedSubtitles(string $ffmpeg, string $destination): void
    {
        $basePath = $destination.'.base.mp4';
        $arabicSubtitle = tempnam(sys_get_temp_dir(), 'friends-arabic-subtitle-');
        $englishSubtitle = tempnam(sys_get_temp_dir(), 'friends-english-subtitle-');
        $this->assertNotFalse($arabicSubtitle);
        $this->assertNotFalse($englishSubtitle);

        try {
            $this->createSampleVideo($ffmpeg, $basePath);
            file_put_contents($arabicSubtitle, "1\n00:00:00,200 --> 00:00:00,800\nمرحبا\n");
            file_put_contents($englishSubtitle, "1\n00:00:00,200 --> 00:00:00,800\nHello\n");

            $process = new Process([
                $ffmpeg,
                '-hide_banner',
                '-loglevel',
                'error',
                '-nostdin',
                '-y',
                '-i',
                $basePath,
                '-i',
                $arabicSubtitle,
                '-i',
                $englishSubtitle,
                '-map',
                '0:v:0',
                '-map',
                '0:a:0',
                '-map',
                '1:0',
                '-map',
                '2:0',
                '-c:v',
                'copy',
                '-c:a',
                'copy',
                '-c:s',
                'mov_text',
                '-metadata:s:s:0',
                'language=ara',
                '-metadata:s:s:0',
                'title=Arabic',
                '-metadata:s:s:1',
                'language=eng',
                '-metadata:s:s:1',
                'title=English',
                '-movflags',
                '+faststart',
                $destination,
            ]);
            $process->setTimeout(30);
            $process->mustRun();
        } finally {
            @unlink($basePath);
            @unlink($arabicSubtitle);
            @unlink($englishSubtitle);
        }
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

    /**
     * @param  list<array<string, mixed>>  $streams
     * @return list<array{codec_type: string, codec_name: string}>
     */
    private function audioVideoStreams(array $streams): array
    {
        return array_values(array_map(
            static fn (array $stream): array => [
                'codec_type' => $stream['codec_type'],
                'codec_name' => $stream['codec_name'],
            ],
            array_filter(
                $streams,
                static fn (array $stream): bool => in_array($stream['codec_type'] ?? null, ['video', 'audio'], true),
            ),
        ));
    }
}
