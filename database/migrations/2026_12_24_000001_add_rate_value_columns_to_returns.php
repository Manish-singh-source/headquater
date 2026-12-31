<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['purchase_return_items', 'sales_return_items'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->decimal('rate', 15, 2)->nullable();
                $table->decimal('gst_percent', 6, 2)->nullable();
                $table->decimal('line_amount', 15, 2)->nullable();
                $table->decimal('tax_amount', 15, 2)->nullable();
                $table->decimal('total_amount', 15, 2)->nullable();
            });
        }
        foreach (['purchase_returns', 'sales_returns'] as $t) {
            Schema::table($t, function (Blueprint $table) {
                $table->decimal('subtotal', 15, 2)->nullable();
                $table->decimal('tax_total', 15, 2)->nullable();
                $table->decimal('total_amount', 15, 2)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['purchase_return_items', 'sales_return_items'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->dropColumn(['rate', 'gst_percent', 'line_amount', 'tax_amount', 'total_amount']));
        }
        foreach (['purchase_returns', 'sales_returns'] as $t) {
            Schema::table($t, fn (Blueprint $table) => $table->dropColumn(['subtotal', 'tax_total', 'total_amount']));
        }
    }
};
