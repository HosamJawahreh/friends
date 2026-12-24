<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $mainAdminId = DB::table('users')->where('is_admin', true)->orderBy('id')->value('id');
        if ($mainAdminId !== null) {
            DB::table('users')->where('is_admin', true)->where('id', '!=', $mainAdminId)->update(['is_admin' => false]);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // The previous administrator roles cannot be reconstructed safely.
    }
};
