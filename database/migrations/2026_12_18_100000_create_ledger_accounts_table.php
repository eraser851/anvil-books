<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The chart of accounts. An account's code is digits only, 3 to 6 of them, so
 * the unique key means the same on every engine (MySQL and MariaDB compare
 * letters without regard to case; SQLite does not). The type decides the
 * normal side; the subtype groups the reports; a role marks the one account
 * the engine finds without asking (receivables, retained earnings ...). The
 * lists of types, subtypes and roles are fixed in code (App\Ledger\Chart).
 * An account with lines is never deleted: the lines' foreign keys refuse it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->id();
            $table->string('code', 6)->unique();
            $table->string('name', 120);
            $table->string('type', 10);
            $table->string('subtype', 30);
            $table->boolean('contra');
            // NULL for most accounts; a unique key allows many NULLs on every engine.
            $table->string('role', 30)->nullable()->unique();
            $table->text('description')->nullable();
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_accounts');
    }
};
