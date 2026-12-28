<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Required (default, as before): the post stays in the popup until
        // answered. Optional: people may answer, nothing forces them.
        Schema::table('announcement_questions', function (Blueprint $table) {
            $table->boolean('required')->default(true)->after('text');
        });
    }

    public function down(): void
    {
        Schema::table('announcement_questions', function (Blueprint $table) {
            $table->dropColumn('required');
        });
    }
};
