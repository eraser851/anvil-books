<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Money received from customers, and money paid back to them out of their
 * credit (the invoicing plan's sections D and K). Both tables are
 * INSERT-ONLY; a payment or a refund recorded by mistake is voided (a row of
 * voids and a reversal entry), never changed. The account is the bank-type
 * account the money went into or came out of. method is a label only
 * (check, cash, card, bank_transfer, other): nothing is processed. An amount
 * above zero is the service's rule; for payments a CHECK in the guard pack
 * repeats it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->date('payment_date');
            $table->bigInteger('amount_minor');
            $table->string('method', 20);
            $table->string('reference', 100)->nullable();
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('memo', 500)->nullable();
            $table->foreignId('entry_id')->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();

            $table->index(['contact_id', 'payment_date']);
        });

        Schema::create('customer_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->date('refund_date');
            $table->bigInteger('amount_minor');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('method', 20);
            $table->string('reference', 100)->nullable();
            $table->string('memo', 500)->nullable();
            $table->foreignId('entry_id')->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_refunds');
        Schema::dropIfExists('customer_payments');
    }
};
