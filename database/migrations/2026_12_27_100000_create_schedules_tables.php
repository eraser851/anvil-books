<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * What comes round (the recurring documents plan's section N): a schedule and
 * the lines it fills in. A schedule is a setting, so both tables may change; it
 * never posts, issues or pays anything.
 *
 * kind is "invoice", "bill", "expense" or "journal". every and unit ("week" or
 * "month") say how often, counted from first_date; the schedule goes on until
 * it is retired, or has a last date or a number of times, one of the two. The
 * dates are worked out, never stored.
 *
 * contact_id is an invoice's customer, a bill's vendor or an expense's vendor
 * (which may be none); a journal entry names its contacts on its lines.
 * account_id and method are an expense's: the account it is paid from, and how.
 *
 * version starts at 1 and goes up with every change, and when the schedule is
 * retired, so an old page cannot undo a newer change. form_key, as on the
 * drafts, lets the form of a new schedule sent twice make one schedule.
 *
 * A line of an invoice has a quantity and a unit price, any other an amount: an
 * expense's or a bill's as its own lines have it, a journal entry's with the
 * ledger's sign. One left empty is asked for each time.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schedules', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);
            $table->string('name', 120);
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->restrictOnDelete();
            $table->unsignedSmallInteger('every');
            $table->string('unit', 10);
            $table->date('first_date');
            $table->date('last_date')->nullable();
            $table->unsignedSmallInteger('times')->nullable();
            $table->string('memo', 500)->nullable();
            $table->foreignId('account_id')->nullable()->constrained('ledger_accounts')->restrictOnDelete();
            $table->string('method', 20)->nullable();
            $table->unsignedInteger('version');
            $table->dateTime('retired_at')->nullable();
            $table->uuid('form_key')->nullable()->unique();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::create('schedule_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('schedule_id')->constrained('schedules')->restrictOnDelete();
            $table->unsignedSmallInteger('line_no');
            $table->foreignId('item_id')->nullable()->constrained('items')->restrictOnDelete();
            $table->foreignId('account_id')->constrained('ledger_accounts')->restrictOnDelete();
            $table->foreignId('contact_id')->nullable()->constrained('contacts')->restrictOnDelete();
            $table->text('description')->nullable();
            $table->decimal('quantity', 14, 4)->nullable();
            $table->bigInteger('unit_price_minor')->nullable();
            $table->bigInteger('amount_minor')->nullable();
            $table->boolean('taxable');
            $table->string('memo', 255)->nullable();

            $table->unique(['schedule_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('schedule_lines');
        Schema::dropIfExists('schedules');
    }
};
