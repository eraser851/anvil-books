<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Bill applications: the settlement records of payables (the bills plan's
 * section I), the twin of invoicing's applications. Each row says that a
 * payment or a vendor credit paid a named bill by an amount on a date: plus
 * applies, minus releases (a bill, a payment or a credit voided).
 * INSERT-ONLY; nothing posts. What a bill is owed, what a payment or a credit
 * has left, and later the cash basis, are worked out from these rows.
 *
 * from_type is "payment" (bill_payments) or "credit" (vendor_credits, of
 * either kind); from_id is that row's id, a plain number because it names one
 * of two tables. A release names the application it turns around
 * (releases_application_id, unique: an application is released once).
 *
 * One form can write several rows, so request_key is not unique alone:
 * line_no is the row's place among those its form wrote, from 1, and the two
 * are unique together. A form sent twice always meets its own row 1. The rows
 * a void releases carry the void's key.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_bill_id')->constrained('vendor_bills')->restrictOnDelete();
            $table->string('from_type', 20);
            $table->unsignedBigInteger('from_id');
            $table->bigInteger('amount_minor');
            $table->date('applied_date');
            $table->string('reason', 200)->nullable();
            $table->foreignId('releases_application_id')->nullable()->unique()->constrained('bill_applications')->restrictOnDelete();
            $table->char('request_key', 32);
            $table->unsignedSmallInteger('line_no');
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();

            $table->unique(['request_key', 'line_no']);
            $table->index(['vendor_bill_id', 'applied_date']);
            $table->index(['from_type', 'from_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_applications');
    }
};
