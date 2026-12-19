<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Voids (the invoicing plan's sections C, D and K): an issued document (an
 * invoice, a credit note, a payment, a refund or a write-off) cancelled by
 * the framework's reversal of its entry. INSERT-ONLY. One void per document
 * and one per reversal entry (unique keys); the document keeps its number and
 * its PDF. document_id is a plain number because it names one of several
 * tables. An undone write-off is a void of the write-off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('voids', function (Blueprint $table) {
            $table->id();
            $table->string('document_type', 20);
            $table->unsignedBigInteger('document_id');
            $table->date('void_date');
            $table->string('reason', 500);
            $table->foreignId('reversal_entry_id')->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->char('request_key', 32)->unique();
            $table->dateTime('voided_at');
            $table->unsignedBigInteger('voided_by')->nullable();

            $table->unique(['document_type', 'document_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('voids');
    }
};
