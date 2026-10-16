<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Test-only migration, never run by "php artisan migrate". It makes two small
 * tables with a foreign key, a unique index, a plain index and a few defaults,
 * so the schema fingerprint tests can look at each of those. They are fixtures
 * for the tests, not tables of the application.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fixture_parents', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
        });

        Schema::create('fixture_children', function (Blueprint $table) {
            $table->id();
            $table->foreignId('fixture_parent_id')->constrained('fixture_parents')->cascadeOnDelete();
            $table->string('code', 40)->unique();
            $table->string('state', 20)->default('draft');
            $table->decimal('amount', 12, 2)->default(0);
            $table->boolean('flag')->default(false);
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['state', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fixture_children');
        Schema::dropIfExists('fixture_parents');
    }
};
