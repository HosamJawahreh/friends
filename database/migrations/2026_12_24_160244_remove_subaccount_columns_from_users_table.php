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
            $table->dropConstrainedForeignId('parent_user_id');
            $table->dropColumn('child_account_limit');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('parent_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedSmallInteger('child_account_limit')->default(0);
        });
    }
};
