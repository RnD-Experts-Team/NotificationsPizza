<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-post behaviour toggles (comments/likes/mentions on or off, ...).
     * Only the keys a post sets explicitly are stored; everything else falls
     * back to Announcement::defaultSettings() on read, so old posts need no
     * backfill and a new toggle later needs no migration.
     */
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->json('settings')->nullable()->after('color_end');
        });
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropColumn('settings');
        });
    }
};
