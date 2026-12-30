<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Many questions and polls per post, in one shared order (`position`), each
 * with its own `required`. Questions also choose who may read the others'
 * answers (`show_answers`) and whether names go with them (`show_names`).
 * Existing posts keep their one question / poll as item 0, answers and votes
 * untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['announcement_questions', 'announcement_polls'] as $table) {
            // A plain index first: MySQL needs one for the foreign key once the unique one goes.
            Schema::table($table, fn (Blueprint $t) => $t->index('announcement_id'));
            Schema::table($table, fn (Blueprint $t) => $t->dropUnique(['announcement_id']));
        }

        Schema::table('announcement_questions', function (Blueprint $table) {
            $table->unsignedSmallInteger('position')->default(0)->after('announcement_id');
            // never = only the post's managers (report); after_answer; always.
            $table->string('show_answers', 20)->default('never')->after('required');
            $table->boolean('show_names')->default(false)->after('show_answers');
        });

        Schema::table('announcement_polls', function (Blueprint $table) {
            $table->unsignedSmallInteger('position')->default(0)->after('announcement_id');
            $table->boolean('required')->default(true)->after('question');
        });
    }

    public function down(): void
    {
        Schema::table('announcement_questions', fn (Blueprint $t) => $t->dropColumn(['position', 'show_answers', 'show_names']));
        Schema::table('announcement_polls', fn (Blueprint $t) => $t->dropColumn(['position', 'required']));

        foreach (['announcement_questions', 'announcement_polls'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->unique(['announcement_id']));
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex(['announcement_id']));
        }
    }
};
