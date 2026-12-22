<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Money moved between two of the business's own bank or card accounts (the
 * expenses plan's sections E and N): savings to checking, or paying the card
 * from checking. INSERT-ONLY; a transfer recorded by mistake is voided. It
 * has no vendor and no lines. An amount above zero and two different accounts
 * are the service's rules, and two CHECKs in the guard pack repeat them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('transfers', function (Blueprint $table) {
            $table->id();
            $table->date('transfer_date')->index();
            $table->foreignId('from_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('to_account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->bigInteger('amount_minor');
            $table->string('reference', 100)->nullable();
            $table->string('memo', 500)->nullable();
            $table->foreignId('entry_id')->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfers');
    }
};
