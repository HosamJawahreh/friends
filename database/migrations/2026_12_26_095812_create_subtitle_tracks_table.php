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
        Schema::create('subtitle_tracks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('movie_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('episode_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('language', 16);
            $table->string('label', 180);
            $table->string('disk_path', 512);
            $table->string('provider', 80)->nullable();
            $table->string('release_name')->nullable();
            $table->string('source_key', 64)->nullable()->unique();
            $table->timestamps();

            $table->index(['movie_id', 'created_at']);
            $table->index(['episode_id', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('subtitle_tracks');
    }
};
