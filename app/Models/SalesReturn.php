<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesReturn extends Model
{
    protected $guarded = [];
    protected $casts = ['return_date' => 'date', 'requested_at' => 'datetime', 'approved_at' => 'datetime', 'received_at' => 'datetime', 'qc_completed_at' => 'datetime', 'completed_at' => 'datetime'];
    public function isManual(): bool { return $this->source_type === 'manual'; }
    public function items() { return $this->hasMany(SalesReturnItem::class); }
    public function invoice() { return $this->belongsTo(Invoice::class); }
    public function customer() { return $this->belongsTo(Customer::class); }
    public function warehouse() { return $this->belongsTo(Warehouse::class); }
}
