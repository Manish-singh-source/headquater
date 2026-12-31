<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Sales returns lost the separate "Goods received" and "Complete" steps: move rows waiting on them forward. No stock changes. */
return new class extends Migration
{
    public function up(): void
    {
        $ids = DB::table('sales_returns')->where('status', 'approved')->pluck('id');
        DB::table('sales_return_items')->whereIn('sales_return_id', $ids)->update(['received_quantity' => DB::raw('requested_quantity')]);
        DB::table('sales_returns')->whereIn('id', $ids)->update(['status' => 'received', 'received_at' => now(), 'received_date' => now()->toDateString()]);
        DB::table('sales_returns')->where('status', 'qc_completed')->update(['status' => 'completed', 'completed_at' => now()]);
    }

    public function down(): void {}
};
