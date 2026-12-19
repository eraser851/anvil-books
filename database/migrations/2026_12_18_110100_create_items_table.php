<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The items list (the invoicing plan's section B): what the business sells,
 * each with a unit price in whole minor units (0 for one priced each time),
 * the income account its lines go to and whether it is taxable. A line copies
 * the item when it is added, so changing or retiring an item never changes a
 * document. An item named on a draft line is kept by that line's foreign key;
 * issued lines keep its id as a plain number, and App\Invoicing\Items refuses
 * to delete an item any line names.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('items', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120)->index();
            $table->text('description')->nullable();
            $table->bigInteger('unit_price_minor');
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->boolean('taxable');
            $table->dateTime('retired_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('items');
    }
};
