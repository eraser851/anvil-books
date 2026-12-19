<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Issued invoices and their lines (the invoicing plan's section K). Both
 * tables are INSERT-ONLY: an issued invoice never changes, so every column is
 * frozen by construction, and what happens to it later (a void, an
 * application, a write-off) is a row of another insert-only table. Status is
 * worked out, never stored.
 *
 * kind is "invoice" (issued in Anvil: it has lines, an entry and a stored PDF)
 * or "carried_in" (an open invoice from before the invoicing start date: no
 * lines, no entry, no PDF; its old number kept as text). The invoice keeps
 * copies of everything that must not change later: the customer's billing
 * details and exemption, the seller's name and address, the tax rate in force
 * on its issue date and every total. Numbers are digits after a fixed prefix,
 * so the unique key never meets a case-insensitive comparison.
 *
 * A line keeps its item's id as a plain number (an item may be deleted once
 * no line names it; the line keeps its own copy). quantity is decimal(14,4),
 * read as a string into brick/math, never as a float.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 12);
            $table->string('number', 24);
            $table->foreignId('contact_id')->constrained('contacts')->restrictOnDelete();
            $table->date('issue_date');
            $table->date('due_date')->index();
            $table->unsignedSmallInteger('terms_days')->nullable();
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
            $table->text('note')->nullable();
            $table->string('memo', 500)->nullable();
            // NULL only for a carried-in invoice.
            $table->foreignId('entry_id')->nullable()->unique()->constrained('ledger_entries')->restrictOnDelete();
            // NULL only for a carried-in invoice.
            $table->char('pdf_sha256', 64)->nullable();
            $table->dateTime('issued_at');
            $table->unsignedBigInteger('issued_by')->nullable();

            $table->unique(['kind', 'number']);
            $table->index(['contact_id', 'issue_date']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained('invoices')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->unsignedBigInteger('item_id')->nullable();
            $table->text('description');
            $table->decimal('quantity', 14, 4);
            $table->bigInteger('unit_price_minor');
            $table->bigInteger('amount_minor');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->boolean('taxable');

            $table->unique(['invoice_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
    }
};
