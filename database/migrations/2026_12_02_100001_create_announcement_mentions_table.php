<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Polymorphic like announcement_likes: comments are the only mentionable
     * today, but the announcement body (or anything else) can be added later
     * with the Mentionable trait and no new table.
     */
    public function up(): void
    {
        Schema::create('announcement_mentions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('mentioned_by')->constrained('users')->cascadeOnDelete();
            $table->morphs('mentionable');
            $table->timestamps();

            $table->unique(['mentionable_type', 'mentionable_id', 'user_id'], 'announcement_mentions_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_mentions');
    }
};
