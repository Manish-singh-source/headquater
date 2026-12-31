<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_returns', function (Blueprint $table) {
            $table->timestamp('requested_at')->nullable()->after('status');
            $table->foreignId('approved_by')->nullable()->after('requested_at')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->foreignId('dispatched_by')->nullable()->after('approved_at')->constrained('users')->nullOnDelete();
            $table->timestamp('dispatched_at')->nullable()->after('dispatched_by');
            $table->timestamp('vendor_confirmed_at')->nullable()->after('dispatched_at');
            $table->string('vendor_confirmation_reference')->nullable()->after('vendor_confirmed_at');
            $table->timestamp('completed_at')->nullable()->after('vendor_confirmation_reference');
        });

        Schema::table('purchase_return_items', function (Blueprint $table) {
            $table->unsignedBigInteger('reserved_warehouse_id')->nullable()->after('purchase_order_product_id');
            $table->decimal('reserved_quantity', 15, 2)->default(0)->after('reserved_warehouse_id');
        });

        Schema::table('sales_returns', function (Blueprint $table) {
            $table->unsignedBigInteger('sales_order_id')->nullable()->after('invoice_id');
            $table->timestamp('requested_at')->nullable()->after('status');
            $table->foreignId('approved_by')->nullable()->after('requested_at')->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable()->after('approved_by');
            $table->timestamp('received_at')->nullable()->after('approved_at');
            $table->timestamp('qc_completed_at')->nullable()->after('received_at');
            $table->timestamp('completed_at')->nullable()->after('qc_completed_at');
        });

        Schema::table('warehouse_stock_logs', function (Blueprint $table) {
            $table->decimal('quantity', 15, 2)->nullable()->after('block_quantity');
            $table->string('movement_type', 50)->nullable()->after('quantity');
            $table->string('reference_type', 50)->nullable()->after('movement_type');
            $table->unsignedBigInteger('reference_id')->nullable()->after('reference_type');
        });
    }

    public function down(): void
    {
        Schema::table('warehouse_stock_logs', function (Blueprint $table) {
            $table->dropColumn(['quantity', 'movement_type', 'reference_type', 'reference_id']);
        });
        Schema::table('sales_returns', function (Blueprint $table) {
            $table->dropForeign(['approved_by']);
            $table->dropColumn(['sales_order_id', 'requested_at', 'approved_by', 'approved_at', 'received_at', 'qc_completed_at', 'completed_at']);
        });
        Schema::table('purchase_return_items', function (Blueprint $table) {
            $table->dropColumn(['reserved_warehouse_id', 'reserved_quantity']);
        });
        Schema::table('purchase_returns', function (Blueprint $table) {
            $table->dropForeign(['approved_by']);
            $table->dropForeign(['dispatched_by']);
            $table->dropColumn(['requested_at', 'approved_by', 'approved_at', 'dispatched_by', 'dispatched_at', 'vendor_confirmed_at', 'vendor_confirmation_reference', 'completed_at']);
        });
    }
};
