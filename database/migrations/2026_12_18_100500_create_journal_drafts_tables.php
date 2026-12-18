<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Journal entries being written, before they post. Drafts live here so the
 * ledger holds only what is final. A draft may be incomplete; only posting
 * demands that it balance. Once posted, posted_entry_id names its entry and
 * the draft stays as the entry's source, read-only. "version" lets two tabs
 * editing one draft notice each other. A discarded draft is deleted, and its
 * lines with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('journal_drafts', function (Blueprint $table) {
            $table->id();
            $table->date('entry_date')->nullable();
            $table->string('memo', 500)->nullable();
            $table->unsignedInteger('version');
            $table->foreignId('posted_entry_id')->nullable()->unique()->constrained('ledger_entries')->restrictOnDelete();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('journal_draft_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('draft_id')->constrained('journal_drafts')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->bigInteger('amount_minor')->nullable();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->restrictOnDelete();
            $table->string('memo', 255)->nullable();

            $table->unique(['draft_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('journal_draft_lines');
        Schema::dropIfExists('journal_drafts');
    }
};
