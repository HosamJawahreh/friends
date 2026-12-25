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
        Schema::create('series_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('series_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('source_url');
            $table->string('status')->default('queued');
            $table->string('phase')->nullable();
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->unsignedSmallInteger('completed_episodes')->default(0);
            $table->unsignedSmallInteger('total_episodes');
            $table->unsignedTinyInteger('current_season_number')->nullable();
            $table->unsignedSmallInteger('current_episode_number')->nullable();
            $table->unsignedBigInteger('downloaded_bytes')->default(0);
            $table->unsignedBigInteger('total_bytes')->nullable();
            $table->unsignedBigInteger('process_id')->nullable();
            $table->text('error')->nullable();
            $table->json('source_metadata')->nullable();
            $table->string('idempotency_key', 64)->unique();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('series_imports');
    }
};
