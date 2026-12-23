<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Finished statements and their undos (the bank import plan's sections I and
 * M). Both are INSERT-ONLY: only the latest standing statement of an account
 * is undone, by a row of reconciliation_undos, with a reason, once (a unique
 * key).
 *
 * The four figures carry the ledger's sign, and the closing balance is the
 * books' balance less what was outstanding plus what straddles the end date
 * (ruling R1); a CHECK in the guard pack repeats it. last_entry_id and
 * last_match_id are marks, not references: the largest ids when the statement
 * was finished (0 for none), so its report says the same for ever (R13a).
 * An account may have the same end date twice, once undone, so that end dates
 * go forward is the service's rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reconciliations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->date('end_date');
            $table->bigInteger('closing_minor');
            $table->bigInteger('book_minor');
            $table->bigInteger('outstanding_minor');
            $table->bigInteger('straddling_minor');
            $table->unsignedInteger('bank_line_count');
            $table->unsignedInteger('outstanding_count');
            $table->unsignedInteger('straddling_count');
            $table->unsignedBigInteger('last_entry_id');
            $table->unsignedBigInteger('last_match_id');
            $table->char('request_key', 32)->unique();
            $table->dateTime('finished_at');
            $table->unsignedBigInteger('finished_by')->nullable();

            $table->index(['account_id', 'end_date']);
        });

        Schema::create('reconciliation_undos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reconciliation_id')->unique()->constrained('reconciliations')->restrictOnDelete();
            $table->string('reason', 200);
            $table->dateTime('undone_at');
            $table->unsignedBigInteger('undone_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_undos');
        Schema::dropIfExists('reconciliations');
    }
};
