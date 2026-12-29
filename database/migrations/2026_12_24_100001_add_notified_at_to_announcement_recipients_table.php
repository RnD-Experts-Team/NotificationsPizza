<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When this recipient got the "new announcement" bell; null = still owed.
     * A recipient added while the post is turned off waits here, and is belled
     * once the post is live again (AnnouncementService::notifyPendingRecipients).
     * Existing rows were belled when they were added (the old behaviour), so
     * they are marked done.
     */
    public function up(): void
    {
        Schema::table('announcement_recipients', function (Blueprint $table) {
            $table->timestamp('notified_at')->nullable()->after('removed_at');
        });

        DB::table('announcement_recipients')->update(['notified_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('announcement_recipients', function (Blueprint $table) {
            $table->dropColumn('notified_at');
        });
    }
};
