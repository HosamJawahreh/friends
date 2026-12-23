<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movie_imports', function (Blueprint $table): void {
            $table->unsignedBigInteger('process_id')->nullable()->index();
            $table->unsignedBigInteger('total_bytes')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('movie_imports', function (Blueprint $table): void {
            $table->dropIndex(['process_id']);
            $table->dropColumn(['process_id', 'total_bytes']);
        });
    }
};
