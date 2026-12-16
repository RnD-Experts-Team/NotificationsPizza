<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Documents (pdf, word, excel) attached to an announcement. The files
     * live on the public disk under announcements/documents/<uuid>/; the
     * cascade skips model events, so Announcement/AnnouncementService delete
     * the files themselves.
     */
    public function up(): void
    {
        Schema::create('announcement_attachments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained('announcements')->cascadeOnDelete();
            $table->string('path')->unique();
            // The original file name: shown to users and used as the download name.
            $table->string('name', 255);
            $table->string('mime_type', 150);
            $table->unsignedBigInteger('size_bytes');
            // The frontends keep "Got it" locked until the user has downloaded it.
            $table->boolean('download_required')->default(false);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_attachments');
    }
};
