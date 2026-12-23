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
            $table->json('source_metadata')->nullable();
        });
        Schema::table('movie_imports', function (Blueprint $table) {
            $table->json('source_metadata')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('movie_imports', function (Blueprint $table) {
            $table->dropColumn('source_metadata');
        });
        Schema::table('movies', function (Blueprint $table) {
            $table->dropColumn('source_metadata');
        });
    }
};
