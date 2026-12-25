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
        Schema::create('series_import_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('series_import_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('season_number');
            $table->unsignedSmallInteger('episode_number');
            $table->string('title');
            $table->string('status')->default('queued');
            $table->string('phase')->nullable();
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->unsignedBigInteger('downloaded_bytes')->default(0);
            $table->unsignedBigInteger('total_bytes')->nullable();
            $table->string('subtitle_status')->nullable();
            $table->text('error')->nullable();
            $table->json('source_metadata')->nullable();
            $table->timestamps();

            $table->unique(['series_import_id', 'season_number', 'episode_number']);
            $table->index(['series_import_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('series_import_items');
    }
};
