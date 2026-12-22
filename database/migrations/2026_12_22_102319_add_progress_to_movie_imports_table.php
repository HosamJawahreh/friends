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
        Schema::table('movie_imports', function (Blueprint $table) {
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->unsignedBigInteger('downloaded_bytes')->default(0);
            $table->string('phase')->default('queued');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('movie_imports', function (Blueprint $table) {
            $table->dropColumn(['progress_percent', 'downloaded_bytes', 'phase']);
        });
    }
};
