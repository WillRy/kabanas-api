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
        // the refresh lookup uses lockForUpdate, without an index MySQL locks every scanned row
        Schema::table('refresh_token', function (Blueprint $table) {
            $table->index('token');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('refresh_token', function (Blueprint $table) {
            $table->dropIndex(['token']);
        });
    }
};
