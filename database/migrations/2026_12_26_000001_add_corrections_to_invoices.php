<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credit notes and storno invoices: `kind` tells the documents apart,
 * `corrects_id` points a correction at the invoice it corrects. Both
 * additive; existing rows become `kind = invoice`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $table = config('invoicing.tables.invoices', 'invoices');

        if (! Schema::hasColumn($table, 'kind')) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('kind', 20)->default('invoice');
            });
        }

        if (! Schema::hasColumn($table, 'corrects_id')) {
            Schema::table($table, function (Blueprint $t) {
                $t->uuid('corrects_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        $table = config('invoicing.tables.invoices', 'invoices');

        if (Schema::hasColumn($table, 'corrects_id')) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropIndex(['corrects_id']);
                $t->dropColumn('corrects_id');
            });
        }

        if (Schema::hasColumn($table, 'kind')) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropColumn('kind');
            });
        }
    }
};
