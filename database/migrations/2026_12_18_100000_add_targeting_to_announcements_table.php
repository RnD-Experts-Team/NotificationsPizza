<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Targeted announcements: created by another service over NATS (source +
 * source_ref identify the thing they point at, e.g. a course), visible only to
 * their recipients, with a button (action_label + action_url).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->boolean('targeted')->default(false)->index()->after('is_pinned');
            $table->string('action_label', 80)->nullable()->after('targeted');
            $table->string('action_url', 500)->nullable()->after('action_label');
            $table->string('source', 50)->nullable()->after('action_url');
            $table->string('source_ref', 100)->nullable()->after('source');
            // Ms-since-epoch version of the source's last applied upsert; older events do not overwrite fields.
            $table->unsignedBigInteger('source_version')->nullable()->after('source_ref');

            $table->unique(['source', 'source_ref', 'source_version']);
        });
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropUnique(['source', 'source_ref']);
            $table->dropIndex(['targeted']);
            $table->dropColumn(['targeted', 'action_label', 'action_url', 'source', 'source_ref']);
        });
    }
};
