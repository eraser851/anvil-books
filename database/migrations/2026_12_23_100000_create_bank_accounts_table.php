<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What Books remembers about a bank or card account for reading its files
 * (the bank import plan's section M): a SETTING, changed as the person
 * answers, each change in the history. One row an account, none until there
 * is something to remember.
 *
 * file_key is a digest of the account's ids in a statement file, never the
 * number, and last_four the number's last four characters. How the digest is
 * made is decided with the import (ruling R24); the column only holds 64
 * characters, one account each. csv_answers is JSON, kept as text as the
 * history's values are, so every engine gives it back as it was written: one
 * set of answers with the heading row they answer. sign_answer is how the
 * person said a file writes a purchase. That the account is a bank or credit
 * card account is the service's rule.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->unique()->constrained('ledger_accounts')->restrictOnDelete();
            $table->char('file_key', 64)->nullable()->unique();
            $table->string('last_four', 4)->nullable();
            $table->longText('csv_answers')->nullable();
            $table->string('sign_answer', 20)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_accounts');
    }
};
