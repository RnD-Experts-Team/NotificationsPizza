<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcement_settings', function (Blueprint $table) {
            // true = the popup offers "Remind me in 1 hour" (once per person).
            $table->boolean('allow_snooze')->default(true)->after('require_reading');
        });
    }

    public function down(): void
    {
        Schema::table('announcement_settings', function (Blueprint $table) {
            $table->dropColumn('allow_snooze');
        });
    }
};
