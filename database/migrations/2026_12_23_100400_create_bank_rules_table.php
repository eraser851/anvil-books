<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Bank rules (the bank import plan's sections F and M): what to suggest for a
 * bank line that has these words. A SETTING: a rule can be changed and
 * retired, each change in the history, and nothing recorded changes with it.
 * It is retired, never deleted, since a match keeps the rule that spoke.
 *
 * sort_order is the person's order, the first that fits wins. account_id is
 * the bank account the rule is for, NULL for all of them; how is contains,
 * starts_with or exactly; direction is in, out or either. The rest is what it
 * suggests: a kind of document, a vendor (contact_id), the account of its
 * line (to_account_id) and a memo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('sort_order');
            $table->foreignId('account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('how', 20);
            $table->string('text', 255);
            $table->string('direction', 10);
            $table->bigInteger('amount_minor')->nullable();
            $table->string('kind', 20);
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->restrictOnDelete();
            $table->foreignId('to_account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('memo', 500)->nullable();
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_rules');
    }
};
