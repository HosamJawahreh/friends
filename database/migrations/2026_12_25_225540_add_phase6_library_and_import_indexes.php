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
        Schema::table('series', function (Blueprint $table): void {
            $table->index(['is_available', 'created_at'], 'series_available_created_index');
            $table->index(['is_available', 'title'], 'series_available_title_index');
        });
        Schema::table('movie_imports', function (Blueprint $table): void {
            $table->index(['status', 'updated_at'], 'movie_imports_status_updated_index');
            $table->index(['user_id', 'status', 'updated_at'], 'movie_imports_user_status_updated_index');
        });
        Schema::table('series_imports', function (Blueprint $table): void {
            $table->index(['status', 'updated_at'], 'series_imports_status_updated_index');
            $table->index(['user_id', 'status', 'updated_at'], 'series_imports_user_status_updated_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('series_imports', function (Blueprint $table): void {
            $table->dropIndex('series_imports_status_updated_index');
            $table->dropIndex('series_imports_user_status_updated_index');
        });
        Schema::table('movie_imports', function (Blueprint $table): void {
            $table->dropIndex('movie_imports_status_updated_index');
            $table->dropIndex('movie_imports_user_status_updated_index');
        });
        Schema::table('series', function (Blueprint $table): void {
            $table->dropIndex('series_available_created_index');
            $table->dropIndex('series_available_title_index');
        });
    }
};
