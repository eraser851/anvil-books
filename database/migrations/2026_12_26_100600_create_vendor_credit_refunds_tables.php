<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A vendor's credit paid back in money, and what it was drawn from (the bills
 * plan's section I), the twins of customer_refunds and refund_draws. Both
 * are INSERT-ONLY: a refund recorded by mistake is voided, and a void gives
 * its draws back from the void's date.
 *
 * vendor_credit_refunds: money that came into a bank or card account.
 * vendor_credit_draws: one row per vendor credit, or payment that left
 * something over, the refund drew from (from_type "credit" or "payment", as
 * bill_applications names them), with the amount. The draws add up to the
 * refund: the service's rule, and the documents check reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_credit_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->date('refund_date');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->string('method', 20);
            $table->string('reference', 100)->nullable();
            $table->string('memo', 500)->nullable();
            $table->foreignId('entry_id')->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();
        });

        Schema::create('vendor_credit_draws', function (Blueprint $table) {
            $table->id();
            $table->foreignId('refund_id')->constrained('vendor_credit_refunds')->restrictOnDelete();
            $table->string('from_type', 20);
            $table->unsignedBigInteger('from_id');
            $table->bigInteger('amount_minor');

            $table->unique(['refund_id', 'from_type', 'from_id']);
            $table->index(['from_type', 'from_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_credit_draws');
        Schema::dropIfExists('vendor_credit_refunds');
    }
};
