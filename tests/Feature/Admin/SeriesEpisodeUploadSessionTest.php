<?php

namespace Tests\Feature\Admin;

use App\Models\Episode;
use App\Models\Series;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

class SeriesEpisodeUploadSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_users_cannot_start_episode_uploads(): void
    {
        $series = Series::factory()->create();

        $this->postJson(route('admin.library.series.uploads.store'), $this->sessionPayload($series))
            ->assertUnauthorized();
    }

    public function test_non_admin_members_cannot_start_episode_uploads(): void
    {
        Storage::fake('local');
        $member = User::factory()->create(['is_admin' => false]);
        $series = Series::factory()->create();

        $this->actingAs($member)
            ->postJson(route('admin.library.series.uploads.store'), $this->sessionPayload($series))
            ->assertForbidden();

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_episode_upload_sessions_accept_exactly_two_gibibytes_and_reject_larger_files(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create();
        $uploadId = '4016393c-1d9a-4bf1-9ae3-f0e8270b099a';

        $this->actingAs($admin)
            ->postJson(
                route('admin.library.series.uploads.store'),
                $this->sessionPayload($series, $uploadId, 2_147_483_648),
            )
            ->assertOk()
            ->assertJsonPath('offset', 0)
            ->assertJsonPath('file_size_bytes', 2_147_483_648)
            ->assertJsonPath('status', 'uploading');

        $tooLargeId = 'a0ebefb7-2e76-458a-9b41-2e5416d7ef31';

        $this->postJson(
            route('admin.library.series.uploads.store'),
            $this->sessionPayload($series, $tooLargeId, 2_147_483_649),
        )
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file_size_bytes');

        $this->getJson(route('admin.library.series.uploads.show', $tooLargeId))
            ->assertNotFound();

        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_administrators_can_resume_an_episode_upload_from_the_saved_chunk_offset(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create();
        $bytes = $this->mp4Bytes();
        $uploadId = 'ff88dcdd-a440-4cd7-97b2-d7c34005c149';

        $this->actingAs($admin)
            ->postJson(
                route('admin.library.series.uploads.store'),
                $this->sessionPayload($series, $uploadId, strlen($bytes)),
            )
            ->assertOk()
            ->assertJsonPath('offset', 0);

        $firstChunk = substr($bytes, 0, 40);

        $this->post(route('admin.library.series.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $firstChunk),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 1-40/'.strlen($bytes),
        ])->assertConflict()->assertJsonPath('offset', 0);

        $this->post(route('admin.library.series.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $firstChunk),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 0-39/'.strlen($bytes),
        ])->assertOk()->assertJsonPath('offset', 40);

        $this->getJson(route('admin.library.series.uploads.show', $uploadId))
            ->assertOk()
            ->assertJsonPath('offset', 40)
            ->assertJsonPath('filename', 'Sample.Show.S01E02.The.Sample.Episode.mp4')
            ->assertJsonPath('season_number', 1)
            ->assertJsonPath('episode_number', 2);

        $this->post(route('admin.library.series.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', substr($bytes, 40)),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 40-'.(strlen($bytes) - 1).'/'.strlen($bytes),
        ])->assertOk()->assertJsonPath('offset', strlen($bytes));
    }

    public function test_episode_upload_sessions_are_private_to_the_administrator_who_started_them(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $otherAdmin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create();
        $uploadId = '6b3403ae-a9b2-4c64-94cf-27fe311abcde';

        $this->actingAs($admin)
            ->postJson(
                route('admin.library.series.uploads.store'),
                $this->sessionPayload($series, $uploadId),
            )
            ->assertOk();

        $this->actingAs($otherAdmin)
            ->getJson(route('admin.library.series.uploads.show', $uploadId))
            ->assertForbidden();
    }

    public function test_incomplete_episode_uploads_cannot_be_finalized(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create();
        $uploadId = '2e677875-fd7f-43ee-8c56-b5cad680d00b';

        $this->actingAs($admin)
            ->postJson(
                route('admin.library.series.uploads.store'),
                $this->sessionPayload($series, $uploadId),
            )
            ->assertOk();

        $this->postJson(route('admin.library.series.uploads.complete', $uploadId))
            ->assertConflict()
            ->assertJsonPath('message', 'The episode upload is incomplete.')
            ->assertJsonPath('offset', 0);

        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_non_mp4_content_cannot_be_finalized_as_a_series_episode(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create();
        $uploadId = 'e89a70d1-84fa-4a75-96d1-74ed1d017473';
        $bytes = 'This is not MP4 content.';

        $this->actingAs($admin)
            ->postJson(
                route('admin.library.series.uploads.store'),
                $this->sessionPayload($series, $uploadId, strlen($bytes)),
            )
            ->assertOk();

        $this->post(route('admin.library.series.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $bytes),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 0-'.(strlen($bytes) - 1).'/'.strlen($bytes),
        ])->assertOk();

        $this->postJson(route('admin.library.series.uploads.complete', $uploadId))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'The uploaded file is not a valid MP4 episode.');

        $this->assertDatabaseCount('episodes', 0);
    }

    public function test_completed_episode_uploads_are_safe_to_finalize_again(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $series = Series::factory()->create(['title' => 'Sample Show', 'slug' => 'sample-show']);
        $this->mock(ExecutableFinder::class)
            ->shouldReceive('find')
            ->once()
            ->with('ffmpeg')
            ->andReturn(null);

        $bytes = $this->mp4Bytes();
        $uploadId = 'ab9df281-9120-4b8c-89e9-9c746c5d1498';

        $this->actingAs($admin)
            ->postJson(
                route('admin.library.series.uploads.store'),
                $this->sessionPayload($series, $uploadId, strlen($bytes)),
            )
            ->assertOk();

        $this->post(route('admin.library.series.uploads.update', $uploadId), [
            'chunk' => UploadedFile::fake()->createWithContent('chunk.bin', $bytes),
        ], [
            'Accept' => 'application/json',
            'Content-Range' => 'bytes 0-'.(strlen($bytes) - 1).'/'.strlen($bytes),
        ])->assertOk()->assertJsonPath('offset', strlen($bytes));

        $this->postJson(route('admin.library.series.uploads.complete', $uploadId))
            ->assertCreated()
            ->assertJsonPath('message', 'Episode uploaded.')
            ->assertJsonPath('episode.series', 'Sample Show')
            ->assertJsonPath('episode.season', 1)
            ->assertJsonPath('episode.number', 2)
            ->assertJsonPath('episode.title', 'The Sample Episode');

        $episode = Episode::query()->sole();
        $this->assertSame($uploadId, $episode->upload_id);
        $this->assertSame('series/sample-show/Season 01/'.$admin->id.'-'.$uploadId.'.mp4', $episode->disk_path);
        Storage::disk('local')->assertExists($episode->disk_path);

        $this->postJson(route('admin.library.series.uploads.complete', $uploadId))
            ->assertOk()
            ->assertJsonPath('episode.id', $episode->id);

        $this->assertDatabaseCount('episodes', 1);
        $this->getJson(route('admin.library.series.uploads.show', $uploadId))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-cache, private')
            ->assertJsonPath('status', 'complete')
            ->assertJsonPath('result.episode.id', $episode->id);
    }

    public function test_friends_episodes_cannot_be_added_through_the_series_upload_session(): void
    {
        Storage::fake('local');
        $admin = User::factory()->create(['is_admin' => true]);
        $friends = Series::query()->where('slug', 'friends')->firstOrFail();

        $this->actingAs($admin)
            ->postJson(
                route('admin.library.series.uploads.store'),
                $this->sessionPayload($friends),
            )
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Friends episodes are managed by the Friends library scanner.');

        Storage::disk('local')->assertEmpty();
        $this->assertDatabaseCount('episodes', 0);
    }

    /**
     * @return array<string, int|string>
     */
    private function sessionPayload(
        Series $series,
        string $uploadId = '93b1a932-8343-4f3e-a355-1bcfa1736f31',
        int $fileSize = 100,
    ): array {
        return [
            'upload_id' => $uploadId,
            'series_id' => $series->id,
            'season_number' => 1,
            'episode_number' => 2,
            'filename' => 'Sample.Show.S01E02.The.Sample.Episode.mp4',
            'file_size_bytes' => $fileSize,
            'file_last_modified' => 1_700_000_000_000,
        ];
    }

    private function mp4Bytes(): string
    {
        return "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2avc1mp41".str_repeat("\x00", 128);
    }
}
