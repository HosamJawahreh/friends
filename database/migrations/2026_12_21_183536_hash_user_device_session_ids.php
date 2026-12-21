<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('user_device_sessions', 'session_id')) {
            return;
        }

        Schema::table('user_device_sessions', function (Blueprint $table): void {
            $table->char('session_id_hash', 64)->nullable()->unique();
        });

        DB::table('user_device_sessions')
            ->select(['id', 'session_id'])
            ->orderBy('id')
            ->chunkById(500, function (Collection $sessions): void {
                foreach ($sessions as $session) {
                    DB::table('user_device_sessions')
                        ->where('id', $session->id)
                        ->update(['session_id_hash' => hash('sha256', $session->session_id)]);
                }
            });

        Schema::table('user_device_sessions', function (Blueprint $table): void {
            $table->dropUnique(['session_id']);
            $table->dropColumn('session_id');
        });
    }

    /**
     * Active device registrations cannot be recovered from their one-way hashes.
     */
    public function down(): void
    {
        if (Schema::hasColumn('user_device_sessions', 'session_id')) {
            return;
        }

        Schema::table('user_device_sessions', function (Blueprint $table): void {
            $table->string('session_id')->nullable()->unique();
        });

        DB::table('user_device_sessions')->delete();

        Schema::table('user_device_sessions', function (Blueprint $table): void {
            $table->dropUnique(['session_id_hash']);
            $table->dropColumn('session_id_hash');
        });
    }
};
