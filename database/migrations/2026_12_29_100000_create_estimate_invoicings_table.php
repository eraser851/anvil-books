<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The lines of estimates that were copied to invoice drafts (section P of the
 * plan for 0.13). INSERT-ONLY: one row for each line copied, written with the
 * draft and never changed. Whether the line still counts as invoiced is worked
 * out from the draft, the invoice it became and that invoice's void, and is
 * stored nowhere (App\Estimates\LinePlaces).
 *
 * invoice_draft_id is a plain number with no foreign key: a discarded draft's
 * row is deleted, and this row must neither stop that nor go with it. A number
 * alone could one day be another draft's (a restored install counts on from the
 * highest id it holds), so a draft is this row's only when its form key is the
 * one made from request_key too. draft_line_no is the line's place in the draft
 * as it was copied, 1, 2, 3 and so on; the draft may be changed afterwards.
 *
 * request_key (32 lower-case hex characters) is the copy form's, the same on
 * every row of one copy: the form sent twice gives the first draft again. Its
 * unique key is with the line, since one form copies a line once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estimate_invoicings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('estimate_line_id')->index()->constrained('estimate_lines')->restrictOnDelete();
            $table->unsignedBigInteger('invoice_draft_id')->index();
            $table->unsignedSmallInteger('draft_line_no');
            $table->char('request_key', 32);
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();

            $table->unique(['request_key', 'estimate_line_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estimate_invoicings');
    }
};
