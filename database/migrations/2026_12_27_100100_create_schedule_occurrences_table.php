<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The answers to a schedule's dates (the recurring documents plan's section
 * N). INSERT-ONLY: one row says that one due date was made, linked or skipped,
 * and is never changed. The unique key keeps two windows from answering one
 * attempt twice.
 *
 * answer is "made" (a document was made from the schedule), "linked" (one that
 * was recorded already is the one) or "skipped" (no document, and a reason if
 * one was given). document_type is "vendor_bill", "expense", "invoice_draft" or
 * "journal_draft"; document_id is that row's id, a plain number because it
 * names one of several tables, and because a draft may be discarded later while
 * its answer stays. An invoice or an entry is found through its draft.
 *
 * attempt starts at 1. A date has a next attempt only when the document of the
 * one before is void or its draft was discarded; that is the service's rule.
 *
 * What a row names is indexed and not unique: a discarded draft's id can be
 * given again after a restore, so two answers may name the same number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedule_occurrences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained('schedules')->restrictOnDelete();
            $table->date('due_date');
            $table->unsignedSmallInteger('attempt');
            $table->string('answer', 10);
            $table->string('document_type', 20)->nullable();
            $table->unsignedBigInteger('document_id')->nullable();
            $table->string('reason', 500)->nullable();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();

            $table->unique(['schedule_id', 'due_date', 'attempt']);
            $table->index(['document_type', 'document_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_occurrences');
    }
};
