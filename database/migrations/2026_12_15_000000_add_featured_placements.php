<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table) {
            $table->dateTime('featured_until')->nullable()->index();
        });
        Schema::create('featured_placements', function (Blueprint $table) {
            $table->string('payment_intent')->primary();
            $table->unsignedBigInteger('post_id')->index();
            $table->string('scopes');
            $table->dateTime('expires_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('featured_placements');
        Schema::table('posts', function (Blueprint $table) {
            $table->dropIndex(['featured_until']);
            $table->dropColumn('featured_until');
        });
    }
};
