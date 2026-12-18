<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('push_devices', function (Blueprint $table) {
            $table->unsignedBigInteger('session_id')->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->char('token_hash', 64)->unique();
            $table->text('token');
        });
        Schema::create('push_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        Schema::create('push_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_key', 120)->nullable()->unique();
            $table->timestamp('created_at')->index();
        });
        Schema::create('push_activity', function (Blueprint $table) {
            $table->unsignedBigInteger('notification_id')->primary();
            $table->foreignId('event_id')->index()->constrained('push_events')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_activity');
        Schema::dropIfExists('push_events');
        Schema::dropIfExists('push_jobs');
        Schema::dropIfExists('push_devices');
    }
};
