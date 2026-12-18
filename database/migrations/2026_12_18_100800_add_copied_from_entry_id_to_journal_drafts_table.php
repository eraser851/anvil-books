<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A draft can be copied from a posted entry ("Reverse and copy to a new
 * draft", the framework plan's section E; the owner's decision of December
 * 18, 2026, with the mockups' approval): copied_from_entry_id names the entry
 * it was copied from, NULL for a draft started empty. The entry is never
 * deleted (the ledger is insert-only), and the foreign key refuses it anyway.
 * A new migration, because the applied ones are never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->foreignId('copied_from_entry_id')->nullable()->constrained('ledger_entries')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('copied_from_entry_id');
        });
    }
};
