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
        Schema::table('movies', function (Blueprint $table) {
            $table->text('subtitle_path')->nullable();
            $table->string('subtitle_language', 12)->nullable();
        });

        Schema::table('episodes', function (Blueprint $table) {
            $table->string('subtitle_language', 12)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('episodes', function (Blueprint $table) {
            $table->dropColumn('subtitle_language');
        });

        Schema::table('movies', function (Blueprint $table) {
            $table->dropColumn(['subtitle_path', 'subtitle_language']);
        });
    }
};
