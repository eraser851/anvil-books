<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A vendor's default account (the expenses plan's sections B and N): the
 * account the first line of a new expense to this vendor starts with, NULL
 * for none. It only fills a form: changing it changes nothing recorded. An
 * account not allowed on an expense line is refused by the service, not here.
 * A new migration, because the applied ones are never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->foreignId('default_account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_account_id');
        });
    }
};
