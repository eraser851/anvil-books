<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Deposits and their lines (the bank import plan's sections G, J and M).
 * Both are INSERT-ONLY; a deposit is voided whole, by invoicing's voids table.
 *
 * kind is "deposit" (undeposited payments and other money paid into the bank)
 * or "return" (a payment the bank took back, which had gone through
 * undeposited funds; returned_payment_id names it). amount_minor is above
 * zero for both, and kind gives the direction (ruling R14). A line is a
 * payment out of undeposited funds (customer_payment_id), or another account's
 * amount, below zero for a fee. That the lines add up to the amount, and that
 * a payment is in one standing deposit, are the service's rules; CHECKs in
 * the guard pack say the amount is above zero and no line is zero.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deposits', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->date('deposit_date')->index();
            $table->bigInteger('amount_minor');
            $table->string('memo', 500)->nullable();
            $table->foreignId('returned_payment_id')->nullable()->index()->constrained('customer_payments')->restrictOnDelete();
            $table->foreignId('entry_id')->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();

            $table->index(['account_id', 'deposit_date']);
        });

        Schema::create('deposit_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('deposit_id')->constrained('deposits')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('customer_payment_id')->nullable()->index()->constrained('customer_payments')->restrictOnDelete();
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->string('memo', 255)->nullable();

            $table->unique(['deposit_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_lines');
        Schema::dropIfExists('deposits');
    }
};
