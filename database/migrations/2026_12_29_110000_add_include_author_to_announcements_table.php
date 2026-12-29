<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A post for picked people or roles: is its author one of its
        // recipients (in their feed, counted)? On by default, as before.
        Schema::table('announcements', function (Blueprint $table) {
            $table->boolean('include_author')->default(true)->after('role_audience');
        });
    }

    public function down(): void
    {
        Schema::table('announcements', function (Blueprint $table) {
            $table->dropColumn('include_author');
        });
    }
};
