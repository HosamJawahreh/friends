<?php

namespace Tests\Feature\Console\Commands;

use App\Models\Series;
use App\Models\SeriesImport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PruneSeriesImportsTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_only_removes_terminal_imports_and_preserves_library_episodes(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $series = Series::factory()->create(['slug' => 'sherlock']);
        $terminalImports = [];
        foreach (['partial', 'failed', 'cancelled'] as $status) {
            $import = SeriesImport::factory()->create([
                'user_id' => $user->id,
                'series_id' => $series->id,
                'status' => $status,
                'process_id' => null,
            ]);
            $terminalImports[] = $import;
            $import->items()->create([
                'season_number' => 1,
                'episode_number' => count($terminalImports),
                'title' => 'Episode '.count($terminalImports),
                'status' => 'failed',
            ]);
            Storage::disk('local')->put(
                'series/.imports/'.$import->id.'/S01E01.partial.mp4',
                'temporary transfer',
            );
        }
        $completedImport = SeriesImport::factory()->create([
            'user_id' => $user->id,
            'series_id' => $series->id,
            'status' => 'complete',
            'process_id' => null,
        ]);
        $episodePath = 'series/sherlock/Season 01/Sherlock.S01E01.720p.Filmohub.mp4';
        Storage::disk('local')->put($episodePath, 'completed episode');
        $episode = $series->episodes()->create([
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'filename' => basename($episodePath),
            'disk_path' => $episodePath,
            'is_available' => true,
        ]);

        $this->artisan('friends:prune-series-imports')
            ->assertExitCode(0)
            ->expectsOutputToContain('Dry run');

        foreach ($terminalImports as $import) {
            $this->assertModelExists($import);
            Storage::disk('local')->assertExists('series/.imports/'.$import->id.'/S01E01.partial.mp4');
        }

        $this->artisan('friends:prune-series-imports', ['--force' => true])
            ->assertExitCode(0)
            ->expectsOutputToContain('Removed 3 series import(s)');

        foreach ($terminalImports as $import) {
            $this->assertDatabaseMissing('series_imports', ['id' => $import->id]);
            $this->assertDatabaseMissing('series_import_items', ['series_import_id' => $import->id]);
            Storage::disk('local')->assertMissing('series/.imports/'.$import->id.'/S01E01.partial.mp4');
        }
        $this->assertModelExists($completedImport);
        $this->assertModelExists($episode);
        $this->assertModelExists($series);
        Storage::disk('local')->assertExists($episodePath);
    }
}
