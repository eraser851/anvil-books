<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Money paid out of a bank or card account, and its lines (the expenses
 * plan's section N). Both tables are INSERT-ONLY: a recorded expense never
 * changes, and what happens to it later (a void, a refund, a receipt) is a
 * new row. Status is worked out, never stored.
 *
 * kind is "expense", "vendor_refund" (money a vendor paid back, into the
 * account) or "sales_tax_payment" (money paid to a tax agency). account_id is
 * the bank or card account the money left or came into; amount_minor is the
 * whole payment, and the lines add up to it. method is a label only. Three
 * columns are used by one kind each, which the service keeps:
 * refunds_expense_id (the expense a vendor refund gives back, when it names
 * one), and tax_from and tax_to (the dates a sales tax payment covers).
 * copied_from_expense_id names the voided expense this one corrects ("void
 * and copy").
 *
 * An amount above zero, a line not zero, and lines that add up to the amount
 * are the service's rules; a CHECK in the guard pack repeats the first two.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->restrictOnDelete();
            $table->date('expense_date')->index();
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->string('method', 20)->nullable();
            $table->string('reference', 100)->nullable();
            $table->string('memo', 500)->nullable();
            $table->foreignId('refunds_expense_id')->nullable()->constrained('expenses')->restrictOnDelete();
            $table->date('tax_from')->nullable();
            $table->date('tax_to')->nullable();
            $table->foreignId('copied_from_expense_id')->nullable()->constrained('expenses')->restrictOnDelete();
            $table->foreignId('entry_id')->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();

            $table->index(['contact_id', 'expense_date']);
            $table->index(['account_id', 'expense_date']);
        });

        Schema::create('expense_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('expense_id')->constrained('expenses')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->string('memo', 255)->nullable();

            $table->unique(['expense_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_lines');
        Schema::dropIfExists('expenses');
    }
};
