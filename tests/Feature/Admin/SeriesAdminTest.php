<?php

namespace Tests\Feature\Admin;

use App\Models\Series;
use App\Models\SeriesImport;
use App\Models\User;
use App\Support\WebpImageValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SeriesAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_edit_series_details_from_the_collection(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create([
            'title' => 'The Sample Show',
            'slug' => 'the-sample-show',
            'description' => 'Original description.',
            'season_count' => 2,
        ]);

        $this->actingAs($admin)
            ->get(route('admin.library.series.create', ['tab' => 'collection']))
            ->assertOk()
            ->assertSee(route('admin.library.series.edit', $series), false)
            ->assertSee(route('admin.library.series.destroy', $series), false);

        $this->get(route('admin.library.series.edit', $series))
            ->assertOk()
            ->assertSee('name="title"', false)
            ->assertSee('name="description"', false)
            ->assertSee('name="season_count"', false)
            ->assertSee('name="is_available"', false);

        $this->patch(route('admin.library.series.update', $series), [
            'title' => 'Updated Sample Show',
            'description' => 'Updated description.',
            'season_count' => 3,
            'is_available' => '0',
        ])
            ->assertRedirect(route('admin.library.series.create', ['tab' => 'collection']))
            ->assertSessionHas('status', 'Series updated.');

        $this->assertDatabaseHas('series', [
            'id' => $series->id,
            'title' => 'Updated Sample Show',
            'slug' => 'the-sample-show',
            'description' => 'Updated description.',
            'season_count' => 3,
            'is_available' => false,
        ]);
    }

    public function test_non_admin_series_contributors_cannot_edit_or_delete_series(): void
    {
        $contributor = User::factory()->create([
            'is_admin' => false,
            'can_add_series' => true,
        ]);
        $series = Series::factory()->create();

        $this->actingAs($contributor)
            ->get(route('admin.library.series.edit', $series))
            ->assertForbidden();

        $this->patch(route('admin.library.series.update', $series), [
            'title' => 'Unauthorized Update',
            'description' => 'No changes should be saved.',
            'season_count' => 2,
            'is_available' => '1',
        ])
            ->assertForbidden();

        $this->delete(route('admin.library.series.destroy', $series))
            ->assertForbidden();

        $this->assertModelExists($series);
    }

    public function test_admin_can_replace_a_series_poster_with_private_webp_artwork(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create(['poster_path' => null]);

        $this->actingAs($admin)
            ->patch(route('admin.library.series.update', $series), [
                'title' => $series->title,
                'description' => $series->description,
                'season_count' => $series->season_count,
                'is_available' => '1',
                'poster' => UploadedFile::fake()->image('new-poster.jpg', 600, 900),
            ])
            ->assertRedirect(route('admin.library.series.create', ['tab' => 'collection']))
            ->assertSessionHas('status', 'Series updated.');

        $series->refresh();
        $this->assertSame('series/'.$series->id.'/poster.webp', $series->poster_path);
        $posterContents = Storage::disk('local')->get($series->poster_path);
        self::assertTrue(WebpImageValidator::isValidContents($posterContents));
    }

    public function test_series_update_rejects_a_title_already_used_by_another_series(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        Series::factory()->create(['title' => 'Existing Series']);
        $series = Series::factory()->create(['title' => 'Current Series']);

        $this->actingAs($admin)
            ->from(route('admin.library.series.edit', $series))
            ->patch(route('admin.library.series.update', $series), [
                'title' => 'Existing Series',
                'description' => $series->description,
                'season_count' => $series->season_count,
                'is_available' => '1',
            ])
            ->assertRedirect(route('admin.library.series.edit', $series))
            ->assertSessionHasErrors([
                'title' => 'A series with this title is already in your library.',
            ]);

        $this->assertSame('Current Series', $series->fresh()->title);
    }

    public function test_admin_can_delete_series_and_episodes_while_preserving_private_media(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create([
            'slug' => 'sample-series',
            'poster_path' => 'series/sample-series/poster.webp',
        ]);
        $episodePath = 'series/sample-series/Season 01/Episode.mp4';
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'filename' => 'Episode.mp4',
            'disk_path' => $episodePath,
            'subtitle_path' => 'series/sample-series/Season 01/Episode.ar.srt',
            'is_available' => true,
        ]);
        $watchProgress = User::factory()->create()->watchProgress()->create([
            'episode_id' => $episode->id,
            'position_seconds' => 25,
            'duration_seconds' => 100,
        ]);
        $import = SeriesImport::factory()->for($series)->for($admin, 'user')->create([
            'status' => 'complete',
            'process_id' => null,
        ]);

        Storage::disk('local')->put($episodePath, 'episode bytes');
        Storage::disk('local')->put($episode->subtitle_path, 'subtitle bytes');
        Storage::disk('local')->put($series->poster_path, 'poster bytes');
        Storage::disk('local')->put('series/.imports/'.$import->id.'/temporary.mp4', 'temporary bytes');

        $this->actingAs($admin)
            ->delete(route('admin.library.series.destroy', $series))
            ->assertRedirect(route('admin.library.series.create', ['tab' => 'collection']))
            ->assertSessionHas('status', 'Series and its episodes were removed. Private media files were kept.');

        $this->assertDatabaseMissing('series', ['id' => $series->id]);
        $this->assertDatabaseMissing('episodes', ['id' => $episode->id]);
        $this->assertDatabaseMissing('watch_progress', ['id' => $watchProgress->id]);
        $this->assertDatabaseMissing('series_imports', ['id' => $import->id]);
        Storage::disk('local')->assertExists($episodePath);
        Storage::disk('local')->assertExists($episode->subtitle_path);
        Storage::disk('local')->assertExists($series->poster_path);
        Storage::disk('local')->assertMissing('series/.imports/'.$import->id.'/temporary.mp4');
    }

    public function test_admin_cannot_delete_a_series_while_an_import_is_active(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create();
        SeriesImport::factory()->for($series)->for($admin, 'user')->create([
            'status' => 'running',
            'process_id' => null,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.library.series.edit', $series))
            ->delete(route('admin.library.series.destroy', $series))
            ->assertRedirect(route('admin.library.series.edit', $series))
            ->assertSessionHasErrors([
                'series' => 'Cancel the active series import and wait for it to stop before deleting this series.',
            ]);

        $this->assertModelExists($series);
    }

    public function test_admin_cannot_delete_the_friends_series(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::query()->where('slug', 'friends')->firstOrFail();

        $this->actingAs($admin)
            ->get(route('admin.library.series.create', ['tab' => 'collection']))
            ->assertOk()
            ->assertDontSee('action="'.route('admin.library.series.destroy', $series).'"', false);

        $this->delete(route('admin.library.series.destroy', $series))
            ->assertRedirect(route('admin.library.series.create', ['tab' => 'collection']))
            ->assertSessionHas('error', 'The Friends series is required by the library and cannot be deleted.');

        $this->assertModelExists($series);
    }

    public function test_admin_cannot_make_the_friends_series_unavailable(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::query()->where('slug', 'friends')->firstOrFail();

        $this->actingAs($admin)
            ->from(route('admin.library.series.edit', $series))
            ->patch(route('admin.library.series.update', $series), [
                'title' => $series->title,
                'description' => $series->description,
                'season_count' => $series->season_count,
                'is_available' => '0',
            ])
            ->assertRedirect(route('admin.library.series.edit', $series))
            ->assertSessionHasErrors([
                'is_available' => 'The Friends series must remain available in the library.',
            ]);

        $this->assertSame(true, $series->fresh()->is_available);
    }

    public function test_series_season_count_cannot_be_reduced_below_existing_episodes(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create(['season_count' => 4]);
        $series->episodes()->create([
            'season_number' => 3,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'filename' => 'Episode.mp4',
            'disk_path' => 'series/example/Season 03/Episode.mp4',
            'is_available' => true,
        ]);

        $this->actingAs($admin)
            ->from(route('admin.library.series.edit', $series))
            ->patch(route('admin.library.series.update', $series), [
                'title' => $series->title,
                'description' => $series->description,
                'season_count' => 2,
                'is_available' => '1',
            ])
            ->assertRedirect(route('admin.library.series.edit', $series))
            ->assertSessionHasErrors([
                'season_count' => 'The season count cannot be less than the highest existing episode season.',
            ]);

        $this->assertSame(4, $series->fresh()->season_count);
    }
}
