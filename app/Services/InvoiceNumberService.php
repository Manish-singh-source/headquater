<?php

namespace App\Services;

use App\Models\Invoice;

class InvoiceNumberService
{
    /**
     * Get the next IIPL invoice number.
     *
     * The caller must already be inside the invoice-creation transaction so
     * the locked rows remain locked until the new invoice is committed.
     */
    public function nextNumber(): string
    {
        $maxNumber = 0;

        // withCancelled(): a cancelled invoice keeps its number, so it must still count here.
        Invoice::withCancelled()
            ->where('invoice_number', 'like', 'IIPL-%')
            ->lockForUpdate()
            ->pluck('invoice_number')
            ->each(function ($invoiceNumber) use (&$maxNumber) {
                if (preg_match('/^IIPL-(\d+)$/', trim((string) $invoiceNumber), $matches)) {
                    $maxNumber = max($maxNumber, (int) $matches[1]);
                }
            });

        return 'IIPL-'.str_pad((string) ($maxNumber + 1), 4, '0', STR_PAD_LEFT);
    }
}
