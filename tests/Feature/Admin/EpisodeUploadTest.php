<?php

namespace Tests\Feature\Admin;

use App\Models\Episode;
use App\Models\User;
use App\Support\EpisodePosterGenerator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class EpisodeUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_upload_page_redirects_to_login(): void
    {
        $this->get(route('admin.episodes.uploads.index'))
            ->assertRedirect(route('login'));
    }

    public function test_members_receive_403_when_opening_the_upload_manager(): void
    {
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->get(route('admin.episodes.uploads.index'))
            ->assertForbidden();
    }

    public function test_members_receive_403_when_uploading_an_episode(): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['is_admin' => false]);

        $this->actingAs($member)
            ->post(route('admin.episodes.uploads.store'), [
                'episode' => UploadedFile::fake()->create('Friends.S05E01.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        Storage::disk('local')->assertEmpty();
    }

    public function test_administrators_can_browse_seasons_without_placeholder_episodes(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $this->createEpisode(5, 1, 'Friends.S05E01.mp4');

        $uploadManager = $this->actingAs($admin)
            ->get(route('admin.episodes.uploads.index'))
            ->assertOk()
            ->assertSee('Upload across seasons')
            ->assertSee('SEASON 01')
            ->assertSee('SEASON 10')
            ->assertSeeText('1 / 24 episodes');
        self::assertSame(10, substr_count((string) $uploadManager->getContent(), 'class="upload-season-card"'));

        $this->actingAs($admin)
            ->get(route('admin.episodes.uploads.season', 10))
            ->assertOk()
            ->assertSeeText('Season 10.')
            ->assertSee('No episodes uploaded for this season yet.');

        $this->assertDatabaseCount('episodes', 1);
    }

    public function test_administrators_can_upload_a_real_episode_to_private_storage(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->once()
            ->with('ffmpeg')
            ->andReturn('/fake/ffmpeg');
        $this->mock(EpisodePosterGenerator::class)
            ->shouldReceive('generate')
            ->once()
            ->andReturnUsing(static function (string $binary, string $videoPath, string $posterPath): ?string {
                if ($binary !== '/fake/ffmpeg' || ! is_file($videoPath)) {
                    return 'The upload was not available to the cover generator.';
                }

                file_put_contents($posterPath, 'generated cover');

                return null;
            });

        $this->actingAs($admin)
            ->post(route('admin.episodes.uploads.store'), [
                'episode' => UploadedFile::fake()
                    ->create('Friends.S05E02.720p.NF.WEB-DL.mp4', 1, 'video/mp4')
                    ->size(500_000),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('episode.season', 5)
            ->assertJsonPath('episode.number', 2)
            ->assertJsonPath('cover_ready', true)
            ->assertJsonPath('warning', null);

        $this->assertDatabaseHas('episodes', [
            'season_number' => 5,
            'episode_number' => 2,
            'filename' => 'Friends.S05E02.720p.NF.WEB-DL.mp4',
            'disk_path' => 'friends/Season 05/Friends.S05E02.720p.NF.WEB-DL.mp4',
            'is_available' => true,
        ]);
        Storage::disk('local')->assertExists([
            'friends/Season 05/Friends.S05E02.720p.NF.WEB-DL.mp4',
            'friends/Season 05/Friends.S05E02.720p.NF.WEB-DL.poster.webp',
        ]);
    }

    public function test_uploads_reject_non_mp4_content_with_a_clear_validation_error(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.episodes.uploads.store'), [
                'episode' => UploadedFile::fake()->create('Friends.S05E02.mp4', 1, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'episode' => 'Only valid MP4 video content can be uploaded.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_uploads_reject_non_mp4_filenames_even_when_the_content_is_video(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.episodes.uploads.store'), [
                'episode' => UploadedFile::fake()->create('Friends.S05E02.mov', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'episode' => 'Episode filenames must use the .mp4 extension.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_uploads_reject_files_larger_than_500_megabytes(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.episodes.uploads.store'), [
                'episode' => UploadedFile::fake()
                    ->create('Friends.S05E02.mp4', 1, 'video/mp4')
                    ->size(500_001),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'episode' => 'Each episode must be 500 MB or smaller.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_season_pages_reject_files_from_another_season(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.episodes.uploads.store'), [
                'season' => 4,
                'episode' => UploadedFile::fake()->create('Friends.S05E02.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This page accepts Season 04 episodes only.');

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_uploads_reject_filenames_without_a_season_and_episode_code(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.episodes.uploads.store'), [
                'episode' => UploadedFile::fake()->create('friends-special.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The filename must contain an episode code such as S05E01.');

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_uploads_return_409_instead_of_overwriting_an_existing_episode(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $existingPath = 'friends/Season 05/Friends.S05E02.existing.mp4';
        Storage::disk('local')->put($existingPath, 'existing video');
        $this->createEpisode(5, 2, basename($existingPath), $existingPath);

        $this->actingAs($admin)
            ->post(route('admin.episodes.uploads.store'), [
                'episode' => UploadedFile::fake()->create('Friends.S05E02.new.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertConflict();

        self::assertSame('existing video', Storage::disk('local')->get($existingPath));
        Storage::disk('local')->assertMissing('friends/Season 05/Friends.S05E02.new.mp4');
        $this->assertDatabaseCount('episodes', 1);
    }

    private function createEpisode(
        int $seasonNumber,
        int $episodeNumber,
        string $filename,
        ?string $diskPath = null,
    ): Episode {
        return Episode::query()->create([
            'season_number' => $seasonNumber,
            'episode_number' => $episodeNumber,
            'title' => sprintf('Episode %d', $episodeNumber),
            'filename' => $filename,
            'disk_path' => $diskPath ?? sprintf('friends/Season %02d/%s', $seasonNumber, $filename),
            'is_available' => true,
        ]);
    }
}
