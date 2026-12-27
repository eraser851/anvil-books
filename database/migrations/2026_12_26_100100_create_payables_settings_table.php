<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The payables start date (the bills plan's sections E and I): from it
 * payables move only through bills, bill payments and vendor credits. NULL
 * until it is set, and then everything works as before. One row, id 1,
 * written only by App\Bills\PayablesSettings; it may be changed until a
 * document exists. A table of its own, as invoicing_settings is, so the row
 * travels in every export and backup like any other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payables_settings', function (Blueprint $table) {
            $table->id();
            $table->date('start_date')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payables_settings');
    }
};
