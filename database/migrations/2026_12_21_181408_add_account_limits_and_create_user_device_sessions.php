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
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('parent_user_id')
                ->nullable()
                ->after('is_admin')
                ->constrained('users')
                ->nullOnDelete();
            $table->unsignedSmallInteger('device_limit')->default(1)->after('parent_user_id');
            $table->unsignedSmallInteger('child_account_limit')->default(0)->after('device_limit');
        });

        Schema::create('user_device_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('session_id_hash', 64)->unique();
            $table->timestamp('last_activity_at');
            $table->timestamps();
            $table->index(['user_id', 'last_activity_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_device_sessions');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('parent_user_id');
            $table->dropColumn(['device_limit', 'child_account_limit']);
        });
    }
};
