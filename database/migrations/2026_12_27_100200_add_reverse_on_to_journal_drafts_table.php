<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * "Reverse on" (the recurring documents plan's section M): the date a journal
 * entry is turned around again, NULL for one that is not. It is after the
 * entry's date, which is asked when the draft is posted and not here: a draft
 * may still be incomplete or wrong. Nothing reads or writes it yet.
 * A new migration, because the applied ones are never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->date('reverse_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('journal_drafts', function (Blueprint $table) {
            $table->dropColumn('reverse_on');
        });
    }
};
