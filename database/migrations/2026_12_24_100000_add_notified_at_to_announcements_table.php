<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the post's "new announcement" bell went out. Null = not yet: a
     * scheduled post (starts_at in the future) or an inactive one gets its bell
     * when it goes live (AnnounceScheduledAnnouncementJob), not when it is saved.
     *
     * Every existing post already had its bell (it used to go out on save), so
     * they are all marked sent: none of them is sent again.
     */
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->timestamp('notified_at')->nullable()->after('ends_at');
            $table->index(['is_active', 'notified_at', 'starts_at']);
        });

        DB::table('announcements')->update(['notified_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropIndex(['is_active', 'notified_at', 'starts_at']);
            $table->dropColumn('notified_at');
        });
    }
};
