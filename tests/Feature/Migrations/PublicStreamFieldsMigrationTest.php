<?php

namespace Tests\Feature\Migrations;

use App\Models\Movie;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PublicStreamFieldsMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_repairs_missing_stream_schema_without_replacing_existing_tokens(): void
    {
        $token = str_repeat('a', 64);
        $movie = Movie::query()->create([
            'title' => 'Existing Stream',
            'description' => null,
            'filename' => 'existing-stream.mp4',
            'disk_path' => 'movies/existing-stream.mp4',
            'poster_path' => null,
            'file_size_bytes' => 10,
            'is_available' => true,
            'public_stream_token' => $token,
            'public_stream_path' => 'media/movies/'.$token.'/movie.mp4',
        ]);

        Schema::table('movies', function (Blueprint $table): void {
            $table->dropUnique(['public_stream_token']);
            $table->dropColumn('public_stream_path');
        });

        $migration = require database_path('migrations/2026_12_20_220430_add_public_stream_fields_to_movies_table.php');
        $migration->up();

        $this->assertTrue(Schema::hasColumn('movies', 'public_stream_token'));
        $this->assertTrue(Schema::hasColumn('movies', 'public_stream_path'));
        $this->assertTrue(Schema::hasIndex('movies', ['public_stream_token'], 'unique'));
        $this->assertSame($token, $movie->fresh()->public_stream_token);
    }
}
