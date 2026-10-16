<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The only table Anvil adds before any accounting tables exist. After each
 * "php artisan migrate" it gets one row: a hash of the live database layout.
 * See docs/databases.md, "Schema fingerprint".
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('anvil_schema_fingerprint', function (Blueprint $table) {
            $table->id();
            $table->char('fingerprint', 64);
            $table->timestamp('recorded_at')->useCurrent();
            $table->string('app_version')->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('anvil_schema_fingerprint');
    }
};
