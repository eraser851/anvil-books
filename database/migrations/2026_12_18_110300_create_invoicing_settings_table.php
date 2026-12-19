<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The install's invoicing defaults (the invoicing plan's section B and J):
 * the payment terms in days for a customer with none of its own, the note
 * printed on new invoices, and the invoicing start date (NULL until it is
 * set). One row, id 1, written only by App\Invoicing\InvoicingSettings. In
 * the database rather than settings.json, because the shared settings file
 * takes only the fields of a setup step; the row travels in every export and
 * backup like any other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invoicing_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('terms_days');
            $table->text('note')->nullable();
            $table->date('start_date')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoicing_settings');
    }
};
