<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Imports, their removals and the bank's lines (the bank import plan's
 * sections B, D and M). All three are INSERT-ONLY: a bank line is evidence,
 * kept as the bank wrote it, and moves no balance. A wrong import is taken
 * off whole by a row of bank_import_removals, with a reason, once (a unique
 * key); its lines then stop counting and stay.
 *
 * format is csv, ofx, qfx or typed; a typed line has no file, so no name,
 * size or sha256. The file itself is not kept. The six counts say what became
 * of the file's lines (ruling R6): brought in, already here, looks alike and
 * not ticked, on or before the bank start, inside a reconciled statement, and
 * left out by the person. They add up to file_lines, and an import that
 * brings in nothing writes no row (R5); CHECKs in the guard pack repeat both.
 *
 * A bank line's amount carries the ledger's sign (section C) and is never
 * zero. identity is a digest of what makes a line the same line, and ordinal
 * counts the lines alike: the next after the largest ever used for that
 * identity, on imports taken off too. fitid is the bank's own id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('format', 10);
            $table->string('file_name', 255)->nullable();
            $table->unsignedInteger('size_bytes')->nullable();
            $table->char('sha256', 64)->nullable();
            $table->date('first_date');
            $table->date('last_date');
            $table->bigInteger('bank_balance_minor')->nullable();
            $table->date('bank_balance_date')->nullable();
            $table->unsignedInteger('file_lines');
            $table->unsignedInteger('new_count');
            $table->unsignedInteger('already_here_count');
            $table->unsignedInteger('looks_alike_count');
            $table->unsignedInteger('before_start_count');
            $table->unsignedInteger('reconciled_count');
            $table->unsignedInteger('left_out_count');
            $table->char('request_key', 32)->unique();
            $table->dateTime('imported_at');
            $table->unsignedBigInteger('imported_by')->nullable();

            $table->index(['account_id', 'last_date']);
        });

        Schema::create('bank_import_removals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_import_id')->unique()->constrained('bank_imports')->restrictOnDelete();
            $table->string('reason', 200);
            $table->dateTime('removed_at');
            $table->unsignedBigInteger('removed_by')->nullable();
        });

        Schema::create('bank_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('bank_import_id')->index()->constrained('bank_imports')->restrictOnDelete();
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->date('line_date');
            $table->bigInteger('amount_minor');
            $table->text('description');
            $table->text('memo')->nullable();
            $table->string('check_number', 100)->nullable();
            $table->string('fitid', 255)->nullable();
            $table->char('identity', 64);
            $table->unsignedInteger('ordinal');
            $table->string('flag', 20)->nullable();

            $table->unique(['account_id', 'identity', 'ordinal']);
            $table->index(['account_id', 'line_date']);
            $table->index(['account_id', 'fitid']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_lines');
        Schema::dropIfExists('bank_import_removals');
        Schema::dropIfExists('bank_imports');
    }
};
