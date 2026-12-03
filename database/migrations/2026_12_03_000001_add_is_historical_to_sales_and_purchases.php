<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historical invoices are old paper invoices entered after go-live: they record money and history but never move stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['sales', 'purchases'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->boolean('is_historical')->default(false)->after('status');
            });
        }
    }

    public function down(): void
    {
        foreach (['sales', 'purchases'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn('is_historical');
            });
        }
    }
};
