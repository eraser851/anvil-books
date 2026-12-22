<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Receipts kept with an expense or a transfer, and their removals (the
 * expenses plan's sections H and N). Both tables are INSERT-ONLY: removing a
 * receipt writes a row of receipt_removals, once per receipt (a unique key),
 * and the receipt's row and its file stay.
 *
 * document_type is "expense" (all three kinds of the expenses table) or
 * "transfer"; document_id is a plain number because it names one of two
 * tables. The file is in the "receipts" store under its sha256, the SHA-256
 * of the bytes as stored; sha256 is not unique, because one file may be kept
 * with several documents. name is the file's name as it was given, and
 * media_type and size_bytes describe the stored bytes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receipts', function (Blueprint $table) {
            $table->id();
            $table->string('document_type', 20);
            $table->unsignedBigInteger('document_id');
            $table->char('sha256', 64)->index();
            $table->string('name', 255);
            $table->string('media_type', 40);
            $table->unsignedInteger('size_bytes');
            $table->char('request_key', 32)->unique();
            $table->dateTime('attached_at');
            $table->unsignedBigInteger('attached_by')->nullable();

            $table->index(['document_type', 'document_id']);
        });

        Schema::create('receipt_removals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receipt_id')->unique()->constrained('receipts')->restrictOnDelete();
            $table->string('reason', 200)->nullable();
            $table->char('request_key', 32)->unique();
            $table->dateTime('removed_at');
            $table->unsignedBigInteger('removed_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_removals');
        Schema::dropIfExists('receipts');
    }
};
