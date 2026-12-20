<?php

namespace Database\Seeders;

use App\Models\Series;
use Illuminate\Database\Seeder;

class SeriesSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        Series::query()->firstOrCreate(
            ['slug' => 'friends'],
            [
                'title' => 'Friends',
                'description' => 'The complete series library.',
                'season_count' => 10,
                'is_available' => true,
            ],
        );
    }
}
