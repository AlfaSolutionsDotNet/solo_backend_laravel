<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::create('share_links', function (Blueprint $table) {
            $table->char('token', 16)->primary();
            $table->string('target_type', 8);
            $table->unsignedBigInteger('target_id');
            $table->unique(['target_type', 'target_id']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('share_links');
    }
};
