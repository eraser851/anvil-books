<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Payments of vendor bills (the bills plan's section I): one row per
 * payment to one vendor, out of a bank or card account. INSERT-ONLY: one
 * recorded by mistake is voided. Which bills it paid is in bill_applications;
 * what it left over is the vendor's to use later. method is a label only.
 * copied_from_bill_payment_id names the voided payment this one corrects.
 *
 * An amount above zero is the service's rule and a CHECK's in the guard pack;
 * that the account is a bank or card account is the service's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->date('payment_date');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->string('method', 20);
            $table->string('reference', 100)->nullable();
            $table->string('memo', 500)->nullable();
            $table->foreignId('copied_from_bill_payment_id')->nullable()->constrained('bill_payments')->restrictOnDelete();
            $table->foreignId('entry_id')->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();

            $table->index(['account_id', 'payment_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_payments');
    }
};
