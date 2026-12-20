<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('episodes', function (Blueprint $table) {
            $table->foreignId('series_id')
                ->nullable()
                ->after('id')
                ->constrained()
                ->restrictOnDelete();
        });

        $friendsSeriesId = DB::table('series')->where('slug', 'friends')->value('id');

        if ($friendsSeriesId === null) {
            throw new RuntimeException('The Friends series record is required before episode records can be migrated.');
        }

        DB::table('episodes')->whereNull('series_id')->update([
            'series_id' => $friendsSeriesId,
        ]);

        Schema::table('episodes', function (Blueprint $table) {
            $table->dropUnique('episodes_season_number_episode_number_unique');
            $table->dropIndex('episodes_is_available_season_number_episode_number_index');
            $table->unique(['series_id', 'season_number', 'episode_number']);
            $table->index(
                ['series_id', 'is_available', 'season_number', 'episode_number'],
                'episodes_series_availability_order_index',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $hasAdditionalSeries = DB::table('series')->where('slug', '!=', 'friends')->exists();

        if ($hasAdditionalSeries) {
            throw new RuntimeException('Remove added series before rolling back the series episode relationship.');
        }

        Schema::table('episodes', function (Blueprint $table) {
            $table->dropUnique('episodes_series_id_season_number_episode_number_unique');
            $table->dropIndex('episodes_series_availability_order_index');
            $table->unique(['season_number', 'episode_number']);
            $table->index(['is_available', 'season_number', 'episode_number']);
            $table->dropConstrainedForeignId('series_id');
        });
    }
};
