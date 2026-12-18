<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The ledger's entries. INSERT-ONLY: nothing in Anvil Books ever updates or
 * deletes a row of this table. A mistake is corrected by a new entry that
 * reverses it (reverses_entry_id). See docs/databases.md, "The ledger's tables".
 *
 * The same source event posts once (the unique key on source_type, source_id
 * and source_event; source_id is 0, never NULL, for a source that is the
 * install itself, so the key always holds). An entry is reversed at most once
 * (the unique key on reverses_entry_id; NULL for every entry that reverses
 * nothing). posted_by is kept as a number, not a foreign key, so the entry
 * outlives the account that posted it. The fingerprint is the entry's link in
 * the tamper-evidence chain.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->string('number', 24)->unique();
            $table->date('entry_date')->index();
            // opening, journal or reversal; the port adds its own.
            $table->string('kind', 20);
            $table->string('source_type', 40);
            $table->unsignedBigInteger('source_id');
            $table->string('source_event', 20);
            $table->string('memo', 500);
            $table->foreignId('reverses_entry_id')->nullable()->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->dateTime('posted_at');
            $table->unsignedBigInteger('posted_by')->nullable();
            $table->char('fingerprint', 64);

            $table->unique(['source_type', 'source_id', 'source_event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_entries');
    }
};
