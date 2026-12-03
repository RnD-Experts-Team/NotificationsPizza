<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-post behaviour toggles, one row per announcement. A post without a
     * row uses these column defaults (see Announcement::settings()).
     */
    public function up(): void
    {
        Schema::create('announcement_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->unique()->constrained('announcements')->cascadeOnDelete();
            $table->boolean('comments_enabled')->default(true);
            $table->boolean('likes_enabled')->default(true);
            $table->boolean('mentions_enabled')->default(true);
            $table->boolean('show_likes_count')->default(true);
            // Send the new/updated post notification at all; the channels
            // come from services.announcements.default_notify_channels.
            $table->boolean('notify_enabled')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_settings');
    }
};
