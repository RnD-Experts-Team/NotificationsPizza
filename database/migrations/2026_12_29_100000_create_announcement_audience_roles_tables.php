<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A "roles" post: who it is for = everyone with one of its roles (in
        // its stores; none = all stores). The server fills its
        // announcement_recipients from them and keeps them up to date when
        // roles change in pizzasys.
        Schema::table('announcements', function (Blueprint $table) {
            $table->boolean('role_audience')->default(false)->after('targeted');
        });

        Schema::create('announcement_audience_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $table->string('role_name', 100); // as in user_store_roles.role_name
            $table->timestamps();

            $table->unique(['announcement_id', 'role_name']);
            $table->index('role_name');
        });

        Schema::create('announcement_audience_stores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $table->string('store_id', 50); // as in user_store_roles.store_id (pizzasys store_lc_id)
            $table->timestamps();

            $table->unique(['announcement_id', 'store_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_audience_stores');
        Schema::dropIfExists('announcement_audience_roles');

        Schema::table('announcements', function (Blueprint $table) {
            $table->dropColumn('role_audience');
        });
    }
};
