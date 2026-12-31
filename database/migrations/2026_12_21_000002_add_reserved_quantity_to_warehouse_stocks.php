<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('warehouse_stocks', function (Blueprint $table) { $table->double('reserved_quantity')->default(0)->after('available_quantity'); });
    }

    public function down(): void
    {
        Schema::table('warehouse_stocks', function (Blueprint $table) { $table->dropColumn('reserved_quantity'); });
    }
};
