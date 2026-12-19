<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Applications: the settlement records (the invoicing plan's section I). Each
 * row says that a payment, a credit note or a write-off paid a named invoice
 * by an amount on a date: plus applies, minus releases (a payment or an
 * invoice voided, a write-off undone). INSERT-ONLY, never edited; nothing
 * posts. An invoice's open balance, a customer's credit and the aging on any
 * date, and later the cash basis, are worked out from these rows.
 *
 * from_type is "payment", "credit_note" (a carried-in credit is a credit
 * note of kind carried_in) or "write_off"; from_id is that row's id, a plain
 * number because it names one of three tables. A release names the
 * application it turns around (releases_application_id, unique: an
 * application is released once), so the cash basis can turn around exactly
 * that application's split. request_key is the one-step form's key, shared
 * by the rows one form writes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->string('from_type', 20);
            $table->unsignedBigInteger('from_id');
            $table->bigInteger('amount_minor');
            $table->date('applied_date');
            $table->string('reason', 200)->nullable();
            $table->foreignId('releases_application_id')->nullable()->unique()->constrained('applications')->restrictOnDelete();
            $table->char('request_key', 32)->nullable();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();

            $table->index(['invoice_id', 'applied_date']);
            $table->index(['from_type', 'from_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('applications');
    }
};
