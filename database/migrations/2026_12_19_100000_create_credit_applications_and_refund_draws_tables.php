<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Two settlement records the invoicing plan's sections D and I need and the
 * first invoicing tables cannot hold. Both are INSERT-ONLY.
 *
 * credit_applications: one row per "Apply credit" form, so the form's request
 * key is kept under a unique key (section D, "One submission, one document")
 * as a payment's, a refund's and a void's are. The applications it wrote
 * (one per credit drawn from, per invoice) carry the same request key.
 *
 * refund_draws: which credit a refund paid back, oldest first: one row per
 * payment, credit note or carried-in credit it drew from, with the amount
 * (from_type "payment" or "credit_note", as applications name them). A
 * customer's credit from each of them is its amount less what it applied and
 * less what refunds not void drew from it, so the cash basis can tell a
 * refunded deposit from an applied one. A void of the refund gives the draws
 * back from the void's date; nothing here changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->date('applied_date');
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();
        });

        Schema::create('refund_draws', function (Blueprint $table) {
            $table->id();
            $table->foreignId('refund_id')->constrained('customer_refunds')->restrictOnDelete();
            $table->string('from_type', 20);
            $table->unsignedBigInteger('from_id');
            $table->bigInteger('amount_minor');

            $table->unique(['refund_id', 'from_type', 'from_id']);
            $table->index(['from_type', 'from_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refund_draws');
        Schema::dropIfExists('credit_applications');
    }
};
