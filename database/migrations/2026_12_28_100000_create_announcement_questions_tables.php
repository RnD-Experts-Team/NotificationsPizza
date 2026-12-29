<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One optional question per announcement. Always required: everyone
        // who can see the post must answer it (in writing).
        Schema::create('announcement_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->unique()->constrained('announcements')->cascadeOnDelete();
            $table->string('text', 500);
            $table->timestamps();
        });

        // One answer per person; answering again edits it.
        Schema::create('announcement_question_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_id')->constrained('announcement_questions')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->text('answer');
            $table->timestamps();

            $table->unique(['question_id', 'user_id'], 'announcement_question_answers_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_question_answers');
        Schema::dropIfExists('announcement_questions');
    }
};
