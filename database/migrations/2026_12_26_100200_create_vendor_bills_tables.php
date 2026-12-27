<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Vendor bills and their lines (the bills plan's section I). Both tables
 * are INSERT-ONLY: a recorded bill never changes, and what happens to it later
 * (a payment or a credit applied, a void, a file) is a new row. What is still
 * owed, and whether it is overdue, is worked out, never stored.
 *
 * kind is "bill" or "carried_in" (what was owed before the payables start
 * date: no lines and no entry, because the ledger has the amount already).
 * number is the vendor's own, not unique: a vendor may use one twice, and the
 * service asks. copied_from_vendor_bill_id names the voided bill this one
 * corrects.
 *
 * A total above zero and an entry exactly when the bill is not carried in are
 * the service's rules, repeated by a CHECK in the guard pack. That the lines
 * add up to the total is the service's, and the documents check reads it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_bills', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->string('number', 100)->nullable();
            $table->date('bill_date');
            $table->date('due_date');
            $table->bigInteger('total_minor');
            $table->string('memo', 500)->nullable();
            $table->foreignId('copied_from_vendor_bill_id')->nullable()->constrained('vendor_bills')->restrictOnDelete();
            $table->foreignId('entry_id')->nullable()->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();

            $table->index(['contact_id', 'due_date']);
            $table->index(['contact_id', 'number']);
        });

        Schema::create('vendor_bill_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_bill_id')->constrained('vendor_bills')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->string('memo', 255)->nullable();

            $table->unique(['vendor_bill_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_bill_lines');
        Schema::dropIfExists('vendor_bills');
    }
};
