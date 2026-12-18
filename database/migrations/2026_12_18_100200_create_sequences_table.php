<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Numbering sequences (J- for journal entries, OB- for the opening entry; the
 * port adds invoices and bills). A number is given when an entry posts, from
 * this row, locked and advanced inside the posting transaction, so numbers
 * are gapless and never reused. "year" is 0 for a sequence that never resets,
 * not NULL, because a unique key ignores NULLs on every engine.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sequences', function (Blueprint $table) {
            $table->id();
            $table->string('key', 20);
            $table->string('prefix', 10);
            $table->unsignedBigInteger('next_number');
            $table->unsignedTinyInteger('padding');
            $table->boolean('yearly');
            $table->unsignedSmallInteger('year');
            $table->timestamps();

            $table->unique(['key', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sequences');
    }
};
