<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Customers and vendors, minimal: a ledger line may name one, and a line on
 * receivables or payables must. A contact named on a line is never deleted
 * (the lines' foreign key refuses it); it can be retired.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            $table->string('name', 200)->index();
            $table->boolean('is_customer');
            $table->boolean('is_vendor');
            $table->string('email', 255)->nullable();
            $table->string('phone', 40)->nullable();
            $table->text('address')->nullable();
            $table->text('note')->nullable();
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contacts');
    }
};
