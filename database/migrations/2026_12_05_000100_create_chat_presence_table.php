<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('chat_presence', function (Blueprint $table) {
            $table->unsignedBigInteger('session_id')->primary();
            $table->unsignedBigInteger('user_id')->index();
            $table->timestamp('last_seen_at');
            $table->boolean('online');
        });
    }

    public function down()
    {
        Schema::dropIfExists('chat_presence');
    }
};
