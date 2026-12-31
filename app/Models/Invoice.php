<?php

namespace App\Models;

use App\Models\Scopes\ActiveInvoiceScope;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    //
    protected $fillable = [
        'warehouse_id',
        'invoice_number',
        'customer_id',
        'sales_order_id',
        'invoice_date',
        'round_off',
        'total_amount',
        'subtotal',
        'taxable_amount',
        'tax_amount',
        'discount_amount',
        'paid_amount',
        'balance_due',
        'payment_mode',
        'payment_status',
        'invoice_type',
        'invoice_item_type',
        'notes',
        'po_number',
        'po_date',
        'irn',
        'ack_no',
        'ack_dt',
        'signed_invoice',
        'signed_qr_code',
        'ewb_no',
        'ewb_dt',
        'ewb_valid_till',
        'einvoice_pdf',
        'ewaybill_pdf',
        'qr_code_url',
        'einvoice_status',
        'status',
        'cancelled_at',
        'cancelled_by',
        'cancel_reason',
        'cancel_remarks',
        'cancel_stock_action',
    ];

    protected static function booted(): void
    {
        static::addGlobalScope(new ActiveInvoiceScope);
    }

    /** Include cancelled invoices (list/detail screens, invoice numbering, the cancel action itself). */
    public function scopeWithCancelled($query)
    {
        return $query->withoutGlobalScope(ActiveInvoiceScope::class);
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function cancelledByUser()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    protected $casts = [
        'cancelled_at' => 'datetime',
        'invoice_date' => 'date',
        'po_date' => 'date',
        'ack_dt' => 'datetime',
        'ewb_dt' => 'datetime',
        'ewb_valid_till' => 'datetime',
    ];

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesOrder()
    {
        return $this->belongsTo(SalesOrder::class);
    }

    public function details()
    {
        return $this->hasMany(InvoiceDetails::class, 'invoice_id', 'id');
    }

    public function warehouseItems()
    {
        return $this->hasMany(InvoiceDetails::class)->with(['product', 'warehouse']);
    }

    public function appointment()
    {
        return $this->hasOne(Appointment::class);
    }

    public function dns()
    {
        return $this->hasOne(Dn::class);
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function einvoices() {
        return $this->hasMany(EInvoice::class);
    }

    public function ewaybills() {
        return $this->hasMany(Ewaybill::class);
    }

    /**
     * Report display value for E-Invoice: active IRN, else 'Cancelled' / 'No'.
     * Uses already-loaded relation to avoid extra queries.
     */
    public function einvoiceReportValue(): array
    {
        $active = $this->einvoices
            ->first(fn ($e) => $e->einvoice_status !== 'CAN' && !empty($e->irn));
        if ($active) {
            return ['value' => $active->irn, 'cancelled' => false];
        }
        $cancelled = $this->einvoices->contains(fn ($e) => $e->einvoice_status === 'CAN');
        return ['value' => 'No', 'cancelled' => $cancelled];
    }

    /**
     * Report display value for E-Way Bill: active EWB no, else 'Cancelled' / 'No'.
     */
    public function ewaybillReportValue(): array
    {
        $active = $this->ewaybills
            ->first(fn ($e) => $e->ewaybill_status !== 'CAN' && !empty($e->ewb_no));
        if ($active) {
            return ['value' => $active->ewb_no, 'cancelled' => false];
        }
        $cancelled = $this->ewaybills->contains(fn ($e) => $e->ewaybill_status === 'CAN');
        return ['value' => 'No', 'cancelled' => $cancelled];
    }

}
