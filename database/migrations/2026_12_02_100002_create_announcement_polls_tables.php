<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One optional poll per announcement. Its behaviour options are real
        // columns (not JSON) because every vote reads them.
        Schema::create('announcement_polls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->unique()->constrained('announcements')->cascadeOnDelete();
            $table->string('question', 500);
            $table->boolean('allow_multiple')->default(false);
            $table->unsignedSmallInteger('min_choices')->default(1);
            $table->unsignedSmallInteger('max_choices')->nullable();
            $table->string('results_visibility', 20)->default('after_vote');
            $table->boolean('show_voters')->default(false);
            $table->boolean('allow_vote_change')->default(true);
            $table->boolean('allow_vote_retract')->default(true);
            $table->timestamp('closes_at')->nullable();
            $table->timestamps();
        });

        Schema::create('announcement_poll_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('poll_id')->constrained('announcement_polls')->cascadeOnDelete();
            $table->string('label');
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('announcement_poll_votes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('poll_id')->constrained('announcement_polls')->cascadeOnDelete();
            $table->foreignId('option_id')->constrained('announcement_poll_options')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['poll_id', 'option_id', 'user_id'], 'announcement_poll_votes_unique');
            $table->index(['poll_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_poll_votes');
        Schema::dropIfExists('announcement_poll_options');
        Schema::dropIfExists('announcement_polls');
    }
};
