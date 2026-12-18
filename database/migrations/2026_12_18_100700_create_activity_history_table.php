<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The activity history, in the same shape as Anvil Keep's: one row for every
 * material change, with what the thing was before and after, as JSON. Rows
 * are only ever added (INSERT-ONLY). The subject is named by its type and id,
 * not by a foreign key, and the person by a number, so the history outlives
 * both. Changes made together share a batch id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('activity_history', function (Blueprint $table) {
            $table->id();
            $table->dateTime('happened_at');
            $table->unsignedBigInteger('user_id')->nullable();
            // For example ledger_entry.posted or lock.changed.
            $table->string('action', 40);
            // For example ledger_account, contact, journal_draft or ledger_entry.
            $table->string('subject_type', 20);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->char('batch', 36)->nullable();
            $table->longText('old_values')->nullable();
            $table->longText('new_values')->nullable();

            $table->index(['subject_type', 'subject_id']);
            $table->index('batch');
            $table->index('happened_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_history');
    }
};
