<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vendor credits and their lines (the bills plan's section I): what a
 * vendor takes off what is owed to it, shaped as its bills are. Both tables
 * are INSERT-ONLY. A credit has a date and no due date.
 *
 * kind is "vendor_credit" or "carried_in" (a credit from before the payables
 * start date: no lines and no entry). vendor_bill_id is the bill it is for,
 * when it names one. copied_from_vendor_credit_id names the voided credit this
 * one corrects.
 *
 * The rules are a bill's, and kept in the same places; that a credit is of
 * its bill's vendor, and that the credits on a bill are at most the bill, is
 * the service's.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_credits', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->string('number', 100)->nullable();
            $table->date('credit_date');
            $table->foreignId('vendor_bill_id')->nullable()->constrained('vendor_bills')->restrictOnDelete();
            $table->bigInteger('total_minor');
            $table->string('memo', 500)->nullable();
            $table->foreignId('copied_from_vendor_credit_id')->nullable()->constrained('vendor_credits')->restrictOnDelete();
            $table->foreignId('entry_id')->nullable()->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();

            $table->index(['contact_id', 'credit_date']);
            $table->index(['contact_id', 'number']);
        });

        Schema::create('vendor_credit_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_credit_id')->constrained('vendor_credits')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->string('memo', 255)->nullable();

            $table->unique(['vendor_credit_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_credit_lines');
        Schema::dropIfExists('vendor_credits');
    }
};
