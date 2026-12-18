<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Every change of the lock date ("closed through"), one row each, never
 * edited: a close, a year close (with its checklist) or a reopen (with its
 * reason). The lock date is the newest row's closed_through; NULL means
 * nothing is closed. INSERT-ONLY.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lock_changes', function (Blueprint $table) {
            $table->id();
            $table->date('closed_through')->nullable();
            // close, year_close or reopen.
            $table->string('kind', 12);
            $table->unsignedSmallInteger('fiscal_year')->nullable();
            $table->string('reason', 500)->nullable();
            $table->json('checklist')->nullable();
            $table->unsignedBigInteger('changed_by')->nullable();
            $table->dateTime('changed_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lock_changes');
    }
};
