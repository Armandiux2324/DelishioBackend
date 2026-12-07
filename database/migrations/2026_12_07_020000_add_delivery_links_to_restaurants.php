<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->string('ubereats_url', 2048)->nullable();
            $table->string('didi_url', 2048)->nullable();
            $table->string('rappi_url', 2048)->nullable();
            $table->string('doordash_url', 2048)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('restaurants', function (Blueprint $table) {
            $table->dropColumn(['ubereats_url', 'didi_url', 'rappi_url', 'doordash_url']);
        });
    }
};
