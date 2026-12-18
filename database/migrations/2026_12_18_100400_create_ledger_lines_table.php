<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The ledger's lines. INSERT-ONLY, as the entries are. One signed amount per
 * line in whole minor units: plus is a debit, minus a credit, never zero; an
 * entry's lines add up to exactly zero. entry_date is copied from the entry so
 * an account's or a contact's lines can be read by date from one index.
 * Every foreign key refuses a delete, so an account, a contact or an entry
 * named on a line is never deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entry_id')->constrained('ledger_entries')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->restrictOnDelete();
            $table->string('memo', 255)->nullable();
            $table->date('entry_date');

            $table->unique(['entry_id', 'line_no']);
            $table->index(['account_id', 'entry_date']);
            $table->index(['contact_id', 'entry_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_lines');
    }
};
