<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Bank starts, their outstanding items and their removals (the bank import
 * plan's sections H and M): the date from which Books keeps an account's
 * bank lines, with the bank's balance on it. All three are INSERT-ONLY and
 * post nothing; a start is taken off by a row of bank_start_removals, once
 * (a unique key).
 *
 * bank_minor and book_minor carry the ledger's sign (what a card is owed is a
 * minus). The books' balance less the start's items is the bank's balance;
 * that, and one standing start an account, are the service's rules, kept
 * under the ledger's lock. last_entry_id is a mark, not a reference: the
 * largest entry id when the start was given, 0 when nothing was posted yet.
 *
 * An item is one of the account's money lines (ledger_line_id), or an old
 * item typed from before the books began (old_date, old_number), never both;
 * a CHECK in the guard pack repeats it. amount_minor is the line's own
 * amount, or what was typed. A line is an item of a start once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_starts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->date('start_date');
            $table->bigInteger('bank_minor');
            $table->bigInteger('book_minor');
            $table->unsignedBigInteger('last_entry_id');
            $table->char('request_key', 32)->unique();
            $table->dateTime('started_at');
            $table->unsignedBigInteger('started_by')->nullable();

            $table->index(['account_id', 'start_date']);
        });

        Schema::create('bank_start_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_start_id')->constrained('bank_starts')->restrictOnDelete();
            // NULL for an old item; a unique key allows many NULLs on every engine.
            $table->foreignId('ledger_line_id')->nullable()->constrained('ledger_lines')->restrictOnDelete();
            $table->date('old_date')->nullable();
            $table->string('old_number', 100)->nullable();
            $table->bigInteger('amount_minor');

            $table->unique(['bank_start_id', 'ledger_line_id']);
        });

        Schema::create('bank_start_removals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_start_id')->unique()->constrained('bank_starts')->restrictOnDelete();
            $table->string('reason', 200)->nullable();
            $table->dateTime('removed_at');
            $table->unsignedBigInteger('removed_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_start_removals');
        Schema::dropIfExists('bank_start_items');
        Schema::dropIfExists('bank_starts');
    }
};
