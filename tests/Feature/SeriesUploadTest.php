<?php

namespace Tests\Feature;

use App\Models\Series;
use App\Models\User;
use App\Support\WebpImageValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class SeriesUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_members_cannot_upload_series_episodes(): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['is_admin' => false]);
        $series = Series::factory()->create();

        $this->actingAs($member)
            ->post(route('admin.library.episodes.store'), [
                'series_id' => $series->id,
                'episode' => UploadedFile::fake()->create('Example.S01E01.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertForbidden();

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_administrators_can_create_series_with_a_private_poster(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $poster = UploadedFile::fake()->image('poster.jpg', 600, 900);

        $response = $this->actingAs($admin)
            ->post(route('admin.library.series.store'), [
                'title' => 'The Sample Show',
                'description' => 'A show for the private family library.',
                'season_count' => 3,
                'poster' => $poster,
            ]);

        $series = Series::query()->where('slug', 'the-sample-show')->firstOrFail();
        $response
            ->assertRedirect(route('admin.library.series.create', ['tab' => 'create', 'series' => $series->id]))
            ->assertSessionHas('status', 'Series added to your library.');
        $this->assertModelExists($series);
        $this->assertSame('The Sample Show', $series->title);
        $this->assertSame('A show for the private family library.', $series->description);
        $this->assertSame(3, $series->season_count);
        Storage::disk('local')->assertExists($series->poster_path);

        $this->actingAs($admin)
            ->get(route('series.poster', $series))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_administrators_can_open_the_series_builder_and_episode_uploader(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'season_count' => 4,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.series.create', ['tab' => 'create', 'series' => $series->id]))
            ->assertOk()
            ->assertSee('aria-controls="series-studio-panel-create" aria-selected="true"', false)
            ->assertSee('data-studio-panel="create"', false)
            ->assertSee('Required: title and number of seasons.')
            ->assertSee('name="title"', false)
            ->assertSee('name="season_count"', false)
            ->assertSee('name="description"', false)
            ->assertSee('name="poster"', false)
            ->assertSee('data-upload-session-url="'.route('admin.library.series.uploads.store').'"', false)
            ->assertSee('data-upload-chunk-size="4194304"', false)
            ->assertSee('data-max-file-size="2147483648"', false)
            ->assertSee('UP TO 2 GB / EPISODE')
            ->assertSee('<option value="'.$series->id.'" data-season-count="4" selected>The Sample Show</option>', false)
            ->assertSee('data-season-count="4"', false);
    }

    public function test_series_studio_renders_find_create_and_collection_tabs(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.library.series.create'))
            ->assertOk()
            ->assertSee('role="tablist" aria-label="Series studio sections"', false)
            ->assertSee('aria-controls="series-studio-panel-find" aria-selected="true"', false)
            ->assertSee('data-studio-tab="find"', false)
            ->assertSee('data-studio-tab="create"', false)
            ->assertSee('data-studio-tab="collection"', false)
            ->assertSee('data-studio-panel="find"', false)
            ->assertSee('data-studio-panel="create"', false)
            ->assertSee('data-studio-panel="collection"', false)
            ->assertSee('Series search and import')
            ->assertDontSee('Filmohub')
            ->assertSee('name="tab" value="collection"', false);
    }

    public function test_series_slugs_remain_unique_for_titles_with_the_same_normalized_name(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $firstResponse = $this->actingAs($admin)->post(route('admin.library.series.store'), [
            'title' => 'Art & Craft',
            'season_count' => 1,
        ]);
        $firstSeries = Series::query()->where('title', 'Art & Craft')->firstOrFail();
        $firstResponse->assertRedirect(route('admin.library.series.create', ['tab' => 'create', 'series' => $firstSeries->id]));

        $secondResponse = $this->post(route('admin.library.series.store'), [
            'title' => 'Art Craft',
            'season_count' => 1,
        ]);
        $secondSeries = Series::query()->where('title', 'Art Craft')->firstOrFail();
        $secondResponse->assertRedirect(route('admin.library.series.create', ['tab' => 'create', 'series' => $secondSeries->id]));

        $this->assertDatabaseHas('series', ['slug' => 'art-craft']);
        $this->assertDatabaseHas('series', ['slug' => 'art-craft-2']);
    }

    public function test_series_creation_requires_a_valid_season_count(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->post(route('admin.library.series.store'), [
                'title' => 'The Seasonless Show',
                'season_count' => 0,
            ])
            ->assertSessionHasErrors([
                'season_count' => 'A series must have at least one season.',
            ]);

        $this->assertDatabaseMissing('series', ['title' => 'The Seasonless Show']);
    }

    public function test_administrators_can_upload_real_episode_files_for_a_series_beyond_season_ten(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'slug' => 'the-sample-show',
            'season_count' => 11,
        ]);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->once()
            ->with('ffmpeg')
            ->andReturn(null);

        $this->actingAs($admin)
            ->post(route('admin.library.episodes.store'), [
                'series_id' => $series->id,
                'season_number' => 11,
                'episode_number' => 1,
                'episode' => UploadedFile::fake()
                    ->create('The.Premiere.mp4', 1, 'video/mp4')
                    ->size(500_000),
            ], ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('episode.series', 'The Sample Show')
            ->assertJsonPath('episode.season', 11)
            ->assertJsonPath('episode.number', 1)
            ->assertJsonPath('episode.title', 'The Premiere')
            ->assertJsonPath('poster_ready', true)
            ->assertJsonPath('poster_source', 'branded')
            ->assertJsonPath('warning', null);

        $episode = $series->episodes()->sole();
        $this->assertModelExists($episode);
        $this->assertSame('series/the-sample-show/Season 11/The.Premiere.mp4', $episode->disk_path);
        $this->assertDatabaseHas('episodes', [
            'series_id' => $series->id,
            'season_number' => 11,
            'episode_number' => 1,
            'title' => 'The Premiere',
            'is_available' => true,
        ]);
        Storage::disk('local')->assertExists($episode->disk_path);
        self::assertTrue(WebpImageValidator::isValidContents(Storage::disk('local')->get(
            'series/the-sample-show/Season 11/The.Premiere.poster.webp',
        )));
    }

    public function test_episode_upload_rejects_a_season_beyond_the_series_season_count(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create(['season_count' => 2]);

        $this->actingAs($admin)
            ->post(route('admin.library.episodes.store'), [
                'series_id' => $series->id,
                'season_number' => 3,
                'episode_number' => 1,
                'episode' => UploadedFile::fake()->create('Premiere.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Choose a season between 1 and 2 for this series.')
            ->assertJsonPath('errors.season_number.0', 'Choose a season between 1 and 2 for this series.');

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_series_may_share_season_and_episode_numbers(): void
    {
        $firstSeries = Series::factory()->create();
        $secondSeries = Series::factory()->create();

        $firstEpisode = $firstSeries->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'First show episode',
            'filename' => 'First.Show.S01E01.mp4',
            'disk_path' => 'series/'.$firstSeries->slug.'/Season 01/First.Show.S01E01.mp4',
            'is_available' => true,
        ]);
        $secondEpisode = $secondSeries->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Second show episode',
            'filename' => 'Second.Show.S01E01.mp4',
            'disk_path' => 'series/'.$secondSeries->slug.'/Season 01/Second.Show.S01E01.mp4',
            'is_available' => true,
        ]);

        $this->assertModelExists($firstEpisode);
        $this->assertModelExists($secondEpisode);
        $this->assertDatabaseCount('episodes', 2);
    }

    public function test_episode_upload_requires_explicit_season_and_episode_numbers(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.library.episodes.store'), [
                'series_id' => $series->id,
                'episode' => UploadedFile::fake()->create('special-feature.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'season_number' => 'Choose the season number for this episode.',
                'episode_number' => 'Enter the episode number.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_episode_upload_rejects_non_mp4_content(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.library.episodes.store'), [
                'series_id' => $series->id,
                'season_number' => 1,
                'episode_number' => 1,
                'episode' => UploadedFile::fake()->create('Example.S01E01.mp4', 1, 'application/pdf'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertInvalid([
                'episode' => 'Only valid MP4 video content can be uploaded.',
            ]);

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_series_uploads_do_not_change_the_friends_discovery_workflow(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $friends = Series::query()->where('slug', 'friends')->firstOrFail();

        $this->actingAs($admin)
            ->post(route('admin.library.episodes.store'), [
                'series_id' => $friends->id,
                'season_number' => 5,
                'episode_number' => 1,
                'episode' => UploadedFile::fake()->create('Friends.S05E01.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Friends episodes are managed by the Friends TV scanner.');

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_episode_upload_does_not_overwrite_an_existing_file_for_the_same_series_episode(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create();
        $existingPath = 'series/'.$series->slug.'/Season 01/Example.S01E01.existing.mp4';
        Storage::disk('local')->put($existingPath, 'existing video');
        $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Existing episode',
            'filename' => basename($existingPath),
            'disk_path' => $existingPath,
            'is_available' => true,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.library.episodes.store'), [
                'series_id' => $series->id,
                'season_number' => 1,
                'episode_number' => 1,
                'episode' => UploadedFile::fake()->create('Example.S01E01.new.mp4', 1, 'video/mp4'),
            ], ['Accept' => 'application/json'])
            ->assertConflict();

        self::assertSame('existing video', Storage::disk('local')->get($existingPath));
        Storage::disk('local')->assertMissing('series/'.$series->slug.'/Season 01/Example.S01E01.new.mp4');
        $this->assertDatabaseCount('episodes', 1);
    }
}
