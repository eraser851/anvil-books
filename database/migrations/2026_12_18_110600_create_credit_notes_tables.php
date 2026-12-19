<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Credit notes and their lines (the invoicing plan's sections D and K). Both
 * tables are INSERT-ONLY. kind is "credit_note" (issued against one invoice
 * that is not void, with an entry and a stored PDF) or "carried_in" (a
 * customer's credit from before the invoicing start date: no invoice, no
 * entry, no PDF). A credit note keeps the same copies as an invoice (billing
 * details, seller, the invoice's rate and exemption) and the same totals.
 * request_key (32 lower-case hex characters) makes the form sent twice give
 * one credit note.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_notes', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 12);
            $table->string('number', 24);
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            // NULL only for a carried-in credit.
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $table->date('credit_date');
            $table->string('reason', 500);
            $table->string('bill_to_name', 200);
            $table->text('bill_to_address')->nullable();
            $table->string('bill_to_email', 255)->nullable();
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
            // NULL only for a carried-in credit.
            $table->foreignId('entry_id')->nullable()->unique()->constrained('ledger_entries')->restrictOnDelete();
            // NULL only for a carried-in credit.
            $table->char('pdf_sha256', 64)->nullable();
            $table->char('request_key', 32)->unique();
            $table->dateTime('issued_at');
            $table->unsignedBigInteger('issued_by')->nullable();

            $table->unique(['kind', 'number']);
        });

        Schema::create('credit_note_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('credit_note_id')->constrained('credit_notes')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->unsignedBigInteger('item_id')->nullable();
            $table->text('description');
            $table->decimal('quantity', 14, 4);
            $table->bigInteger('unit_price_minor');
            $table->bigInteger('amount_minor');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->boolean('taxable');

            $table->unique(['credit_note_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_note_lines');
        Schema::dropIfExists('credit_notes');
    }
};
