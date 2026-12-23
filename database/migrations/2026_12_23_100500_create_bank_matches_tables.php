<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Matches, their lines and their removals (the bank import plan's sections E
 * and M): a person's word that these bank lines are those money lines. All
 * three are INSERT-ONLY; a match is taken off by a row of
 * bank_match_removals, once (a unique key), and its rows stay.
 *
 * made is "matched" (to something already recorded), "recorded" (the document
 * was recorded from the bank's line) or "returned" (a payment the bank took
 * back); for the last two document_type and document_id name the document, a
 * plain number because it names one of several tables. rule_id is the rule
 * that suggested it. reason is given when money lines alone are matched
 * (ruling R13a).
 *
 * A match's line is one bank line, one money line (ledger_line_id) or one
 * item of the bank start (start_item_id), exactly one of the three; a CHECK in
 * the guard pack repeats it. The keys start with the line, so whether a line
 * is matched is read from them. That the two sides are equal, on one account,
 * and no line is in two standing matches, are the service's rules, kept under
 * the ledger's lock: no unique key can say the last, since a match taken off
 * keeps its rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_matches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->index()->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('made', 20);
            $table->foreignId('rule_id')->nullable()->constrained('bank_rules')->restrictOnDelete();
            $table->string('document_type', 20)->nullable();
            $table->unsignedBigInteger('document_id')->nullable();
            $table->string('reason', 200)->nullable();
            $table->char('request_key', 32)->unique();
            $table->dateTime('matched_at');
            $table->unsignedBigInteger('matched_by')->nullable();

            $table->index(['document_type', 'document_id']);
        });

        Schema::create('bank_match_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_match_id')->index()->constrained('bank_matches')->restrictOnDelete();
            $table->foreignId('bank_line_id')->nullable()->constrained('bank_lines')->restrictOnDelete();
            $table->foreignId('ledger_line_id')->nullable()->constrained('ledger_lines')->restrictOnDelete();
            $table->foreignId('start_item_id')->nullable()->constrained('bank_start_items')->restrictOnDelete();
            $table->bigInteger('amount_minor');

            $table->unique(['bank_line_id', 'bank_match_id']);
            $table->unique(['ledger_line_id', 'bank_match_id']);
            $table->unique(['start_item_id', 'bank_match_id']);
        });

        Schema::create('bank_match_removals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_match_id')->unique()->constrained('bank_matches')->restrictOnDelete();
            $table->string('reason', 200)->nullable();
            $table->dateTime('removed_at');
            $table->unsignedBigInteger('removed_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_match_removals');
        Schema::dropIfExists('bank_match_lines');
        Schema::dropIfExists('bank_matches');
    }
};
