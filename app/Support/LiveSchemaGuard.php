<?php

namespace App\Support;

use Illuminate\Support\Facades\Schema;

class LiveSchemaGuard
{
    public function ensureMovieStreamColumns(): void
    {
        if (! Schema::hasColumn('movies', 'public_stream_token')) {
            Schema::table('movies', function ($table): void {
                $table->char('public_stream_token', 64)->nullable()->unique();
            });
        }

        if (! Schema::hasColumn('movies', 'public_stream_path')) {
            Schema::table('movies', function ($table): void {
                $table->string('public_stream_path')->nullable();
            });
        }
    }
}
