<?php

namespace Database\Factories;

use App\Models\SeriesImport;
use App\Models\SeriesImportItem;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SeriesImportItem>
 */
class SeriesImportItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'series_import_id' => SeriesImport::factory(),
            'season_number' => 1,
            'episode_number' => 1,
            'title' => 'Episode 1',
            'status' => 'queued',
        ];
    }
}
