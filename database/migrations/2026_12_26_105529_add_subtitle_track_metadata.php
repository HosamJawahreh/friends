<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('subtitle_tracks', function (Blueprint $table): void {
            $table->string('language_name', 80)->nullable();
            $table->string('uploader', 100)->nullable();
            $table->string('subtitle_format', 4)->nullable();
            $table->string('validation_status', 20)->default('validated');
            $table->char('content_hash', 64)->nullable();
            $table->unique(
                ['movie_id', 'language', 'content_hash'],
                'subtitle_tracks_movie_language_hash_unique',
            );
            $table->unique(
                ['episode_id', 'language', 'content_hash'],
                'subtitle_tracks_episode_language_hash_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subtitle_tracks', function (Blueprint $table): void {
            $table->dropUnique('subtitle_tracks_movie_language_hash_unique');
            $table->dropUnique('subtitle_tracks_episode_language_hash_unique');
            $table->dropColumn([
                'language_name',
                'uploader',
                'subtitle_format',
                'validation_status',
                'content_hash',
            ]);
        });
    }
};
