<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Browser push: one row per browser that allowed notifications (its
     * Firebase token). Not user_devices: those are the mobile app's devices,
     * synced from pizzasys with pizzasys' ids. A token that Firebase says is
     * gone (browser unsubscribed) is deleted by SendWebPushJob.
     */
    public function up(): void
    {
        Schema::create('web_push_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token', 500)->unique();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('web_push_tokens');
    }
};
