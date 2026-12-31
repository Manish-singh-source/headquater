<?php

namespace App\Http\Controllers;

use App\Models\{Customer, Invoice, PurchaseOrder, PurchaseReturn, PurchaseReturnItem, SalesReturn, SalesReturnItem, Product, Vendor, VendorPIProduct, Warehouse, WarehouseStock, WarehouseStockLog};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\SimpleExcel\SimpleExcelReader;
use Spatie\SimpleExcel\SimpleExcelWriter;

/**
 * MOM-4 Purchase / Sales return workflows.
 *
 * Stock rules (see MOM-4):
 *  - Purchase return: stock is reduced ONLY at dispatch. Submitting a return checks warehouse stock
 *    and reserves it, so the same stock cannot be returned twice.
 *  - Sales return: Submit means the goods have been received; Save QC also completes the return.
 *    Stock changes ONLY at QC, where each received quantity is split into
 *    sellable (added to available stock) and unsellable (separate bucket, never sold).
 *  - Reference numbers (challan, courier, LR, settlement) are optional and can be added later.
 */
class ReturnWorkflowController extends Controller
{
    private const SETTLEMENTS = ['Credit Note', 'Replacement', 'Refund', 'No Settlement'];
    private const OPEN_STATUSES_EXCLUDED = ['draft', 'cancelled']; // draft / cancelled returns do not consume the returnable balance
    private const EDITABLE = ['draft', 'requested', 'approved']; // no separate approval step: a submitted return is approved straight away

    /* ------------------------------------------------------------------ listing / pages */

    public function index()
    {
        return view('returns.index', [
            'purchaseReturns' => PurchaseReturn::with(['vendor', 'warehouse', 'items', 'purchaseOrder'])->latest()->get(),
            'salesReturns' => SalesReturn::with(['customer', 'warehouse', 'items', 'invoice'])->latest()->get(),
            'activeTab' => request('tab', 'purchase') === 'sales' ? 'sales' : 'purchase',
        ]);
    }

    public function purchaseIndex()
    {
        return view('returns.index', [
            'purchaseReturns' => PurchaseReturn::with(['vendor', 'warehouse', 'items', 'purchaseOrder'])->latest()->get(),
            'salesReturns' => collect(),
            'activeTab' => 'purchase',
            'onlyModule' => 'purchase',
        ]);
    }

    public function salesIndex()
    {
        return view('returns.index', [
            'purchaseReturns' => collect(),
            'salesReturns' => SalesReturn::with(['customer', 'warehouse', 'items', 'invoice'])->latest()->get(),
            'activeTab' => 'sales',
            'onlyModule' => 'sales',
        ]);
    }

    public function create()
    {
        return redirect()->route('purchase.returns.create');
    }

    public function purchaseCreate()
    {
        return $this->createForModule('purchase');
    }

    public function salesCreate()
    {
        return $this->createForModule('sales');
    }

    public function purchaseEdit(int $id)
    {
        $return = PurchaseReturn::with('items')->findOrFail($id);
        return $this->createForModule('purchase', $this->editable($return));
    }

    public function salesEdit(int $id)
    {
        $return = SalesReturn::with('items')->findOrFail($id);
        return $this->createForModule('sales', $this->editable($return));
    }

    private function editable($return)
    {
        abort_unless($this->canEdit($return), 403, 'Only returns that have not moved any stock can be edited.');
        return $return;
    }

    /** A sales return stays editable until QC, because nothing has touched stock yet. */
    private function canEdit($return): bool
    {
        return in_array($return->status, self::EDITABLE, true) || ($return instanceof SalesReturn && $return->status === 'received');
    }

    private function createForModule(string $module, $editReturn = null)
    {
        return view('returns.create', [
            'editReturn' => $editReturn,
            'purchaseOrders' => $module === 'purchase' ? $this->receivedPurchaseOrders()->with('vendor')->latest()->get() : collect(),
            'vendorInvoices' => $module === 'purchase' ? $this->vendorInvoiceOptions() : collect(),
            'invoices' => $module === 'sales' ? Invoice::with('customer')->whereNotNull('customer_id')->latest()->get() : collect(),
            'vendors' => $module === 'purchase' ? Vendor::orderBy('client_name')->get() : collect(),
            'customers' => $module === 'sales' ? Customer::orderBy('client_name')->get() : collect(),
            'warehouses' => Warehouse::orderBy('name')->get(),
            'fixedModule' => $module,
        ]);
    }

    /** Distinct vendor invoices (per PO) that have received goods: [key => "poId|invoiceNo", text]. */
    private function vendorInvoiceOptions()
    {
        $rows = VendorPIProduct::query()->where('quantity_received', '>', 0)->whereNotNull('vendor_invoice_no')->where('vendor_invoice_no', '!=', '')
            ->select('purchase_order_id', 'vendor_invoice_no')->groupBy('purchase_order_id', 'vendor_invoice_no')->orderByDesc('purchase_order_id')->get();
        $pos = PurchaseOrder::with('vendor')->whereIn('id', $rows->pluck('purchase_order_id')->unique())->get()->keyBy('id');
        return $rows->filter(fn ($r) => $pos->has($r->purchase_order_id))->map(fn ($r) => [
            'key' => $r->purchase_order_id.'|'.$r->vendor_invoice_no,
            'text' => $r->vendor_invoice_no.' — '.($pos[$r->purchase_order_id]->vendor?->client_name ?? 'Vendor').' ('.($pos[$r->purchase_order_id]->order_number ?? ('PO #'.$r->purchase_order_id)).')',
        ])->values();
    }

    /** Only POs whose vendor PI has been received (quantity_received > 0) can be returned. */
    private function receivedPurchaseOrders()
    {
        return PurchaseOrder::whereIn('id', VendorPIProduct::where('quantity_received', '>', 0)->select('purchase_order_id'));
    }

    public function purchaseTemplate()
    {
        return $this->template('purchase-return-manual-template.xlsx', 'ABC-001');
    }

    public function salesTemplate()
    {
        return $this->template('sales-return-manual-template.xlsx', 'ABC-001');
    }

    private function template(string $name, string $sku)
    {
        $path = storage_path('app/'.uniqid('tpl_').'-'.$name);
        SimpleExcelWriter::create($path)->addRows([
            ['SKU' => $sku, 'Return Quantity' => 1, 'Condition' => 'Damaged', 'Line Reason' => 'Damaged in transit', 'Rate' => '', 'GST %' => ''],
        ])->close();
        return response()->download($path, $name)->deleteFileAfterSend(true);
    }

    /* ------------------------------------------------------------------ AJAX helpers */

    public function purchaseLines(PurchaseOrder $purchaseOrder)
    {
        $balance = $this->purchaseBalance($purchaseOrder, request()->integer('exclude') ?: null);
        $warehouseId = request()->integer('warehouse_id') ?: $this->poWarehouseId($purchaseOrder);
        return response()->json([
            'vendor_id' => $purchaseOrder->vendor_id,
            'warehouse_id' => $warehouseId,
            'lines' => $this->withStock($balance, $warehouseId, request()->integer('exclude') ?: null),
        ]);
    }

    /** Lines of one vendor invoice (a PO can carry several vendor invoices). */
    public function vendorInvoiceLines(Request $request)
    {
        $po = $this->receivedPurchaseOrders()->findOrFail((int) $request->query('po'));
        $invoiceNo = trim((string) $request->query('invoice_no'));
        abort_if($invoiceNo === '', 422, 'Vendor invoice number is required.');
        $balance = $this->purchaseBalance($po, $request->integer('exclude') ?: null, $invoiceNo);
        $warehouseId = $request->integer('warehouse_id') ?: $this->poWarehouseId($po);
        return response()->json([
            'vendor_id' => $po->vendor_id,
            'vendor' => $po->vendor?->client_name,
            'po' => $po->order_number ?? ('PO #'.$po->id),
            'invoice_no' => $invoiceNo,
            'warehouse_id' => $warehouseId,
            'lines' => $this->withStock($balance, $warehouseId, $request->integer('exclude') ?: null),
        ]);
    }

    private function poWarehouseId(PurchaseOrder $po): ?int
    {
        return is_numeric($po->received_warehouse_id) ? (int) $po->received_warehouse_id : (is_numeric($po->warehouse_id) ? (int) $po->warehouse_id : null);
    }

    /** Adds the free warehouse stock to each line; the return being edited does not block itself. */
    private function withStock(array $balance, ?int $warehouseId, ?int $excludeReturnId): array
    {
        return array_values(array_map(function ($line) use ($warehouseId, $excludeReturnId) {
            $line['available'] = null;
            if ($warehouseId) {
                [, $current, $reserved] = $this->stockInfo($warehouseId, $line['sku']);
                $own = $excludeReturnId ? (float) PurchaseReturnItem::where('purchase_return_id', $excludeReturnId)->where('sku', $line['sku'])->where('reserved_warehouse_id', $warehouseId)->sum('reserved_quantity') : 0;
                $line['available'] = max(0, $current - max(0, $reserved - $own));
            }
            return $line;
        }, $balance));
    }

    public function salesLines(Invoice $invoice)
    {
        $invoice->loadMissing('customer', 'salesOrder', 'warehouse');
        return response()->json([
            'customer_id' => $invoice->customer_id,
            'customer' => $invoice->customer?->client_name,
            'sales_order_id' => $invoice->sales_order_id,
            'sales_order' => $invoice->salesOrder ? ($invoice->salesOrder->order_number ?? ('SO #'.$invoice->sales_order_id)) : null,
            'warehouse_id' => $invoice->warehouse_id,
            'warehouse' => $invoice->warehouse?->name,
            'lines' => array_values($this->salesBalance($invoice, request()->integer('exclude') ?: null)),
        ]);
    }

    public function validateRows(Request $request)
    {
        $data = $request->validate([
            'module' => ['required', Rule::in(['purchase', 'sales'])],
            'warehouse_id' => 'nullable|integer',
            'party_id' => 'nullable|integer',
            'stock_bucket' => ['nullable', Rule::in(['sellable', 'unsellable'])],
            'exclude' => 'nullable|integer',
            'items' => 'nullable|array',
            'items.*.sku' => 'nullable|string|max:255',
            'items.*.quantity' => 'nullable|numeric',
        ]);
        return response()->json(['rows' => $this->checkManualRows($data['module'], (int) ($data['warehouse_id'] ?? 0), $data['items'] ?? [], (int) ($data['exclude'] ?? 0) ?: null, (int) ($data['party_id'] ?? 0), $data['stock_bucket'] ?? 'sellable')]);
    }

    public function parseExcel(Request $request)
    {
        $request->validate(['excel_file' => 'required|file|mimes:xlsx,csv,xls,txt|max:10240']);
        $file = $request->file('excel_file');
        $rows = SimpleExcelReader::create($file->getPathname(), strtolower($file->getClientOriginalExtension()) === 'csv' ? 'csv' : 'xlsx')->getRows();
        $items = [];
        foreach ($rows as $row) {
            $row = array_change_key_case(array_map(fn ($v) => is_string($v) ? trim($v) : $v, $row), CASE_LOWER);
            $sku = trim((string) ($row['sku'] ?? $row['sku code'] ?? ''));
            $qty = $row['return quantity'] ?? $row['quantity'] ?? $row['qty'] ?? '';
            if ($sku === '' && ($qty === '' || $qty === null)) continue;
            $items[] = ['sku' => $sku, 'quantity' => $qty, 'condition' => $row['condition'] ?? 'Good', 'reason' => $row['line reason'] ?? $row['reason'] ?? '', 'rate' => $row['rate'] ?? '', 'gst_percent' => $row['gst %'] ?? $row['gst'] ?? $row['gst percent'] ?? ''];
        }
        if (!$items) {
            return response()->json(['message' => 'The uploaded file has no data rows. Columns: SKU, Return Quantity, Condition, Line Reason, Rate, GST %.'], 422);
        }
        return response()->json(['items' => $items]);
    }

    /* ------------------------------------------------------------------ balances */

    /**
     * Received (not just ordered) quantity per SKU on a PO, minus quantity in open/completed returns.
     * With $invoiceNo the balance is limited to what that vendor invoice delivered (and never exceeds the PO-level balance).
     */
    private function purchaseBalance(PurchaseOrder $po, ?int $excludeReturnId = null, ?string $invoiceNo = null): array
    {
        $piRows = VendorPIProduct::where('purchase_order_id', $po->id)->get();
        $norm = fn ($v) => strtolower(trim((string) $v));
        $invRows = $invoiceNo === null ? $piRows : $piRows->filter(fn ($r) => $norm($r->vendor_invoice_no) === $norm($invoiceNo))->values();
        $codesOf = fn ($lines) => collect($lines)->flatMap(fn ($l) => [$l->sku, $l->vendor_code])->map($norm)->filter()->unique()->all();
        $matches = fn ($r, $codes) => in_array($norm($r->vendor_sku_code), $codes, true) || in_array($norm($r->item_code), $codes, true) || in_array($norm($r->portal_code), $codes, true);
        // a SKU may sit on several PO lines: match PI rows against every code of every line with that SKU, each PI row counted once
        $receivedFor = fn ($lines, $rows) => (float) $rows->filter(fn ($r) => $matches($r, $codesOf($lines)))->sum('quantity_received');
        // vendor rate per SKU: the purchase rate actually billed on the vendor PI rows
        $rateFor = function ($lines) use ($invRows, $matches, $codesOf) {
            $codes = $codesOf($lines);
            $row = $invRows->first(fn ($r) => is_numeric($r->purchase_rate) && $matches($r, $codes));
            return [$row ? (float) $row->purchase_rate : null, $row && is_numeric($row->gst) ? (float) $row->gst : null];
        };

        $returnedBase = fn () => PurchaseReturnItem::query()
            ->join('purchase_returns', 'purchase_returns.id', '=', 'purchase_return_items.purchase_return_id')
            ->where('purchase_returns.purchase_order_id', $po->id)
            ->whereNotIn('purchase_returns.status', self::OPEN_STATUSES_EXCLUDED)
            ->when($excludeReturnId, fn ($q) => $q->where('purchase_returns.id', '!=', $excludeReturnId));
        $sumBySku = fn ($q) => $q->selectRaw('LOWER(purchase_return_items.sku) as sku, SUM(purchase_return_items.quantity) as qty')->groupBy(DB::raw('LOWER(purchase_return_items.sku)'))->pluck('qty', 'sku');
        $returned = $sumBySku($returnedBase());
        $returnedInv = $invoiceNo === null ? $returned : $sumBySku($returnedBase()->whereRaw('LOWER(TRIM(purchase_returns.vendor_invoice_reference)) = ?', [$norm($invoiceNo)]));

        $map = [];
        $po->loadMissing('purchaseOrderProducts.product');
        foreach ($po->purchaseOrderProducts as $line) {
            $key = strtolower(trim((string) $line->sku));
            if (isset($map[$key])) continue;
            $lines = $po->purchaseOrderProducts->where('sku', $line->sku);
            // Only goods actually received on the vendor PI (matched by our SKU or the vendor's code) can be returned.
            $received = $receivedFor($lines, $invRows);
            if ($invoiceNo !== null && $received <= 0) continue; // not on this vendor invoice
            $doneInv = (float) ($returnedInv[$key] ?? 0);
            $max = max(0, $received - $doneInv);
            if ($invoiceNo !== null) $max = min($max, max(0, $receivedFor($lines, $piRows) - (float) ($returned[$key] ?? 0))); // PO-level cap
            [$rate, $gst] = $rateFor($lines);
            $fb = $this->productRate('purchase', $line->product);
            $map[$key] = ['sku' => $line->sku, 'name' => $line->product?->brand_title ?? $line->product?->product_name, 'received' => $received, 'returned' => $doneInv, 'max' => $max, 'line_id' => $line->id, 'rate' => $rate ?? $fb[0], 'gst' => $gst ?? $fb[1]];
        }
        return $map;
    }

    /** Invoiced quantity per SKU minus quantity already in open/completed returns. */
    private function salesBalance(Invoice $invoice, ?int $excludeReturnId = null): array
    {
        $returned = SalesReturnItem::query()
            ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
            ->where('sales_returns.invoice_id', $invoice->id)
            ->whereNotIn('sales_returns.status', self::OPEN_STATUSES_EXCLUDED)
            ->when($excludeReturnId, fn ($q) => $q->where('sales_returns.id', '!=', $excludeReturnId))
            ->selectRaw('LOWER(sales_return_items.sku) as sku, SUM(CASE WHEN sales_returns.received_at IS NOT NULL THEN sales_return_items.received_quantity ELSE sales_return_items.requested_quantity END) as qty')
            ->groupBy(DB::raw('LOWER(sales_return_items.sku)'))->pluck('qty', 'sku');

        $map = [];
        foreach ($invoice->details()->with('product')->get() as $line) {
            if (!$line->product?->sku) continue; // service / non-product lines are not returnable
            $key = strtolower(trim($line->product->sku));
            if (!isset($map[$key])) {
                $map[$key] = ['sku' => $line->product->sku, 'name' => $line->product->brand_title ?? $line->product->product_name, 'received' => 0.0, 'returned' => (float) ($returned[$key] ?? 0), 'max' => 0.0, 'line_id' => $line->id, 'rate' => null, 'gst' => (float) $line->tax, '_net' => 0.0];
            }
            $map[$key]['received'] += (float) $line->quantity;
            $map[$key]['_net'] += max((float) $line->amount - (float) $line->discount, 0); // net of discount, before tax
        }
        foreach ($map as &$row) {
            $row['max'] = max(0, $row['received'] - $row['returned']);
            $row['rate'] = $row['received'] > 0 ? round($row['_net'] / $row['received'], 2) : 0;
            unset($row['_net']);
        }
        return $map;
    }

    /** [rate, gst%] from the product master (fallback when no document rate exists). */
    private function productRate(string $module, ?Product $product): array
    {
        if (!$product) return [null, null];
        $rate = $module === 'purchase' ? $product->vendor_purchase_rate : ($product->basic_rate ?: $product->mrp);
        return [is_numeric($rate) && (float) $rate > 0 ? (float) $rate : null, is_numeric($product->gst) ? (float) $product->gst : null];
    }

    /** Suggested [rate, gst%] for a Direct Manual line: the party's latest billed rate first, then the product master. */
    private function suggestRate(string $module, ?Product $product, int $partyId): array
    {
        if (!$product) return [null, null];
        if ($module === 'purchase' && $partyId) {
            $row = VendorPIProduct::query()
                ->join('purchase_orders', 'purchase_orders.id', '=', 'vendor_p_i_products.purchase_order_id')
                ->where('purchase_orders.vendor_id', $partyId)
                ->where(fn ($q) => $q->where('vendor_p_i_products.item_code', $product->sku)->orWhere('vendor_p_i_products.vendor_sku_code', $product->sku)->orWhere('vendor_p_i_products.portal_code', $product->sku))
                ->whereNotNull('vendor_p_i_products.purchase_rate')->where('vendor_p_i_products.purchase_rate', '>', 0)
                ->orderByDesc('vendor_p_i_products.id')->first(['vendor_p_i_products.purchase_rate', 'vendor_p_i_products.gst']);
            if ($row) return [(float) $row->purchase_rate, is_numeric($row->gst) ? (float) $row->gst : $this->productRate($module, $product)[1]];
        }
        if ($module === 'sales' && $partyId) {
            $row = \App\Models\InvoiceDetails::query()
                ->join('invoices', 'invoices.id', '=', 'invoice_details.invoice_id')
                ->where('invoices.status', '!=', 'cancelled')
                ->where('invoices.customer_id', $partyId)->where('invoice_details.product_id', $product->id)->where('invoice_details.quantity', '>', 0)
                ->orderByDesc('invoice_details.id')->first(['invoice_details.quantity', 'invoice_details.amount', 'invoice_details.discount', 'invoice_details.tax']);
            if ($row) return [round(max((float) $row->amount - (float) $row->discount, 0) / (float) $row->quantity, 2), (float) $row->tax];
        }
        return $this->productRate($module, $product);
    }

    /** Rate, GST and line values for one item; a rate typed by the user wins over the suggested/document rate. */
    private function priceItem(array $item, ?float $fallbackRate, ?float $fallbackGst): array
    {
        $has = fn ($k) => isset($item[$k]) && $item[$k] !== '' && $item[$k] !== null;
        $rate = $has('rate') ? (float) $item['rate'] : (float) ($fallbackRate ?? 0);
        $gst = $has('gst_percent') ? (float) $item['gst_percent'] : (float) ($fallbackGst ?? 0);
        $amount = round($item['quantity'] * $rate, 2);
        $tax = round($amount * $gst / 100, 2);
        return ['rate' => $rate, 'gst_percent' => $gst, 'line_amount' => $amount, 'tax_amount' => $tax, 'total_amount' => $amount + $tax];
    }

    /** Available-to-return stock for a manual purchase return in a warehouse (physical available minus reserved). */
    private function stockInfo(int $warehouseId, string $sku, bool $lock = false): array
    {
        $q = WarehouseStock::where('warehouse_id', $warehouseId)->where('sku', $sku);
        $stock = $lock ? $q->lockForUpdate()->first() : $q->first();
        $current = (float) ($stock->available_quantity ?? 0);
        $reserved = (float) ($stock->reserved_quantity ?? 0);
        return [$stock, $current, $reserved, max(0, $current - $reserved)];
    }

    /** Row-by-row validation of a Direct Manual return (also used for the live preview). */
    private function checkManualRows(string $module, int $warehouseId, array $items, ?int $excludeReturnId = null, int $partyId = 0, string $bucket = 'sellable'): array
    {
        $seen = [];
        $rows = [];
        foreach (array_values($items) as $i => $item) {
            $skuRaw = trim((string) ($item['sku'] ?? ''));
            $qty = (float) ($item['quantity'] ?? 0);
            $errors = [];
            $product = $skuRaw === '' ? null : Product::where('sku', $skuRaw)->first();
            $current = $reserved = $available = null;

            if ($skuRaw === '') $errors[] = 'SKU is required';
            elseif (!$product) $errors[] = 'SKU not found in product catalogue';
            if ($skuRaw !== '' && isset($seen[strtolower($skuRaw)])) $errors[] = 'Duplicate SKU';
            $seen[strtolower($skuRaw)] = true;
            if ($qty <= 0) $errors[] = 'Quantity must be greater than zero';

            if ($module === 'purchase' && $product) {
                if (!$warehouseId) {
                    $errors[] = 'Select a warehouse first';
                } elseif ($bucket === 'unsellable') {
                    [$stock] = $this->stockInfo($warehouseId, $product->sku);
                    $current = (float) ($stock->unsellable_quantity ?? 0);
                    $reserved = PurchaseReturn::unsellableHeld($warehouseId, $product->sku, $excludeReturnId);
                    $available = max(0, $current - $reserved);
                    if ($current <= 0) $errors[] = 'No unsellable stock for this SKU in the selected warehouse';
                    elseif ($qty > $available) $errors[] = "Quantity exceeds free unsellable stock ({$available})";
                } else {
                    [$stock, $current, $reservedAll, $available] = $this->stockInfo($warehouseId, $product->sku);
                    // reserved quantity of the return being edited/requested must not block itself
                    $own = $excludeReturnId ? (float) PurchaseReturnItem::where('purchase_return_id', $excludeReturnId)->where('sku', $product->sku)->where('reserved_warehouse_id', $warehouseId)->sum('reserved_quantity') : 0;
                    $reserved = max(0, $reservedAll - $own);
                    $available = max(0, $current - $reserved);
                    if (!$stock || $current <= 0) $errors[] = 'SKU is not available in the selected warehouse';
                    elseif ($qty > $available) $errors[] = "Quantity exceeds available-to-return stock ({$available})";
                }
            }
            [$sugRate, $sugGst] = $this->suggestRate($module, $product, $partyId);
            $rows[] = ['rate' => $sugRate, 'gst' => $sugGst, 'index' => $i, 'sku' => $product->sku ?? $skuRaw, 'name' => $product ? ($product->brand_title ?? $product->product_name) : null, 'quantity' => $qty, 'condition' => $item['condition'] ?? null, 'reason' => $item['reason'] ?? null, 'current' => $current, 'reserved' => $reserved, 'available' => $available, 'errors' => $errors, 'status' => $errors ? 'error' : 'ok'];
        }
        return $rows;
    }

    private function fail(string|array $messages, string $key = 'items'): never
    {
        throw ValidationException::withMessages([$key => (array) $messages]);
    }

    /* ------------------------------------------------------------------ store */

    private function rules(): array
    {
        return [
            'module' => ['required', Rule::in(['purchase', 'sales'])],
            'source_type' => ['required', Rule::in(['purchase_order', 'vendor_invoice', 'manual', 'invoice'])],
            'vendor_invoice_key' => 'nullable|string|max:400',
            'reference_id' => 'nullable|integer',
            'vendor_id' => 'nullable|integer|exists:vendors,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'return_date' => 'required|date',
            'external_reference' => 'nullable|string|max:255',
            'main_reason' => 'required|string|max:255',
            'settlement_type' => ['nullable', Rule::in(self::SETTLEMENTS)],
            'stock_bucket' => ['nullable', Rule::in(['sellable', 'unsellable'])],
            'items' => 'required|array|min:1',
            'items.*.sku' => 'required|string|max:255',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.condition' => 'nullable|string|max:50',
            'items.*.reason' => 'nullable|string|max:255',
            'items.*.rate' => 'nullable|numeric|min:0|max:99999999',
            'items.*.gst_percent' => 'nullable|numeric|min:0|max:100',
            'submit' => 'required|in:draft,approval',
        ];
    }

    private const MESSAGES = ['items.required' => 'Add at least one SKU.', 'items.*.sku.required' => 'Every row needs a SKU.', 'items.*.quantity.required' => 'Every row needs a return quantity.'];

    /** Edit a draft or requested return. Any stock reservation is released first and re-taken if sent for approval again. */
    public function update(Request $request, string $module, int $id)
    {
        abort_unless(in_array($module, ['purchase', 'sales'], true), 404);
        $request->merge(['module' => $module]);
        $data = $request->validate($this->rules(), self::MESSAGES);
        $data['settlement_type'] = $data['settlement_type'] ?: 'No Settlement';

        try {
            $return = DB::transaction(function () use ($data, $module, $id) {
                $model = ($module === 'purchase' ? PurchaseReturn::class : SalesReturn::class)::with('items')->lockForUpdate()->findOrFail($id);
                if (!$this->canEdit($model)) $this->fail("A {$model->status} return can no longer be edited.", 'status');
                // the source document cannot be changed on edit
                $data['source_type'] = $model->source_type;
                $data['reference_id'] = $module === 'purchase' ? $model->purchase_order_id : $model->invoice_id;
                if ($module === 'purchase') {
                    $this->releaseReservation($model);
                    return $this->storePurchase($data, $model);
                }
                return $this->storeSales($data, $model);
            });
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        return redirect()->route($module === 'purchase' ? 'purchase.returns.index' : 'sales.returns.index')
            ->with('success', ucfirst($module).' return '.$return->return_number.' updated and saved as '.ucfirst($return->status).'.');
    }

    /** Give back the stock reserved by a manual purchase return. */
    private function releaseReservation(PurchaseReturn $return): void
    {
        foreach ($return->items as $item) {
            if ((float) $item->reserved_quantity <= 0 || !$item->reserved_warehouse_id) continue;
            $stock = WarehouseStock::where('warehouse_id', $item->reserved_warehouse_id)->where('sku', $item->sku)->lockForUpdate()->first();
            if ($stock) {
                $stock->reserved_quantity = max(0, (float) ($stock->reserved_quantity ?? 0) - (float) $item->reserved_quantity);
                $stock->save();
            }
            $item->update(['reserved_quantity' => 0, 'reserved_warehouse_id' => null]);
        }
    }

    public function store(Request $request)
    {
        $data = $request->validate($this->rules(), self::MESSAGES);

        $valid = $data['module'] === 'purchase' ? ['purchase_order', 'vendor_invoice', 'manual'] : ['invoice', 'manual'];
        if (!in_array($data['source_type'], $valid, true)) $this->fail('Invalid flow for this return type.', 'source_type');
        $data['settlement_type'] = $data['settlement_type'] ?: 'No Settlement';

        try {
            $return = DB::transaction(fn () => $data['module'] === 'purchase' ? $this->storePurchase($data) : $this->storeSales($data));
        } catch (ValidationException $e) {
            return back()->withInput()->withErrors($e->errors());
        }

        $route = $data['module'] === 'purchase' ? 'purchase.returns.index' : 'sales.returns.index';
        return redirect()->route($route)->with('success', ($data['module'] === 'purchase' ? 'Purchase' : 'Sales').' return '.$return->return_number.' saved as '.ucfirst($return->status).'.');
    }

    private function normalizeItems(array $items): array
    {
        return array_map(fn ($i) => ['sku' => trim($i['sku']), 'quantity' => (float) $i['quantity'], 'condition' => $i['condition'] ?? null, 'reason' => $i['reason'] ?? null, 'rate' => $i['rate'] ?? null, 'gst_percent' => $i['gst_percent'] ?? null], array_values($items));
    }

    private function storePurchase(array $data, ?PurchaseReturn $existing = null): PurchaseReturn
    {
        $items = $this->normalizeItems($data['items']);
        $manual = $data['source_type'] === 'manual';
        $bucket = $data['stock_bucket'] ?? 'sellable';
        $po = null;
        $invoiceNo = null;
        if ($data['source_type'] === 'vendor_invoice') {
            [$poId, $invoiceNo] = array_pad(explode('|', (string) ($data['vendor_invoice_key'] ?? ''), 2), 2, '');
            if ($poId === '' || trim($invoiceNo) === '') $this->fail('Select a vendor invoice.', 'vendor_invoice_key');
            $po = $this->receivedPurchaseOrders()->lockForUpdate()->find((int) $poId) ?? $this->fail('Vendor invoice not found or not received yet.', 'vendor_invoice_key');
            $invoiceNo = trim($invoiceNo);
            $data['vendor_id'] = $po->vendor_id;
            $data['external_reference'] = $invoiceNo; // the vendor invoice number is the return reference
        } elseif (!$manual) {
            if (empty($data['reference_id'])) $this->fail('Purchase Order is required.', 'reference_id');
            $po = $this->receivedPurchaseOrders()->lockForUpdate()->findOrFail($data['reference_id']);
            $data['vendor_id'] = $po->vendor_id;
        } elseif (empty($data['vendor_id'])) {
            $this->fail('Vendor is required for a Direct Manual return.', 'vendor_id');
        }

        $this->assertNoDuplicates($items);
        $lineIds = [];
        $balance = [];
        if ($po) {
            $balance = $this->purchaseBalance($po, $existing?->id, $invoiceNo);
            $lineIds = $this->assertWithinBalance($balance, $items, $invoiceNo ? "received on vendor invoice {$invoiceNo}" : 'received on the PO');
        } else {
            $errors = $this->rowErrors($this->checkManualRows('purchase', (int) $data['warehouse_id'], $items, $existing?->id, (int) $data['vendor_id'], $bucket));
            if ($errors) $this->fail($errors);
        }

        $request = $data['submit'] === 'approval';
        $attrs = [
            'source_type' => $data['source_type'], 'purchase_order_id' => $po?->id, 'vendor_id' => $data['vendor_id'],
            'warehouse_id' => $data['warehouse_id'], 'stock_bucket' => $bucket, 'return_date' => $data['return_date'], 'vendor_invoice_reference' => $data['external_reference'] ?? null,
            'main_reason' => $data['main_reason'], 'settlement_type' => $data['settlement_type'], 'status' => $request ? 'approved' : 'draft',
            'requested_at' => $request ? now() : null, 'approved_by' => $request ? auth()->id() : null, 'approved_at' => $request ? now() : null,
        ];
        if ($existing) {
            $return = $existing;
            $return->items()->delete();
            $return->update($attrs);
        } else {
            $return = PurchaseReturn::create($attrs + ['return_number' => 'TMP'.uniqid(), 'created_by' => auth()->id()]);
            $return->update(['return_number' => ($manual ? 'PRM-' : 'PR-').now()->format('Ym').'-'.str_pad((string) $return->id, 5, '0', STR_PAD_LEFT)]);
        }

        $sub = $taxSum = 0;
        foreach ($items as $item) {
            $product = Product::where('sku', $item['sku'])->first();
            $b = $balance[strtolower($item['sku'])] ?? null;
            [$fr, $fg] = $b ? [$b['rate'], $b['gst']] : $this->suggestRate('purchase', $product, (int) $data['vendor_id']);
            $price = $this->priceItem($item, $fr, $fg);
            $sub += $price['line_amount']; $taxSum += $price['tax_amount'];
            $return->items()->create([
                'sku' => $product->sku ?? $item['sku'], 'product_name' => $product ? ($product->brand_title ?? $product->product_name) : null,
                'quantity' => $item['quantity'], 'condition' => $item['condition'], 'reason' => $item['reason'],
                'purchase_order_product_id' => $lineIds[strtolower($item['sku'])] ?? null,
            ] + $price);
        }
        $return->update(['subtotal' => $sub, 'tax_total' => $taxSum, 'total_amount' => $sub + $taxSum]);
        if ($request && $return->isUnsellable()) $this->assertUnsellableStock($return->load('items'));
        elseif ($request) $this->reservePurchaseStock($return->load('items'));
        return $return;
    }

    private function storeSales(array $data, ?SalesReturn $existing = null): SalesReturn
    {
        $items = $this->normalizeItems($data['items']);
        $manual = $data['source_type'] === 'manual';
        $invoice = null;
        if (!$manual) {
            if (empty($data['reference_id'])) $this->fail('Sales invoice is required.', 'reference_id');
            $invoice = Invoice::lockForUpdate()->findOrFail($data['reference_id']);
            $data['customer_id'] = $invoice->customer_id;
            if ($invoice->warehouse_id) $data['warehouse_id'] = $invoice->warehouse_id;
        } elseif (empty($data['customer_id'])) {
            $this->fail('Customer is required for a Direct Manual return.', 'customer_id');
        }

        $this->assertNoDuplicates($items);
        $lineIds = [];
        $balance = [];
        if ($invoice) {
            $balance = $this->salesBalance($invoice, $existing?->id);
            $lineIds = $this->assertWithinBalance($balance, $items, 'invoiced');
        } else {
            $errors = $this->rowErrors($this->checkManualRows('sales', (int) $data['warehouse_id'], $items, null, (int) $data['customer_id']));
            if ($errors) $this->fail($errors);
        }

        $request = $data['submit'] === 'approval';
        $attrs = [
            'source_type' => $data['source_type'], 'invoice_id' => $invoice?->id, 'sales_order_id' => $invoice?->sales_order_id,
            'customer_id' => $data['customer_id'], 'warehouse_id' => $data['warehouse_id'], 'return_date' => $data['return_date'],
            'external_reference' => $data['external_reference'] ?? null, 'main_reason' => $data['main_reason'], 'settlement_type' => $data['settlement_type'],
            'status' => $request ? 'approved' : 'draft', 'requested_at' => $request ? now() : null,
            'approved_by' => $request ? auth()->id() : null, 'approved_at' => $request ? now() : null,
            'received_at' => null, 'received_date' => null,
        ];
        if ($existing) {
            $return = $existing;
            $return->items()->delete();
            $return->update($attrs);
        } else {
            $return = SalesReturn::create($attrs + ['return_number' => 'TMP'.uniqid(), 'created_by' => auth()->id()]);
            $return->update(['return_number' => ($manual ? 'SRM-' : 'SR-').now()->format('Ym').'-'.str_pad((string) $return->id, 5, '0', STR_PAD_LEFT)]);
        }

        $sub = $taxSum = 0;
        foreach ($items as $item) {
            $product = Product::where('sku', $item['sku'])->first();
            $b = $balance[strtolower($item['sku'])] ?? null;
            [$fr, $fg] = $b ? [$b['rate'], $b['gst']] : $this->suggestRate('sales', $product, (int) $data['customer_id']);
            $price = $this->priceItem($item, $fr, $fg);
            $sub += $price['line_amount']; $taxSum += $price['tax_amount'];
            $return->items()->create([
                'sku' => $product->sku ?? $item['sku'], 'product_name' => $product ? ($product->brand_title ?? $product->product_name) : null,
                'requested_quantity' => $item['quantity'], 'condition' => $item['condition'], 'reason' => $item['reason'],
                'invoice_detail_id' => $lineIds[strtolower($item['sku'])] ?? null,
            ] + $price);
        }
        $return->update(['subtotal' => $sub, 'tax_total' => $taxSum, 'total_amount' => $sub + $taxSum]);
        if ($request) $this->markSalesReceived($return);
        return $return;
    }

    private function assertNoDuplicates(array $items): void
    {
        $skus = array_map(fn ($i) => strtolower($i['sku']), $items);
        if (count($skus) !== count(array_unique($skus))) $this->fail('Duplicate SKU rows are not allowed.');
    }

    /** @return array<string,int> sku(lowercase) => source line id */
    private function assertWithinBalance(array $balance, array $items, string $label): array
    {
        $errors = [];
        $ids = [];
        foreach ($items as $item) {
            $key = strtolower($item['sku']);
            $line = $balance[$key] ?? null;
            if (!$line) { $errors[] = "{$item['sku']} is not part of the selected document."; continue; }
            if ($item['quantity'] > $line['max']) $errors[] = "{$item['sku']}: return quantity {$item['quantity']} exceeds the remaining returnable quantity {$line['max']} ({$line['received']} {$label}, {$line['returned']} already in other returns).";
            $ids[$key] = $line['line_id'];
        }
        if ($errors) $this->fail($errors);
        return $ids;
    }

    private function rowErrors(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) foreach ($row['errors'] as $e) $out[] = "Row ".($row['index'] + 1)." ({$row['sku']}): {$e}";
        return $out;
    }

    /* ------------------------------------------------------------------ workflow */

    public function status(Request $request, string $module, int $id)
    {
        abort_unless(in_array($module, ['purchase', 'sales'], true), 404);
        $request->validate(['status' => 'required|string']);

        try {
            DB::transaction(function () use ($request, $module, $id) {
                $model = ($module === 'purchase' ? PurchaseReturn::class : SalesReturn::class)::with('items')->lockForUpdate()->findOrFail($id);
                $to = $request->input('status');
                $manual = $model->source_type === 'manual';
                $flow = $module === 'purchase'
                    ? ['draft' => 'approved', 'requested' => 'approved', 'approved' => 'dispatched', 'dispatched' => 'vendor_confirmed', 'vendor_confirmed' => 'completed']
                    : ['draft' => 'approved', 'requested' => 'approved', 'received' => 'qc_completed'];
                if ($to === 'cancelled') {
                    // only before stock moves. Reserved stock is given back.
                    if (!in_array($model->status, $module === 'sales' ? ['requested', 'approved', 'received'] : ['requested', 'approved'], true)) $this->fail("A {$model->status} return cannot be cancelled.", 'status');
                    $reason = trim((string) $request->input('cancel_reason'));
                    if ($reason === '') $this->fail('Enter a cancellation reason.', 'status');
                    if ($module === 'purchase') $this->releaseReservation($model);
                    $model->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => $reason]);
                    return;
                }
                if (($flow[$model->status] ?? null) !== $to) $this->fail("Cannot move a {$model->status} return to {$to}.", 'status');

                $stamp = [];
                if ($to === 'approved') {
                    // submit and approve in one step; legacy 'requested' rows were already validated / reserved
                    if ($model->status === 'draft') $this->revalidateOnRequest($module, $model);
                    $stamp = ['requested_at' => $model->requested_at ?? now(), 'approved_by' => auth()->id(), 'approved_at' => now()];
                    if ($module === 'sales') {
                        $this->markSalesReceived($model);
                        $to = 'received';
                    }
                } elseif ($module === 'purchase' && $to === 'dispatched') {
                    $this->dispatchPurchase($model, $request);
                    if ($manual) $to = 'completed'; // Direct Manual: dispatch completes the return
                } elseif ($module === 'purchase' && $to === 'vendor_confirmed') {
                    $stamp = ['vendor_confirmed_at' => now(), 'vendor_confirmation_reference' => $request->input('vendor_confirmation_reference', $model->vendor_confirmation_reference)];
                } elseif ($module === 'sales' && $to === 'qc_completed') {
                    $this->completeSalesQc($model, $request);
                    $stamp = ['qc_completed_at' => now()];
                    $to = 'completed';
                } elseif ($to === 'completed') {
                    $ref = trim((string) $request->input('settlement_reference'));
                    $stamp = ['settlement_reference' => $ref !== '' ? $ref : $model->settlement_reference, 'completed_at' => now()];
                }
                if ($to === 'completed' && !isset($stamp['completed_at'])) $stamp['completed_at'] = now();
                $model->update(array_merge($stamp, ['status' => $to]));
            });
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors());
        }
        return back()->with('success', 'Return status updated.');
    }

    private function revalidateOnRequest(string $module, $model): void
    {
        $items = $model->items->map(fn ($i) => ['sku' => $i->sku, 'quantity' => (float) ($module === 'purchase' ? $i->quantity : $i->requested_quantity)])->all();
        if ($module === 'purchase') {
            if ($model->source_type === 'manual') {
                $errors = $this->rowErrors($this->checkManualRows('purchase', (int) $model->warehouse_id, $items, $model->id, 0, $model->stock_bucket));
                if ($errors) $this->fail($errors);
            } else {
                $this->assertWithinBalance($this->purchaseBalance($model->purchaseOrder, $model->id, $model->source_type === 'vendor_invoice' ? $model->vendor_invoice_reference : null), $items, 'received on the PO / vendor invoice');
            }
            if ($model->isUnsellable()) $this->assertUnsellableStock($model);
            else $this->reservePurchaseStock($model);
        } elseif ($model->invoice_id) {
            $this->assertWithinBalance($this->salesBalance($model->invoice, $model->id), $items, 'invoiced');
        }
    }

    /** A return from unsellable stock needs that much free unsellable stock. */
    private function assertUnsellableStock(PurchaseReturn $return): void
    {
        foreach ($return->items as $item) {
            [$stock] = $this->stockInfo((int) $return->warehouse_id, $item->sku, true);
            $free = max(0, (float) ($stock->unsellable_quantity ?? 0) - PurchaseReturn::unsellableHeld((int) $return->warehouse_id, $item->sku, $return->id));
            if ((float) $item->quantity > $free) $this->fail("Insufficient unsellable stock for {$item->sku}. Free: {$free}.");
        }
    }

    /** Reserve (not reduce) warehouse stock for a submitted purchase return; fails if the stock is not there. */
    private function reservePurchaseStock(PurchaseReturn $return): void
    {
        foreach ($return->items as $item) {
            [$stock, , $reserved] = $this->stockInfo((int) $return->warehouse_id, $item->sku, true);
            $available = $stock ? max(0, (float) $stock->available_quantity - (float) ($stock->reserved_quantity ?? 0)) : 0;
            if (!$stock || (float) $item->quantity > $available) $this->fail("Insufficient stock for {$item->sku} in the selected warehouse. Available to return: {$available}, required: ".(float) $item->quantity.'.');
            $stock->reserved_quantity = (float) ($stock->reserved_quantity ?? 0) + (float) $item->quantity;
            $stock->save();
            $item->update(['reserved_warehouse_id' => $return->warehouse_id, 'reserved_quantity' => $item->quantity]);
        }
    }

    private function dispatchPurchase(PurchaseReturn $return, Request $request): void
    {
        $request->validate(['challan_reference' => 'nullable|string|max:255', 'courier_reference' => 'nullable|string|max:255', 'dispatch_date' => 'nullable|date']);
        $challan = $request->input('challan_reference', $return->challan_reference);
        $remark = $return->return_number.($challan ? ' / challan '.$challan : '');
        foreach ($return->items as $item) {
            $stock = WarehouseStock::where('warehouse_id', $return->warehouse_id)->where('sku', $item->sku)->lockForUpdate()->first();
            $qty = (float) $item->quantity;
            if ($return->isUnsellable()) {
                if (!$stock || (float) $stock->unsellable_quantity < $qty) $this->fail("Insufficient unsellable stock for {$item->sku} at dispatch (unsellable ".(float) ($stock->unsellable_quantity ?? 0).', required '.$qty.').', 'status');
                $stock->unsellable_quantity = (float) $stock->unsellable_quantity - $qty;
                $stock->save();
                $item->update(['dispatched_at' => now()]);
                $this->logStock($return->warehouse_id, $item->sku, -$qty, 'purchase_return_dispatch_unsellable', 'purchase_return', $return->id, 'Unsellable stock returned to vendor', $remark);
                continue;
            }
            if (!$stock || (float) $stock->available_quantity < $qty) $this->fail("Insufficient stock for {$item->sku} at dispatch (available ".(float) ($stock->available_quantity ?? 0).', required '.$qty.').', 'status');
            $stock->available_quantity = (float) $stock->available_quantity - $qty;
            $stock->original_quantity = max(0, (float) $stock->original_quantity - $qty);
            $stock->reserved_quantity = max(0, (float) ($stock->reserved_quantity ?? 0) - (float) $item->reserved_quantity);
            $stock->save();
            $item->update(['dispatched_at' => now(), 'reserved_quantity' => 0]);
            $this->logStock($return->warehouse_id, $item->sku, -$qty, 'purchase_return_dispatch', 'purchase_return', $return->id, 'Purchase return dispatched', $remark);
        }
        $return->update([
            'challan_reference' => $challan, 'courier_reference' => $request->input('courier_reference', $return->courier_reference),
            'dispatch_date' => $request->input('dispatch_date') ?: ($return->dispatch_date ?: now()->toDateString()), 'dispatched_at' => now(), 'dispatched_by' => auth()->id(),
        ]);
    }

    /** Submitting a sales return means the goods are in: received = returned quantity. No stock change. */
    private function markSalesReceived(SalesReturn $return): void
    {
        foreach ($return->items()->get() as $item) {
            $item->update(['received_quantity' => $item->requested_quantity]);
        }
        $return->update(['status' => 'received', 'received_at' => now(), 'received_date' => now()->toDateString()]);
    }

    /** QC: every received unit is either sellable or unsellable. */
    private function completeSalesQc(SalesReturn $return, Request $request): void
    {
        foreach ($return->items as $item) {
            $received = (float) $item->received_quantity;
            if ($received <= 0) { $item->update(['qc_completed_at' => now()]); continue; }
            $sellable = $request->input("sellable.{$item->id}");
            $unsellable = $request->input("unsellable.{$item->id}");
            if (!is_numeric($sellable) || !is_numeric($unsellable) || (float) $sellable < 0 || (float) $unsellable < 0 || abs((float) $sellable + (float) $unsellable - $received) > 0.001) {
                $this->fail("{$item->sku}: sellable + unsellable must equal the received quantity {$received}.", 'status');
            }
            $sellable = (float) $sellable;
            $unsellable = (float) $unsellable;

            $stock = WarehouseStock::where('warehouse_id', $return->warehouse_id)->where('sku', $item->sku)->lockForUpdate()->first()
                ?? WarehouseStock::create(['warehouse_id' => $return->warehouse_id, 'sku' => $item->sku, 'original_quantity' => 0, 'available_quantity' => 0, 'block_quantity' => 0, 'reserved_quantity' => 0]);
            $stock->available_quantity = (float) $stock->available_quantity + $sellable;
            $stock->original_quantity = (float) $stock->original_quantity + $sellable;
            $stock->unsellable_quantity = (float) $stock->unsellable_quantity + $unsellable;
            $stock->save();
            if ($sellable > 0) $this->logStock($return->warehouse_id, $item->sku, $sellable, 'sales_return_restock', 'sales_return', $return->id, 'Sales return: sellable after QC', $return->return_number, $return->customer_id);
            if ($unsellable > 0) $this->logStock($return->warehouse_id, $item->sku, $unsellable, 'sales_return_unsellable', 'sales_return', $return->id, 'Sales return: unsellable after QC', $return->return_number, $return->customer_id);

            $item->update([
                'sellable_quantity' => $sellable, 'unsellable_quantity' => $unsellable,
                'qc_result' => $unsellable <= 0 ? 'sellable' : ($sellable <= 0 ? 'unsellable' : 'mixed'), 'qc_completed_at' => now(),
            ]);
        }
    }

    private function logStock($warehouseId, string $sku, float $qty, string $type, string $refType, int $refId, string $reason, ?string $remark = null, $customerId = null): void
    {
        WarehouseStockLog::create([
            'warehouse_id' => $warehouseId, 'customer_id' => $customerId, 'sku' => $sku, 'block_quantity' => 0,
            'quantity' => $qty, 'movement_type' => $type, 'reference_type' => $refType, 'reference_id' => $refId,
            'reason' => $reason, 'remark' => $remark,
        ]);
    }

    /* ------------------------------------------------------------------ reference details (any time after submit) */

    public function updateDetails(Request $request, string $module, int $id)
    {
        abort_unless(in_array($module, ['purchase', 'sales'], true), 404);
        $return = $module === 'purchase' ? PurchaseReturn::findOrFail($id) : SalesReturn::findOrFail($id);
        if (in_array($return->status, ['draft', 'cancelled'], true)) {
            return back()->withErrors(['status' => "Details cannot be added to a {$return->status} return."]);
        }
        $rules = ['courier_reference' => 'nullable|string|max:255', 'settlement_reference' => 'nullable|string|max:255'];
        $rules += $module === 'purchase'
            ? ['challan_reference' => 'nullable|string|max:255', 'vendor_confirmation_reference' => 'nullable|string|max:255']
            : ['lr_number' => 'nullable|string|max:255'];
        if ($module === 'purchase' && $return->dispatched_at) $rules['dispatch_date'] = 'required|date';
        if ($module === 'sales' && $return->received_at) $rules['received_date'] = 'required|date';

        $return->update($request->validate($rules));
        return back()->with('success', 'Details saved for '.$return->return_number.'.');
    }

    /* ------------------------------------------------------------------ challan / delete */

    public function purchaseChallan(int $id)
    {
        $return = PurchaseReturn::with(['items', 'vendor', 'warehouse', 'purchaseOrder'])->findOrFail($id);
        abort_if(in_array($return->status, ['draft', 'requested', 'cancelled'], true), 404, 'Challan is available only for a submitted return.');
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('returns.challan', ['return' => $return])->setPaper('a4');
        $name = 'Return-Challan-'.$return->return_number.'.pdf';
        return request()->boolean('download') ? $pdf->download($name) : $pdf->stream($name);
    }

    public function salesReceipt(int $id)
    {
        $return = SalesReturn::with(['items', 'customer', 'warehouse', 'invoice'])->findOrFail($id);
        abort_unless($return->received_at, 404, 'Receipt is available only after goods are received.');
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('returns.sales-receipt', ['return' => $return])->setPaper('a4');
        $name = 'Sales-Return-Receipt-'.$return->return_number.'.pdf';
        return request()->boolean('download') ? $pdf->download($name) : $pdf->stream($name);
    }

    public function destroy(string $module, int $id)
    {
        abort_unless(in_array($module, ['purchase', 'sales'], true), 404);
        $model = $module === 'purchase' ? PurchaseReturn::findOrFail($id) : SalesReturn::findOrFail($id);
        if ($model->status !== 'draft') {
            return back()->withErrors(['status' => 'Only draft returns can be deleted. Requested, approved, dispatched/received and completed returns are kept for stock and audit accuracy.']);
        }
        $model->delete();
        return back()->with('success', 'Draft return deleted.');
    }
}
