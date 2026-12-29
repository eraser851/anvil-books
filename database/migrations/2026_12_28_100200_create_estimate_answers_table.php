<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The answers to estimates (section P of the plan for 0.13). INSERT-ONLY: one
 * row says that an estimate was accepted, declined or withdrawn, and is never
 * changed. A later answer is a new row, and the one recorded last (the highest
 * id) counts, whatever dates they have.
 *
 * answer is "accepted", "declined" or "withdrawn". answer_date is the day the
 * answer came, as typed, and not before the estimate's date; recorded_at is
 * when it was written down. An answer posts nothing.
 *
 * request_key (32 lower-case hex characters) makes the form sent twice give
 * the first answer again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estimate_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('estimate_id')->index()->constrained('estimates')->restrictOnDelete();
            $table->string('answer', 10);
            $table->date('answer_date');
            $table->string('note', 500)->nullable();
            $table->char('request_key', 32)->unique();
            $table->dateTime('recorded_at');
            $table->unsignedBigInteger('recorded_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estimate_answers');
    }
};
