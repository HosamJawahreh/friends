<?php

namespace Database\Factories;

use App\Models\Series;
use App\Models\SeriesImport;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SeriesImport>
 */
class SeriesImportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'series_id' => Series::factory(),
            'title' => 'Sherlock',
            'source_url' => 'https://www.filmohub.com/foreign/tv/sherlock',
            'status' => 'queued',
            'total_episodes' => 1,
            'idempotency_key' => hash('sha256', fake()->uuid()),
        ];
    }
}
