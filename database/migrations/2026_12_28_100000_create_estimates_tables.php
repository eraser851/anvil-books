<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Issued estimates and their lines (sections P and Q of the plan for 0.13).
 * Both tables are INSERT-ONLY: an issued estimate never changes, so every
 * column is frozen by construction. What becomes of it later (an answer, a
 * line copied to an invoice) will be a row of another insert-only table, and
 * a later estimate that replaces it names it (replaces_estimate_id). Status
 * is worked out, never stored.
 *
 * An estimate posts nothing, so it names no entry. It keeps copies of
 * everything that must not change later, as an invoice does: the contact's
 * name, address and email and the exemption, the seller's name and address,
 * the tax rate in force on its own date (kept for an exempt contact too, for
 * whom it charges nothing) and every total. good_until is the last day the
 * offer stands, and may be empty. pdf_sha256 names its PDF, made once.
 *
 * replaces_estimate_id is unique: an estimate is replaced once.
 *
 * A line keeps its item's id as a plain number, and its own copy of what the
 * item said, as an invoice's line does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estimates', function (Blueprint $table) {
            $table->id();
            $table->string('number', 24)->unique();
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->date('estimate_date');
            $table->date('good_until')->nullable();
            $table->foreignId('replaces_estimate_id')->nullable()->unique()->constrained('estimates')->restrictOnDelete();
            $table->string('to_name', 200);
            $table->text('to_address')->nullable();
            $table->string('to_email', 255)->nullable();
            $table->string('seller_name', 150);
            $table->text('seller_address')->nullable();
            $table->string('tax_rate_name', 60)->nullable();
            $table->unsignedInteger('tax_rate_millionths')->nullable();
            $table->boolean('tax_exempt');
            $table->string('tax_exempt_note', 200)->nullable();
            $table->bigInteger('subtotal_minor');
            $table->bigInteger('taxable_minor');
            $table->bigInteger('exempt_minor');
            $table->bigInteger('tax_minor');
            $table->bigInteger('total_minor');
            $table->text('introduction')->nullable();
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();
            $table->char('pdf_sha256', 64);
            $table->dateTime('issued_at');
            $table->unsignedBigInteger('issued_by')->nullable();

            $table->index(['contact_id', 'estimate_date']);
        });

        Schema::create('estimate_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('estimate_id')->constrained('estimates')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->unsignedBigInteger('item_id')->nullable();
            $table->text('description');
            $table->decimal('quantity', 14, 4);
            $table->bigInteger('unit_price_minor');
            $table->bigInteger('amount_minor');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->boolean('taxable');

            $table->unique(['estimate_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estimate_lines');
        Schema::dropIfExists('estimates');
    }
};
