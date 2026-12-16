<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcement_settings', function (Blueprint $table) {
            // true = the frontends keep "Got it" locked until the post's
            // reading rules are met (scroll, video, poll vote, required file
            // downloads); false = "Got it" works at once. A client gate only:
            // the backend stores and returns it.
            $table->boolean('require_reading')->default(true)->after('notify_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('announcement_settings', function (Blueprint $table) {
            $table->dropColumn('require_reading');
        });
    }
};
