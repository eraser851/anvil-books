<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Bad debts written off (the invoicing plan's section D): the whole open
 * balance of one invoice, moved to an expense account (the bad_debts role's
 * by default). INSERT-ONLY; undoing a write-off is a void of it (a row of
 * voids and a reversal entry). At most one standing write-off per invoice is
 * the service's rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('write_offs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->date('write_off_date');
            $table->bigInteger('amount_minor');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('reason', 500);
            $table->foreignId('entry_id')->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('write_offs');
    }
};
