<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            // 'active' for every existing invoice; 'cancelled' once cancelled.
            $table->string('status', 20)->default('active')->after('invoice_number')->index();
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->text('cancel_remarks')->nullable();
            // returned = stock went back to a warehouse, kept = goods stay dispatched, none = nothing to move
            $table->string('cancel_stock_action', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropColumn([
                'status',
                'cancelled_at',
                'cancelled_by',
                'cancel_reason',
                'cancel_remarks',
                'cancel_stock_action',
            ]);
        });
    }
};
