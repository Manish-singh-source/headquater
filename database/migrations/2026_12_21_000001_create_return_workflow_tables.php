<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('purchase_returns')) {
            Schema::create('purchase_returns', function (Blueprint $table) {
            $table->id();
            $table->string('return_number')->unique();
            $table->string('source_type')->default('purchase_order');
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->unsignedBigInteger('vendor_id')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->date('return_date');
            $table->string('vendor_invoice_reference')->nullable();
            $table->string('main_reason')->nullable();
            $table->string('settlement_type')->nullable();
            $table->string('settlement_reference')->nullable();
            $table->string('challan_reference')->nullable();
            $table->string('courier_reference')->nullable();
            $table->date('dispatch_date')->nullable();
            $table->string('status')->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'warehouse_id']);
            });
        }

        if (! Schema::hasTable('purchase_return_items')) {
            Schema::create('purchase_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_return_id')->constrained()->cascadeOnDelete();
            $table->string('sku');
            $table->string('product_name')->nullable();
            $table->decimal('quantity', 15, 2);
            $table->string('condition')->nullable();
            $table->string('reason')->nullable();
            $table->unsignedBigInteger('purchase_order_product_id')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamps();
            $table->index(['sku', 'purchase_return_id']);
            });
        }

        if (! Schema::hasTable('sales_returns')) {
            Schema::create('sales_returns', function (Blueprint $table) {
            $table->id();
            $table->string('return_number')->unique();
            $table->string('source_type')->default('invoice');
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable();
            $table->unsignedBigInteger('warehouse_id')->nullable();
            $table->date('return_date');
            $table->string('external_reference')->nullable();
            $table->string('main_reason')->nullable();
            $table->string('settlement_type')->nullable();
            $table->string('settlement_reference')->nullable();
            $table->string('status')->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'warehouse_id']);
            });
        }

        if (! Schema::hasTable('sales_return_items')) {
            Schema::create('sales_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_return_id')->constrained()->cascadeOnDelete();
            $table->string('sku');
            $table->string('product_name')->nullable();
            $table->decimal('requested_quantity', 15, 2);
            $table->decimal('received_quantity', 15, 2)->default(0);
            $table->string('condition')->nullable();
            $table->string('reason')->nullable();
            $table->string('qc_result')->nullable();
            $table->unsignedBigInteger('invoice_detail_id')->nullable();
            $table->timestamp('qc_completed_at')->nullable();
            $table->timestamps();
            $table->index(['sku', 'sales_return_id']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_return_items');
        Schema::dropIfExists('sales_returns');
        Schema::dropIfExists('purchase_return_items');
        Schema::dropIfExists('purchase_returns');
    }
};
