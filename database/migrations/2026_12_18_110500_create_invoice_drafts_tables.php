<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Invoices being written, and their lines (the invoicing plan's sections C
 * and K). A draft may be incomplete and posts nothing; it has no number.
 * Issuing writes an invoice and records it on the draft under a unique key,
 * so a draft issued twice gives one invoice; after that the draft does not
 * change. version catches two tabs editing one draft; form_key, as on journal
 * drafts, lets the new-draft form sent twice make one draft. A discarded
 * draft is deleted, with its lines.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoice_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->restrictOnDelete();
            $table->date('issue_date')->nullable();
            $table->date('due_date')->nullable();
            $table->unsignedSmallInteger('terms_days')->nullable();
            $table->text('note')->nullable();
            $table->string('memo', 500)->nullable();
            $table->foreignId('copied_from_invoice_id')->nullable()->constrained('invoices')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('issued_invoice_id')->nullable()->unique()->constrained('invoices')->restrictOnDelete();
            $table->uuid('form_key')->nullable()->unique();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('invoice_draft_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('draft_id')->constrained('invoice_drafts')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('item_id')->nullable()->constrained('items')->restrictOnDelete();
            $table->text('description')->nullable();
            $table->decimal('quantity', 14, 4)->nullable();
            $table->bigInteger('unit_price_minor')->nullable();
            $table->foreignId('account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->boolean('taxable');

            $table->unique(['draft_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_draft_lines');
        Schema::dropIfExists('invoice_drafts');
    }
};
