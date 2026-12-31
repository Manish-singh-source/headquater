<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Customer;
use App\Models\Dn;
use App\Models\EInvoice;
use App\Models\Ewaybill;
use App\Models\EwayTransportDetail;
use App\Models\Invoice;
use App\Models\InvoiceDetails;
use App\Models\Scopes\ActiveInvoiceScope;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductMapping;
use App\Models\SalesOrder;
use App\Models\SalesOrderProduct;
use App\Models\State;
use App\Models\TempOrder;
use App\Models\Warehouse;
use App\Models\WarehouseAllocation;
use App\Models\WarehouseStock;
use App\Models\WarehouseStockLog;
use App\Services\InvoiceStockReturnService;
use App\Services\InvoiceNumberService;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Spatie\SimpleExcel\SimpleExcelReader;
use Spatie\SimpleExcel\SimpleExcelWriter;

class InvoiceController extends Controller
{
    public function index(Request $request)
    {
        $user = Auth::user();
        $isSuperAdmin = $user->hasRole('Super Admin');
        $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;
        $userWarehouseId = $user->warehouse_id;
        $filters = [
            'invoice_no' => trim((string) $request->query('invoice_no', '')),
        ];

        // Fetch all invoices with relationships
        $query = Invoice::withCancelled()->with(['warehouse', 'details', 'customer', 'salesOrder.customerGroup', 'appointment', 'dns', 'payments'])
            ->orderBy('created_at', 'desc');

        $applyInvoiceFilters = function ($invoiceQuery) use ($isSuperAdmin, $isAdmin, $userWarehouseId, $filters) {
            // The invoice list also shows cancelled invoices (with a badge).
            $invoiceQuery->withoutGlobalScope(ActiveInvoiceScope::class);

            // Warehouse users can only see invoices for their warehouse
            if (! $isSuperAdmin && ! $isAdmin && $userWarehouseId) {
                $invoiceQuery->where('warehouse_id', $userWarehouseId);
            }

            if ($filters['invoice_no'] !== '') {
                $invoiceQuery->where('invoice_number', 'like', '%'.$filters['invoice_no'].'%');
            }
        };

        $applyInvoiceFilters($query);

        if ($filters['invoice_no'] !== '') {
            $invoice = (clone $query)
                ->with(['salesOrder'])
                ->first();

            if (! $invoice) {
                return redirect()->route('invoices')->with('error', 'No invoice found for the entered invoice number.');
            }

            if ($invoice->sales_order_id) {
                return redirect()->route('invoices.view', [
                    'id' => $invoice->sales_order_id,
                    'invoice_no' => $filters['invoice_no'],
                ]);
            }

            return redirect()->route('invoices-details', $invoice->id);
        }

        $invoices = $query->get();

        // Separate manual and sales order invoices
        $manualInvoices = $invoices->where('invoice_type', 'manual');
        $salesOrderInvoices = SalesOrder::with([
            'customerGroup',
            'invoices' => function ($invoiceQuery) use ($applyInvoiceFilters) {
                $applyInvoiceFilters($invoiceQuery);
            },
        ])
            ->whereHas('invoices', function ($invoiceQuery) use ($applyInvoiceFilters) {
                $applyInvoiceFilters($invoiceQuery);
            })
            ->orderBy('created_at', 'desc')
            ->get();

        return view('invoice.index', compact('invoices', 'manualInvoices', 'salesOrderInvoices', 'filters'));
    }

    public function view($id)
    {
        $user = Auth::user();
        $isSuperAdmin = $user->hasRole('Super Admin');
        $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;
        $userWarehouseId = $user->warehouse_id;

        // Fetch invoices for this sales order
        $query = Invoice::withCancelled()->with(['warehouse', 'customer', 'salesOrder', 'appointment', 'dns', 'payments', 'einvoices', 'ewaybills'])
            ->where('sales_order_id', $id);

        // Filter invoices based on user role
        if (! $isSuperAdmin && ! $isAdmin && $userWarehouseId) {
            // Warehouse users can only see invoices for their warehouse
            $query->where('warehouse_id', $userWarehouseId);
        }

        $data = [
            'title' => 'Invoices',
            'invoices' => $query->get(),
            'cancelWarehouses' => $isAdmin
                ? Warehouse::active()->orderBy('name')->get()
                : Warehouse::active()->where('id', $userWarehouseId)->get(),
        ];

        return view('invoice.invoices', $data);
    }

    public function downloadPdf($id)
    {
        $invoice = Invoice::withCancelled()->with(['warehouse', 'customer', 'salesOrder'])->findOrFail($id);

        return $this->buildInvoicePdf($invoice)->stream('Invoice-'.$invoice->invoice_number.'.pdf');
    }

    public function downloadBulkPdfs(Request $request, int $id)
    {
        $validated = $request->validate([
            'invoice_ids' => ['required', 'array', 'min:1', 'max:50'],
            'invoice_ids.*' => ['required', 'integer', 'distinct', 'exists:invoices,id'],
        ]);

        $user = Auth::user();
        $isSuperAdmin = $user->hasRole('Super Admin');
        $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;

        $invoiceQuery = Invoice::with(['warehouse', 'customer', 'salesOrder'])
            ->where('sales_order_id', $id)
            ->whereIn('id', $validated['invoice_ids']);

        if (! $isSuperAdmin && ! $isAdmin && $user->warehouse_id) {
            $invoiceQuery->where('warehouse_id', $user->warehouse_id);
        }

        $invoices = $invoiceQuery->get();
        abort_unless($invoices->count() === count($validated['invoice_ids']), 403);

        if ($invoices->count() === 1) {
            $invoice = $invoices->first();

            return $this->buildInvoicePdf($invoice)->download('Invoice-'.$invoice->invoice_number.'.pdf');
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'invoice-zip-');
        abort_if($zipPath === false, 500, 'Unable to create invoice archive.');

        $zip = new \ZipArchive;
        if ($zip->open($zipPath, \ZipArchive::OVERWRITE) !== true) {
            unlink($zipPath);
            abort(500, 'Unable to create invoice archive.');
        }

        try {
            foreach ($invoices as $invoice) {
                $fileName = 'Invoice-'.$invoice->invoice_number.'-'.$invoice->id.'.pdf';
                if (! $zip->addFromString($fileName, $this->buildInvoicePdf($invoice)->output())) {
                    throw new \RuntimeException('Unable to add an invoice PDF to the archive.');
                }
            }

            $zip->close();
        } catch (\Throwable $exception) {
            $zip->close();
            unlink($zipPath);

            throw $exception;
        }

        return response()->download($zipPath, 'Invoices-'.$id.'.zip')->deleteFileAfterSend(true);
    }

    private function buildInvoicePdf(Invoice $invoice): \Barryvdh\DomPDF\PDF
    {
        $data = [
            'title' => 'Welcome to Headquaters',
            'date' => date('m/d/Y'),
        ];
        $path = public_path('assets/images/logo-icon.png');
        $base64 = base64_encode(file_get_contents($path));
        $base64Image = 'data:image/png;base64,'.$base64;

        $sign = public_path('assets/images/sign-transparent.png');
        $sign64 = base64_encode(file_get_contents($sign));
        $sign64Image = 'data:image/png;base64,'.$sign64;

        $path1 = public_path('assets/images/e-inv.png');
        $base642 = base64_encode(file_get_contents($path1));
        $base643Image = 'data:image/png;base64,'.$base642;

        $invoiceDetails = InvoiceDetails::with('product', 'tempOrder', 'salesOrderProduct')
            ->where('invoice_id', $invoice->id)
            ->get();

        // Determine GST type: CGST/SGST if intra-state, IGST if inter-state
        $igstStatus = ($invoice->customer->shipping_state === 'Maharashtra');

        // Check if it's a sales order invoice or manual invoice
        if ($invoice->sales_order_id) {
            // Sales Order Invoice - get ALL products for this sales order and customer
            $salesOrderProducts = SalesOrderProduct::with('product', 'tempOrder', 'warehouseAllocations.warehouse')
                ->where('sales_order_id', $invoice->sales_order_id)
                ->where('customer_id', $invoice->customer_id)
                ->get();

            $totalWeight = $salesOrderProducts->sum('weight');
            $totalBoxCount = $salesOrderProducts->sum('box_count');
        } else {
            // Manual Invoice - get totals from invoice_details
            $salesOrderProducts = collect();
            $totalWeight = $invoiceDetails->sum('weight');
            $totalBoxCount = $invoiceDetails->sum('box_count');
        }

        $data = [
            'title' => 'Invoice',
            'invoice' => $invoice,
            'invoiceDetails' => $invoiceDetails,
            'salesOrderProducts' => $salesOrderProducts,
            'TotalWeight' => $totalWeight,
            'TotalBoxCount' => $totalBoxCount,
            'igstStatus' => $igstStatus,
            'invoiceItemType' => $invoice->invoice_item_type ?? 'product',
        ];

        $pdf = \PDF::loadView('invoice/invoice-pdf', ['image' => $base64Image, 'image1' => $base643Image, 'sign64Image' => $sign64Image] + $data);
        $pdf->setPaper('a4');

        return $pdf;
    }

    public function downloadEInvoicePdf($id)
    {
        $eInvoice = EInvoice::findOrFail($id);
        $invoice = Invoice::findOrFail($eInvoice->invoice_id);

        return $this->buildEInvoicePdf($eInvoice)->stream('E-Invoice-'.$invoice->invoice_number.'.pdf');
    }

    private function buildEInvoicePdf(EInvoice $eInvoice): \Barryvdh\DomPDF\PDF
    {
        $id = $eInvoice->invoice_id;
        $data = [
            'title' => 'E-Invoice',
            'date' => date('m/d/Y'),
        ];
        $path = public_path('assets/images/logo-icon.png');
        $base64 = base64_encode(file_get_contents($path));
        $base64Image = 'data:image/png;base64,'.$base64;

        $sign = public_path('assets/images/sign-transparent.png');
        $sign64 = base64_encode(file_get_contents($sign));
        $sign64Image = 'data:image/png;base64,'.$sign64;

        $path1 = public_path('assets/images/e-inv.png');
        $base642 = base64_encode(file_get_contents($path1));
        $base643Image = 'data:image/png;base64,'.$base642;
        $invoice = Invoice::withCancelled()->with(['warehouse', 'customer', 'salesOrder'])->findOrFail($id);
        $invoiceDetails = InvoiceDetails::with('product', 'tempOrder', 'salesOrderProduct')->where('invoice_id', $id)->get();

        // Determine GST type: CGST/SGST if intra-state, IGST if inter-state
        $igstStatus = ($invoice->customer->shipping_state === 'Maharashtra');

        // Check if it's a sales order invoice or manual invoice
        if ($invoice->sales_order_id) {
            // Sales Order Invoice - get ALL products for this sales order and customer
            $salesOrderProducts = SalesOrderProduct::with('product', 'tempOrder', 'warehouseAllocations.warehouse')
                ->where('sales_order_id', $invoice->sales_order_id)
                ->where('customer_id', $invoice->customer_id)
                ->get();

            $totalWeight = $salesOrderProducts->sum('weight');
            $totalBoxCount = $salesOrderProducts->sum('box_count');
        } else {
            // Manual Invoice - get totals from invoice_details
            $salesOrderProducts = collect();
            $totalWeight = $invoiceDetails->sum('weight');
            $totalBoxCount = $invoiceDetails->sum('box_count');
        }

        // Generate QR code from IRN if available
        $qrCodeImage = null;
        if ($eInvoice->signed_qr_code) {
            $qrCodeImage = $this->generateQRCode($eInvoice->signed_qr_code);
        }

        $data = [
            'title' => 'E-Invoice',
            'invoice' => $invoice,
            'eInvoice' => $eInvoice,
            'invoiceDetails' => $invoiceDetails,
            'salesOrderProducts' => $salesOrderProducts,
            'TotalWeight' => $totalWeight,
            'TotalBoxCount' => $totalBoxCount,
            'igstStatus' => $igstStatus,
            'invoiceItemType' => $invoice->invoice_item_type ?? 'product',
            'qrCodeImage' => $qrCodeImage,
            'sign64Image' => $sign64Image,
        ];
        $pdf = \PDF::loadView('invoice/einvoice-pdf', ['image' => $base64Image, 'image1' => $base643Image] + $data);
        $pdf->setPaper('a4');

        return $pdf;
    }

    private function getStoredEInvoicePdfContents(EInvoice $eInvoice): ?string
    {
        $storedPdf = trim((string) $eInvoice->einvoice_pdf);

        if ($storedPdf === '') {
            return null;
        }

        if (str_starts_with($storedPdf, '%PDF')) {
            return $storedPdf;
        }

        if (filter_var($storedPdf, FILTER_VALIDATE_URL)) {
            $response = Http::timeout(30)->get($storedPdf);

            if ($response->successful() && str_starts_with($response->body(), '%PDF')) {
                return $response->body();
            }
        }

        $decodedPdf = base64_decode($storedPdf, true);

        return $decodedPdf !== false && str_starts_with($decodedPdf, '%PDF')
            ? $decodedPdf
            : null;
    }

    public function downloadBulkEInvoicePdfs(Request $request)
    {
        set_time_limit(0);

        if (is_string($request->input('einvoice_ids'))) {
            $decodedIds = json_decode($request->input('einvoice_ids'), true);

            if (is_array($decodedIds)) {
                $request->merge(['einvoice_ids' => $decodedIds]);
            }
        }

        $validated = $request->validate([
            'einvoice_ids' => ['required', 'array', 'min:1'],
            'einvoice_ids.*' => ['required', 'integer', 'distinct', 'exists:e_invoices,id'],
        ]);

        $eInvoices = EInvoice::with('invoice')
            ->whereIn('id', $validated['einvoice_ids'])
            ->where('einvoice_status', 'ACT')
            ->get();

        abort_if($eInvoices->count() !== count($validated['einvoice_ids']), 403);

        $zipPath = tempnam(sys_get_temp_dir(), 'einvoice-zip-');
        abort_if($zipPath === false, 500, 'Unable to create e-invoice archive.');

        $zip = new \ZipArchive;
        if ($zip->open($zipPath, \ZipArchive::OVERWRITE) !== true) {
            unlink($zipPath);
            abort(500, 'Unable to create e-invoice archive.');
        }

        try {
            foreach ($eInvoices as $eInvoice) {
                $invoiceNo = $eInvoice->invoice->invoice_number ?? $eInvoice->id;
                $fileName = 'E-Invoice-'.$invoiceNo.'-'.$eInvoice->id.'.pdf';
                $pdfContents = $this->buildEInvoicePdf($eInvoice)->output();

                if (! $zip->addFromString($fileName, $pdfContents)) {
                    throw new \RuntimeException('Unable to add an e-invoice PDF to the archive.');
                }
            }

            $zip->close();
        } catch (\Throwable $exception) {
            $zip->close();
            unlink($zipPath);

            throw $exception;
        }

        return response()->download($zipPath, 'E-Invoices-'.now()->format('YmdHis').'.zip')->deleteFileAfterSend(true);
    }

    public function downloadEWayBillPdf($id)
    {
        $ewaybill = Ewaybill::with('invoice')->findOrFail($id);

        if (! $ewaybill->ewaybill_pdf) {
            return redirect()->back()->with('error', 'E-Way Bill PDF not available.');
        }

        // Fetch the PDF from the external URL
        $response = Http::get($ewaybill->ewaybill_pdf);

        if ($response->failed()) {
            return redirect()->back()->with('error', 'Failed to download E-Way Bill PDF.');
        }

        // Return the PDF with proper headers for download
        return response($response->body(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="E-Way-Bill-'.$ewaybill->invoice->invoice_number.'.pdf"',
        ]);
    }

    public function downloadBulkEWayBillPdfs(Request $request)
    {
        $validated = $request->validate([
            'ewaybill_ids' => ['required', 'array', 'min:1', 'max:50'],
            'ewaybill_ids.*' => ['required', 'integer', 'distinct', 'exists:ewaybills,id'],
        ]);

        $ewaybills = Ewaybill::with('invoice')
            ->whereIn('id', $validated['ewaybill_ids'])
            ->where('ewaybill_status', 'ACT')
            ->get();

        abort_if($ewaybills->count() !== count($validated['ewaybill_ids']), 403);

        $zipPath = tempnam(sys_get_temp_dir(), 'ewaybill-zip-');
        abort_if($zipPath === false, 500, 'Unable to create e-way bill archive.');

        $zip = new \ZipArchive;
        if ($zip->open($zipPath, \ZipArchive::OVERWRITE) !== true) {
            unlink($zipPath);
            abort(500, 'Unable to create e-way bill archive.');
        }

        try {
            foreach ($ewaybills as $ewaybill) {
                if (! $ewaybill->ewaybill_pdf) {
                    throw new \RuntimeException('E-Way Bill PDF not available.');
                }

                $response = Http::get($ewaybill->ewaybill_pdf);
                if ($response->failed()) {
                    throw new \RuntimeException('Failed to download an E-Way Bill PDF.');
                }

                $invoiceNo = $ewaybill->invoice->invoice_number ?? $ewaybill->id;
                $fileName = 'E-Way-Bill-'.$invoiceNo.'-'.$ewaybill->id.'.pdf';

                if (! $zip->addFromString($fileName, $response->body())) {
                    throw new \RuntimeException('Unable to add an e-way bill PDF to the archive.');
                }
            }

            $zip->close();
        } catch (\Throwable $exception) {
            $zip->close();
            unlink($zipPath);

            throw $exception;
        }

        return response()->download($zipPath, 'E-Way-Bills-'.now()->format('YmdHis').'.zip')->deleteFileAfterSend(true);
    }

    public function invoiceAppointmentUpdate(Request $request, $id)
    {
        // Logic to update invoice appointment details

        $validated = Validator::make($request->all(), [
            'appointment_date' => 'nullable|date',
            'grn_date' => 'nullable|date',
            'pod' => 'nullable|file|mimes:jpg,jpeg,png,pdf',
            'grn' => 'nullable|file|mimes:jpg,jpeg,png,pdf',
            'grn_number' => 'nullable|string',
        ]);

        if (
            ! $request->filled('appointment_date') &&
            ! $request->filled('grn_date') &&
            ! $request->hasFile('pod') &&
            ! $request->hasFile('grn') &&
            ! $request->filled('grn_number')
        ) {
            return redirect()->back()->with('error', 'Please provide at least one field to update.')->withInput();
        }

        if ($validated->fails()) {
            return redirect()->back()->with('error', $validated->errors()->first())->withInput();
        }

        // Handle file uploads and other logic here

        try {
            // Ensure $id is scalar to avoid Illegal offset type error
            if (! is_scalar($id)) {
                return redirect()->back()->with('error', 'Invalid invoice ID.');
            }
            $appointment = Appointment::firstOrNew(['invoice_id' => (int) $id]);

            if ($request->filled('appointment_date')) {
                $appointment->appointment_date = $request->input('appointment_date');
            }
            if ($request->filled('grn_date')) {
                $appointment->grn_date = $request->input('grn_date');
            }

            if ($request->hasFile('pod')) {
                $pod = $request->file('pod');
                $ext = $pod->getClientOriginalExtension();
                $podName = time().'_pod.'.$ext;

                // Store original image
                $pod->move(public_path('uploads/pod'), $podName);
                $appointment->pod = $podName;
            }

            if ($request->hasFile('grn')) {
                $grn = $request->file('grn');
                $ext = $grn->getClientOriginalExtension();
                $grnName = time().'_grn.'.$ext;

                // Store original image
                $grn->move(public_path('uploads/grn'), $grnName);
                $appointment->grn = $grnName;
            }

            if ($request->filled('grn_number')) {
                $appointment->grn_number = $request->input('grn_number');
            }

            $appointment->save();
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Failed to update invoice: '.$e->getMessage());
        }

        return redirect()->back()->with('success', 'Invoice updated successfully.');
    }

    public function invoiceDnUpdate(Request $request, $id)
    {
        // Logic to update invoice DN details
        $validated = Validator::make($request->all(), [
            'dn_number' => 'nullable|string|max:255|unique:dns,dn_number,'.$id.',invoice_id',
            'dn_amount' => 'nullable|numeric|min:0',
            'dn_reason' => 'nullable|string|max:255',
            'dn_receipt' => 'nullable|file|mimes:jpg,jpeg,png,pdf',
        ]);

        if ($validated->fails()) {
            // If validation fails, redirect back with errors
            return redirect()->back()->with('error', $validated->errors()->first())->withInput();
        }

        // Handle file uploads and other logic here

        try {

            $dn = new Dn;
            $dn->invoice_id = $id;
            $dn->dn_amount = $request->input('dn_amount');
            $dn->dn_reason = $request->input('dn_reason');
            $dn->dn_number = $request->input('dn_number');
            if ($request->hasFile('dn_receipt')) {
                $dnReceipt = $request->file('dn_receipt');
                $ext = $dnReceipt->getClientOriginalExtension();
                $dnReceiptName = time().'.'.$ext;

                // Store original image
                $dnReceipt->move(public_path('uploads/dn_receipts'), $dnReceiptName);
                $dn->dn_receipt = $dnReceiptName;
            }

            $dn->save();
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'Failed to update invoice: '.$e->getMessage());
        }

        return redirect()->back()->with('success', 'Invoice updated successfully.');
    }

    public function invoicePaymentUpdate(Request $request, $id)
    {
        // Logic to update invoice payment details
        $validator = Validator::make($request->all(), [
            'utr_no' => 'required|unique:payments,payment_utr_no',
            'pay_amount' => 'required|numeric|min:0.01',
            'payment_method' => 'required|string',
            'payment_status' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        DB::beginTransaction();
        try {
            $invoice = Invoice::with('payments')->findOrFail($id);

            // Calculate current paid amount and due amount
            $currentPaidAmount = $invoice->payments->sum('amount');
            $currentDueAmount = $invoice->total_amount - $currentPaidAmount;

            // Validate payment amount
            if ($currentDueAmount <= 0) {
                DB::rollBack();

                return redirect()->back()->with('error', 'Invoice is already fully paid.')->withInput();
            }

            if ($request->input('pay_amount') > $currentDueAmount) {
                DB::rollBack();

                return redirect()->back()->with('error', 'Payment amount (₹'.number_format($request->input('pay_amount'), 2).') is greater than due amount (₹'.number_format($currentDueAmount, 2).').')->withInput();
            }

            // Create payment record
            $payment = new Payment;
            $payment->invoice_id = $id;
            $payment->payment_utr_no = $request->input('utr_no');
            $payment->amount = $request->input('pay_amount');
            $payment->payment_method = $request->input('payment_method');
            $payment->payment_status = $request->input('payment_status', 'paid');
            $payment->save();

            // Update invoice paid_amount and balance_due
            $newPaidAmount = $currentPaidAmount + $request->input('pay_amount');
            $newBalanceDue = $invoice->total_amount - $newPaidAmount;

            // Determine payment status
            if ($newBalanceDue <= 0) {
                $invoicePaymentStatus = 'paid';
            } elseif ($newPaidAmount > 0) {
                $invoicePaymentStatus = 'partial';
            } else {
                $invoicePaymentStatus = 'unpaid';
            }

            // Update invoice
            $invoice->paid_amount = $newPaidAmount;
            $invoice->balance_due = $newBalanceDue;
            $invoice->payment_status = $invoicePaymentStatus;
            $invoice->save();

            DB::commit();
            activity()->performedOn($invoice)->causedBy(Auth::user())->log('Payment added: ₹'.number_format($request->input('pay_amount'), 2));

            return redirect()->back()->with('success', 'Payment added successfully. Paid: ₹'.number_format($newPaidAmount, 2).', Due: ₹'.number_format($newBalanceDue, 2));
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Invoice Payment Update Error: '.$e->getMessage());

            return redirect()->back()->with('error', 'Error: '.$e->getMessage())->withInput();
        }
    }

    public function downloadBulkInvoiceTemplate()
    {
        $headers = [
            'invoice_number',
            'appointment_date',
            'grn_date',
            'pod_file',
            'grn_file',
            'dn_number',
            'dn_amount',
            'dn_reason',
            'dn_receipt_file',
            'utr_no',
            'pay_amount',
            'payment_method',
        ];

        return response()->streamDownload(function () use ($headers) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, $headers);
            fclose($handle);
        }, 'invoice_bulk_upload_template.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    public function bulkUpdateFromExcel(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'invoice_excel' => 'required|file|mimes:xlsx,xls,csv',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        $file = $request->file('invoice_excel');
        $filepath = $file->getPathname();
        $extension = $file->getClientOriginalExtension();

        $requiredHeaders = [
            'invoice_number',
            'appointment_date',
            'grn_date',
            'pod_file',
            'grn_file',
            'dn_number',
            'dn_amount',
            'dn_reason',
            'dn_receipt_file',
            'utr_no',
            'pay_amount',
            'payment_method',
        ];

        DB::beginTransaction();

        try {
            $rows = collect(SimpleExcelReader::create($filepath, $extension)->getRows()->toArray())
                ->map(fn ($row) => array_change_key_case($row, CASE_LOWER))
                ->values()
                ->toArray();

            if (empty($rows)) {
                DB::rollBack();

                return redirect()->back()->with('error', 'The uploaded file does not contain any data rows.')->withInput();
            }

            $fileHeaders = array_keys($rows[0] ?? []);
            $missingHeaders = array_diff($requiredHeaders, $fileHeaders);

            if (! empty($missingHeaders)) {
                DB::rollBack();

                return redirect()->back()->with('error', 'Missing required columns: '.implode(', ', $missingHeaders))->withInput();
            }

            foreach ($rows as $index => $row) {
                $rowNumber = $index + 2;
                $invoiceNumber = trim((string) ($row['invoice_number'] ?? ''));

                if ($invoiceNumber === '') {
                    DB::rollBack();

                    return redirect()->back()->with('error', 'invoice_number is required on row '.$rowNumber.'.')->withInput();
                }

                $invoice = Invoice::with(['appointment', 'payments'])->where('invoice_number', $invoiceNumber)->first();

                if (! $invoice) {
                    DB::rollBack();

                    return redirect()->back()->with('error', 'Invoice not found for invoice_number '.$invoiceNumber.' on row '.$rowNumber.'.')->withInput();
                }

                $hasAppointmentData = trim((string) ($row['appointment_date'] ?? '')) !== '' || trim((string) ($row['grn_date'] ?? '')) !== '' || trim((string) ($row['pod_file'] ?? '')) !== '' || trim((string) ($row['grn_file'] ?? '')) !== '';
                $hasDnData = trim((string) ($row['dn_number'] ?? '')) !== '' || trim((string) ($row['dn_amount'] ?? '')) !== '' || trim((string) ($row['dn_reason'] ?? '')) !== '' || trim((string) ($row['dn_receipt_file'] ?? '')) !== '';
                $hasPaymentData = trim((string) ($row['utr_no'] ?? '')) !== '' || trim((string) ($row['pay_amount'] ?? '')) !== '' || trim((string) ($row['payment_method'] ?? '')) !== '';

                if ($hasAppointmentData) {
                    $appointment = Appointment::firstOrNew(['invoice_id' => $invoice->id]);

                    if (trim((string) ($row['appointment_date'] ?? '')) !== '') {
                        $appointment->appointment_date = $row['appointment_date'];
                    }

                    if (trim((string) ($row['grn_date'] ?? '')) !== '') {
                        $appointment->grn_date = $row['grn_date'];
                    }

                    if (trim((string) ($row['pod_file'] ?? '')) !== '') {
                        $podFile = public_path('uploads/pod/'.trim((string) $row['pod_file']));

                        if (! file_exists($podFile)) {
                            DB::rollBack();

                            return redirect()->back()->with('error', 'POD file not found for invoice '.$invoiceNumber.' on row '.$rowNumber.'.')->withInput();
                        }

                        $appointment->pod = basename($podFile);
                    }

                    if (trim((string) ($row['grn_file'] ?? '')) !== '') {
                        $grnFile = public_path('uploads/grn/'.trim((string) $row['grn_file']));

                        if (! file_exists($grnFile)) {
                            DB::rollBack();

                            return redirect()->back()->with('error', 'GRN file not found for invoice '.$invoiceNumber.' on row '.$rowNumber.'.')->withInput();
                        }

                        $appointment->grn = basename($grnFile);
                    }

                    $appointment->invoice_id = $invoice->id;
                    $appointment->save();
                }

                if ($hasDnData) {
                    $dnReceipt = trim((string) ($row['dn_receipt_file'] ?? ''));

                    if ($dnReceipt === '') {
                        DB::rollBack();

                        return redirect()->back()->with('error', 'dn_receipt_file is required when DN data is provided on row '.$rowNumber.'.')->withInput();
                    }

                    $dnPath = public_path('uploads/dn_receipts/'.$dnReceipt);

                    if (! file_exists($dnPath)) {
                        DB::rollBack();

                        return redirect()->back()->with('error', 'DN receipt file not found for invoice '.$invoiceNumber.' on row '.$rowNumber.'.')->withInput();
                    }

                    $existingDn = Dn::where('invoice_id', $invoice->id)->first();
                    $dn = $existingDn ?: new Dn;
                    $dn->invoice_id = $invoice->id;
                    $dn->dn_number = trim((string) ($row['dn_number'] ?? ''));
                    $dn->dn_amount = (float) ($row['dn_amount'] ?? 0);
                    $dn->dn_reason = trim((string) ($row['dn_reason'] ?? ''));
                    $dn->dn_receipt = basename($dnPath);
                    $dn->save();
                }

                if ($hasPaymentData) {
                    $payAmount = (float) ($row['pay_amount'] ?? 0);
                    $paymentMethod = trim((string) ($row['payment_method'] ?? ''));
                    $utrNo = trim((string) ($row['utr_no'] ?? ''));

                    if ($utrNo === '' || $payAmount <= 0 || $paymentMethod === '') {
                        DB::rollBack();

                        return redirect()->back()->with('error', 'utr_no, pay_amount, and payment_method are required when payment data is provided on row '.$rowNumber.'.')->withInput();
                    }

                    $currentPaidAmount = (float) $invoice->payments->sum('amount');
                    $currentDueAmount = (float) $invoice->total_amount - $currentPaidAmount;

                    if ($currentDueAmount <= 0) {
                        DB::rollBack();

                        return redirect()->back()->with('error', 'Invoice '.$invoiceNumber.' is already fully paid.')->withInput();
                    }

                    if ($payAmount > $currentDueAmount) {
                        DB::rollBack();

                        return redirect()->back()->with('error', 'Payment amount is greater than due amount for invoice '.$invoiceNumber.' on row '.$rowNumber.'.')->withInput();
                    }

                    if (Payment::where('payment_utr_no', $utrNo)->exists()) {
                        DB::rollBack();

                        return redirect()->back()->with('error', 'UTR number already exists for invoice '.$invoiceNumber.' on row '.$rowNumber.'.')->withInput();
                    }

                    $payment = new Payment;
                    $payment->invoice_id = $invoice->id;
                    $payment->payment_utr_no = $utrNo;
                    $payment->amount = $payAmount;
                    $payment->payment_method = $paymentMethod;
                    $payment->payment_status = 'paid';
                    $payment->save();

                    $newPaidAmount = $currentPaidAmount + $payAmount;
                    $newBalanceDue = (float) $invoice->total_amount - $newPaidAmount;
                    $invoice->paid_amount = $newPaidAmount;
                    $invoice->balance_due = $newBalanceDue;
                    $invoice->payment_status = $newBalanceDue <= 0 ? 'paid' : 'partial';
                    $invoice->save();
                }
            }

            DB::commit();

            return redirect()->back()->with('success', 'Invoice bulk update completed successfully.');
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Invoice bulk import error: '.$e->getMessage());

            return redirect()->back()->with('error', 'Something went wrong: '.$e->getMessage())->withInput();
        }
    }

    public function invoiceDetails($id)
    {
        $invoiceDetails = Invoice::withCancelled()->with([
            'details.product',
            'cancelledByUser',
            'appointment',
            'dns',
            'payments',
            'customer',
            'warehouse',
            'einvoices.ewaybills' => function ($query) {
                $query->where('ewaybill_status', 'ACT');
            },

            // 'ewaybills' => function ($query) {
            //     $query->where('ewaybill_status', 'ACT');
            // }
            'ewaybills',
        ])->find($id);
        // dd($invoiceDetails);
        // count total active einvoices
        $total_einvoices = $invoiceDetails->einvoices->where('einvoice_status', 'ACT')->count();
        $total_ewaybills = $invoiceDetails->ewaybills->count();

        // Warehouses a cancelled invoice's stock can be returned to (warehouse users: their own only).
        $user = Auth::user();
        $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;
        $cancelWarehouses = Warehouse::active()
            ->when(! $isAdmin && $user->warehouse_id, fn ($q) => $q->where('id', $user->warehouse_id))
            ->orderBy('name')
            ->get(['id', 'name']);

        return view('invoice.invoice-details', compact('invoiceDetails', 'total_einvoices', 'total_ewaybills', 'cancelWarehouses'));
    }

    public function editInvoice($id)
    {
        $user = Auth::user();
        $isSuperAdmin = $user->hasRole('Super Admin');
        $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;
        $userWarehouseId = $user->warehouse_id;

        $query = Invoice::with(['details.product', 'details.tempOrder', 'details.salesOrderProduct', 'customer', 'warehouse', 'salesOrder', 'payments'])
            ->where('id', $id);

        if (! $isSuperAdmin && ! $isAdmin && $userWarehouseId) {
            $query->where('warehouse_id', $userWarehouseId);
        }

        $invoice = $query->firstOrFail();
        $warehousesQuery = Warehouse::active()->orderBy('name');

        if (! $isAdmin && $userWarehouseId) {
            $warehousesQuery->where('id', $userWarehouseId);
        }

        $warehouses = $warehousesQuery->get(['id', 'name']);

        return view('invoice.edit', compact('invoice', 'warehouses'));
    }

    public function downloadInvoiceAddProductsTemplate(int $id)
    {
        Invoice::findOrFail($id);

        $tempXlsxPath = storage_path('app/invoice_add_products_'.uniqid().'.xlsx');
        $writer = SimpleExcelWriter::create($tempXlsxPath);
        $writer->addRow([
            'sku' => 'SKU-001',
            'quantity' => 1,
            'warehouse_id' => 1,
            'unit_price' => 100,
            'discount' => 0,
            'tax' => 18,
            'box_count' => 0,
            'weight' => 0,
            'hsn' => '',
            'item_code' => '',
            'description' => '',
            'remark' => 'Extra added after invoice creation',
        ]);
        $writer->close();

        return response()->download($tempXlsxPath, 'invoice-add-products-template.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    public function addInvoiceProductsFromExcel(Request $request, int $id)
    {
        $validator = Validator::make($request->all(), [
            'invoice_products_excel' => 'required|file|mimes:xlsx,xls,csv',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        $file = $request->file('invoice_products_excel');
        $filepath = $file->getPathname();
        $extension = $file->getClientOriginalExtension();
        $requiredHeaders = ['sku', 'quantity', 'warehouse_id', 'unit_price'];

        DB::beginTransaction();

        try {
            $user = Auth::user();
            $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;

            $invoiceQuery = Invoice::with(['payments'])->whereKey($id);
            if (! $isAdmin && $user->warehouse_id) {
                $invoiceQuery->where('warehouse_id', $user->warehouse_id);
            }

            $invoice = $invoiceQuery->lockForUpdate()->firstOrFail();

            if (! $invoice->sales_order_id) {
                throw new \DomainException('Products can be added by Excel only for sales order invoices.');
            }

            if ($invoice->payments()->exists() || (float) $invoice->paid_amount > 0) {
                throw new \DomainException('Products cannot be added after a payment has been recorded.');
            }

            $hasActiveStatutoryRecord = $invoice->einvoices()
                ->where('einvoice_status', '!=', 'CAN')
                ->exists()
                || $invoice->ewaybills()
                    ->where('ewaybill_status', '!=', 'CAN')
                    ->exists();

            if ($hasActiveStatutoryRecord) {
                throw new \DomainException('Products cannot be added after an E-Invoice or E-Way Bill record exists.');
            }

            $rows = collect(SimpleExcelReader::create($filepath, $extension)->getRows()->toArray())
                ->map(fn ($row) => array_change_key_case($row, CASE_LOWER))
                ->values();

            if ($rows->isEmpty()) {
                throw new \DomainException('The uploaded file does not contain any data rows.');
            }

            $fileHeaders = array_keys($rows->first() ?? []);
            $missingHeaders = array_diff($requiredHeaders, $fileHeaders);
            if (! empty($missingHeaders)) {
                throw new \DomainException('Missing required columns: '.implode(', ', $missingHeaders));
            }

            $changedSalesOrderProductIds = collect();
            $addedCount = 0;

            foreach ($rows as $index => $row) {
                $rowNumber = $index + 2;
                $sku = trim((string) ($row['sku'] ?? ''));
                $quantity = (float) ($row['quantity'] ?? 0);
                $warehouseId = (int) ($row['warehouse_id'] ?? 0);
                $unitPrice = (float) ($row['unit_price'] ?? 0);
                $discount = (float) ($row['discount'] ?? 0);
                $taxPercent = (float) ($row['tax'] ?? 0);
                $boxCount = (float) ($row['box_count'] ?? 0);
                $weight = (float) ($row['weight'] ?? 0);
                $remark = trim((string) ($row['remark'] ?? ''));

                if ($sku === '') {
                    throw new \DomainException("sku is required on row {$rowNumber}.");
                }

                if ($quantity <= 0) {
                    throw new \DomainException("quantity must be greater than 0 on row {$rowNumber}.");
                }

                if ($warehouseId <= 0) {
                    throw new \DomainException("warehouse_id is required on row {$rowNumber}.");
                }

                if ($unitPrice < 0 || $discount < 0 || $taxPercent < 0) {
                    throw new \DomainException("unit_price, discount, and tax cannot be negative on row {$rowNumber}.");
                }

                if (! $isAdmin && $user->warehouse_id && $warehouseId !== (int) $user->warehouse_id) {
                    throw new \DomainException("You can only add stock from your assigned warehouse. Check row {$rowNumber}.");
                }

                $product = Product::where('sku', $sku)->first();
                if (! $product) {
                    throw new \DomainException("Product not found for SKU {$sku} on row {$rowNumber}.");
                }

                $warehouse = Warehouse::active()->find($warehouseId);
                if (! $warehouse) {
                    throw new \DomainException("Active warehouse not found for warehouse_id {$warehouseId} on row {$rowNumber}.");
                }

                $stock = WarehouseStock::where('warehouse_id', $warehouseId)
                    ->where('sku', $sku)
                    ->lockForUpdate()
                    ->first();

                if (! $stock || (float) $stock->available_quantity < $quantity) {
                    $available = $stock ? (float) $stock->available_quantity : 0;
                    throw new \DomainException("Insufficient available stock for SKU {$sku} in warehouse {$warehouseId} on row {$rowNumber}. Available: {$available}.");
                }

                $salesOrderProduct = SalesOrderProduct::where('sales_order_id', $invoice->sales_order_id)
                    ->where('customer_id', $invoice->customer_id)
                    ->where('sku', $sku)
                    ->lockForUpdate()
                    ->first();

                $createdSalesOrderLine = false;
                if (! $salesOrderProduct) {
                    $customer = $invoice->customer;
                    $tempOrder = TempOrder::create([
                        'customer_name' => $customer?->client_name,
                        'po_number' => $invoice->po_number,
                        'sku' => $sku,
                        'facility_name' => $customer?->facility_name,
                        'facility_location' => $customer?->shipping_city,
                        'po_date' => optional($invoice->po_date)->format('Y-m-d'),
                        'hsn' => trim((string) ($row['hsn'] ?? '')) ?: ($product->hsn ?? null),
                        'gst' => $taxPercent,
                        'item_code' => trim((string) ($row['item_code'] ?? '')) ?: ($product->item_code ?? null),
                        'description' => trim((string) ($row['description'] ?? '')) ?: ($product->brand_title ?? null),
                        'basic_rate' => $unitPrice,
                        'product_basic_rate' => $unitPrice,
                        'mrp' => $unitPrice,
                        'product_mrp' => $unitPrice,
                        'po_qty' => $quantity,
                        'available_quantity' => $quantity,
                        'available_quantity_track' => $quantity,
                        'unavailable_quantity' => 0,
                        'unavailable_quantity_track' => 0,
                        'block' => $quantity,
                        'case_pack_quantity' => 0,
                        'purchase_order_quantity' => 0,
                        'vendor_pi_fulfillment_quantity' => 0,
                        'vendor_pi_received_quantity' => 0,
                        'customer_status' => 'available',
                        'vendor_status' => 'available',
                        'product_status' => 'available',
                    ]);

                    $salesOrderProduct = SalesOrderProduct::create([
                        'warehouse_stock_id' => $stock->id,
                        'temp_order_id' => $tempOrder->id,
                        'sales_order_id' => $invoice->sales_order_id,
                        'customer_id' => $invoice->customer_id,
                        'product_id' => $product->id,
                        'sku' => $sku,
                        'ordered_quantity' => $quantity,
                        'purchase_ordered_quantity' => 0,
                        'dispatched_quantity' => $quantity,
                        'final_dispatched_quantity' => $quantity,
                        'final_final_dispatched_quantity' => $quantity,
                        'box_count' => $boxCount,
                        'weight' => $weight,
                        'price' => $unitPrice,
                        'subtotal' => $quantity * $unitPrice,
                        'status' => 'dispatched',
                        'invoice_status' => 'completed',
                        'product_status' => 'completed',
                    ]);
                    $createdSalesOrderLine = true;
                } else {
                    $salesOrderProduct->warehouse_stock_id = $salesOrderProduct->warehouse_stock_id ?: $stock->id;
                    $salesOrderProduct->product_id = $salesOrderProduct->product_id ?: $product->id;
                    $salesOrderProduct->ordered_quantity = (float) ($salesOrderProduct->ordered_quantity ?? 0) + $quantity;
                    $salesOrderProduct->dispatched_quantity = (float) ($salesOrderProduct->dispatched_quantity ?? 0) + $quantity;
                    $salesOrderProduct->final_dispatched_quantity = (float) ($salesOrderProduct->final_dispatched_quantity ?? 0) + $quantity;
                    $salesOrderProduct->final_final_dispatched_quantity = (float) ($salesOrderProduct->final_final_dispatched_quantity ?? 0) + $quantity;
                    $salesOrderProduct->box_count = (float) ($salesOrderProduct->box_count ?? 0) + $boxCount;
                    $salesOrderProduct->weight = (float) ($salesOrderProduct->weight ?? 0) + $weight;
                    $salesOrderProduct->price = $salesOrderProduct->price ?: $unitPrice;
                    $salesOrderProduct->subtotal = (float) ($salesOrderProduct->subtotal ?? 0) + ($quantity * $unitPrice);
                    $salesOrderProduct->status = 'dispatched';
                    $salesOrderProduct->save();
                }

                if ($salesOrderProduct->tempOrder && ! $createdSalesOrderLine) {
                    $salesOrderProduct->tempOrder->block = (float) ($salesOrderProduct->tempOrder->block ?? 0) + $quantity;
                    $salesOrderProduct->tempOrder->available_quantity = (float) ($salesOrderProduct->tempOrder->available_quantity ?? 0) + $quantity;
                    $salesOrderProduct->tempOrder->available_quantity_track = (float) ($salesOrderProduct->tempOrder->available_quantity_track ?? 0) + $quantity;
                    $salesOrderProduct->tempOrder->unavailable_quantity = max(0, (float) ($salesOrderProduct->tempOrder->po_qty ?? 0) - (float) $salesOrderProduct->tempOrder->block);
                    $salesOrderProduct->tempOrder->unavailable_quantity_track = max(0, (float) ($salesOrderProduct->tempOrder->po_qty ?? 0) - (float) $salesOrderProduct->tempOrder->block);
                    $salesOrderProduct->tempOrder->save();
                }

                $stock->available_quantity = max(0, (float) $stock->available_quantity - $quantity);
                $stock->block_quantity = (float) $stock->block_quantity + $quantity;
                $stock->save();

                $rtsCountId = WarehouseAllocation::where('sales_order_id', $invoice->sales_order_id)
                    ->whereNotNull('rts_count_id')
                    ->max('rts_count_id') ?: 1;

                WarehouseAllocation::create([
                    'sales_order_id' => $invoice->sales_order_id,
                    'sales_order_product_id' => $salesOrderProduct->id,
                    'warehouse_id' => $warehouseId,
                    'sku' => $sku,
                    'rts_count_id' => $rtsCountId,
                    'allocated_quantity' => $quantity,
                    'final_dispatched_quantity' => $quantity,
                    'final_final_dispatched_quantity' => $quantity,
                    'box_count' => $boxCount,
                    'weight' => $weight,
                    'sequence' => ((int) WarehouseAllocation::where('sales_order_product_id', $salesOrderProduct->id)->max('sequence')) + 1,
                    'status' => 'fulfilled',
                    'approval_status' => 'approved',
                    'product_status' => 'completed',
                    'shipping_status' => 'shipped',
                    'invoice_status' => 'completed',
                    'approved_by' => $user->id,
                    'approved_at' => now(),
                    'notes' => $remark ?: 'Extra added after invoice creation',
                ]);

                $amount = $quantity * $unitPrice;
                $lineTaxable = max($amount - $discount, 0);
                $taxAmount = ($lineTaxable * $taxPercent) / 100;

                InvoiceDetails::create([
                    'invoice_id' => $invoice->id,
                    'warehouse_id' => $warehouseId,
                    'product_id' => $product->id,
                    'sales_order_product_id' => $salesOrderProduct->id,
                    'temp_order_id' => $salesOrderProduct->temp_order_id,
                    'hsn' => trim((string) ($row['hsn'] ?? '')) ?: ($product->hsn ?? null),
                    'quantity' => $quantity,
                    'box_count' => $boxCount,
                    'weight' => $weight,
                    'unit_price' => $unitPrice,
                    'discount' => $discount,
                    'amount' => $amount,
                    'tax' => $taxPercent,
                    'total_price' => $lineTaxable + $taxAmount,
                    'description' => trim((string) ($row['description'] ?? '')) ?: ($product->brand_title ?? null),
                    'po_number' => $invoice->po_number,
                    'item_code' => trim((string) ($row['item_code'] ?? '')) ?: ($product->item_code ?? null),
                ]);

                WarehouseStockLog::create([
                    'warehouse_id' => $warehouseId,
                    'sales_order_id' => $invoice->sales_order_id,
                    'customer_id' => $invoice->customer_id,
                    'sku' => $sku,
                    'block_quantity' => $quantity,
                    'reason' => 'Extra invoice product added after invoice creation',
                    'remark' => ($remark ?: 'Extra added after invoice creation').($createdSalesOrderLine ? ' (new sales order line)' : ''),
                ]);

                $changedSalesOrderProductIds->push($salesOrderProduct->id);
                $addedCount++;
            }

            foreach ($changedSalesOrderProductIds->unique() as $salesOrderProductId) {
                $this->syncSalesOrderInvoiceStatuses((int) $salesOrderProductId);
            }

            $this->recalculateInvoiceTotals($invoice->fresh(['payments']));

            DB::commit();
            activity()->performedOn($invoice)->causedBy($user)->log("Invoice products added from Excel: {$addedCount} line(s)");

            return redirect()->route('invoice.edit', $invoice->id)->with('success', "{$addedCount} product line(s) added to invoice successfully.");
        } catch (\DomainException $e) {
            DB::rollBack();

            return redirect()->back()->with('error', $e->getMessage())->withInput();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Invoice product Excel add failed: '.$e->getMessage());

            return redirect()->back()->with('error', 'Could not add products to invoice: '.$e->getMessage())->withInput();
        }
    }

    public function updateInvoice(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'invoice_date' => 'required|date',
            'po_number' => 'nullable|string|max:255',
            'po_date' => 'nullable|date',
            'round_off' => 'nullable|numeric',
            'notes' => 'nullable|string',
            'details' => 'required|array|min:1',
            'details.*.id' => 'required|integer|exists:invoice_details,id',
            'details.*.hsn' => 'nullable|string|max:255',
            'details.*.quantity' => 'required|numeric|min:0',
            'details.*.box_count' => 'nullable|numeric|min:0',
            'details.*.weight' => 'nullable|numeric|min:0',
            'details.*.unit_price' => 'required|numeric|min:0',
            'details.*.discount' => 'nullable|numeric|min:0',
            'details.*.tax' => 'nullable|numeric|min:0',
            'details.*.description' => 'nullable|string|max:1000',
            'return_warehouse_id' => 'nullable|integer|exists:warehouses,id',
            'return_remark' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        DB::beginTransaction();
        try {
            $invoice = Invoice::with(['details', 'payments'])->lockForUpdate()->findOrFail($id);
            $detailIds = collect($request->details)->pluck('id')->map(fn ($detailId) => (int) $detailId)->all();

            $details = InvoiceDetails::where('invoice_id', $invoice->id)
                ->whereIn('id', $detailIds)
                ->get()
                ->keyBy('id');

            if ($details->count() !== count($detailIds)) {
                DB::rollBack();

                return redirect()->back()->with('error', 'One or more invoice lines are invalid.')->withInput();
            }

            $salesOrderProductIdsWithQuantityChanges = collect();
            $hasSalesOrderQuantityChange = false;
            $hasSalesOrderQuantityReduction = false;

            foreach ($request->details as $line) {
                $detail = $details[(int) $line['id']];
                $newQuantity = (float) $line['quantity'];
                $currentQuantity = (float) $detail->quantity;

                if ($invoice->sales_order_id && $newQuantity !== $currentQuantity) {
                    $hasSalesOrderQuantityChange = true;
                    $salesOrderProductIdsWithQuantityChanges->push((int) $detail->sales_order_product_id);

                    if ($newQuantity < $currentQuantity) {
                        $hasSalesOrderQuantityReduction = true;
                    }
                }
            }

            $returnWarehouse = null;

            if ($hasSalesOrderQuantityChange) {
                if ($invoice->payments()->exists() || (float) $invoice->paid_amount > 0) {
                    throw new \DomainException('Invoice quantity cannot be changed after a payment has been recorded.');
                }

                $hasActiveStatutoryRecord = $invoice->einvoices()
                    ->where('einvoice_status', '!=', 'CAN')
                    ->exists()
                    || $invoice->ewaybills()
                    ->where('ewaybill_status', '!=', 'CAN')
                    ->exists();

                if ($hasActiveStatutoryRecord) {
                    throw new \DomainException('Invoice quantity cannot be changed after an E-Invoice or E-Way Bill record exists.');
                }
            }

            if ($hasSalesOrderQuantityReduction) {

                $user = Auth::user();
                $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;
                $returnWarehouse = Warehouse::active()->find($request->return_warehouse_id);

                if (! $returnWarehouse) {
                    throw new \DomainException('Select an active warehouse for the returned quantity.');
                }

                if (! $isAdmin && $user->warehouse_id && (int) $returnWarehouse->id !== (int) $user->warehouse_id) {
                    throw new \DomainException('You can only return stock to your assigned warehouse.');
                }
            }

            $subtotal = 0;
            $taxableAmount = 0;
            $totalDiscount = 0;
            $totalTax = 0;

            foreach ($request->details as $line) {
                $detail = $details[(int) $line['id']];

                $quantity = (float) $line['quantity'];
                $unitPrice = (float) $line['unit_price'];
                $discount = (float) ($line['discount'] ?? 0);
                $taxPercent = (float) ($line['tax'] ?? 0);
                $amount = $quantity * $unitPrice;
                $lineTaxable = max($amount - $discount, 0);
                $taxAmount = ($lineTaxable * $taxPercent) / 100;
                $totalPrice = $lineTaxable + $taxAmount;

                $subtotal += $amount;
                $taxableAmount += $lineTaxable;
                $totalDiscount += $discount;
                $totalTax += $taxAmount;

                if ($invoice->sales_order_id && $quantity < (float) $detail->quantity) {
                    $releasedQuantity = (float) $detail->quantity - $quantity;
                    $sku = $detail->product?->sku ?? $detail->salesOrderProduct?->sku ?? 'SKU';
                    $autoRemark = "Invoice {$invoice->invoice_number} {$sku} qty updated from {$detail->quantity} to {$quantity}; released {$releasedQuantity}.";
                    $returnRemark = trim((string) $request->input('return_remark', ''));
                    $returnRemark = $returnRemark !== ''
                        ? $autoRemark.' '.$returnRemark
                        : $autoRemark;

                    app(InvoiceStockReturnService::class)->returnQuantity(
                        $invoice,
                        $detail,
                        $releasedQuantity,
                        $returnWarehouse,
                        $returnRemark,
                    );
                }

                if ($invoice->sales_order_id && $quantity > (float) $detail->quantity) {
                    $addedQuantity = $quantity - (float) $detail->quantity;
                    $this->addQuantityToInvoiceDetail(
                        $invoice,
                        $detail,
                        $addedQuantity,
                        "Invoice {$invoice->invoice_number} ".($detail->product?->sku ?? $detail->salesOrderProduct?->sku ?? 'SKU')." qty updated from {$detail->quantity} to {$quantity}; added {$addedQuantity} from warehouse stock.",
                    );
                }

                $detail->update([
                    'hsn' => $line['hsn'] ?? $detail->hsn,
                    'quantity' => $quantity,
                    'box_count' => $line['box_count'] ?? 0,
                    'weight' => $line['weight'] ?? 0,
                    'unit_price' => $unitPrice,
                    'discount' => $discount,
                    'tax' => $taxPercent,
                    'amount' => $amount,
                    'total_price' => $totalPrice,
                    'description' => $line['description'] ?? $detail->description,
                ]);
            }

            foreach ($salesOrderProductIdsWithQuantityChanges->unique() as $salesOrderProductId) {
                $this->syncSalesOrderInvoiceStatuses((int) $salesOrderProductId);
            }

            $roundOff = (float) ($request->round_off ?? 0);
            $totalAmount = $taxableAmount + $totalTax + $roundOff;
            $paidAmount = (float) $invoice->payments->sum('amount');
            $balanceDue = $totalAmount - $paidAmount;

            if ($balanceDue <= 0) {
                $paymentStatus = 'paid';
            } elseif ($paidAmount > 0) {
                $paymentStatus = 'partial';
            } else {
                $paymentStatus = 'unpaid';
            }

            $invoice->update([
                'invoice_date' => $request->invoice_date,
                'po_number' => $request->po_number,
                'po_date' => $request->po_date,
                'subtotal' => $subtotal,
                'taxable_amount' => $taxableAmount,
                'tax_amount' => $totalTax,
                'discount_amount' => $totalDiscount,
                'round_off' => $roundOff,
                'total_amount' => $totalAmount,
                'paid_amount' => $paidAmount,
                'balance_due' => $balanceDue,
                'payment_status' => $paymentStatus,
                'notes' => $request->notes,
            ]);

            DB::commit();
            activity()->performedOn($invoice)->causedBy(Auth::user())->log('Invoice updated');

            return redirect()->route('invoices-details', $invoice->id)->with('success', 'Invoice updated successfully.');
        } catch (\DomainException $e) {
            DB::rollBack();

            return redirect()->back()->with('error', $e->getMessage())->withInput();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Invoice Update Error: '.$e->getMessage());

            return redirect()->back()->with('error', 'Failed to update invoice: '.$e->getMessage())->withInput();
        }
    }

    public function returnInvoiceDetailToWarehouse(Request $request, int $id, int $detailId)
    {
        $validator = Validator::make($request->all(), [
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'remark' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator);
        }

        DB::beginTransaction();

        try {
            $user = Auth::user();
            $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;
            $invoiceQuery = Invoice::whereKey($id);

            if (! $isAdmin && $user->warehouse_id) {
                $invoiceQuery->where('warehouse_id', $user->warehouse_id);
            }

            $invoice = $invoiceQuery->lockForUpdate()->firstOrFail();
            $destinationWarehouse = Warehouse::active()->find($request->warehouse_id);

            if (! $destinationWarehouse) {
                throw new \DomainException('Please select an active warehouse.');
            }

            if (! $isAdmin && $user->warehouse_id && (int) $destinationWarehouse->id !== (int) $user->warehouse_id) {
                throw new \DomainException('You can only return stock to your assigned warehouse.');
            }

            $detail = InvoiceDetails::where('invoice_id', $invoice->id)
                ->lockForUpdate()
                ->findOrFail($detailId);

            if ($invoice->payments()->exists() || (float) $invoice->paid_amount > 0) {
                throw new \DomainException('Invoice lines cannot be removed after a payment has been recorded.');
            }

            if ($invoice->einvoices()->exists() || $invoice->ewaybills()->exists()) {
                throw new \DomainException('Invoice lines cannot be removed after an E-Invoice or E-Way Bill record exists.');
            }

            $salesOrderProduct = app(InvoiceStockReturnService::class)->returnQuantity(
                $invoice,
                $detail,
                (float) $detail->quantity,
                $destinationWarehouse,
                $request->input('remark'),
            );

            $detail->delete();
            $this->syncSalesOrderInvoiceStatuses((int) $salesOrderProduct->id);

            if (! InvoiceDetails::where('invoice_id', $invoice->id)->exists()) {
                Dn::where('invoice_id', $invoice->id)->delete();
                Appointment::where('invoice_id', $invoice->id)->delete();
                activity()->performedOn($invoice)->causedBy($user)->log('Invoice removed after returning its final line to stock');
                $invoice->delete();

                DB::commit();

                return redirect()->route('invoices')->with('success', 'Final invoice line returned to stock and the empty invoice was removed.');
            }

            $subtotal = 0;
            $taxableAmount = 0;
            $totalDiscount = 0;
            $totalTax = 0;

            foreach ($invoice->details()->get() as $remainingDetail) {
                $amount = (float) $remainingDetail->quantity * (float) $remainingDetail->unit_price;
                $discount = (float) ($remainingDetail->discount ?? 0);
                $lineTaxable = max($amount - $discount, 0);
                $subtotal += $amount;
                $taxableAmount += $lineTaxable;
                $totalDiscount += $discount;
                $totalTax += ($lineTaxable * (float) ($remainingDetail->tax ?? 0)) / 100;
            }

            $roundOff = (float) ($invoice->round_off ?? 0);
            $totalAmount = $taxableAmount + $totalTax + $roundOff;
            $invoice->update([
                'subtotal' => $subtotal,
                'taxable_amount' => $taxableAmount,
                'tax_amount' => $totalTax,
                'discount_amount' => $totalDiscount,
                'total_amount' => $totalAmount,
                'paid_amount' => 0,
                'balance_due' => $totalAmount,
                'payment_status' => 'unpaid',
            ]);

            DB::commit();
            activity()->performedOn($invoice)->causedBy($user)->log('Invoice line removed and returned to warehouse stock');

            return redirect()->route('invoice.edit', $invoice->id)->with('success', 'Invoice line removed and quantity returned to the selected warehouse.');
        } catch (\DomainException $e) {
            DB::rollBack();

            return redirect()->back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Invoice line stock return failed: '.$e->getMessage());

            return redirect()->back()->with('error', 'Could not remove the invoice line or return its stock. No changes were saved.');
        }
    }

    private function syncSalesOrderInvoiceStatuses(int $salesOrderProductId): void
    {
        $salesOrderProduct = SalesOrderProduct::lockForUpdate()->findOrFail($salesOrderProductId);
        // whereHas('invoice') skips cancelled invoices (ActiveInvoiceScope), so their lines don't count as invoiced.
        $remainingInvoiceQuantity = (float) InvoiceDetails::where('sales_order_product_id', $salesOrderProductId)
            ->whereHas('invoice')
            ->sum('quantity');
        $dispatchedQuantity = (float) ($salesOrderProduct->final_final_dispatched_quantity ?? 0);
        $salesOrderProduct->invoice_status = $dispatchedQuantity > 0 && $remainingInvoiceQuantity >= $dispatchedQuantity
            ? 'completed'
            : 'pending';
        $salesOrderProduct->save();

        $allocations = WarehouseAllocation::where('sales_order_product_id', $salesOrderProductId)
            ->lockForUpdate()
            ->get();

        foreach ($allocations as $allocation) {
            $remainingAllocationInvoiceQuantity = (float) InvoiceDetails::where('sales_order_product_id', $salesOrderProductId)
                ->whereHas('invoice')
                ->where('warehouse_id', $allocation->warehouse_id)
                ->sum('quantity');
            $allocationDispatchedQuantity = (float) ($allocation->final_final_dispatched_quantity ?? 0);
            $allocation->invoice_status = $allocationDispatchedQuantity > 0 && $remainingAllocationInvoiceQuantity >= $allocationDispatchedQuantity
                ? 'completed'
                : 'pending';
            $allocation->save();
        }
    }

    private function addQuantityToInvoiceDetail(
        Invoice $invoice,
        InvoiceDetails $detail,
        float $quantity,
        string $remark
    ): SalesOrderProduct {
        if (! $invoice->sales_order_id || ! $detail->sales_order_product_id || ! $detail->product_id) {
            throw new \DomainException('Only sales order product lines can be increased from this page.');
        }

        if ($quantity <= 0) {
            throw new \DomainException('Add quantity must be greater than zero.');
        }

        $user = Auth::user();
        $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;
        $warehouseId = (int) ($detail->warehouse_id ?: $invoice->warehouse_id);

        if (! $warehouseId) {
            throw new \DomainException('Could not find the warehouse for this invoice line.');
        }

        if (! $isAdmin && $user->warehouse_id && $warehouseId !== (int) $user->warehouse_id) {
            throw new \DomainException('You can only add stock from your assigned warehouse.');
        }

        $product = Product::findOrFail($detail->product_id);
        $salesOrderProduct = SalesOrderProduct::with('tempOrder')
            ->lockForUpdate()
            ->findOrFail($detail->sales_order_product_id);

        $stock = WarehouseStock::where('warehouse_id', $warehouseId)
            ->where('sku', $product->sku)
            ->lockForUpdate()
            ->first();

        if (! $stock || (float) $stock->available_quantity < $quantity) {
            $available = $stock ? (float) $stock->available_quantity : 0;
            $shortQuantity = $quantity - $available;

            if (! $isAdmin) {
                throw new \DomainException("Insufficient available stock for {$product->sku}. Available: {$available}, required: {$quantity}.");
            }

            $sourceStock = WarehouseStock::where('sku', $product->sku)
                ->where('warehouse_id', '!=', $warehouseId)
                ->where('available_quantity', '>=', $shortQuantity)
                ->lockForUpdate()
                ->orderByDesc('available_quantity')
                ->first();

            if (! $sourceStock) {
                throw new \DomainException("Insufficient available stock for {$product->sku}. Available in invoice warehouse: {$available}, required: {$quantity}.");
            }

            if (! $stock) {
                $stock = WarehouseStock::create([
                    'warehouse_id' => $warehouseId,
                    'sku' => $product->sku,
                    'original_quantity' => 0,
                    'available_quantity' => 0,
                    'block_quantity' => 0,
                ]);
            }

            $sourceStock->available_quantity = (float) $sourceStock->available_quantity - $shortQuantity;
            $sourceStock->original_quantity = max(0, (float) $sourceStock->original_quantity - $shortQuantity);
            $sourceStock->save();

            $stock->original_quantity = (float) $stock->original_quantity + $shortQuantity;
            $stock->available_quantity = (float) $stock->available_quantity + $shortQuantity;
            $stock->save();

            WarehouseStockLog::create([
                'warehouse_id' => $sourceStock->warehouse_id,
                'sales_order_id' => $invoice->sales_order_id,
                'customer_id' => $salesOrderProduct->customer_id,
                'sku' => $product->sku,
                'block_quantity' => 0,
                'reason' => 'Stock transferred for invoice quantity increase',
                'remark' => $remark,
            ]);
        }

        $stock->available_quantity = max(0, (float) $stock->available_quantity - $quantity);
        $stock->block_quantity = (float) $stock->block_quantity + $quantity;
        $stock->save();

        $allocation = WarehouseAllocation::where('sales_order_product_id', $salesOrderProduct->id)
            ->where('warehouse_id', $warehouseId)
            ->where('shipping_status', 'shipped')
            ->lockForUpdate()
            ->orderByDesc('id')
            ->first();

        if ($allocation) {
            $allocation->allocated_quantity = (float) ($allocation->allocated_quantity ?? 0) + $quantity;
            $allocation->final_dispatched_quantity = (float) ($allocation->final_dispatched_quantity ?? 0) + $quantity;
            $allocation->final_final_dispatched_quantity = (float) ($allocation->final_final_dispatched_quantity ?? 0) + $quantity;
            $allocation->status = 'fulfilled';
            $allocation->product_status = 'completed';
            $allocation->invoice_status = 'completed';
            $allocation->save();
        } else {
            $rtsCountId = WarehouseAllocation::where('sales_order_id', $invoice->sales_order_id)
                ->whereNotNull('rts_count_id')
                ->max('rts_count_id') ?: 1;

            $allocation = WarehouseAllocation::create([
                'sales_order_id' => $invoice->sales_order_id,
                'sales_order_product_id' => $salesOrderProduct->id,
                'warehouse_id' => $warehouseId,
                'sku' => $product->sku,
                'rts_count_id' => $rtsCountId,
                'allocated_quantity' => $quantity,
                'final_dispatched_quantity' => $quantity,
                'final_final_dispatched_quantity' => $quantity,
                'box_count' => 0,
                'weight' => 0,
                'sequence' => ((int) WarehouseAllocation::where('sales_order_product_id', $salesOrderProduct->id)->max('sequence')) + 1,
                'status' => 'fulfilled',
                'approval_status' => 'approved',
                'product_status' => 'completed',
                'shipping_status' => 'shipped',
                'invoice_status' => 'completed',
                'approved_by' => $user->id,
                'approved_at' => now(),
                'notes' => $remark,
            ]);
        }

        $newFinalDispatchedQuantity = (float) ($salesOrderProduct->final_final_dispatched_quantity ?? 0) + $quantity;
        $salesOrderProduct->ordered_quantity = max((float) ($salesOrderProduct->ordered_quantity ?? 0), $newFinalDispatchedQuantity);
        $salesOrderProduct->dispatched_quantity = (float) ($salesOrderProduct->dispatched_quantity ?? 0) + $quantity;
        $salesOrderProduct->final_dispatched_quantity = (float) ($salesOrderProduct->final_dispatched_quantity ?? 0) + $quantity;
        $salesOrderProduct->final_final_dispatched_quantity = $newFinalDispatchedQuantity;
        $salesOrderProduct->status = 'dispatched';
        $salesOrderProduct->save();

        if ($salesOrderProduct->tempOrder) {
            $salesOrderProduct->tempOrder->po_qty = max((float) ($salesOrderProduct->tempOrder->po_qty ?? 0), $newFinalDispatchedQuantity);
            $salesOrderProduct->tempOrder->block = (float) ($salesOrderProduct->tempOrder->block ?? 0) + $quantity;
            $salesOrderProduct->tempOrder->available_quantity = (float) ($salesOrderProduct->tempOrder->available_quantity ?? 0) + $quantity;
            $salesOrderProduct->tempOrder->available_quantity_track = (float) ($salesOrderProduct->tempOrder->available_quantity_track ?? 0) + $quantity;
            $salesOrderProduct->tempOrder->unavailable_quantity = max(0, (float) ($salesOrderProduct->tempOrder->po_qty ?? 0) - (float) $salesOrderProduct->tempOrder->block);
            $salesOrderProduct->tempOrder->unavailable_quantity_track = max(0, (float) ($salesOrderProduct->tempOrder->po_qty ?? 0) - (float) $salesOrderProduct->tempOrder->block);
            $salesOrderProduct->tempOrder->save();
        }

        WarehouseStockLog::create([
            'warehouse_id' => $warehouseId,
            'sales_order_id' => $invoice->sales_order_id,
            'customer_id' => $salesOrderProduct->customer_id,
            'sku' => $product->sku,
            'block_quantity' => $quantity,
            'reason' => 'Invoice quantity increased from available stock',
            'remark' => $remark,
        ]);

        return $salesOrderProduct;
    }

    private function recalculateInvoiceTotals(Invoice $invoice): void
    {
        $subtotal = 0;
        $taxableAmount = 0;
        $totalDiscount = 0;
        $totalTax = 0;

        foreach ($invoice->details()->get() as $detail) {
            $amount = (float) $detail->quantity * (float) $detail->unit_price;
            $discount = (float) ($detail->discount ?? 0);
            $lineTaxable = max($amount - $discount, 0);
            $taxAmount = ($lineTaxable * (float) ($detail->tax ?? 0)) / 100;

            $subtotal += $amount;
            $taxableAmount += $lineTaxable;
            $totalDiscount += $discount;
            $totalTax += $taxAmount;

            $detail->update([
                'amount' => $amount,
                'total_price' => $lineTaxable + $taxAmount,
            ]);
        }

        $roundOff = (float) ($invoice->round_off ?? 0);
        $totalAmount = $taxableAmount + $totalTax + $roundOff;
        $paidAmount = (float) $invoice->payments()->sum('amount');
        $balanceDue = $totalAmount - $paidAmount;

        $invoice->update([
            'subtotal' => $subtotal,
            'taxable_amount' => $taxableAmount,
            'tax_amount' => $totalTax,
            'discount_amount' => $totalDiscount,
            'total_amount' => $totalAmount,
            'paid_amount' => $paidAmount,
            'balance_due' => $balanceDue,
            'payment_status' => $balanceDue <= 0 ? 'paid' : ($paidAmount > 0 ? 'partial' : 'unpaid'),
        ]);
    }

    /**
     * Cancel an invoice (instead of deleting it): the record and its invoice number stay,
     * the sales order line becomes invoiceable again, and stock either goes back to a
     * warehouse ("return") or stays dispatched ("keep").
     *
     * An active E-Way Bill / E-Invoice (IRN) must be cancelled first, and an invoice
     * with payments cannot be cancelled.
     */
    public function cancelInvoice(Request $request, $id)
    {
        $request->validate([
            'cancel_reason' => 'required|string|max:255',
            'cancel_remarks' => 'nullable|string|max:1000',
            'stock_action' => 'required|in:return,keep',
            'warehouse_id' => 'nullable|array',
            'warehouse_id.*' => 'nullable|integer|exists:warehouses,id',
        ]);

        DB::beginTransaction();

        try {
            $user = Auth::user();
            $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;

            [$invoice, $stockAction] = $this->cancelOneInvoice(
                (int) $id,
                $request->cancel_reason,
                $request->cancel_remarks,
                $request->stock_action,
                (array) $request->input('warehouse_id', []),
                $user,
                $isAdmin
            );

            DB::commit();

            return redirect()->route('invoices-details', $invoice->id)->with(
                'success',
                'Invoice '.$invoice->invoice_number.' cancelled.'.($stockAction === 'returned' ? ' Stock returned to warehouse.' : '')
            );
        } catch (\DomainException $e) {
            DB::rollBack();

            return redirect()->back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Invoice cancel failed: '.$e->getMessage(), ['invoice_id' => $id]);

            return redirect()->back()->withInput()->with('error', 'Could not cancel the invoice. No changes were saved. '.$e->getMessage());
        }
    }

    /**
     * Cancel several invoices at once. Each invoice is its own transaction, so one blocked
     * invoice (active E-Invoice, payment, ...) never stops the others from being cancelled.
     * Stock goes back to the warehouse each line was dispatched from, or to one chosen warehouse.
     */
    public function bulkCancelInvoices(Request $request)
    {
        $request->validate([
            'invoice_ids' => 'required|array|min:1',
            'invoice_ids.*' => 'integer',
            'cancel_reason' => 'required|string|max:255',
            'cancel_remarks' => 'nullable|string|max:1000',
            'stock_action' => 'required|in:return,keep',
            'warehouse_id' => 'nullable|integer|exists:warehouses,id',
        ]);

        $user = Auth::user();
        $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;
        $chosenWarehouseId = $request->stock_action === 'return' ? $request->input('warehouse_id') : null;

        $done = [];
        $failed = [];

        foreach (array_unique($request->invoice_ids) as $invoiceId) {
            DB::beginTransaction();

            try {
                $label = Invoice::withCancelled()->whereKey($invoiceId)->value('invoice_number') ?: ('#'.$invoiceId);

                $warehouseByDetail = [];
                if ($chosenWarehouseId) {
                    foreach (InvoiceDetails::where('invoice_id', $invoiceId)->pluck('id') as $detailId) {
                        $warehouseByDetail[$detailId] = $chosenWarehouseId;
                    }
                }

                [$invoice] = $this->cancelOneInvoice(
                    (int) $invoiceId,
                    $request->cancel_reason,
                    $request->cancel_remarks,
                    $request->stock_action,
                    $warehouseByDetail,
                    $user,
                    $isAdmin
                );

                DB::commit();
                $done[] = $invoice->invoice_number;
            } catch (\DomainException $e) {
                DB::rollBack();
                $failed[] = ($label ?? '#'.$invoiceId).': '.$e->getMessage();
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error('Bulk invoice cancel failed: '.$e->getMessage(), ['invoice_id' => $invoiceId]);
                $failed[] = ($label ?? '#'.$invoiceId).': could not be cancelled (no changes saved).';
            }
        }

        $redirect = redirect()->back();

        if ($done) {
            $redirect->with('success', count($done).' invoice(s) cancelled: '.implode(', ', $done).'.'
                .($request->stock_action === 'return' ? ' Stock returned to warehouse.' : ''));
        }
        if ($failed) {
            $redirect->with('error', count($failed).' invoice(s) not cancelled — '.implode(' | ', $failed));
        }

        return $redirect;
    }

    /**
     * Cancel one invoice inside the caller's DB transaction. Throws DomainException when blocked.
     * $warehouseByDetail: [invoice_details.id => warehouse_id]; missing = return to the original warehouse.
     *
     * @return array{0: Invoice, 1: string}
     */
    private function cancelOneInvoice(int $id, string $reason, ?string $remarks, string $requestedStockAction, array $warehouseByDetail, $user, bool $isAdmin, bool $isDelete = false): array
    {
        $invoice = Invoice::withCancelled()
                ->with(['details', 'payments', 'einvoices', 'ewaybills'])
                ->lockForUpdate()
                ->findOrFail($id);

            if (! $isAdmin && $user->warehouse_id && (int) $invoice->warehouse_id !== (int) $user->warehouse_id) {
                throw new \DomainException('This invoice belongs to another warehouse.');
            }

            if ($invoice->isCancelled()) {
                throw new \DomainException('This invoice is already cancelled.');
            }

            // Order matters: E-Way Bill first, then E-Invoice, then the invoice.
            if ($invoice->ewaybills->contains(fn ($e) => $e->ewaybill_status !== 'CAN')) {
                throw new \DomainException('Cancel the E-Way Bill first, then cancel the E-Invoice, then cancel the invoice.');
            }

            if ($invoice->einvoices->contains(fn ($e) => $e->einvoice_status !== 'CAN')) {
                throw new \DomainException('Cancel the E-Invoice (IRN) first, then cancel the invoice.');
            }

            if ($invoice->payments->isNotEmpty() || (float) $invoice->paid_amount > 0) {
                throw new \DomainException('This invoice has a payment recorded. Remove the payment before cancelling the invoice.');
            }

            $stockLines = $invoice->details->filter(fn ($d) => $d->sales_order_product_id);
            $hasStockLines = $invoice->sales_order_id && $stockLines->isNotEmpty();
            $stockAction = ! $hasStockLines ? 'none' : ($requestedStockAction === 'return' ? 'returned' : 'kept');

            // Mark cancelled first so every "is it invoiced?" check below ignores this invoice.
            $invoice->update([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancelled_by' => $user->id,
                'cancel_reason' => $reason,
                'cancel_remarks' => $remarks,
                'cancel_stock_action' => $stockAction,
            ]);

            if ($stockAction === 'returned') {
                $service = app(InvoiceStockReturnService::class);
                $remark = 'Invoice '.$invoice->invoice_number.($isDelete ? ' deleted: ' : ' cancelled: ').$reason;

                foreach ($stockLines as $detail) {
                    if (! $detail->product_id || (float) $detail->quantity <= 0) {
                        continue;
                    }

                    $destination = null; // null = back to the warehouse(s) it was dispatched from
                    $chosenWarehouseId = $warehouseByDetail[$detail->id] ?? null;
                    if ($chosenWarehouseId) {
                        $destination = Warehouse::active()->find($chosenWarehouseId);
                        if (! $destination) {
                            throw new \DomainException('Please select an active warehouse.');
                        }
                        if (! $isAdmin && $user->warehouse_id && (int) $destination->id !== (int) $user->warehouse_id) {
                            throw new \DomainException('You can only return stock to your assigned warehouse.');
                        }
                    }

                    $service->returnQuantity($invoice, $detail, (float) $detail->quantity, $destination, $remark);
                }
            } elseif ($stockAction === 'kept') {
                $this->releaseInvoicedAllocations($invoice);
            }

            if ($stockAction === 'returned') {
                foreach ($stockLines->pluck('sales_order_product_id')->unique() as $salesOrderProductId) {
                    $this->syncSalesOrderInvoiceStatuses((int) $salesOrderProductId);
                }
            }

            if (! $isDelete) {
                activity()->performedOn($invoice)->causedBy($user)->log(
                    'Invoice cancelled ('.$reason.'), stock: '.$stockAction
                );
            }


        return [$invoice, $stockAction];
    }

    /**
     * Cancel (keep stock dispatched): make this invoice's shipped allocations "invoice pending"
     * again so a corrected invoice can be generated. Mirrors the allocation handling in deleteInvoice().
     */
    private function releaseInvoicedAllocations(Invoice $invoice): void
    {
        foreach ($invoice->details as $detail) {
            if (! $detail->sales_order_product_id) {
                continue;
            }

            $remainingQty = (float) $detail->quantity;
            $allocations = WarehouseAllocation::where('sales_order_product_id', $detail->sales_order_product_id)
                ->where('shipping_status', 'shipped')
                ->where('invoice_status', 'completed')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->get();

            foreach ($allocations as $allocation) {
                if ($remainingQty <= 0) {
                    break;
                }

                $allocationQty = (float) ($allocation->final_final_dispatched_quantity ?? $allocation->final_dispatched_quantity ?? 0);
                if ($allocationQty <= 0) {
                    continue;
                }

                $allocation->invoice_status = 'pending';
                $allocation->save();
                $remainingQty -= $allocationQty;
            }
        }

        foreach ($invoice->details->pluck('sales_order_product_id')->filter()->unique() as $salesOrderProductId) {
            $salesOrderProduct = SalesOrderProduct::find($salesOrderProductId);
            if (! $salesOrderProduct) {
                continue;
            }

            $hasCompletedAllocations = WarehouseAllocation::where('sales_order_product_id', $salesOrderProductId)
                ->where('shipping_status', 'shipped')
                ->where('invoice_status', 'completed')
                ->exists();

            if ($hasCompletedAllocations) {
                $salesOrderProduct->invoice_status = 'completed';
                $salesOrderProduct->status = 'dispatched';
            } else {
                $salesOrderProduct->invoice_status = 'pending';
                if ($salesOrderProduct->status === 'dispatched') {
                    $salesOrderProduct->status = 'shipped';
                }
            }

            $salesOrderProduct->save();
        }
    }

    /**
     * Delete an invoice for good (for invoices created by mistake). Strict checks first, then the
     * stock is released exactly like a cancel, and the invoice row is removed so its number is free
     * again (the next invoice gets it back when it was the latest one).
     *
     * Not allowed when an E-Invoice / E-Way Bill record exists (the number reached the GST portal -
     * use Cancel instead) or when a payment is recorded.
     */
    public function deleteInvoice(Request $request, $id)
    {
        $request->validate([
            'delete_reason' => 'required|string|max:255',
            'delete_remarks' => 'nullable|string|max:1000',
            'stock_action' => 'required|in:return,keep',
            'warehouse_id' => 'nullable|integer|exists:warehouses,id',
        ]);

        DB::beginTransaction();

        try {
            $user = Auth::user();
            $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;

            [$invoiceNumber, $stockAction] = $this->deleteOneInvoice(
                (int) $id,
                $request->delete_reason,
                $request->delete_remarks,
                $request->stock_action,
                $request->filled('warehouse_id') ? (int) $request->warehouse_id : null,
                $user,
                $isAdmin
            );

            DB::commit();

            return redirect()->back()->with(
                'success',
                'Invoice '.$invoiceNumber.' deleted.'.($stockAction === 'returned' ? ' Stock returned to warehouse.' : '')
            );
        } catch (\DomainException $e) {
            DB::rollBack();

            return redirect()->back()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Invoice Delete Error: '.$e->getMessage(), ['invoice_id' => $id]);

            return redirect()->back()->with('error', 'Could not delete the invoice. No changes were saved. '.$e->getMessage());
        }
    }

    /**
     * Delete several invoices at once. Each invoice is its own transaction, so one blocked invoice
     * (E-Invoice / E-Way Bill record, payment, ...) never stops the others. They are processed from
     * the newest to the oldest so the freed invoice numbers can be used again without gaps.
     */
    public function bulkDeleteInvoices(Request $request)
    {
        $request->validate([
            'invoice_ids' => 'required|array|min:1',
            'invoice_ids.*' => 'integer',
            'delete_reason' => 'required|string|max:255',
            'delete_remarks' => 'nullable|string|max:1000',
            'stock_action' => 'required|in:return,keep',
            'warehouse_id' => 'nullable|integer|exists:warehouses,id',
        ]);

        $user = Auth::user();
        $isAdmin = $user->hasRole(['Super Admin', 'Admin']) || ! $user->warehouse_id;
        $warehouseId = $request->stock_action === 'return' && $request->filled('warehouse_id')
            ? (int) $request->warehouse_id
            : null;

        $ids = collect($request->invoice_ids)->map(fn ($v) => (int) $v)->unique()->sortDesc()->values();

        $done = [];
        $failed = [];

        foreach ($ids as $invoiceId) {
            $label = Invoice::withCancelled()->whereKey($invoiceId)->value('invoice_number') ?: ('#'.$invoiceId);

            DB::beginTransaction();

            try {
                [$number] = $this->deleteOneInvoice(
                    $invoiceId,
                    $request->delete_reason,
                    $request->delete_remarks,
                    $request->stock_action,
                    $warehouseId,
                    $user,
                    $isAdmin
                );

                DB::commit();
                $done[] = $number;
            } catch (\DomainException $e) {
                DB::rollBack();
                $failed[] = $label.': '.$e->getMessage();
            } catch (\Throwable $e) {
                DB::rollBack();
                Log::error('Bulk invoice delete failed: '.$e->getMessage(), ['invoice_id' => $invoiceId]);
                $failed[] = $label.': could not be deleted (no changes saved).';
            }
        }

        $redirect = redirect()->back();

        if ($done) {
            $redirect->with('success', count($done).' invoice(s) deleted: '.implode(', ', $done).'.'
                .($request->stock_action === 'return' ? ' Stock returned to warehouse.' : ''));
        }
        if ($failed) {
            $redirect->with('error', count($failed).' invoice(s) not deleted — '.implode(' | ', $failed));
        }

        return $redirect;
    }

    /**
     * Delete one invoice inside the caller's DB transaction. Throws DomainException when blocked.
     *
     * @return array{0: string, 1: string} [invoice number, stock action: returned|kept|none]
     */
    private function deleteOneInvoice(int $id, string $reasonText, ?string $remarks, string $requestedStockAction, ?int $returnWarehouseId, $user, bool $isAdmin): array
    {
        $invoice = Invoice::withCancelled()
            ->with(['details', 'payments', 'einvoices', 'ewaybills'])
            ->lockForUpdate()
            ->findOrFail($id);

        if (! $isAdmin && $user->warehouse_id && (int) $invoice->warehouse_id !== (int) $user->warehouse_id) {
            throw new \DomainException('This invoice belongs to another warehouse.');
        }

        if ($invoice->isCancelled()) {
            throw new \DomainException('A cancelled invoice cannot be deleted. It stays on record with its number.');
        }

        if ($invoice->einvoices->isNotEmpty() || $invoice->ewaybills->isNotEmpty()) {
            throw new \DomainException('An E-Invoice / E-Way Bill record exists, so it cannot be deleted. Cancel the E-Way Bill, then the E-Invoice, then use Cancel Invoice.');
        }

        if ($invoice->payments->isNotEmpty() || (float) $invoice->paid_amount > 0) {
            throw new \DomainException('A payment is recorded. Remove the payment before deleting the invoice.');
        }

        $invoiceNumber = $invoice->invoice_number;
        $invoiceKey = $invoice->id;

        $warehouseByDetail = [];
        if ($requestedStockAction === 'return' && $returnWarehouseId) {
            foreach ($invoice->details as $detail) {
                $warehouseByDetail[$detail->id] = $returnWarehouseId;
            }
        }

        // Releases the stock (or allocations) and runs the same safety checks as cancel.
        [, $stockAction] = $this->cancelOneInvoice(
            (int) $invoice->id,
            $reasonText,
            $remarks,
            $requestedStockAction,
            $warehouseByDetail,
            $user,
            $isAdmin,
            true
        );

        Dn::where('invoice_id', $invoiceKey)->delete();
        Appointment::where('invoice_id', $invoiceKey)->delete();
        InvoiceDetails::where('invoice_id', $invoiceKey)->delete();
        Invoice::withCancelled()->whereKey($invoiceKey)->delete();

        activity()->causedBy($user)->withProperties([
            'invoice_id' => $invoiceKey,
            'invoice_number' => $invoiceNumber,
            'reason' => $reasonText,
            'remarks' => $remarks,
            'stock' => $stockAction,
        ])->log('Invoice '.$invoiceNumber.' deleted (stock: '.$stockAction.')');

        return [$invoiceNumber, $stockAction];
    }
    // Manual Invoice Methods
    public function createManualInvoice()
    {
        $customers = Customer::active()->get();
        $warehouses = Warehouse::where('status', '1')->get();
        $products = Product::all();
        $customerGroups = \App\Models\CustomerGroup::active()->get();

        return view('invoice.create-manual-invoice', compact('customers', 'warehouses', 'products', 'customerGroups'));
    }

    public function getProducts(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'search' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        try {
            $search = $request->input('search', '');
            $products = Product::where('product_name', 'LIKE', "%{$search}%")
                ->orWhere('sku', 'LIKE', "%{$search}%")
                ->limit(20)
                ->get(['id', 'product_name', 'sku', 'mrp', 'hsn_code']);

            return response()->json(['success' => true, 'products' => $products]);
        } catch (\Exception $e) {
            Log::error('Get Products Error: '.$e->getMessage());

            return response()->json(['success' => false, 'message' => 'Failed to fetch products'], 500);
        }
    }

    public function checkStock(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'warehouse_id' => 'required|exists:warehouses,id',
            'product_id' => 'required|exists:products,id',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        try {
            $product = Product::findOrFail($request->product_id);
            $stock = WarehouseStock::where('warehouse_id', $request->warehouse_id)
                ->where('sku', $product->sku)
                ->first();

            $availableQty = $stock ? $stock->available_quantity : 0;

            return response()->json([
                'success' => true,
                'available_quantity' => $availableQty,
                'product' => $product,
            ]);
        } catch (\Exception $e) {
            Log::error('Check Stock Error: '.$e->getMessage());

            return response()->json(['success' => false, 'message' => 'Failed to check stock'], 500);
        }
    }

    public function storeManualInvoice(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'required|exists:customers,id',
            'invoice_date' => 'required|date',
            'po_number' => 'nullable|string|max:255|unique:invoices,po_number',
            'po_date' => 'nullable|date',
            'invoice_item_type' => 'required|in:product,service',
            'products' => 'required_if:invoice_item_type,product|array',
            'products.*.warehouse_id' => 'required_with:products|exists:warehouses,id',
            'products.*.product_id' => 'required_with:products|exists:products,id',
            'products.*.item_code' => 'nullable|string|max:255',
            'products.*.hsn' => 'nullable|string|max:255',
            'products.*.quantity' => 'required_with:products|numeric',
            'products.*.box_count' => 'nullable|integer|min:0',
            'products.*.weight' => 'nullable|numeric|min:0',
            'products.*.unit_price' => 'required_with:products|numeric|min:0',
            'products.*.discount' => 'nullable|numeric|min:0',
            'products.*.tax' => 'nullable|numeric|min:0',
            'services' => 'required_if:invoice_item_type,service|array',
            'services.*.service_title' => 'nullable|string|max:255',
            'services.*.service_category' => 'nullable|string|max:255',
            'services.*.service_description' => 'nullable|string',
            'services.*.campaign_name' => 'nullable|string|max:255',
            'services.*.quantity' => 'required_with:services|integer|min:1',
            'services.*.unit_price' => 'required_with:services|numeric|min:0',
            'services.*.discount' => 'nullable|numeric|min:0',
            'services.*.tax' => 'nullable|numeric|min:0',
            'payment_mode' => 'nullable|string|max:255',
            'paid_amount' => 'nullable|numeric|min:0',
            'notes' => 'nullable|string',
            // 'total_amount' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withErrors($validator)->withInput();
        }

        // Additional validation: Ensure either customer_id or customer_group_id is provided
        $customerId = $request->input('customer_id');
        $customerGroupId = $request->input('customer_group_id');

        if (! $customerId && ! $customerGroupId) {
            return redirect()->back()->withErrors(['customer_selection' => 'Either Customer or Customer Group must be selected.'])->withInput();
        }

        if ($customerId && $customerGroupId) {
            return redirect()->back()->withErrors(['customer_selection' => 'Please select either Customer or Customer Group, not both.'])->withInput();
        }

        // Validate that the selected customer/group exists and is active
        if ($customerId) {
            $customer = Customer::active()->find($customerId);
            if (! $customer) {
                return redirect()->back()->withErrors(['customer_id' => 'Selected customer is not available.'])->withInput();
            }
        }

        if ($customerGroupId) {
            $customerGroup = \App\Models\CustomerGroup::active()->find($customerGroupId);
            if (! $customerGroup) {
                return redirect()->back()->withErrors(['customer_group_id' => 'Selected customer group is not available.'])->withInput();
            }
        }

        DB::beginTransaction();
        try {
            // Generate the next number from the highest numeric IIPL suffix.
            $invoiceNumber = app(InvoiceNumberService::class)->nextNumber();

            // Calculate totals based on invoice type
            $subtotal = 0;
            $totalTax = 0;
            $totalDiscount = 0;

            if ($request->invoice_item_type === 'product') {
                foreach ($request->products as $item) {
                    $amount = $item['quantity'] * $item['unit_price'];
                    $discount = $item['discount'] ?? 0;
                    $tax = $item['tax'] ?? 0;

                    $subtotal += $amount;
                    $totalDiscount += $discount;
                    $totalTax += $tax;
                }
            } else {
                // Service invoice - calculation with discount and tax
                foreach ($request->services as $item) {
                    $amount = $item['quantity'] * $item['unit_price'];
                    $discount = $item['discount'] ?? 0;
                    $tax = $item['tax'] ?? 0;

                    $subtotal += $amount;
                    $totalDiscount += $discount;
                    $totalTax += $tax;
                }
            }

            $totalAmount = $subtotal - $totalDiscount + $totalTax;
            $paidAmount = $request->paid_amount ?? 0;
            $balanceDue = $totalAmount - $paidAmount;

            // Determine payment status
            if ($paidAmount >= $totalAmount) {
                $paymentStatus = 'paid';
            } elseif ($paidAmount > 0) {
                $paymentStatus = 'partial';
            } else {
                $paymentStatus = 'unpaid';
            }

            // Determine customer type and ID
            $customerId = $request->customer_id;
            $customerGroupId = $request->customer_group_id;
            $customerType = $customerId ? 'customer' : 'group';

            // Create invoice with warehouse_id = 0 (meaning "All Warehouses")
            // Individual warehouse info is stored in invoice_details table
            $invoice = Invoice::create([
                'warehouse_id' => 0,
                'invoice_number' => $invoiceNumber,
                'customer_id' => $customerId,
                'customer_group_id' => $customerGroupId,
                'customer_type' => $customerType,
                'sales_order_id' => null,
                'invoice_date' => $request->invoice_date,
                'po_number' => $request->po_number,
                'po_date' => $request->po_date,
                'subtotal' => $subtotal,
                'taxable_amount' => $subtotal,
                'tax_amount' => $totalTax,
                'discount_amount' => $totalDiscount,
                'round_off' => 0,
                'total_amount' => $totalAmount,
                'paid_amount' => $paidAmount,
                'balance_due' => $balanceDue,
                'payment_mode' => $request->payment_mode,
                'payment_status' => $paymentStatus,
                'invoice_type' => 'manual',
                'invoice_item_type' => $request->invoice_item_type,
                'notes' => $request->notes,
            ]);

            // Create invoice details based on type
            if ($request->invoice_item_type === 'product') {
                // Create product invoice details and update stock
                foreach ($request->products as $item) {
                    $product = Product::findOrFail($item['product_id']);
                    $productMapping = ProductMapping::where('sku', $product->sku)->first();

                    $amount = $item['quantity'] * $item['unit_price'];
                    $discount = $item['discount'] ?? 0;
                    $taxAmount = $item['tax'] ?? 0;

                    // convert tax in percentage
                    if (! $item['tax']) {
                        $item['tax'] = 0;
                        $percentage = 0;
                    } else {
                        $percentage = ((intval($item['tax']) ?? 0) / $amount) * 100;
                    }
                    $tax = $percentage ?? 0;
                    $totalPrice = $amount - $discount + $taxAmount;

                    InvoiceDetails::create([
                        'invoice_id' => $invoice->id,
                        'warehouse_id' => $item['warehouse_id'],
                        'product_id' => $item['product_id'],
                        'hsn' => $item['hsn'] ?? null,
                        'quantity' => $item['quantity'],
                        'box_count' => $item['box_count'] ?? null,
                        'weight' => $item['weight'] ?? null,
                        'unit_price' => $item['unit_price'],
                        'discount' => $discount,
                        'amount' => $amount,
                        'tax' => $tax,
                        'total_price' => $totalPrice,
                        'description' => $product->brand_title ?? null,
                        // 'description' => $item['description'] ?? null,
                        'item_code' => $item['item_code'] ?? null,
                    ]);

                    // Update warehouse stock
                    // $stock = WarehouseStock::where('warehouse_id', $item['warehouse_id'])
                    //     ->where('sku', $product->sku)
                    //     ->first();

                    // if ($stock) {
                    // if ($stock->available_quantity < $item['quantity']) {
                    //     DB::rollBack();

                    //     return redirect()->back()
                    //         ->with('error', "Insufficient stock for product: {$product->product_name}. Available: {$stock->available_quantity}")
                    //         ->withInput();
                    // }

                    // $stock->available_quantity -= $item['quantity'];
                    // $stock->original_quantity -= $item['quantity'];
                    // $stock->save();
                    // }
                }
            } else {
                // Create service invoice details (no stock management)
                foreach ($request->services as $item) {
                    $amount = $item['quantity'] * $item['unit_price'];
                    $discount = $item['discount'] ?? 0;
                    $tax = $item['tax'] ?? 0;
                    $totalPrice = $amount - $discount + $tax;

                    $taxPercent = ((intval($item['tax']) ?? 0) / $amount) * 100;

                    InvoiceDetails::create([
                        'invoice_id' => $invoice->id,
                        'warehouse_id' => null,
                        'product_id' => null,
                        'quantity' => $item['quantity'],
                        'unit_price' => $item['unit_price'],
                        'amount' => $amount,
                        'total_price' => $totalPrice,
                        'discount' => $discount,
                        'tax' => $taxPercent,
                        'service_title' => $item['service_title'] ?? null,
                        'service_category' => $item['service_category'] ?? null,
                        'service_description' => $item['service_description'] ?? null,
                        'campaign_name' => $item['campaign_name'] ?? null,
                        // Not collected for service invoices.
                        'unit_type' => null,
                        'box_count' => null,
                        'weight' => null,
                    ]);
                }
            }

            // Create payment record if paid amount > 0
            if ($paidAmount > 0) {
                Payment::create([
                    'invoice_id' => $invoice->id,
                    'amount' => $paidAmount,
                    'payment_method' => $request->payment_mode,
                    'payment_status' => 'completed',
                    'payment_utr_no' => null,
                ]);
            }

            DB::commit();
            activity()->performedOn($invoice)->causedBy(Auth::user())->log('Manual invoice created');

            return redirect()->route('invoices-details', $invoice->id)->with('success', 'Invoice created successfully!');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Manual Invoice Creation Error: '.$e->getMessage());

            return redirect()->back()->with('error', 'Error: '.$e->getMessage())->withInput();
        }
    }

    // Check PO Number
    // if po number is already exists then return cannot use this po number
    // if po number is not exists then return you can use this po number
    public function checkPoNumber(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'po_number' => 'nullable|string|max:255',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'message' => $validator->errors()->first()], 422);
        }

        try {
            $poNumber = $request->po_number;
            $invoice = Invoice::where('po_number', $poNumber)->first();

            if ($invoice) {
                return response()->json(['success' => false, 'message' => 'PO Number already exists']);
            } else {
                return response()->json(['success' => true, 'message' => 'PO Number is available']);
            }
        } catch (\Exception $e) {
            Log::error('Check PO Number Error: '.$e->getMessage());

            return response()->json(['success' => false, 'message' => 'Failed to check PO Number'], 500);
        }
    }

    public function generateEInvoice($id)
    {
        try {
            $invoice = Invoice::with(['customer', 'warehouse', 'details.product', 'einvoices'])->findOrFail($id);
            $einvoice = EInvoice::where('invoice_id', $id)->where('einvoice_status', 'ACT')->first();

            // if(count($invoice->einvoices) > 0) {
            //     $activeEInvoice = EInvoice::where('invoice_id', $id)->where('einvoice_status', 'ACT')->first();
            //     if(!$activeEInvoice) {
            //         $invoice->invoice_number
            //     }
            // }

            // Check if e-invoice already generated
            if ($einvoice && $einvoice->irn) {
                return redirect()->back()->with('error', 'E-Invoice already generated for this invoice.');
            }

            // Validate required data
            if (! $invoice->customer || ! $invoice->customer->gstin) {
                return redirect()->back()->with('error', 'Customer GSTIN is required for e-invoice generation. Please update the customer GSTIN in the customer details.');
            }

            // For manual invoices (warehouse_id = 0), we can proceed with default company data
            // But if warehouse exists, check for GSTIN
            if ($invoice->warehouse_id != 0 && (! $invoice->warehouse || ! $invoice->warehouse->gst_number)) {
                return redirect()->back()->with('error', 'Warehouse GSTIN is required for e-invoice generation. Please update the warehouse GSTIN in the warehouse details.');
            }

            if ($invoice->details->isEmpty()) {
                return redirect()->back()->with('error', 'Invoice must have at least one item for e-invoice generation. Please add items to the invoice.');
            }

            // Get JWT token
            $token = $this->getEInvoiceToken();
            if (! $token) {
                return redirect()->back()->with('error', 'Failed to authenticate with e-invoice API. Please check the API credentials (EINVOICE_API_USERNAME and EINVOICE_API_PASSWORD) in the environment configuration.');
            }

            // Prepare API request data
            $requestData = $this->prepareEInvoiceData($invoice);
            if (! $requestData) {
                return redirect()->back()->with('error', 'Failed to prepare e-invoice data. Please check invoice details and try again.');
            }

            // Make API call
            $response = $this->callEInvoiceAPI($token, $requestData);
            if (! $response) {
                return redirect()->back()->with('error', 'Failed to connect to e-invoice API. Please check your internet connection and try again.');
            }

            if (! isset($response['results'])) {
                Log::error('E-Invoice API Invalid Response Structure: '.json_encode($response));

                return redirect()->back()->with('error', 'Invalid response from e-invoice API. Please contact support with the error details.');
            }

            $results = $response['results'];

            if (! isset($results['status']) || $results['status'] !== 'Success' || ! isset($results['message'])) {
                $errorMessage = $results['errorMessage'] ?? $results['InfoDtls'] ?? 'Unknown API error occurred';
                $status = $results['status'] ?? 'Unknown';
                Log::error('E-Invoice API Error Response: '.json_encode($response));

                if (str_contains(strtolower((string) $errorMessage), 'einvoice username or password is missing')) {
                    return redirect()->back()->with('error', 'Masters India production account is missing e-invoice credentials or GSTIN mapping for this user. Please verify the GSTIN onboarding in Masters India.');
                }

                return redirect()->back()->with('error', 'Failed to generate e-invoice (Status: '.$status.'): '.$errorMessage.'. Please check the invoice data and try again.');
            }

            $message = $results['message'];
            // dd($message);
            if (isset($message['Status']) && $message['Status'] === 'CAN') {
                Log::error('E-Invoice API returned cancelled status on generation: '.json_encode($response));

                return redirect()->back()->with('error', 'E-Invoice generation returned a cancelled status. Please verify the invoice details and try again.');
            }

            // Validate required response data
            if (! isset($message['Irn'])) {
                Log::error('E-Invoice API Missing IRN: '.json_encode($response));

                return redirect()->back()->with('error', 'E-Invoice generated but IRN not received. Please contact support.');
            }

            // Save e-invoice details to database
            try {
                EInvoice::create([
                    'invoice_id' => $invoice->id,
                    'irn' => $message['Irn'] ?? null,
                    'ack_no' => $message['AckNo'] ?? null,
                    'ack_dt' => isset($message['AckDt']) ? date('Y-m-d H:i:s', strtotime($message['AckDt'])) : null,
                    'signed_invoice' => $message['SignedInvoice'] ?? null,
                    'signed_qr_code' => $message['SignedQRCode'] ?? null,
                    'einvoice_pdf' => $message['EinvoicePdf'] ?? null,
                    'qr_code_url' => $message['QRCodeUrl'] ?? null,
                    'einvoice_status' => $message['Status'] ?? null,
                    'created_by' => Auth::id(),
                ]);
            } catch (\Exception $e) {
                Log::error('E-Invoice Database Save Error: '.$e->getMessage());

                return redirect()->back()->with('error', 'E-Invoice generated successfully, but failed to save details to database. IRN: '.($message['Irn'] ?? 'N/A').'. Please contact support.');
            }

            $irn = $message['Irn'] ?? 'N/A';

            return redirect()->back()->with('success', 'E-Invoice generated successfully. IRN: '.$irn);
        } catch (\Exception $e) {
            Log::error('E-Invoice Generation Error: '.$e->getMessage());

            return redirect()->back()->with('error', 'An error occurred while generating e-invoice: '.$e->getMessage());
        }
    }

    private function prepareEInvoiceData($invoice)
    {
        $dispatchWarehouse = $invoice->warehouse;
        $warehouse = Warehouse::where('id', 3)->first();
        $customer = $invoice->customer;

        // Use the provided test GSTINs
        // $sellerGstin = '09AAAPG7885R002'; // Test GSTIN for seller
        // $buyerGstin = '05AAAPG7885R002'; // Test GSTIN for buyer

        $sellerGstin = $warehouse ? $warehouse->gst_number : env('DEFAULT_COMPANY_GSTIN', '27AAGCI3319H1ZM'); // Default GSTIN for manual invoices
        $dispatchWarehouseGstin = $dispatchWarehouse ? $dispatchWarehouse->gst_number : null;
        $buyerGstin = $customer ? $customer->gstin : null;

        // Extract state codes from GSTINs (first 2 digits)
        $sellerStateCode = substr($sellerGstin, 0, 2);
        $dispatchWarehouseStateCode = $dispatchWarehouseGstin ? substr($dispatchWarehouse->state->code, 0, 2) : null;
        $buyerStateCode = substr($buyerGstin, 0, 2);

        // Fetch GST State Code
        // $sellerStateCode = $this->normalizeStateCode($warehouse ? $this->getStateCode($warehouse->state->name) : '27'); // Default state code
        // $buyerStateCode = $this->normalizeStateCode($this->getStateCode($customer->billing_state ?? $customer->shipping_state));
        // Use pincodes that match the test GSTIN states
        // $sellerPincode = '263001'; // Uttarakhand pincode
        // $buyerPincode = '201301'; // Uttar Pradesh pincode

        // Fetch pincode from warehouse and customer
        $sellerPincode = (int) ($warehouse ? $warehouse->pincode : '421302'); // Default pincode
        $dispatchWarehousePincode = $dispatchWarehouse ? (int) $dispatchWarehouse->pincode : null;
        $buyerPincode = (int) ($customer ? ($customer->shipping_zip ?? $customer->billing_zip ?? 0) : 0);

        $checkIntraState = $sellerStateCode === $buyerStateCode;

        $itemList = [];
        foreach ($invoice->details as $index => $detail) {
            $gstRate = $detail->tax ?? 0; // Default GST rate
            $assessableValue = $detail->amount - $detail->discount;
            $igstAmount = round(($assessableValue * $gstRate) / 100, 2);
            $totalItemValue = $assessableValue + $igstAmount;
            if ($checkIntraState) {
                $cgstAmount = round($igstAmount / 2, 2);
                $sgstAmount = round($igstAmount / 2, 2);
                $igstAmount = 0; // For intra-state, IGST is 0
            } else {
                $cgstAmount = 0;
                $sgstAmount = 0;
                // IGST remains as calculated
            }
            $itemList[] = [
                'item_serial_number' => $index + 1,
                'product_description' => $this->sanitizeEInvoiceText($detail->product->brand_title ?? 'Product'),
                'is_service' => $invoice->invoice_item_type === 'service' ? 'Y' : 'N',
                'hsn_code' => preg_replace('/[^0-9]/', '', $detail->hsn ?? $detail->product->hsn ?? '1001') ?: '1001',
                'quantity' => $detail->quantity,
                'unit' => 'PCS', // Default unit
                'unit_price' => $detail->unit_price,
                'total_amount' => $detail->amount,
                'assessable_value' => $assessableValue,
                'gst_rate' => $gstRate,
                'cgst_amount' => $cgstAmount,
                'sgst_amount' => $sgstAmount,
                'igst_amount' => $igstAmount,
                'total_item_value' => number_format($totalItemValue, 2, '.', ''),
                'product_serial_number' => (string) ($detail->product->id ?? 'N/A'),
                'modified_at' => (string) now()->timestamp,
            ];
        }

        return [
            'user_gstin' => $sellerGstin,
            'data_source' => 'erp',
            'transaction_details' => [
                'supply_type' => 'B2B',
                'charge_type' => 'N',
                'igst_on_intra' => 'N',
                'ecommerce_gstin' => '',
            ],
            'document_details' => [
                'document_type' => 'INV',
                'document_number' => $invoice->invoice_number,
                'document_date' => $invoice->invoice_date->format('d/m/Y'),
            ],
            'seller_details' => [
                'gstin' => $sellerGstin,
                'legal_name' => $this->sanitizeEInvoiceText($warehouse ? $warehouse->name : 'Default Company'),
                'address1' => $this->sanitizeEInvoiceAddress($warehouse ? $warehouse->address_line_1 : 'Default Address', 100),
                // 'address2' => $this->sanitizeEInvoiceAddress($warehouse ? ($warehouse->address_line_2 ?? '') : '', 100),
                'location' => $this->sanitizeEInvoiceText($warehouse ? ($warehouse->cities->name ?? 'Default City') : 'Default City', 50),
                'pincode' => $sellerPincode,
                // 'pincode' => 201301,
                'state_code' => $sellerStateCode,
            ],
            'buyer_details' => [
                'gstin' => $buyerGstin,
                'legal_name' => $this->sanitizeEInvoiceText($customer->client_name),
                'address1' => $this->sanitizeEInvoiceAddress($customer->billing_address ?? $customer->shipping_address ?? 'Default Address', 100),
                'location' => $this->sanitizeEInvoiceText($customer->billing_city ?? $customer->shipping_city ?? 'Default City', 50),
                'pincode' => $buyerPincode,
                // 'pincode' => 263001,
                'place_of_supply' => $buyerStateCode,
                'state_code' => $buyerStateCode,
            ],
            'dispatch_details' => [
                'company_name' => $this->sanitizeEInvoiceText($dispatchWarehouse ? $dispatchWarehouse->name : 'Default Company', 60),
                'address1' => $this->sanitizeEInvoiceAddress($dispatchWarehouse ? $dispatchWarehouse->address_line_1 : 'Default Address', 100),
                'location' => $this->sanitizeEInvoiceText($dispatchWarehouse ? ($dispatchWarehouse->cities->name ?? 'Default City') : 'Default City', 50),
                'pincode' => $dispatchWarehousePincode,
                // 'pincode' => 201301,
                'state_code' => $dispatchWarehouseStateCode,
            ],
            'ship_details' => [
                'gstin' => $buyerGstin,
                'legal_name' => $this->sanitizeEInvoiceText($customer->client_name),
                'address1' => $this->sanitizeEInvoiceAddress($customer->shipping_address ?? $customer->billing_address ?? 'Default Address', 100),
                'location' => $this->sanitizeEInvoiceText($customer->shipping_city ?? $customer->billing_city ?? 'Default City', 100),
                'pincode' => $buyerPincode,
                // 'pincode' => 263001,
                'state_code' => $buyerStateCode,
            ],
            'value_details' => [
                'total_assessable_value' => number_format(collect($itemList)->sum('assessable_value'), 2, '.', ''),
                'total_cgst_value' => number_format(collect($itemList)->sum('cgst_amount'), 2, '.', ''),
                'total_sgst_value' => number_format(collect($itemList)->sum('sgst_amount'), 2, '.', ''),
                // Ensure total IGST is formatted to two decimals so it matches /^\d+\.?\d{0,2}$/
                'total_igst_value' => number_format(collect($itemList)->sum('igst_amount'), 2, '.', ''),
                'total_cess_value' => 0,
                'total_cess_value_of_state' => 0,
                'total_discount' => $invoice->discount_amount ?? 0,
                'total_other_charge' => 0,
                'total_invoice_value' => number_format(
                    collect($itemList)->sum('assessable_value')
                        + collect($itemList)->sum('cgst_amount')
                        + collect($itemList)->sum('sgst_amount')
                        + collect($itemList)->sum('igst_amount')
                        - ($invoice->discount_amount ?? 0)
                        + ($invoice->round_off ?? 0),
                    2,
                    '.',
                    ''
                ),
                'round_off_amount' => $invoice->round_off ?? 0,
            ],
            'item_list' => $itemList,
        ];
    }

    private function callEInvoiceAPI($token, $data)
    {
        try {
            $einvoiceUrl = $this->getEInvoiceApiBaseUrl().'/einvoice/';

            Log::debug('E-Invoice API Request Payload', [
                'url' => $einvoiceUrl,
                'data' => $data,
            ]);

            $response = Http::withHeaders($this->getEInvoiceAuthHeaders($token))
                ->asJson()
                ->post($einvoiceUrl, $data);

            Log::debug('E-Invoice API Response', [
                'status' => $response->status(),
                'body' => $response->body(),
            ]);

            return $response->json();
        } catch (\Exception $e) {
            Log::error('E-Invoice API Call Error: '.$e->getMessage());

            return null;
        }
    }

    public function cancelEInvoice($id, Request $request)
    {
        try {
            $invoice = EInvoice::with('invoice.warehouse')->find($id);

            // Check if e-invoice exists
            if (! $invoice) {
                return redirect()->back()->with('error', 'No E-Invoice found for this invoice.');
            }

            // Check if already cancelled
            if ($invoice->einvoice_status === 'CAN') {
                return redirect()->back()->with('error', 'E-Invoice is already cancelled.');
            }

            // Check if there's an active E-waybill
            if ($invoice->ewb_no && $invoice->ewb_valid_till && $invoice->ewb_valid_till > now()) {
                return redirect()->back()->with('error', 'Cannot cancel E-Invoice with active E-waybill. Cancel the E-waybill first.');
            }

            // Get JWT token
            $token = $this->getEInvoiceToken();
            if (! $token) {
                return redirect()->route('invoices-details', $ewaybill->invoice_id)
                    ->with('error', 'Failed to authenticate with e-invoice API.');
            }

            // Prepare API request data
            $requestData = [
                // 'user_gstin' => $invoice->invoice->warehouse->gst_number, // Using test GSTIN same gstin who created invoice
                'user_gstin' => '27AAGCI3319H1ZM', // Using test GSTIN same gstin who created invoice
                // 'user_gstin' => '09AAAPG7885R002', // Using test GSTIN same gstin who created invoice
                'irn' => $invoice->irn,
                'cancel_reason' => $request->cancel_reason, // Default reason: Wrong entry
                'cancel_remarks' => $request->cancel_remark ?? '',
            ];

            // Make API call with JSON body
            $response = Http::withHeaders($this->getEInvoiceAuthHeaders($token))
                ->asJson()
                ->post($this->getEInvoiceApiBaseUrl().'/cancel-einvoice/', $requestData);

            $data = $response->json();

            Log::debug('E-Invoice Cancel API Response', [
                'url' => $this->getEInvoiceApiBaseUrl().'/cancel-einvoice/',
                'status' => $response->status(),
                'body' => $response->body(),
                'request' => $requestData,
            ]);

            if ($response->successful() && isset($data['results'])) {
                $results = $data['results'];

                if (isset($results['status']) && $results['status'] === 'Success' && isset($results['message'])) {
                    $message = $results['message'];

                    // Update invoice with cancellation details
                    $invoice->update([
                        'einvoice_status' => 'CAN', // Cancelled
                        'cancel_reason' => $request->cancel_reason,
                        'cancel_remarks' => $request->cancel_remark ?? '',
                        // Keep other fields as they are, or clear them if needed
                    ]);

                    activity()->performedOn($invoice)->causedBy(Auth::user())->log('E-Invoice cancelled: IRN '.$invoice->irn);

                    return redirect()->back()->with('success', 'E-Invoice cancelled successfully.');
                } else {
                    $errorMessage = $results['errorMessage'] ?? $results['InfoDtls'] ?? 'Unknown error occurred';
                    Log::error('E-Invoice Cancel API Error Response: '.json_encode($data));

                    return redirect()->back()->with('error', 'Failed to cancel e-invoice: '.$errorMessage);
                }
            } else {
                Log::error('E-Invoice Cancel API Invalid Response: '.json_encode($data));

                return redirect()->back()->with('error', 'Invalid response from e-invoice API');
            }
        } catch (\Exception $e) {
            Log::error('E-Invoice Cancellation Error: '.$e->getMessage());

            return redirect()->back()->with('error', 'An error occurred while cancelling e-invoice: '.$e->getMessage());
        }
    }

    public function generateEWayBill(Request $request, $id)
    {
        try {

            // Get JWT token
            $token = $this->getEInvoiceToken();
            if (! $token) {
                return redirect()->back()->with('error', 'Failed to authenticate with e-invoice API.');
            }

            $invoice = Invoice::with('customer', 'warehouse', 'ewaybills')->find($request->invoice_id);
            $einvoice = EInvoice::with('ewaybills')->find($request->einvoice_id);

            // Check if e-invoice exists
            if (! $invoice || ! $einvoice || $einvoice->invoice_id !== $invoice->id || ! $einvoice->irn) {
                return redirect()->back()->with('error', 'E-Invoice must be generated first before creating E-Way Bill.');
            }

            // Check if e-waybill already generated and still valid
            $existingEwaybill = $einvoice->ewaybills()
                ->whereNotNull('ewb_no')
                ->where(function ($query) {
                    $query->whereNull('ewaybill_status')
                        ->orWhere('ewaybill_status', '!=', 'CAN');
                })
                ->where(function ($query) {
                    $query->whereNull('ewb_valid_till')
                        ->orWhere('ewb_valid_till', '>', now());
                })
                ->latest()
                ->first();

            if ($existingEwaybill) {
                return redirect()->back()->with('error', 'E-Way Bill already exists. EWB No: '.$existingEwaybill->ewb_no);
            }

            // Validate request data
            $validated = $request->validate([
                'update_mode' => 'nullable|string',
                'vehicle_number' => ['nullable', 'string', 'regex:/^[A-Z]{2}[0-9]{1,2}[A-Z]{1,3}[0-9]{4}$/i'],
                // 'place_of_consignor' => 'nullable|string',
                // 'state_of_consignor' => 'nullable|string',
                'transporter_id' => 'nullable|string',
                'transporter_name' => 'nullable|string|required_with:transporter_id',
                'distance' => 'nullable|string',
                // 'transportation_mode' => 'nullable|string',
                // 'transporter_document_number' => 'nullable|string',
                // 'transporter_document_date' => 'nullable|string',
            ]);

            $vehicleNumber = isset($validated['vehicle_number']) ? strtoupper(preg_replace('/\s+/', '', $validated['vehicle_number'])) : null;
            // validations

            // Map transportation mode to API values
            // $transportationModeMap = [
            //     'Road' => '1',
            //     'Rail' => '2',
            //     'Air' => '3',
            //     'Ship' => '4',
            // ];
            // $transportationMode = $transportationModeMap[$validated['transportation_mode']] ?? '1';

            // Get JWT token
            $token = $this->getEInvoiceToken();
            if (! $token) {
                return redirect()->back()->with('error', 'Failed to authenticate with e-invoice API.');
            }

            // Use the invoice warehouse GSTIN so the e-way bill request stays in the same account context as the e-invoice.
            $warehouse = $warehouse = Warehouse::where('id', 3)->first();
            $dispatchWarehouse = $invoice->warehouse;

            $sellerGstin = $warehouse?->gst_number ?: env('DEFAULT_COMPANY_GSTIN', '27AAGCI3319H1ZM');

            // For test GSTIN 05AAAPG7885R002, state is Uttarakhand
            // $stateOfConsignor = $validated['state_of_consignor'];
            // dd($stateOfConsignor);

            // The API spec expects dd/mm/yyyy for transporter_document_date.
            // $vehicleUpdateDate = date('Y-m-d', strtotime(str_replace('/', '-', $validated['vehicle_number_update_date'])));
            // $transporterDocDate = $validated['transporter_document_date'];

            // Customer Details
            $customer = $invoice->customer;
            $warehousePincode = $this->normalizePincode($dispatchWarehouse->pincode);
            $customerPincode = $this->normalizePincode($customer->shipping_zip ?? $customer->billing_zip);
            $isSamePincodeMove = $warehousePincode && $customerPincode && $warehousePincode === $customerPincode;
            $sellerStateCode = $this->normalizeStateCode($dispatchWarehouse ? $this->getStateCode($dispatchWarehouse->state->name) : '27'); // Default state code
            // $buyerStateCode = $this->normalizeStateCode($this->getStateCode($customer->billing_state ?? $customer->shipping_state));

            $requestData = [
                'user_gstin' => $sellerGstin,
                'irn' => $einvoice->irn,
                'transporter_id' => $validated['transporter_id'] ?? null, // Test transporter ID - keep as is for now
                'transporter_name' => $validated['transporter_name'] ?? null, // Keep as is
                // 'transportation_mode' => '1', // Road transport mode for IRN-based e-way bill generation.
                // 'vehicle_number' => null,
                // 'vehicle_type' => null,
                // 'transporter_document_number' => $validated['transporter_document_number'] ?? null,
                // 'transporter_document_date' => $transporterDocDate ?? null,
                // 'place_of_consignor' => $validated['place_of_consignor'] ?? null,
                // 'state_of_consignor' => $stateOfConsignor ?? null,
                'data_source' => 'erp',
                'dispatch_details' => [
                    'company_name' => $this->sanitizeEInvoiceText($dispatchWarehouse ? $dispatchWarehouse->name : 'Default Company', 60),
                    'address1' => $this->sanitizeEInvoiceAddress($dispatchWarehouse ? $dispatchWarehouse->address_line_1 : 'Default Address', 100),
                    'location' => $this->sanitizeEInvoiceText($dispatchWarehouse ? ($dispatchWarehouse->cities->name ?? 'Default City') : 'Default City', 50),
                    'pincode' => $dispatchWarehouse->pincode,
                    // 'pincode' => 201301,
                    'state_code' => $sellerStateCode,
                ],
            ];

            if (! empty($vehicleNumber)) {
                $requestData['vehicle_number'] = $vehicleNumber;
                // API requires transport mode when vehicle number is provided.
                // For vehicle-based movement, treat this as Road transport.
                $requestData['transportation_mode'] = '1';
                $requestData['vehicle_type'] = 'R';
            }

            if ($isSamePincodeMove) {
                $requestData['distance'] = '54';
            } elseif (isset($validated['distance']) && $validated['distance'] > 0) {
                $requestData['distance'] = $validated['distance'];
            }

            // Make API call with JSON body
            $response = Http::withHeaders($this->getEInvoiceAuthHeaders($token))
                ->asJson()
                ->post($this->getEInvoiceApiBaseUrl().'/gen-ewb-by-irn/', $requestData);

            $data = $response->json();

            Log::debug('E-Way Bill API Response', [
                'url' => $this->getEInvoiceApiBaseUrl().'/gen-ewb-by-irn/',
                'status' => $response->status(),
                'body' => $response->body(),
                'request' => $requestData,
            ]);

            $apiErrorMessage = (string) data_get($data, 'results.errorMessage', '');

            if ($response->successful() && str_contains($apiErrorMessage, '4029:')) {
                $requestData['distance'] = '54';

                $response = Http::withHeaders($this->getEInvoiceAuthHeaders($token))
                    ->asJson()
                    ->post($this->getEInvoiceApiBaseUrl().'/gen-ewb-by-irn/', $requestData);

                $data = $response->json();

                Log::debug('E-Way Bill API Response After Distance Retry', [
                    'url' => $this->getEInvoiceApiBaseUrl().'/gen-ewb-by-irn/',
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'request' => $requestData,
                ]);
            }

            if ($response->successful() && isset($data['results'])) {
                $results = $data['results'];
                // dd($results);
                Log::error('E-Way Bill API Response: '.json_encode($results));

                if (isset($results['status']) && $results['status'] === 'Success' && isset($results['message'])) {
                    $message = $results['message'];

                    DB::beginTransaction();
                    // Update invoice with e-waybill details

                    $ewaybill = Ewaybill::create([
                        'invoice_id' => $invoice->id,
                        'einvoice_id' => $einvoice->id,
                        'ewb_no' => $message['EwbNo'] ?? null,
                        'ewb_dt' => isset($message['EwbDt']) ? date('Y-m-d H:i:s', strtotime($message['EwbDt'])) : null,
                        'ewb_valid_till' => isset($message['EwbValidTill']) ? date('Y-m-d H:i:s', strtotime($message['EwbValidTill'])) : null,
                        'ewaybill_pdf' => $message['EwaybillPdf'] ?? null,
                        'ewaybill_status' => 'ACT',
                    ]);

                    if (! $ewaybill) {
                        DB::rollBack();

                        return redirect()->back()->with('error', 'Failed to generate e-way bill.');
                    }

                    $transportDetail = EwayTransportDetail::create([
                        'ewaybill_id' => $ewaybill->id,
                        'transportation_mode' => '',
                        'vehicle_number' => $vehicleNumber ?? '',
                        'transporter_name' => $validated['transporter_name'] ?? '',
                        'transporter_document_number' => '',
                        'transporter_document_date' => '',
                        'place_of_consignor' => '',
                        'state_of_consignor' => '',
                    ]);

                    if (! $transportDetail) {
                        DB::rollBack();

                        return redirect()->back()->with('error', 'Failed to generate e-way bill.');
                    }

                    DB::commit();

                    $ewbNo = $message['EwbNo'] ?? 'N/A';
                    activity()->performedOn($invoice)->causedBy(Auth::user())->log('E-Way Bill generated: '.$ewbNo);

                    return redirect()->back()->with('success', 'E-Way Bill generated successfully. EWB No: '.$ewbNo);
                } else {
                    $errorMessage = $results['errorMessage'] ?? $results['InfoDtls'] ?? 'Unknown error occurred';
                    Log::error('E-Way Bill API Error Response: '.json_encode($data));
                    // Show detailed error for debugging
                    $debugInfo = isset($results['errorMessage']) ? $results['errorMessage'] : (isset($results['InfoDtls']) ? $results['InfoDtls'] : json_encode($results));

                    if (str_contains($debugInfo, '4026:') && preg_match('/EwbNo\s*-\s*\(?([0-9]+)\)?/i', $debugInfo, $matches)) {
                        $ewbNo = $matches[1];
                        $ewaybillDetails = [];

                        $ewaybillDataResponse = Http::withHeaders($this->getEInvoiceAuthHeaders($token))
                            ->get($this->getEInvoiceApiBaseUrl().'/getEwayBillData/', [
                                'action' => 'GetEwayBill',
                                'gstin' => $sellerGstin,
                                'eway_bill_number' => $ewbNo,
                            ]);

                        $ewaybillData = $ewaybillDataResponse->json();

                        Log::debug('E-Way Bill Duplicate Recovery API Response', [
                            'url' => $this->getEInvoiceApiBaseUrl().'/getEwayBillData/',
                            'status' => $ewaybillDataResponse->status(),
                            'body' => $ewaybillDataResponse->body(),
                            'request' => [
                                'action' => 'GetEwayBill',
                                'gstin' => $sellerGstin,
                                'eway_bill_number' => $ewbNo,
                            ],
                        ]);

                        if ($ewaybillDataResponse->successful() && data_get($ewaybillData, 'results.status') === 'Success') {
                            $ewaybillDetails = (array) data_get($ewaybillData, 'results.message', []);
                        }

                        $ewaybill = Ewaybill::updateOrCreate(
                            [
                                'invoice_id' => $invoice->id,
                                'einvoice_id' => $einvoice->id,
                                'ewb_no' => $ewbNo,
                            ],
                            [
                                'ewb_dt' => isset($ewaybillDetails['eway_bill_date']) ? date('Y-m-d H:i:s', strtotime($ewaybillDetails['eway_bill_date'])) : null,
                                'ewb_valid_till' => isset($ewaybillDetails['eway_bill_valid_date']) ? date('Y-m-d H:i:s', strtotime($ewaybillDetails['eway_bill_valid_date'])) : null,
                                'ewaybill_pdf' => $ewaybillDetails['EwaybillPdf'] ?? null,
                                'ewaybill_status' => $ewaybillDetails['eway_bill_status'] ?? 'ACT',
                            ]
                        );

                        EwayTransportDetail::firstOrCreate(
                            ['ewaybill_id' => $ewaybill->id],
                            [
                                'transportation_mode' => '',
                                'vehicle_number' => $vehicleNumber ?? '',
                                'transporter_name' => $validated['transporter_name'] ?? '',
                                'transporter_document_number' => '',
                                'transporter_document_date' => '',
                                'place_of_consignor' => '',
                                'state_of_consignor' => '',
                            ]
                        );

                        return redirect()->back()->with('success', 'E-Way Bill already exists on GST portal. Local record updated. EWB No: '.$ewbNo);
                    }

                    return redirect()->back()->with('error', 'Failed to generate e-way bill: '.$debugInfo);
                }
            } else {
                Log::error('E-Way Bill API Invalid Response: '.json_encode($data));

                return redirect()->back()->with('error', 'Invalid response from e-way bill API');
            }
        } catch (\Exception $e) {
            Log::error('E-Way Bill Generation Error: '.$e->getMessage());

            return redirect()->back()->with('error', 'An error occurred while generating e-way bill: '.$e->getMessage());
        }
    }

    public function cancelEWayBill($id)
    {
        Log::info('E-Way Bill cancel request started', [
            'ewaybill_id' => $id,
            'user_id' => Auth::id(),
        ]);

        $validator = Validator::make(['id' => $id], [
            'id' => 'required|exists:ewaybills,id',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->with('error', $validator->errors()->first());
        }

        DB::beginTransaction();
        $invoiceId = null;
        try {
            $ewaybill = Ewaybill::with('invoice.customer', 'invoice.warehouse')->findOrFail($id);
            $invoiceId = $ewaybill->invoice_id;

            Log::info('E-Way Bill cancel record loaded', [
                'ewaybill_id' => $ewaybill->id,
                'invoice_id' => $ewaybill->invoice_id,
                'ewb_no' => $ewaybill->ewb_no,
                'ewb_dt' => optional($ewaybill->ewb_dt)->toDateTimeString(),
                'ewb_valid_till' => optional($ewaybill->ewb_valid_till)->toDateTimeString(),
                'status' => $ewaybill->ewaybill_status,
            ]);

            $sellerGstin = '27AAGCI3319H1ZM'; // Test GSTIN for e-waybill consignor

            // Check if e-waybill exists
            if (! $ewaybill->ewb_no) {
                return redirect()->back()->with('error', 'No E-Way Bill found for this invoice.');
            }

            $cancelBefore = $ewaybill->ewb_dt
                ? $ewaybill->ewb_dt->copy()->addDay()
                : ($ewaybill->created_at ? $ewaybill->created_at->copy()->addDay() : null);

            // Check if already cancelled or outside the cancellation window
            if ($cancelBefore && now()->greaterThanOrEqualTo($cancelBefore)) {
                return redirect()->back()->with('error', 'E-Way Bill can no longer be cancelled.');
            }

            // Get JWT token
            Log::info('E-Way Bill cancel token request starting', [
                'token_url' => $this->getEInvoiceApiBaseUrl().'/token-auth',
                'username_present' => filled(config('services.einvoice.username')),
                'password_present' => filled(config('services.einvoice.password')),
            ]);

            $tokenUrl = $this->getEInvoiceApiBaseUrl().'/token-auth';
            $username = trim((string) 'support@technofra.com');
            $password = trim((string) 'Support@0987#!');

            if ($username === '' || $password === '') {
                Log::error('E-Way Bill Cancel Token Configuration Missing', [
                    'url' => $tokenUrl,
                    'username_present' => $username !== '',
                    'password_present' => $password !== '',
                ]);

                return redirect()->back()->with('error', 'Failed to authenticate with e-invoice API.');
            }

            $tokenResponse = Http::asForm()->timeout(30)->post($tokenUrl, [
                'username' => $username,
                'password' => $password,
            ]);

            $tokenData = $tokenResponse->json();

            Log::debug('E-Way Bill Cancel Token API Response', [
                'url' => $tokenUrl,
                'status' => $tokenResponse->status(),
                'body' => $tokenResponse->body(),
                'data' => $tokenData,
            ]);

            $token = data_get($tokenData, 'token');
            if (! $token) {
                Log::error('E-Way Bill Cancel Token API Error', [
                    'url' => $tokenUrl,
                    'status' => $tokenResponse->status(),
                    'body' => $tokenResponse->body(),
                    'username_present' => $username !== '',
                    'password_present' => $password !== '',
                ]);

                return redirect()->back()->with('error', 'Failed to authenticate with e-invoice API.');
            }

            Log::info('E-Way Bill cancel token received', [
                'ewaybill_id' => $ewaybill->id,
                'token_length' => strlen($token),
            ]);

            // Prepare API request data
            $requestData = [
                'userGstin' => $sellerGstin, // Using test GSTIN
                'eway_bill_number' => $ewaybill->ewb_no,
                'reason_of_cancel' => 'Others',
                'cancel_remark' => 'Cancelled by user',
                'data_source' => 'erp',
            ];

            Log::info('E-Way Bill cancel API request payload prepared', [
                'ewaybill_id' => $ewaybill->id,
                'request' => $requestData,
            ]);

            // Make API call with JSON body
            $response = Http::withHeaders($this->getEInvoiceAuthHeaders($token))
                ->asJson()
                ->post($this->getEInvoiceApiBaseUrl().'/ewayBillCancel/', $requestData);

            $data = $response->json();

            Log::debug('E-Way Bill Cancel API Response', [
                'url' => $this->getEInvoiceApiBaseUrl().'/ewayBillCancel/',
                'status' => $response->status(),
                'body' => $response->body(),
                'request' => $requestData,
            ]);

            Log::info('E-Way Bill cancel API response received', [
                'ewaybill_id' => $ewaybill->id,
                'http_status' => $response->status(),
                'response_successful' => $response->successful(),
                'results_status' => data_get($data, 'results.status'),
                'results_code' => data_get($data, 'results.code'),
                'results_message' => data_get($data, 'results.message'),
                'top_level_success' => data_get($data, 'success'),
            ]);

            // Check for different response structures
            if (isset($data['success']) && $data['success'] === false) {
                // Handle error response with 'success' field
                $errorMessage = $data['message'] ?? 'Invalid response from e-way bill API';
                Log::error('E-Way Bill Cancel API Invalid Response: '.json_encode($data));
                DB::rollBack();

                return redirect()->back()
                    ->with('error', 'Failed to cancel e-way bill: '.$errorMessage);
            }

            $results = (array) data_get($data, 'results', []);
            $apiStatus = strtolower(trim((string) data_get($results, 'status', data_get($data, 'status', ''))));
            $apiMessage = data_get($results, 'message')
                ?? data_get($data, 'message')
                ?? data_get($results, 'InfoDtls')
                ?? data_get($data, 'InfoDtls');

            $isSuccess = $response->successful() && (
                $apiStatus === 'success'
                || $apiStatus === 'successful'
                || $apiStatus === 'ok'
                || data_get($data, 'success') === true
                || data_get($results, 'success') === true
            );

            if ($isSuccess) {
                // Update only the e-way bill row; the invoices table no longer has e-way bill fields.
                $ewaybillUpdated = $ewaybill->update([
                    'ewb_valid_till' => null,
                    'ewaybill_status' => 'CAN',
                    'ewaybill_cancel_reason' => 'Others',
                    'ewaybill_cancel_remarks' => 'Cancelled by user',
                ]);

                Log::info('E-Way Bill cancel local update result', [
                    'ewaybill_id' => $ewaybill->id,
                    'ewaybill_updated' => $ewaybillUpdated,
                ]);

                DB::commit();
                activity()->performedOn($ewaybill)->causedBy(Auth::user())->log('E-Way Bill cancelled: '.$ewaybill->ewb_no);

                return redirect()->back()
                    ->with('success', $apiMessage ?: 'E-Way Bill cancelled successfully.');
            }

            if ($response->successful()) {
                Log::error('E-Way Bill Cancel API Unexpected Success Response: '.json_encode($data));
                DB::rollBack();

                return redirect()->back()
                    ->with('error', 'E-Way bill API returned an unexpected success response. Please check the logs.');
            }

            Log::error('E-Way Bill Cancel API Invalid Response: '.json_encode($data));
            DB::rollBack();

            return redirect()->back()
                ->with('error', 'Invalid response from e-way bill API');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('E-Way Bill Cancellation Error: '.$e->getMessage());

            return redirect()->back()
                ->with('error', 'An error occurred while cancelling e-way bill: '.$e->getMessage());
        }
    }

    public function checkAndUpdateEWayBill($id)
    {
        $validator = Validator::make(['id' => $id], [
            'id' => 'required|exists:invoices,id',
        ]);

        if ($validator->fails()) {
            return redirect()->back()->with('error', $validator->errors()->first());
        }

        DB::beginTransaction();
        try {
            $invoice = Invoice::findOrFail($id);

            // Check if e-waybill exists
            if (! $invoice->ewb_no) {
                return redirect()->back()->with('error', 'No E-Way Bill found for this invoice.');
            }

            // Get JWT token
            $token = $this->getEInvoiceToken();
            if (! $token) {
                return redirect()->back()->with('error', 'Failed to authenticate with e-invoice API.');
            }

            // Prepare API request data
            $requestData = [
                'user_gstin' => $invoice->warehouse->gst_number,
                'ewb_no' => $invoice->ewb_no,
            ];

            // Make API call to get ewaybill details with JSON body
            $response = Http::withHeaders($this->getEInvoiceAuthHeaders($token))
                ->asJson()
                ->post($this->getEInvoiceApiBaseUrl().'/getEwayBillData/', $requestData);

            $data = $response->json();

            Log::debug('E-Way Bill Check API Response', [
                'url' => $this->getEInvoiceApiBaseUrl().'/getEwayBillData/',
                'status' => $response->status(),
                'body' => $response->body(),
                'request' => $requestData,
            ]);

            // Check for different response structures
            if (isset($data['success']) && $data['success'] === false) {
                // Handle error response with 'success' field
                $errorMessage = $data['message'] ?? 'Invalid response from e-way bill API';
                Log::error('E-Way Bill Check API Invalid Response: '.json_encode($data));
                DB::rollBack();

                return redirect()->back()->with('error', 'Failed to check e-way bill status: '.$errorMessage);
            }

            if ($response->successful() && isset($data['results'])) {
                $results = $data['results'];

                if (isset($results['status']) && $results['status'] === 'Success' && isset($results['message'])) {
                    $message = $results['message'];

                    // Update invoice with latest ewaybill details
                    $invoice->update([
                        'ewb_valid_till' => isset($message['EwbValidTill']) ? date('Y-m-d H:i:s', strtotime($message['EwbValidTill'])) : $invoice->ewb_valid_till,
                        'ewaybill_pdf' => $message['EwaybillPdf'] ?? $invoice->ewaybill_pdf,
                        // Update other fields if available
                    ]);

                    DB::commit();
                    activity()->performedOn($invoice)->causedBy(Auth::user())->log('E-Way Bill status updated: '.$invoice->ewb_no);

                    return redirect()->back()->with('success', 'E-Way Bill status updated successfully.');
                } else {
                    $errorMessage = $results['errorMessage'] ?? $results['InfoDtls'] ?? 'Unknown error occurred';
                    Log::error('E-Way Bill Check API Error Response: '.json_encode($data));
                    DB::rollBack();

                    return redirect()->back()->with('error', 'Failed to check e-way bill status: '.$errorMessage);
                }
            } else {
                Log::error('E-Way Bill Check API Invalid Response: '.json_encode($data));
                DB::rollBack();

                return redirect()->back()->with('error', 'Invalid response from e-way bill API');
            }
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('E-Way Bill Check/Update Error: '.$e->getMessage());

            return redirect()->back()->with('error', 'An error occurred while checking e-way bill status: '.$e->getMessage());
        }
    }

    private function generateQRCode($data)
    {
        try {
            $qrCode = new QrCode($data);
            $writer = new PngWriter;
            $result = $writer->write($qrCode);

            // Return as base64 encoded data URL
            return 'data:image/png;base64,'.base64_encode($result->getString());
        } catch (\Exception $e) {
            Log::error('QR Code Generation Error: '.$e->getMessage());

            return null;
        }
    }

    private function getStateCode($stateName)
    {
        $state = State::where('name', $stateName)->first();

        return $state ? $state->code : null;
    }

    private function normalizeStateCode($stateCode)
    {
        if ($stateCode === null || $stateCode === '') {
            return null;
        }

        return str_pad((string) $stateCode, 2, '0', STR_PAD_LEFT);
    }

    private function sanitizeEInvoiceText($value, $maxLength = null)
    {
        $text = preg_replace('/\\s+/', ' ', trim((string) $value));

        if ($maxLength !== null) {
            $text = mb_substr($text, 0, $maxLength);
        }

        return $text;
    }

    private function sanitizeEInvoiceAddress($value, $maxLength = 100)
    {
        $text = $this->sanitizeEInvoiceText($value, $maxLength);

        return $text === '' ? 'NA' : $text;
    }

    private function normalizePincode($value)
    {
        $digits = preg_replace('/\D+/', '', (string) $value);

        return $digits !== '' ? $digits : null;
    }

    private function resolveTransportationDistance($source, $destination, $token)
    {
        $sourcePincode = $this->normalizePincode($source);
        $destinationPincode = $this->normalizePincode($destination);

        if ($sourcePincode && $destinationPincode && $sourcePincode === $destinationPincode) {
            return 1;
        }

        $distance = $this->getDistance($sourcePincode, $destinationPincode, $token);

        if ($distance !== null && $distance > 0) {
            return $distance;
        }

        Log::warning('Falling back to default e-way bill distance.', [
            'source_pincode' => $sourcePincode,
            'destination_pincode' => $destinationPincode,
            'distance' => $distance,
        ]);

        return 0;
    }

    private function getDistance($source, $destination, $token)
    {
        try {
            $response = Http::withHeaders($this->getEInvoiceAuthHeaders($token))
                ->get($this->getEInvoiceApiBaseUrl().'/distance/?fromPincode='.$source.'&toPincode='.$destination);

            $data = $response->json();

            return (int) round((float) data_get($data, 'results.distance', 0));
        } catch (\Exception $e) {
            Log::error('E-Invoice API Call Error: '.$e->getMessage());

            return null;
        }
    }

    private function getEInvoiceToken()
    {
        try {
            $tokenUrl = $this->getEInvoiceApiBaseUrl().'/token-auth';
            $username = trim((string) config('services.einvoice.username', ''));
            $password = trim((string) config('services.einvoice.password', ''));

            if ($username === '' || $password === '') {
                Log::error('E-Invoice Token Configuration Missing', [
                    'url' => $tokenUrl,
                    'username_present' => $username !== '',
                    'password_present' => $password !== '',
                ]);

                return null;
            }

            $response = Http::asForm()->timeout(30)->post($tokenUrl, [
                'username' => $username,
                'password' => $password,
            ]);

            $data = $response->json();

            Log::debug('E-Invoice Token API Response', [
                'url' => $tokenUrl,
                'status' => $response->status(),
                'body' => $response->body(),
                'data' => $data,
            ]);

            if (! $response->successful() || empty($data['token'])) {
                Log::error('E-Invoice Token API Error', [
                    'url' => $tokenUrl,
                    'status' => $response->status(),
                    'body' => $response->body(),
                    'username_present' => $username !== '',
                    'password_present' => $password !== '',
                ]);
            }

            return $data['token'] ?? null;
        } catch (\Exception $e) {
            Log::error('E-Invoice Token Error: '.$e->getMessage());

            return null;
        }
    }

    private function getEInvoiceApiBaseUrl()
    {
        return rtrim((string) config('services.einvoice.url', 'https://prod-api.mastersindia.co/api/v1/'), '/');
    }

    private function getEInvoiceAuthHeaders($token)
    {
        return [
            'Authorization' => 'JWT '.$token,
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];
    }

    public function einvoicesList()
    {
        $eInvoice = EInvoice::with(['invoice' => fn ($q) => $q->withCancelled(), 'invoice.salesOrder', 'invoice.customer'])
            ->get()
            ->sortByDesc(function ($eInvoice) {
                return $this->invoiceNumberSortValue($eInvoice->invoice?->invoice_number);
            })
            ->values();

        return view('einvoice.index', compact('eInvoice'));
    }

    public function eWayBillList()
    {
        $eWayBill = Ewaybill::with(['invoice' => fn ($q) => $q->withCancelled(), 'invoice.salesOrder', 'invoice.customer'])
            ->get()
            ->sortByDesc(function ($eWayBill) {
                return $this->invoiceNumberSortValue($eWayBill->invoice?->invoice_number);
            })
            ->values();

        return view('ewaybill.index', compact('eWayBill'));
    }

    private function invoiceNumberSortValue(?string $invoiceNumber): int
    {
        if (preg_match('/(\d+)$/', trim((string) $invoiceNumber), $matches)) {
            return (int) $matches[1];
        }

        return -1;
    }
}
