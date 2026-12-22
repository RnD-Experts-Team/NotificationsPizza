<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Replies: one level only. A reply's parent is always a top-level comment
     * (a reply to a reply is filed under that reply's parent).
     */
    public function up(): void
    {
        Schema::table('announcement_comments', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('announcement_id')->constrained('announcement_comments')->cascadeOnDelete();
            $table->index(['announcement_id', 'parent_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('announcement_comments', function (Blueprint $table) {
            $table->dropIndex(['announcement_id', 'parent_id', 'created_at']);
            $table->dropConstrainedForeignId('parent_id');
        });
    }
};
