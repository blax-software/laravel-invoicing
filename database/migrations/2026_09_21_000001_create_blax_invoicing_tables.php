<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(config('invoicing.tables.invoice_sequences', 'invoice_sequences'), function (Blueprint $table) {
            $table->unsignedSmallInteger('year')->primary();
            $table->unsignedBigInteger('last')->default(0);
            $table->timestamps();
        });

        Schema::create(config('invoicing.tables.invoices', 'invoices'), function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number')->nullable()->unique();
            $table->unsignedSmallInteger('year')->nullable();
            $table->unsignedBigInteger('sequence')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamp('issued_at')->nullable();
            $table->date('due_at')->nullable();
            $table->date('service_date')->nullable();
            $table->string('currency', 3)->default('EUR');
            $table->string('locale', 8)->default('en');
            $table->string('tax_mode', 20)->default('vat');
            $table->json('seller');
            $table->json('buyer');
            $table->nullableUuidMorphs('invoiceable');
            $table->bigInteger('subtotal_net')->default(0);
            $table->bigInteger('tax_total')->default(0);
            $table->bigInteger('total_gross')->default(0);
            $table->text('notes')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['status', 'issued_at']);
            $table->index(['year', 'sequence']);
        });

        Schema::create(config('invoicing.tables.invoice_lines', 'invoice_lines'), function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('invoice_id');
            $table->unsignedInteger('sort')->default(0);
            $table->string('description');
            $table->decimal('quantity', 12, 3)->default(1);
            $table->bigInteger('unit_net')->default(0);
            $table->unsignedInteger('tax_rate')->default(0);
            $table->bigInteger('line_net')->default(0);
            $table->bigInteger('line_tax')->default(0);
            $table->bigInteger('line_gross')->default(0);
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['invoice_id', 'sort']);
            $table->foreign('invoice_id')
                ->references('id')
                ->on(config('invoicing.tables.invoices', 'invoices'))
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(config('invoicing.tables.invoice_lines', 'invoice_lines'));
        Schema::dropIfExists(config('invoicing.tables.invoices', 'invoices'));
        Schema::dropIfExists(config('invoicing.tables.invoice_sequences', 'invoice_sequences'));
    }
};
