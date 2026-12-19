<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('movies', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->string('filename');
            $table->string('disk_path')->unique();
            $table->string('poster_path')->nullable();
            $table->unsignedBigInteger('file_size_bytes');
            $table->boolean('is_available')->default(true);
            $table->timestamps();

            $table->index(['is_available', 'title']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movies');
    }
};
