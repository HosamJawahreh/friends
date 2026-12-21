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
        $hasPublicStreamToken = Schema::hasColumn('movies', 'public_stream_token');
        $hasPublicStreamPath = Schema::hasColumn('movies', 'public_stream_path');
        $hasPublicStreamTokenUniqueIndex = $hasPublicStreamToken
            && Schema::hasIndex('movies', ['public_stream_token'], 'unique');

        if (! $hasPublicStreamToken || ! $hasPublicStreamPath || ! $hasPublicStreamTokenUniqueIndex) {
            Schema::table('movies', function (Blueprint $table) use (
                $hasPublicStreamToken,
                $hasPublicStreamPath,
                $hasPublicStreamTokenUniqueIndex
            ): void {
                if (! $hasPublicStreamToken) {
                    $table->char('public_stream_token', 64)->nullable();
                }

                if (! $hasPublicStreamPath) {
                    $table->string('public_stream_path')->nullable();
                }

                if (! $hasPublicStreamTokenUniqueIndex) {
                    $table->unique('public_stream_token');
                }
            });
        }
    }

    /**
     * The stream columns may predate a partially applied deployment, so removing
     * them cannot be done safely without risking existing stream data.
     */
    public function down(): void
    {
    }
};
