<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // unsellable stock is its own bucket: it is NOT part of available / original quantity
        Schema::table('warehouse_stocks', function (Blueprint $table) { $table->double('unsellable_quantity')->default(0)->after('reserved_quantity'); });
        Schema::table('sales_return_items', function (Blueprint $table) {
            $table->decimal('sellable_quantity', 15, 2)->default(0)->after('received_quantity');
            $table->decimal('unsellable_quantity', 15, 2)->default(0)->after('sellable_quantity');
        });
        Schema::table('purchase_returns', function (Blueprint $table) { $table->string('stock_bucket', 20)->default('sellable')->after('warehouse_id'); });
        DB::table('sales_return_items')->where('qc_result', 'restock')->update(['sellable_quantity' => DB::raw('received_quantity')]);
    }

    public function down(): void
    {
        Schema::table('warehouse_stocks', function (Blueprint $table) { $table->dropColumn('unsellable_quantity'); });
        Schema::table('sales_return_items', function (Blueprint $table) { $table->dropColumn(['sellable_quantity', 'unsellable_quantity']); });
        Schema::table('purchase_returns', function (Blueprint $table) { $table->dropColumn('stock_bucket'); });
    }
};
