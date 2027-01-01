<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The business's phone and email on its documents (the plan for 0.14, order
 * step 4): each issued invoice, credit note and estimate keeps its own copy,
 * beside seller_name and seller_address. NULL: there was none when it was
 * issued, or it was issued before this. Nothing fills in an older row: its PDF
 * was made without them and is never made again. The lengths are the ones
 * Settings › Branding takes (Anvil\Platform\BusinessContact).
 *
 * Each column is added only where it is missing, so a run that stopped between
 * two tables (MySQL and MariaDB take no ALTER TABLE back) can be run again.
 * A new migration, because the applied ones are never edited.
 */
return new class extends Migration
{
    private const TABLES = ['invoices', 'credit_notes', 'estimates'];

    private const COLUMNS = ['seller_phone' => 40, 'seller_email' => 255];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            $missing = array_filter(self::COLUMNS, static fn (string $column): bool => ! Schema::hasColumn($name, $column), ARRAY_FILTER_USE_KEY);

            if ($missing !== []) {
                Schema::table($name, function (Blueprint $table) use ($missing) {
                    foreach ($missing as $column => $length) {
                        $table->string($column, $length)->nullable();
                    }
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            $there = array_values(array_filter(array_keys(self::COLUMNS), static fn (string $column): bool => Schema::hasColumn($name, $column)));

            if ($there !== []) {
                Schema::table($name, function (Blueprint $table) use ($there) {
                    $table->dropColumn($there);
                });
            }
        }
    }
};
