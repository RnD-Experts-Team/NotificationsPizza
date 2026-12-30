<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcement_user_states', function (Blueprint $table) {
            // When this person snoozed the post's popup (once only). The post is
            // out of their popup until snoozed_at + the snooze time.
            $table->timestamp('snoozed_at')->nullable()->after('seen_at');
        });
    }

    public function down(): void
    {
        Schema::table('announcement_user_states', function (Blueprint $table) {
            $table->dropColumn('snoozed_at');
        });
    }
};
