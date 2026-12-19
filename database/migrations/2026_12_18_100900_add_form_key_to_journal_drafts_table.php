<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The new-entry form's key (a UUID the page carries), so the same form sent
 * twice makes one draft. Two requests that arrive together (a double click on
 * a server that answers both at once) each read their own copy of the session,
 * so the key is held here, by a unique index, and not only in the session.
 * NULL for a draft not started from that form (a copy of a posted entry).
 * A new migration, because the applied ones are never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->uuid('form_key')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->dropUnique(['form_key']);
            $table->dropColumn('form_key');
        });
    }
};
