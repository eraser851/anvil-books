<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Estimates being written, and their lines (section P of the plan for 0.13).
 * A draft may be incomplete and has no number. Issuing writes an estimate and
 * records it on the draft under a unique key, so a draft issued twice gives
 * one estimate; after that the draft does not change. version catches two
 * tabs editing one draft; form_key lets the new-draft form sent twice make one
 * draft. A discarded draft is deleted, with its lines.
 *
 * replaces_estimate_id is the estimate a changed offer is to replace, named
 * from the draft on. It is not unique here: the old estimate is replaced only
 * when the new one is issued.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estimate_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->restrictOnDelete();
            $table->date('estimate_date')->nullable();
            $table->date('good_until')->nullable();
            $table->text('introduction')->nullable();
            $table->text('notes')->nullable();
            $table->text('terms')->nullable();
            $table->foreignId('replaces_estimate_id')->nullable()->constrained('estimates')->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->foreignId('issued_estimate_id')->nullable()->unique()->constrained('estimates')->restrictOnDelete();
            $table->uuid('form_key')->nullable()->unique();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('estimate_draft_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('draft_id')->constrained('estimate_drafts')->cascadeOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('item_id')->nullable()->constrained('items')->restrictOnDelete();
            $table->text('description')->nullable();
            $table->decimal('quantity', 14, 4)->nullable();
            $table->bigInteger('unit_price_minor')->nullable();
            $table->foreignId('account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->boolean('taxable');

            $table->unique(['draft_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estimate_draft_lines');
        Schema::dropIfExists('estimate_drafts');
    }
};
