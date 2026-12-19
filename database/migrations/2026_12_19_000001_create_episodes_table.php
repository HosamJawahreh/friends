<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('episodes', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('season_number');
            $table->unsignedSmallInteger('episode_number');
            $table->string('title');
            $table->string('filename');
            $table->text('disk_path');
            $table->text('subtitle_path')->nullable();
            $table->boolean('is_available')->default(true);
            $table->timestamps();

            $table->unique(['season_number', 'episode_number']);
            $table->index(['is_available', 'season_number', 'episode_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('episodes');
    }
};
