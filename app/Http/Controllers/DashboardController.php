<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderProduct;
use App\Models\VendorPIProduct;
use App\Models\WarehouseStock;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $periodStart = $this->parseDate($request->input('start_date'), Carbon::now()->startOfMonth())->startOfDay();
        $periodEnd = $this->parseDate($request->input('end_date'), Carbon::now()->endOfMonth())->endOfDay();

        if ($periodEnd->lt($periodStart)) {
            [$periodStart, $periodEnd] = [$periodEnd->copy()->startOfDay(), $periodStart->copy()->endOfDay()];
        }

        $startDate = $periodStart->format('Y-m-d');
        $endDate = $periodEnd->format('Y-m-d');
        $selectedBrands = $this->normalizeBrands($request->input('brands', []));

        // Get all unique brands for filter dropdown
        $allBrands = Product::whereNotNull('brand')
            ->where('brand', '!=', '')
            ->distinct()
            ->pluck('brand')
            ->sort()
            ->values();

        // 1. SALES SECTION
        $salesData = $this->getSalesData($periodStart, $periodEnd, $selectedBrands);

        // SALES ORDER DATA SECTION
        $salesOrderStatusCounts = $this->getSalesOrderStatusCounts($periodStart, $periodEnd);
        $salesOrderData = $this->getSalesOrderData($periodStart, $periodEnd);

        // 2. PURCHASE SECTION
        $purchaseData = $this->getPurchaseData($periodStart, $periodEnd, $selectedBrands);

        // dd($purchaseData);
        // INVOICE WORKFLOW SUMMARY SECTION
        $invoiceWorkflowData = $this->getInvoiceWorkflowData($periodStart, $periodEnd);

        // 3. ORDER STATUS SECTION
        $orderStatusData = $this->getOrderStatusData($periodStart, $periodEnd, $selectedBrands);

        // 4. DISPATCH SECTION
        $dispatchData = $this->getDispatchData($periodStart, $periodEnd, $selectedBrands);

        // dd($dispatchData);
        // 5. DELIVERY CONFIRMATION SECTION
        $deliveryData = $this->getDeliveryData($periodStart, $periodEnd, $selectedBrands);

        // 6. GRN SECTION
        $grnData = $this->getGRNData($periodStart, $periodEnd, $selectedBrands);

        // 7. PAYMENT SECTION
        $paymentData = $this->getPaymentData($periodStart, $periodEnd, $selectedBrands);

        // 8. WAREHOUSE SECTION
        $warehouseData = $this->getWarehouseData($selectedBrands);

        $user = auth()->user();


        // Sales Order Data
        // $totalSalesOrders = SalesOrder::count();
        
        // $totalSalesOrderProductsOrderedQuantity = SalesOrderProduct::sum('ordered_quantity');
        // $totalSalesOrderProductsDispatchedQuantity = SalesOrderProduct::sum('dispatched_quantity');
        // $totalSalesOrderProductsFinalDispatchedQuantity = SalesOrderProduct::sum('final_dispatched_quantity');
        
        // dd($totalSalesOrderProductsOrderedQuantity, $totalSalesOrderProductsDispatchedQuantity, $totalSalesOrderProductsFinalDispatchedQuantity);

        // dd($warehouseData);
        return view('index', compact(
            'user',
            'allBrands',
            'selectedBrands',
            'startDate',
            'endDate',
            'salesOrderStatusCounts',
            'salesOrderData',
            'salesData',
            'purchaseData',
            'invoiceWorkflowData',
            'orderStatusData',
            'dispatchData',
            'deliveryData',
            'grnData',
            'paymentData',
            'warehouseData'
        ));
    }

    private function parseDate($date, Carbon $fallback)
    {
        try {
            return $date ? Carbon::parse($date) : $fallback->copy();
        } catch (\Throwable $e) {
            return $fallback->copy();
        }
    }

    private function normalizeBrands($brands)
    {
        if (is_string($brands)) {
            $brands = [$brands];
        }

        if (! is_array($brands)) {
            return [];
        }

        return collect($brands)
            ->map(fn ($brand) => trim((string) $brand))
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    private function applySalesOrderBrandFilter($query, array $selectedBrands)
    {
        if (! empty($selectedBrands)) {
            $query->whereHas('orderedProducts.product', function ($productQuery) use ($selectedBrands) {
                $productQuery->whereIn('brand', $selectedBrands);
            });
        }

        return $query;
    }

    private function applyInvoiceBrandFilter($query, array $selectedBrands)
    {
        if (! empty($selectedBrands)) {
            $query->whereHas('details.product', function ($productQuery) use ($selectedBrands) {
                $productQuery->whereIn('brand', $selectedBrands);
            });
        }

        return $query;
    }

    private function applyPaymentBrandFilter($query, array $selectedBrands)
    {
        if (! empty($selectedBrands)) {
            $query->whereHas('invoice.details.product', function ($productQuery) use ($selectedBrands) {
                $productQuery->whereIn('brand', $selectedBrands);
            });
        }

        return $query;
    }

    private function monthlyPeriods(Carbon $startDate, Carbon $endDate)
    {
        $periods = [];
        $monthStart = $startDate->copy()->startOfMonth();

        while ($monthStart->lte($endDate)) {
            $periodStart = $monthStart->lt($startDate) ? $startDate->copy() : $monthStart->copy();
            $monthEnd = $monthStart->copy()->endOfMonth();
            $periodEnd = $monthEnd->gt($endDate) ? $endDate->copy() : $monthEnd;

            $periods[] = [
                'label' => $monthStart->format('M Y'),
                'start' => $periodStart,
                'end' => $periodEnd,
            ];

            $monthStart->addMonthNoOverflow()->startOfMonth();
        }

        return $periods;
    }

    private function getSalesData($startDate, $endDate, $selectedBrands)
    {
        $totalSalesQuery = Invoice::join('invoice_details', 'invoices.id', '=', 'invoice_details.invoice_id')
            ->join('products', 'invoice_details.product_id', '=', 'products.id')
            ->whereBetween('invoices.invoice_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->whereNotNull('products.brand')
            ->where('products.brand', '!=', '');

        $overallSalesQuery = Invoice::whereBetween('invoice_date', [
            $startDate->toDateString(),
            $endDate->toDateString(),
        ]);

        if (! empty($selectedBrands)) {
            $totalSalesQuery->whereIn('products.brand', $selectedBrands);
        }

        $totalSalesByBrand = $totalSalesQuery
            ->select('products.brand', DB::raw('SUM(invoice_details.total_price) as total_sales'))
            ->groupBy('products.brand')
            ->orderByDesc(DB::raw('SUM(invoice_details.total_price)'))
            ->get();

        $monthlyTrend = [];
        foreach ($this->monthlyPeriods($startDate, $endDate) as $period) {
            $monthlySalesQuery = Invoice::join('invoice_details', 'invoices.id', '=', 'invoice_details.invoice_id')
                ->join('products', 'invoice_details.product_id', '=', 'products.id')
                ->whereBetween('invoices.invoice_date', [$period['start']->toDateString(), $period['end']->toDateString()])
                ->whereNotNull('products.brand')
                ->where('products.brand', '!=', '');

            if (! empty($selectedBrands)) {
                $monthlySalesQuery->whereIn('products.brand', $selectedBrands);
            }

            $monthlySales = $monthlySalesQuery
                ->select('products.brand', DB::raw('SUM(invoice_details.total_price) as total_sales'))
                ->groupBy('products.brand')
                ->get();

            $monthlyTrend[] = [
                'month' => $period['label'],
                'data' => $monthlySales,
            ];
        }

        $invoicesData = Invoice::with('details.product')
            ->where('invoice_type', 'sales_order')
            ->whereBetween('invoice_date', [$startDate->toDateString(), $endDate->toDateString()])
            ->get();

        $total_sales_overall = $invoicesData->sum(function ($invoice) {
            return $invoice->details->sum('total_price');
        });

        return [
            'total_sales_by_brand' => $totalSalesByBrand,
            'monthly_trend' => $monthlyTrend,
            'total_sales_overall' => (float) $total_sales_overall,
        ];
    }

    // done
    private function getPurchaseData($startDate, $endDate, $selectedBrands)
    {
        $grossPurchaseAmount = "SUM(vendor_p_i_products.quantity_received * vendor_p_i_products.purchase_rate * (1 + COALESCE(NULLIF(vendor_p_i_products.gst, ''), 0) / 100)) as total_cost";
        $totalPurchasesQuery = VendorPIProduct::leftJoin('products', 'vendor_p_i_products.vendor_sku_code', '=', 'products.sku')
            ->whereHas('order', function ($query) {
                $query->where('status', 'completed');
            })
            ->whereBetween('vendor_p_i_products.created_at', [$startDate, $endDate]);

        if (! empty($selectedBrands)) {
            $totalPurchasesQuery->whereIn('products.brand', $selectedBrands);
        }

        $totalPurchasesQuery->select(
            \DB::raw("COALESCE(NULLIF(products.brand, ''), 'Unbranded') as brand"),
            \DB::raw('SUM(vendor_p_i_products.quantity_received) as total_quantity'),
            \DB::raw('SUM(vendor_p_i_products.purchase_rate) as total_mrp'),
            \DB::raw($grossPurchaseAmount)
        )
            ->groupBy('brand');

        $totalPurchasesByBrand = $totalPurchasesQuery->get();

        $monthlyTrend = [];
        foreach ($this->monthlyPeriods($startDate, $endDate) as $period) {
            $monthlyPurchasesQuery = VendorPIProduct::leftJoin('products', 'vendor_p_i_products.vendor_sku_code', '=', 'products.sku')
                ->whereHas('order', function ($query) {
                    $query->where('status', 'completed');
                })
                ->whereBetween('vendor_p_i_products.created_at', [$period['start'], $period['end']]);

            if (! empty($selectedBrands)) {
                $monthlyPurchasesQuery->whereIn('products.brand', $selectedBrands);
            }

            $monthlyPurchasesQuery->select(
                \DB::raw("COALESCE(NULLIF(products.brand, ''), 'Unbranded') as brand"),
                \DB::raw('SUM(vendor_p_i_products.quantity_received) as total_quantity'),
                \DB::raw('SUM(vendor_p_i_products.purchase_rate) as total_mrp'),
                \DB::raw($grossPurchaseAmount)
            )
                ->groupBy('brand');

            $monthlyPurchases = $monthlyPurchasesQuery->get();

            $monthlyTrend[] = [
                'month' => $period['label'],
                'data' => $monthlyPurchases,
            ];
        }

        return [
            'total_purchases_by_brand' => $totalPurchasesByBrand,
            'monthly_trend' => $monthlyTrend,
            'total_amount_overall' => $totalPurchasesByBrand->sum('total_cost'),
        ];

    }

    private function getInvoiceWorkflowData($startDate, $endDate)
    {
        $invoiceDateRange = [$startDate->toDateString(), $endDate->toDateString()];

        $appointmentCount = function ($column) use ($invoiceDateRange) {
            return DB::table('appointments')
                ->join('invoices', 'appointments.invoice_id', '=', 'invoices.id')
                ->where('invoices.status', '!=', 'cancelled')
                ->whereBetween('invoices.invoice_date', $invoiceDateRange)
                ->whereNotNull("appointments.$column")
                ->where("appointments.$column", '!=', '')
                ->distinct('appointments.invoice_id')
                ->count('appointments.invoice_id');
        };

        return [
            'total_invoices' => DB::table('invoices')
                ->where('invoices.status', '!=', 'cancelled')
                ->whereBetween('invoice_date', $invoiceDateRange)
                ->count(),
            'appointment_date_added' => $appointmentCount('appointment_date'),
            'pod' => $appointmentCount('pod'),
            'grn' => $appointmentCount('grn'),
            'grn_number' => $appointmentCount('grn_number'),
            'dn_details' => DB::table('dns')
                ->join('invoices', 'dns.invoice_id', '=', 'invoices.id')
                ->where('invoices.status', '!=', 'cancelled')
                ->whereBetween('invoices.invoice_date', $invoiceDateRange)
                ->where(function ($query) {
                    $query->whereNull('dns.dn_reason')
                        ->orWhereRaw('LOWER(dns.dn_reason) != ?', ['cancel']);
                })
                ->where(function ($query) {
                    $query->where(function ($fieldQuery) {
                        $fieldQuery->whereNotNull('dns.dn_number')->where('dns.dn_number', '!=', '');
                    })->orWhere(function ($fieldQuery) {
                        $fieldQuery->whereNotNull('dns.dn_amount')->where('dns.dn_amount', '!=', '');
                    })->orWhere(function ($fieldQuery) {
                        $fieldQuery->whereNotNull('dns.dn_receipt')->where('dns.dn_receipt', '!=', '');
                    });
                })
                ->distinct('dns.invoice_id')
                ->count('dns.invoice_id'),
            'payment_details' => DB::table('payments')
                ->join('invoices', 'payments.invoice_id', '=', 'invoices.id')
                ->where('invoices.status', '!=', 'cancelled')
                ->whereBetween('invoices.invoice_date', $invoiceDateRange)
                ->where(function ($query) {
                    $query->whereNotNull('payments.id')
                        ->orWhereNotNull('payments.invoice_id')
                        ->orWhereNotNull('payments.amount')
                        ->orWhere(function ($fieldQuery) {
                            $fieldQuery->whereNotNull('payments.payment_utr_no')->where('payments.payment_utr_no', '!=', '');
                        })
                        ->orWhere(function ($fieldQuery) {
                            $fieldQuery->whereNotNull('payments.payment_method')->where('payments.payment_method', '!=', '');
                        })
                        ->orWhere(function ($fieldQuery) {
                            $fieldQuery->whereNotNull('payments.payment_status')->where('payments.payment_status', '!=', '');
                        });
                })
                ->distinct('payments.invoice_id')
                ->count('payments.invoice_id'),
        ];
    }
    // done
    private function getOrderStatusData($startDate, $endDate, $selectedBrands)
    {
        $ordersQuery = SalesOrder::join('sales_order_products', 'sales_orders.id', '=', 'sales_order_products.sales_order_id')
            ->join('products', 'sales_order_products.product_id', '=', 'products.id')
            ->whereBetween('sales_orders.created_at', [$startDate, $endDate])
            ->whereNotNull('products.brand')
            ->where('products.brand', '!=', '');

        if (! empty($selectedBrands)) {
            $ordersQuery->whereIn('products.brand', $selectedBrands);
        }

        $ordersByBrand = $ordersQuery
            ->select(
                'products.brand',
                DB::raw('COUNT(sales_order_products.id) as total_orders'),
                DB::raw('COUNT(CASE WHEN sales_orders.status IN ("pending", "blocked", "ready_to_package", "ready_to_ship", "shipped", "delivered") THEN sales_order_products.id END) as open_orders'),
                DB::raw('COUNT(CASE WHEN sales_orders.status IN ("completed") THEN sales_order_products.id END) as processed_orders')
            )
            ->groupBy('products.brand')
            ->get();

        return [
            'orders_by_brand' => $ordersByBrand,
            'total_orders' => $ordersByBrand->sum('total_orders'),
            'total_open' => $ordersByBrand->sum('open_orders'),
            'total_processed' => $ordersByBrand->sum('processed_orders'),
        ];
    }

    // done
    private function getDispatchData($startDate, $endDate, $selectedBrands)
    {
        $invoiceDateRange = [$startDate->toDateString(), $endDate->toDateString()];

        $totalAppointmentQuery = Invoice::whereBetween('invoice_date', $invoiceDateRange);
        $this->applyInvoiceBrandFilter($totalAppointmentQuery, $selectedBrands);
        $totalAppointments = $totalAppointmentQuery->count();

        $appointmentDateAddedQuery = Invoice::whereBetween('invoice_date', $invoiceDateRange)
            ->whereHas('appointment', function ($query) {
                $query->whereNotNull('appointment_date')
                    ->where('appointment_date', '!=', '');
            });
        $this->applyInvoiceBrandFilter($appointmentDateAddedQuery, $selectedBrands);
        $appointmentDateAdded = $appointmentDateAddedQuery->count();

        return [
            'total_appointments' => $totalAppointments,
            'appointment_date_added' => $appointmentDateAdded,
            'appointment_date_pending' => max(0, $totalAppointments - $appointmentDateAdded),
        ];
    }

    // done
    private function getDeliveryData($startDate, $endDate, $selectedBrands)
    {
        $invoiceDateRange = [$startDate->toDateString(), $endDate->toDateString()];

        $totalPodQuery = Invoice::whereBetween('invoice_date', $invoiceDateRange);
        $this->applyInvoiceBrandFilter($totalPodQuery, $selectedBrands);
        $totalPodReceived = $totalPodQuery->count();

        $podReceivedQuery = Invoice::whereBetween('invoice_date', $invoiceDateRange)
            ->whereHas('appointment', function ($query) {
                $query->whereNotNull('pod')
                    ->where('pod', '!=', '');
            });
        $this->applyInvoiceBrandFilter($podReceivedQuery, $selectedBrands);
        $podReceived = $podReceivedQuery->count();

        $podNotReceived = max(0, $totalPodReceived - $podReceived);

        return [
            'total_pod_received' => $totalPodReceived,
            'pod_received' => $podReceived,
            'pod_not_received' => $podNotReceived,
        ];
    }

    // done
    private function getGRNData($startDate, $endDate, $selectedBrands)
    {
        $invoiceDateRange = [$startDate->toDateString(), $endDate->toDateString()];

        $totalQuery = Invoice::whereBetween('invoice_date', $invoiceDateRange);
        $this->applyInvoiceBrandFilter($totalQuery, $selectedBrands);
        $total = $totalQuery->count();

        $grnDoneQuery = Invoice::whereBetween('invoice_date', $invoiceDateRange)
            ->whereHas('appointment', function ($query) {
                $query->whereNotNull('grn')
                    ->where('grn', '!=', '');
            });
        $this->applyInvoiceBrandFilter($grnDoneQuery, $selectedBrands);
        $grnDone = $grnDoneQuery->count();

        $grnPending = max(0, $total - $grnDone);

        $grnNumberDoneQuery = Invoice::whereBetween('invoice_date', $invoiceDateRange)
            ->whereHas('appointment', function ($query) {
                $query->whereNotNull('grn_number')
                    ->where('grn_number', '!=', '');
            });
        $this->applyInvoiceBrandFilter($grnNumberDoneQuery, $selectedBrands);
        $grnNumberDone = $grnNumberDoneQuery->count();

        $grnNumberPending = max(0, $total - $grnNumberDone);

        return [
            'total' => $total,
            'grn_done' => $grnDone,
            'grn_not_done' => $grnPending,
            'grn_number_done' => $grnNumberDone,
            'grn_number_not_done' => $grnNumberPending,
        ];
    }

    // done
    private function getPaymentData($startDate, $endDate, $selectedBrands)
    {
        $overdueCutoff = Carbon::now()->subDays(30);

        $invoiceQuery = Invoice::with(['details.product', 'payments'])
            ->where('invoice_type', 'sales_order')
            ->whereBetween('invoice_date', [$startDate->toDateString(), $endDate->toDateString()]);
        $this->applyInvoiceBrandFilter($invoiceQuery, $selectedBrands);

        $invoiceTotals = $invoiceQuery->get();

        $totalPaymentInvoicesQuery = Invoice::whereBetween('invoice_date', [
            $startDate->toDateString(),
            $endDate->toDateString(),
        ]);
        $this->applyInvoiceBrandFilter($totalPaymentInvoicesQuery, $selectedBrands);
        $totalPaymentInvoices = $totalPaymentInvoicesQuery->count();

        $paymentDetailsAddedQuery = Invoice::whereBetween('invoice_date', [
            $startDate->toDateString(),
            $endDate->toDateString(),
        ])->whereHas('payments');
        $this->applyInvoiceBrandFilter($paymentDetailsAddedQuery, $selectedBrands);
        $paymentDetailsAdded = $paymentDetailsAddedQuery->count();

        $totalInvoiceValue = $invoiceTotals->sum(function ($invoice) {
            return (float) $invoice->details->sum('total_price');
        });

        $totalPaidValue = $invoiceTotals->sum(function ($invoice) {
            $invoiceTotal = (float) $invoice->details->sum('total_price');

            return min($invoiceTotal, (float) $invoice->payments->sum('amount'));
        });

        $totalUnpaidValue = $invoiceTotals->sum(function ($invoice) {
            $invoiceTotal = (float) $invoice->details->sum('total_price');

            return max(0, $invoiceTotal - (float) $invoice->payments->sum('amount'));
        });

        $monthlyReceivedQuery = Payment::whereBetween('created_at', [$startDate, $endDate])
            ->whereHas('invoice', function ($query) {
                $query->where('invoice_type', 'sales_order');
            });
        $this->applyPaymentBrandFilter($monthlyReceivedQuery, $selectedBrands);
        $monthlyReceived = $monthlyReceivedQuery->sum('amount');
        // $monthlyReceived = Payment::whereBetween('created_at', [$monthStart, $monthEnd])
        //     ->where('payment_status', 'paid')
        //     ->sum('amount');

        // Payment Due Outstanding (overdue unpaid balance, including partial payments)
        $paymentDueOutstandingQuery = Invoice::with(['details.product', 'payments'])
            ->where('invoice_type', 'sales_order')
            ->where('invoice_date', '<', $overdueCutoff);
        $this->applyInvoiceBrandFilter($paymentDueOutstandingQuery, $selectedBrands);
        $paymentDueOutstanding = $paymentDueOutstandingQuery->get()->sum(function ($invoice) {
            $invoiceTotal = (float) $invoice->details->sum('total_price');

            return max(0, $invoiceTotal - $invoice->payments->sum('amount'));
        });

        $monthlyTrend = [];
        foreach ($this->monthlyPeriods($startDate, $endDate) as $period) {
            $monthlyPaymentQuery = Payment::whereBetween('created_at', [$period['start'], $period['end']])
                ->whereHas('invoice', function ($query) {
                    $query->where('invoice_type', 'sales_order');
                });
            $this->applyPaymentBrandFilter($monthlyPaymentQuery, $selectedBrands);
            $monthlyPayment = $monthlyPaymentQuery->sum('amount');
            // $monthlyPayment = Payment::whereBetween('created_at', [$monthStart, $monthEnd])
            //     ->where('payment_status', 'paid')
            //     ->sum('amount');

            $monthlyTrend[] = [
                'month' => $period['label'],
                'amount' => $monthlyPayment,
            ];
        }

        return [
            'total_payment_invoices' => $totalPaymentInvoices,
            'payment_details_added' => $paymentDetailsAdded,
            'payment_details_pending' => max(0, $totalPaymentInvoices - $paymentDetailsAdded),
            'total_invoice_value' => $totalInvoiceValue,
            'total_paid_value' => $totalPaidValue,
            'total_unpaid_value' => $totalUnpaidValue,
            'total_outstanding' => $totalUnpaidValue,
            'monthly_received' => $monthlyReceived,
            'payment_due_outstanding' => $paymentDueOutstanding,
            'monthly_trend' => $monthlyTrend,
        ];
    }

    private function getSalesOrderStatusCounts($startDate, $endDate)
    {
        $totalSalesOrders = SalesOrder::whereBetween('created_at', [$startDate, $endDate])->count();

        $warehouseOrderCount = function ($callback) use ($startDate, $endDate) {
            $query = DB::table('warehouse_allocations')
                ->join('sales_orders', 'warehouse_allocations.sales_order_id', '=', 'sales_orders.id')
                ->whereBetween('sales_orders.created_at', [$startDate, $endDate]);

            $callback($query);

            return $query->distinct('warehouse_allocations.sales_order_id')
                ->count('warehouse_allocations.sales_order_id');
        };

        $allocationUpdated = $warehouseOrderCount(function ($query) {
            $query->where('warehouse_allocations.final_dispatched_quantity', '>', 0);
        });

        return [
            'total_sales_orders' => $totalSalesOrders,
            'pending' => max(0, $totalSalesOrders - $allocationUpdated),
            'allocation_updated' => $allocationUpdated,
            'send_to_packaging' => $warehouseOrderCount(function ($query) {
                $query->where(function ($statusQuery) {
                    $statusQuery->whereIn('warehouse_allocations.product_status', ['packaging', 'packaged', 'approval_pending', 'completed'])
                        ->orWhere('warehouse_allocations.shipping_status', 'shipped');
                });
            }),
            'packaged' => $warehouseOrderCount(function ($query) {
                $query->where('warehouse_allocations.final_final_dispatched_quantity', '>', 0)
                    ->where(function ($statusQuery) {
                        $statusQuery->whereIn('warehouse_allocations.product_status', ['packaged', 'approval_pending', 'completed'])
                            ->orWhere('warehouse_allocations.shipping_status', 'shipped');
                    });
            }),
            'admin_approval_pending' => $warehouseOrderCount(function ($query) {
                $query->where('warehouse_allocations.approval_status', 'pending')
                    ->where('warehouse_allocations.product_status', 'approval_pending');
            }),
            'admin_approved' => $warehouseOrderCount(function ($query) {
                $query->where('warehouse_allocations.approval_status', 'approved')
                    ->whereIn('warehouse_allocations.product_status', ['completed', 'complete']);
            }),
            'shipped' => $warehouseOrderCount(function ($query) {
                $query->where('warehouse_allocations.shipping_status', 'shipped');
            }),
            'invoiced' => DB::table('invoices')
                ->where('invoices.status', '!=', 'cancelled')
                ->join('invoice_details', 'invoices.id', '=', 'invoice_details.invoice_id')
                ->join('sales_orders', 'invoices.sales_order_id', '=', 'sales_orders.id')
                ->whereBetween('sales_orders.created_at', [$startDate, $endDate])
                ->whereNotNull('invoices.sales_order_id')
                ->where('invoice_details.quantity', '>', 0)
                ->distinct('invoices.sales_order_id')
                ->count('invoices.sales_order_id'),
            'completed' => $warehouseOrderCount(function ($query) {
                $query->whereIn('warehouse_allocations.product_status', ['completed', 'complete']);
            }),
        ];
    }
    private function getSalesOrderData($startDate, $endDate)
    {
        $poQuantitySubquery = DB::table('sales_order_products')
            ->leftJoin('temp_orders', 'sales_order_products.temp_order_id', '=', 'temp_orders.id')
            ->select(
                'sales_order_products.sales_order_id',
                DB::raw('COALESCE(SUM(CAST(temp_orders.po_qty AS DECIMAL(15, 2))), 0) as po_qty')
            )
            ->groupBy('sales_order_products.sales_order_id');

        $warehouseAllocationSubquery = DB::table('warehouse_allocations')
            ->select(
                'sales_order_id',
                DB::raw('COALESCE(SUM(final_dispatched_quantity), 0) as update_po_qty'),
                DB::raw("COALESCE(SUM(CASE WHEN product_status IN ('packaging', 'packaged', 'approval_pending', 'completed') OR shipping_status = 'shipped' THEN final_dispatched_quantity ELSE 0 END), 0) as send_to_packaging_qty"),
                DB::raw("COALESCE(SUM(CASE WHEN product_status IN ('packaged', 'approval_pending', 'completed') OR shipping_status = 'shipped' THEN final_final_dispatched_quantity ELSE 0 END), 0) as packaged_qty"),
                DB::raw("COALESCE(SUM(CASE WHEN approval_status = 'pending' AND product_status = 'approval_pending' THEN final_final_dispatched_quantity ELSE 0 END), 0) as admin_approval_pending_qty"),
                DB::raw("COALESCE(SUM(CASE WHEN approval_status = 'approved' AND product_status IN ('completed', 'complete') THEN final_final_dispatched_quantity ELSE 0 END), 0) as admin_approved_qty"),
                DB::raw("COALESCE(SUM(CASE WHEN shipping_status = 'shipped' THEN final_final_dispatched_quantity ELSE 0 END), 0) as shipped_qty")
            )
            ->groupBy('sales_order_id');

        $invoiceQuantitySubquery = DB::table('invoice_details')
            ->join('invoices', 'invoice_details.invoice_id', '=', 'invoices.id')
            ->where('invoices.status', '!=', 'cancelled')
            ->select(
                'invoices.sales_order_id',
                DB::raw('COALESCE(SUM(invoice_details.quantity), 0) as invoice_qty')
            )
            ->whereNotNull('invoices.sales_order_id')
            ->groupBy('invoices.sales_order_id');

        return SalesOrder::query()
            ->leftJoinSub($poQuantitySubquery, 'po_quantities', function ($join) {
                $join->on('sales_orders.id', '=', 'po_quantities.sales_order_id');
            })
            ->leftJoinSub($warehouseAllocationSubquery, 'warehouse_quantities', function ($join) {
                $join->on('sales_orders.id', '=', 'warehouse_quantities.sales_order_id');
            })
            ->leftJoinSub($invoiceQuantitySubquery, 'invoice_quantities', function ($join) {
                $join->on('sales_orders.id', '=', 'invoice_quantities.sales_order_id');
            })
            ->whereBetween('sales_orders.created_at', [$startDate, $endDate])
            ->orderByDesc('sales_orders.created_at')
            ->paginate(10, [
                'sales_orders.order_number',
                DB::raw('COALESCE(po_quantities.po_qty, 0) as po_qty'),
                DB::raw('COALESCE(warehouse_quantities.update_po_qty, 0) as update_po_qty'),
                DB::raw('COALESCE(warehouse_quantities.send_to_packaging_qty, 0) as send_to_packaging_qty'),
                DB::raw('COALESCE(warehouse_quantities.packaged_qty, 0) as packaged_qty'),
                DB::raw('COALESCE(warehouse_quantities.admin_approval_pending_qty, 0) as admin_approval_pending_qty'),
                DB::raw('COALESCE(warehouse_quantities.admin_approved_qty, 0) as admin_approved_qty'),
                DB::raw('COALESCE(warehouse_quantities.shipped_qty, 0) as shipped_qty'),
                DB::raw('COALESCE(invoice_quantities.invoice_qty, 0) as invoice_qty'),
            ], 'sales_order_page')
            ->withQueryString();
    }
    // done
    private function getWarehouseData($selectedBrands)
    {
        $warehouseQuery = WarehouseStock::join('products', 'warehouse_stocks.sku', '=', 'products.sku')
            ->whereNotNull('products.brand')
            ->where('products.brand', '!=', '');

        if (! empty($selectedBrands)) {
            $warehouseQuery->whereIn('products.brand', $selectedBrands);
        }

        $inventoryByBrand = $warehouseQuery
            ->select(
                'products.brand',
                DB::raw('SUM(warehouse_stocks.available_quantity) as total_units'),
                DB::raw('SUM(warehouse_stocks.available_quantity * products.mrp) as total_value'),
                DB::raw('SUM(warehouse_stocks.available_quantity * products.mrp) as total_cost')
            )
            ->groupBy('products.brand')
            ->get();

        return [
            'inventory_by_brand' => $inventoryByBrand,
            'total_units' => $inventoryByBrand->sum('total_units'),
            'total_value' => $inventoryByBrand->sum('total_value'),
            'total_cost' => $inventoryByBrand->sum('total_cost'),
        ];
    }
}

