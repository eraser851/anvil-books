<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Sales tax rates (the invoicing plan's section F): one rate at a time per
 * install, each from the date it starts until the next one starts. The rate
 * is held in millionths (8% is 80000; 8.875% is 88750). The unique start date
 * keeps one rate in force on any date. A rate from 1 to 999999 is the
 * service's rule, repeated by a CHECK in the guard pack.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_tax_rates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 60);
            $table->unsignedInteger('rate_millionths');
            $table->date('starts_on')->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_tax_rates');
    }
};
