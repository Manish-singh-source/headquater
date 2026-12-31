<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseReturn extends Model
{
    protected $guarded = [];
    protected $casts = ['return_date' => 'date', 'dispatch_date' => 'date', 'requested_at' => 'datetime', 'approved_at' => 'datetime', 'dispatched_at' => 'datetime', 'vendor_confirmed_at' => 'datetime', 'completed_at' => 'datetime'];

    public function items() { return $this->hasMany(PurchaseReturnItem::class); }
    public function purchaseOrder() { return $this->belongsTo(PurchaseOrder::class); }
    public function vendor() { return $this->belongsTo(Vendor::class); }
    public function warehouse() { return $this->belongsTo(Warehouse::class); }
    public function isManual(): bool { return $this->source_type === 'manual'; }
    public function isUnsellable(): bool { return $this->stock_bucket === 'unsellable'; }

    /** Unsellable quantity already promised to submitted (not yet dispatched) vendor returns. */
    public static function unsellableHeld(int $warehouseId, string $sku, ?int $excludeReturnId = null): float
    {
        return (float) PurchaseReturnItem::query()
            ->where('sku', $sku)
            ->whereHas('purchaseReturn', fn ($q) => $q->where('warehouse_id', $warehouseId)->where('stock_bucket', 'unsellable')->where('status', 'approved')
                ->when($excludeReturnId, fn ($w) => $w->where('id', '!=', $excludeReturnId)))
            ->sum('quantity');
    }
}
