<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A customer's invoicing fields (the invoicing plan's section B): payment
 * terms in days (NULL: the install's default; 0: due on receipt), whether the
 * customer is tax-exempt, and the exemption's note printed on its invoices (a
 * note only when exempt, kept by App\Invoicing\Customers). A new migration,
 * because the applied ones are never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->unsignedSmallInteger('terms_days')->nullable();
            $table->boolean('tax_exempt')->default(false);
            $table->string('tax_exempt_note', 200)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn(['terms_days', 'tax_exempt', 'tax_exempt_note']);
        });
    }
};
