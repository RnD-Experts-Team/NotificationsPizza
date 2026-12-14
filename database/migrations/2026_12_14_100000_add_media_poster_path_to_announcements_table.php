<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A video announcement's cover photo: a frame the uploading browser captured,
 * uploaded through the image endpoint (announcements/media/<uuid>.jpg).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->string('media_poster_path', 255)->nullable()->after('media_type');
        });
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropColumn('media_poster_path');
        });
    }
};
