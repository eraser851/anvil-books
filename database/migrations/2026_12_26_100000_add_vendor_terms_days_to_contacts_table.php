<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A vendor's payment terms in days (the bills plan's sections A and I): a
 * new bill's due date is its date plus these. NULL for none: such a bill is
 * due on its own date. Apart from terms_days, which are the contact's terms as
 * a customer: a contact can be both. A new migration, because the applied
 * ones are never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->unsignedSmallInteger('vendor_terms_days')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('vendor_terms_days');
        });
    }
};
