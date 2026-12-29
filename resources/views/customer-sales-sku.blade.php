@extends('layouts.master')
@section('main-content')
@php
    $statuses = [
        'pending' => 'Pending',
        'blocked' => 'Blocked',
        'shipped' => 'Shipped',
        'completed' => 'Complete',
        'ready_to_ship' => 'Ready To Ship',
        'ready_to_package' => 'Ready To Package',
    ];
@endphp

<main class="main-wrapper">
    <div class="main-content"> <!-- Breadcrumb Navigation -->
        <div class="page-breadcrumb d-none d-sm-flex align-items-center mb-3">
            <div class="">
                <nav aria-label="breadcrumb">
                    <ol class="breadcrumb mb-0 p-0">
                        <li class="breadcrumb-item"><a href="{{ route('index') }}"><i class="bx bx-home-alt"></i></a> </li>
                        <li class="breadcrumb-item active" aria-current="page">Customer Sales SKU Level</li>
                    </ol>
                </nav>
            </div>
        </div> <!-- Success/Error Messages -->
        @if (session('success'))
            <div class="alert alert-success alert-dismissible fade show" role="alert"> <i
                    class="bx bx-check-circle me-2"></i>{{ session('success') }} <button type="button"
                    class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button> </div>
            @endif @if (session('error'))
                <div class="alert alert-danger alert-dismissible fade show" role="alert"> <i
                        class="bx bx-error-circle me-2"></i>{{ session('error') }} <button type="button"
                        class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button> </div>
                @endif @if (session('info'))
                    <div class="alert alert-info alert-dismissible fade show" role="alert"> <i
                            class="bx bx-info-circle me-2"></i>{{ session('info') }} <button type="button"
                            class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button> </div>
                    @endif @if ($errors->any())
                        <div class="alert alert-danger alert-dismissible fade show" role="alert"> <i
                                class="bx bx-error-circle me-2"></i>
                            <ul class="mb-0">
                                @foreach ($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul> <button type="button" class="btn-close" data-bs-dismiss="alert"
                                aria-label="Close"></button>
                        </div>
                    @endif {{-- Total Records  --}} <div class="row"> {{-- Total Invoices --}} <div
                            class="col-xl-3 col-sm-6 col-12 d-flex">
                            <div class="card bg-white sale-widget flex-fill">
                                <div class="card-body d-flex align-items-center"> <span
                                        class="sale-icon bg-white text-primary"> <i class="ti ti-package fs-24"></i>
                                    </span>
                                    <div class="ms-2">
                                        <p class="text-dark mb-1">Total Invoices</p>
                                        <div class="d-inline-flex align-items-center flex-wrap gap-2">
                                            <h4 class="mb-0 fw-bold">{{ $totalInvoices }}</h4>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div> {{-- Total Customer --}} <div class="col-xl-3 col-sm-6 col-12 d-flex">
                            <div class="card bg-white sale-widget flex-fill">
                                <div class="card-body d-flex align-items-center"> <span
                                        class="sale-icon bg-white text-primary"> <i class="ti ti-package fs-24"></i>
                                    </span>
                                    <div class="ms-2">
                                        <p class="text-dark mb-1">Total Customers</p>
                                        <div class="d-inline-flex align-items-center flex-wrap gap-2">
                                            <h4 class="mb-0 fw-bold">{{ $totalCustomers }}</h4>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div> {{-- Total Taxable Amount --}} <div class="col-xl-3 col-sm-6 col-12 d-flex">
                            <div class="card bg-white sale-widget flex-fill">
                                <div class="card-body d-flex align-items-center"> <span
                                        class="sale-icon bg-white text-primary"> <i class="ti ti-package fs-24"></i>
                                    </span>
                                    <div class="ms-2">
                                        <p class="text-dark mb-1">Total Taxable Amount</p>
                                        <div class="d-inline-flex align-items-center flex-wrap gap-2">
                                            <h4 class="mb-0 fw-bold">₹{{ number_format($totalTaxableAmount, 2) }}
                                            </h4>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div> {{-- Total Invoice Amount --}} <div class="col-xl-3 col-sm-6 col-12 d-flex">
                            <div class="card bg-white sale-widget flex-fill">
                                <div class="card-body d-flex align-items-center"> <span
                                        class="sale-icon bg-white text-primary"> <i class="ti ti-package fs-24"></i>
                                    </span>
                                    <div class="ms-2">
                                        <p class="text-dark mb-1">Total Invoice Amount</p>
                                        <div class="d-inline-flex align-items-center flex-wrap gap-2">
                                            <h4 class="mb-0 fw-bold">₹{{ number_format($total_sales_overall, 2) }}
                                            </h4>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div> {{-- Total Purchase Order --}} <div class="col-xl-3 col-sm-6 col-12 d-flex">
                            <div class="card bg-white sale-widget flex-fill">
                                <div class="card-body d-flex align-items-center"> <span
                                        class="sale-icon bg-white text-primary"> <i class="ti ti-package fs-24"></i>
                                    </span>
                                    <div class="ms-2">
                                        <p class="text-dark mb-1">Total Sales Order</p>
                                        <div class="d-inline-flex align-items-center flex-wrap gap-2">
                                            <h4 class="mb-0 fw-bold">{{ $totalPurchaseOrder }}</h4>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div> {{-- Total Purchase Order Quantity --}} <div class="col-xl-3 col-sm-6 col-12 d-flex">
                            <div class="card bg-white sale-widget flex-fill">
                                <div class="card-body d-flex align-items-center"> <span
                                        class="sale-icon bg-white text-primary"> <i class="ti ti-package fs-24"></i>
                                    </span>
                                    <div class="ms-2">
                                        <p class="text-dark mb-1">Total Dispatched Quantity</p>
                                        <div class="d-inline-flex align-items-center flex-wrap gap-2">
                                            <h4 class="mb-0 fw-bold"><span class=""
                                                    id="summary-total-po-quantity">0</span> </h4>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div> <!-- Filter Section -->
                    <div class="card">
                        <div class="card-body">
                            <h6 class="mb-3 fw-bold"><i class="bx bx-filter-alt me-2"></i>Filter Options</h6>
                            <form method="GET" action="{{ route('customer-sales-sku') }}" id="filterForm">
                                <div class="row align-items-start">
                                    <div class="col-lg-10">
                                        <div class="row"> <!-- From Date Filter -->
                                            {{-- Sales order date filters temporarily disabled. --}}
                                            {{--
                                            <div class="col-md-2">
                                                <div class="mb-3"> <label class="form-label">From Sales Order
                                                        Date</label> <input type="date" class="form-control"
                                                        name="from_date" id="from_date"
                                                        value="{{ $filters['from_date'] ?? '' }}"
                                                        placeholder="Select from date"> </div>
                                            </div> <!-- To Date Filter -->
                                            <div class="col-md-2">
                                                <div class="mb-3"> <label class="form-label">To Sales Order
                                                        Date</label> <input type="date" class="form-control"
                                                        name="to_date" id="to_date"
                                                        value="{{ $filters['to_date'] ?? '' }}"
                                                        placeholder="Select to date"> </div>
                                            </div>
                                            --}}
                                            <div class="col-md-2">
                                                <div class="mb-3"> <label class="form-label">From Invoice
                                                        Date</label> <input type="date" class="form-control"
                                                        name="invoice_from_date" id="invoice_from_date"
                                                        value="{{ $filters['invoice_from_date'] ?? '' }}"
                                                        placeholder="Select invoice from date"> </div>
                                            </div>
                                            <div class="col-md-2">
                                                <div class="mb-3"> <label class="form-label">To Invoice
                                                        Date</label> <input type="date" class="form-control"
                                                        name="invoice_to_date" id="invoice_to_date"
                                                        value="{{ $filters['invoice_to_date'] ?? '' }}"
                                                        placeholder="Select invoice to date"> </div>
                                            </div> <!-- Customer Name Filter -->
                                            <div class="col-md-2">
                                                <div class="mb-3"> <label class="form-label">Customer
                                                        Name</label>
                                                    <div class="dropdown"> <button
                                                            class="btn btn-outline-secondary dropdown-toggle w-100 text-start"
                                                            type="button" id="customerDropdown"
                                                            data-bs-toggle="dropdown"> <i
                                                                class="bx bx-filter-alt me-1"></i> <span
                                                                id="customerDropdownText">
                                                                @if (is_array($filters['customer_id'] ?? null) && count($filters['customer_id']) > 0)
                                                                    {{ count($filters['customer_id']) }} selected
                                                                @else
                                                                    Select Customer
                                                                @endif
                                                            </span> </button>
                                                        <ul class="dropdown-menu w-100" id="customerCheckboxList"
                                                            style="max-height: 250px; overflow-y: auto;">
                                                            <li class="dropdown-search px-2 py-1">
                                                                <input type="search" class="form-control form-control-sm dropdown-search-input" placeholder="Search customers..." aria-label="Search customers">
                                                            </li>
                                                            @foreach ($customers as $customer)
                                                                <li class="px-2 py-1">
                                                                    <div class="form-check"> <input
                                                                            class="form-check-input customer-checkbox"
                                                                            type="checkbox" name="customer_id[]"
                                                                            value="{{ $customer['id'] }}"
                                                                            id="customer_{{ $customer['id'] }}"
                                                                            {{ in_array($customer['id'], (array) ($filters['customer_id'] ?? [])) ? 'checked' : '' }}>
                                                                        <label
                                                                            class="form-check-label w-100 cursor-pointer"
                                                                            for="customer_{{ $customer['id'] }}">
                                                                            {{ $customer['name'] }} </label>
                                                                    </div>
                                                                </li>
                                                            @endforeach
                                                        </ul>
                                                    </div>
                                                </div>
                                            </div> <!-- Warehouse Filter -->
                                            <div class="col-md-2">
                                                <div class="mb-3"> <label class="form-label">Warehouse</label>
                                                    <div class="dropdown"> <button
                                                            class="btn btn-outline-secondary dropdown-toggle w-100 text-start"
                                                            type="button" id="warehouseDropdown"
                                                            data-bs-toggle="dropdown"> <i
                                                                class="bx bx-filter-alt me-1"></i> <span
                                                                id="warehouseDropdownText">
                                                                @if (is_array($filters['warehouse_id'] ?? null) && count($filters['warehouse_id']) > 0)
                                                                    {{ count($filters['warehouse_id']) }} selected
                                                                @else
                                                                    Select Warehouse
                                                                @endif
                                                            </span> </button>
                                                        <ul class="dropdown-menu w-100" id="warehouseCheckboxList"
                                                            style="max-height: 250px; overflow-y: auto;">
                                                            <li class="dropdown-search px-2 py-1">
                                                                <input type="search" class="form-control form-control-sm dropdown-search-input" placeholder="Search warehouses..." aria-label="Search warehouses">
                                                            </li>
                                                            @foreach ($warehouses as $warehouse)
                                                                <li class="px-2 py-1">
                                                                    <div class="form-check"> <input
                                                                            class="form-check-input warehouse-checkbox"
                                                                            type="checkbox" name="warehouse_id[]"
                                                                            value="{{ $warehouse->id }}"
                                                                            id="warehouse_{{ $warehouse->id }}"
                                                                            {{ in_array($warehouse->id, (array) ($filters['warehouse_id'] ?? [])) ? 'checked' : '' }}>
                                                                        <label
                                                                            class="form-check-label w-100 cursor-pointer"
                                                                            for="warehouse_{{ $warehouse->id }}">
                                                                            {{ $warehouse->name }} </label>
                                                                    </div>
                                                                </li>
                                                            @endforeach
                                                        </ul>
                                                    </div>
                                                </div>
                                            </div> <!-- Customer Type Filter -->
                                            <div class="col-md-2">
                                                <div class="mb-3"> <label class="form-label">Customer
                                                        Group</label>
                                                    <div class="dropdown"> <button
                                                            class="btn btn-outline-secondary dropdown-toggle w-100 text-start"
                                                            type="button" id="customerTypeDropdown"
                                                            data-bs-toggle="dropdown"> <i
                                                                class="bx bx-filter-alt me-1"></i> <span
                                                                id="customerTypeDropdownText">
                                                                @if (is_array($filters['customer_type'] ?? null) && count($filters['customer_type']) > 0)
                                                                    {{ count($filters['customer_type']) }} selected
                                                                @else
                                                                    Select Group Name
                                                                @endif
                                                            </span> </button>
                                                        <ul class="dropdown-menu w-100" id="customerTypeCheckboxList"
                                                            style="max-height: 250px; overflow-y: auto;">
                                                            <li class="dropdown-search px-2 py-1">
                                                                <input type="search" class="form-control form-control-sm dropdown-search-input" placeholder="Search customer groups..." aria-label="Search customer groups">
                                                            </li>
                                                            @foreach ($customerGroups as $group)
                                                                <li class="px-2 py-1">
                                                                    <div class="form-check"> <input
                                                                            class="form-check-input customer-type-checkbox"
                                                                            type="checkbox" name="customer_type[]"
                                                                            value="{{ $group->id }}"
                                                                            id="customer_type_{{ $group->id }}"
                                                                            {{ in_array($group->id, (array) ($filters['customer_type'] ?? [])) ? 'checked' : '' }}>
                                                                        <label
                                                                            class="form-check-label w-100 cursor-pointer"
                                                                            for="customer_type_{{ $group->id }}">
                                                                            {{ $group->name }} </label>
                                                                    </div>
                                                                </li>
                                                            @endforeach
                                                        </ul>
                                                    </div>
                                                </div>
                                            </div> <!-- PO No Filter -->
                                            <div class="col-md-2">
                                                <div class="mb-3"> <label class="form-label">PO No</label>
                                                    <div class="dropdown"> <button
                                                            class="btn btn-outline-secondary dropdown-toggle w-100 text-start"
                                                            type="button" id="poNoDropdown"
                                                            data-bs-toggle="dropdown"> <i
                                                                class="bx bx-filter-alt me-1"></i> <span
                                                                id="poNoDropdownText">
                                                                @if (is_array($filters['po_no'] ?? null) && count($filters['po_no']) > 0)
                                                                    {{ count($filters['po_no']) }} selected
                                                                @else
                                                                    Select PO
                                                                @endif
                                                            </span> </button>
                                                        <ul class="dropdown-menu w-100" id="poNoCheckboxList"
                                                            style="max-height: 250px; overflow-y: auto;">
                                                            <li class="dropdown-search px-2 py-1">
                                                                <input type="search" class="form-control form-control-sm dropdown-search-input" placeholder="Search PO numbers..." aria-label="Search PO numbers">
                                                            </li>
                                                            @foreach ($poNumbers as $poNo)
                                                                <li class="px-2 py-1">
                                                                    <div class="form-check"> <input
                                                                            class="form-check-input po-no-checkbox"
                                                                            type="checkbox" name="po_no[]"
                                                                            value="{{ $poNo }}"
                                                                            id="po_no_{{ $loop->index }}"
                                                                            {{ in_array($poNo, (array) ($filters['po_no'] ?? [])) ? 'checked' : '' }}>
                                                                        <label
                                                                            class="form-check-label w-100 cursor-pointer"
                                                                            for="po_no_{{ $loop->index }}">
                                                                            {{ $poNo }} </label>
                                                                    </div>
                                                                </li>
                                                            @endforeach
                                                        </ul>
                                                    </div>
                                                </div>
                                            </div> <!-- Sales Order No Filter -->
                                            <div class="col-md-2">
                                                <div class="mb-3"> <label class="form-label">Sales Order
                                                        No</label>
                                                    <div class="dropdown"> <button
                                                            class="btn btn-outline-secondary dropdown-toggle w-100 text-start"
                                                            type="button" id="salesOrderNoDropdown"
                                                            data-bs-toggle="dropdown"> <i
                                                                class="bx bx-filter-alt me-1"></i> <span
                                                                id="salesOrderNoDropdownText">
                                                                @if (is_array($filters['sales_order_no'] ?? null) && count($filters['sales_order_no']) > 0)
                                                                    {{ count($filters['sales_order_no']) }}
                                                                    selected
                                                                @else
                                                                    Select Sales Order No
                                                                @endif
                                                            </span> </button>
                                                        <ul class="dropdown-menu w-100" id="salesOrderNoCheckboxList"
                                                            style="max-height: 250px; overflow-y: auto;">
                                                            <li class="dropdown-search px-2 py-1">
                                                                <input type="search" class="form-control form-control-sm dropdown-search-input" placeholder="Search sales orders..." aria-label="Search sales orders">
                                                            </li>
                                                            @foreach ($salesOrderNumbers as $salesOrderNo)
                                                                <li class="px-2 py-1">
                                                                    <div class="form-check"> <input
                                                                            class="form-check-input sales-order-no-checkbox"
                                                                            type="checkbox" name="sales_order_no[]"
                                                                            value="{{ $salesOrderNo }}"
                                                                            id="sales_order_no_{{ $loop->index }}"
                                                                            {{ in_array($salesOrderNo, (array) ($filters['sales_order_no'] ?? [])) ? 'checked' : '' }}>
                                                                        <label
                                                                            class="form-check-label w-100 cursor-pointer"
                                                                            for="sales_order_no_{{ $loop->index }}">
                                                                            {{ $salesOrderNo }} </label>
                                                                    </div>
                                                                </li>
                                                            @endforeach
                                                        </ul>
                                                    </div>
                                                </div>
                                            </div>
                                            <div class="col-md-2">
                                                <div class="mb-3">
                                                    <label class="form-label">Invoice Status</label>
                                                    <select class="form-select" name="invoice_status[]" id="invoice_status">
                                                        <option value="">All Statuses</option>
                                                        <option value="pending" {{ in_array('pending', (array) ($filters['invoice_status'] ?? [])) ? 'selected' : '' }}>Pending</option>
                                                        <option value="completed" {{ in_array('completed', (array) ($filters['invoice_status'] ?? [])) ? 'selected' : '' }}>Completed</option>
                                                    </select>
                                                </div>
                                            </div>
                                        </div>
                                    </div> <!-- Filter Buttons Column -->
                                    <div class="col-lg-2">
                                        <div class="row"> <!-- Apply Filter Button -->
                                            <div class="col-md-12">
                                                <div class="mb-2"> {{-- <label class="form-label">&nbsp;</label> --}} <button type="submit"
                                                        id="filterData" class="btn btn-primary w-100"> <i
                                                            class="bx bx-filter-alt me-1"></i>Apply Filter
                                                    </button> </div>
                                            </div> <!-- Reset Filter Button -->
                                            <div class="col-md-12">
                                                <div class="mb-2"> {{-- <label class="form-label">&nbsp;</label> --}} <button type="button"
                                                        id="resetFilters" class="btn btn-secondary w-100"> <i
                                                            class="bx bx-reset me-1"></i>Reset Filters </button>
                                                </div>
                                            </div> <!-- Action Buttons -->
                                            <div class="col-md-12">
                                                <div class="mb-2">
                                                    <div class="d-flex gap-2"> <button type="button"
                                                            id="generateExcelReport" class="btn btn-danger w-100">
                                                            <i class="bx bx-download me-1"></i>Generate Report
                                                        </button> </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div> <!-- Customer Sales Summary Table -->
                    <div class="card mt-4">
                        <div class="card-header">
                            <h5 class="mb-0">Customer Sales SKU Level</h5>
                            <div class="small text-muted mt-1">
                                Pending: <span id="summary-pending-count">0</span> |
                                Completed: <span id="summary-completed-count">0</span>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="table-responsive">
                                <table id="customerSalesTable" class="table table-striped table-hover align-middle">
                                    <thead class="table-light">
                                        <tr>
                                            <th>Sales&nbsp;Order&nbsp;No</th>
                                            <th>Sales&nbsp;Order&nbsp;Date</th>
                                            <th>Customer&nbsp;Group&nbsp;Name</th>
                                            <th>Warehouse&nbsp;Name</th>
                                            <th>Customer&nbsp;Name</th>
                                            <th>Invoice&nbsp;No</th>
                                            <th>Invoice&nbsp;Date</th>
                                            <th>Customer&nbsp;Phone&nbsp;No</th>
                                            <th>Customer&nbsp;Email</th>
                                            <th>Customer&nbsp;City</th>
                                            <th>Customer&nbsp;State</th>
                                            <th>PO&nbsp;Date</th>
                                            <th>PO&nbsp;Expiry&nbsp;Date</th>
                                            <th>PO&nbsp;No</th>
                                            <th>SKU&nbsp;Code</th>
                                            <th>Title</th>
                                            <th>Brand</th>
                                            <th>HSN</th>
                                            <th>Ordered&nbsp;Quantity</th>
                                            <th>Allocation&nbsp;Quantity</th>
                                            <th>Allocation&nbsp;Date</th>
                                            <th>Dispatched&nbsp;Quantity</th>
                                            <th>Dispatched&nbsp;Date</th>
                                            <th>Box&nbsp;Count</th>
                                            <th>Weight</th>
                                            <th>Unit&nbsp;Price</th>
                                            <th>Taxable&nbsp;Amount</th>
                                            <th>GST</th>
                                            <th>GST&nbsp;Amount</th>
                                            <th>Invoice&nbsp;Amount</th>
                                            <th>Purchase&nbsp;Order&nbsp;Quantity</th>
                                            <th>Purchase&nbsp;Rate</th>
                                            <th>Subtotal</th>
                                            <th>GST</th>
                                            <th>GST&nbsp;Amount</th>
                                            <th>Total&nbsp;Amount</th>
                                            <th>Product&nbsp;Status</th>
                                            <th>Invoice&nbsp;Status</th>
                                            <th>Remark</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
    </div>
</main>
@endsection
@section('script')
<script>
    $(document).ready(function() {
        /**
         * Prevent dropdown from closing when clicking on checkboxes
         */
        $(document).on('click', '.dropdown-menu', function(e) {
            e.stopPropagation();
        });

        // Filter every multi-select dropdown while preserving checked options.
        $(document).on('input', '.dropdown-search-input', function() {
            var search = $.trim($(this).val()).toLowerCase();
            $(this).closest('.dropdown-menu').find('li').not('.dropdown-search').each(function() {
                $(this).toggle($(this).text().toLowerCase().indexOf(search) !== -1);
            });
        });

        $('.dropdown').on('shown.bs.dropdown', function() {
            $(this).find('.dropdown-search-input').trigger('focus');
        });

        $('.dropdown').on('hide.bs.dropdown', function() {
            var searchInput = $(this).find('.dropdown-search-input');
            searchInput.val('').trigger('input');
        });

        /**
         * Add cursor pointer styling to checkbox labels
         */
        $('.form-check-label').css('cursor', 'pointer');

        // DataTables requests one SKU/allocation page at a time.
        if ($.fn.DataTable && $('#customerSalesTable').length) {
            $('#customerSalesTable').DataTable({
                processing: true,
                serverSide: true,
                searchDelay: 350,
                lengthChange: true,
                pageLength: 10,
                scrollX: true,
                autoWidth: false,
                order: [[6, 'asc']],
                ajax: function(requestData, callback) {
                    $.ajax({
                        url: window.location.pathname,
                        type: 'POST',
                        headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                        data: $.param({
                            draw: requestData.draw,
                            start: requestData.start,
                            length: requestData.length,
                            order: requestData.order,
                            search: { value: requestData.search.value },
                        }) + (window.location.search ? '&' + window.location.search.substring(1) : ''),
                        dataType: 'json',
                    }).done(function(response) {
                        $('#customerSalesError').remove();
                        const table = document.createElement('table');
                        table.innerHTML = '<tbody>' + response.html + '</tbody>';
                        $('#summary-total-po-quantity').text(
                            Number(response.summary.po_quantity).toLocaleString('en-IN')
                        );
                        $('#summary-pending-count').text(
                            Number(response.summary.pending_count || 0).toLocaleString('en-IN')
                        );
                        $('#summary-completed-count').text(
                            Number(response.summary.completed_count || 0).toLocaleString('en-IN')
                        );
                        const rows = Array.from(table.tBodies[0].rows, function(row) {
                            return Array.from(row.cells, function(cell) {
                                return cell.innerHTML;
                            });
                        });
                        callback({
                            draw: response.draw,
                            recordsTotal: response.recordsTotal,
                            recordsFiltered: response.recordsFiltered,
                            data: rows,
                        });
                    }).fail(function(xhr) {
                        const status = xhr.status ? ' (HTTP ' + xhr.status + ')' : '';
                        const message = xhr.responseJSON?.message ||
                            'Customer sales report could not load' + status + '. Please reload the page or contact support.';
                        if (!$('#customerSalesError').length) {
                            $('#customerSalesTable').before(
                                '<div id="customerSalesError" class="alert alert-danger" role="alert"></div>'
                            );
                        }
                        $('#customerSalesError').text(message);
                        callback({
                            draw: requestData.draw,
                            recordsTotal: 0,
                            recordsFiltered: 0,
                            data: [],
                        });
                    });
                },
                language: {
                    emptyTable: 'No customer sales records found for the selected criteria.',
                },
            });
        }

        /**
         * Helper function to update dropdown text
         */
        function updateDropdownText(checkboxClass, dropdownId, spanId, defaultText) {
            var checkedBoxes = $(checkboxClass + ':checked');
            var count = checkedBoxes.length;
            var text = count > 0 ? count + ' selected' : defaultText;
            $('#' + spanId).text(text);
        }

        /**
         * Update dropdown button text when checkboxes change
         */
        $(document).on('change', '.customer-checkbox', function() {
            updateDropdownText(
                '.customer-checkbox',
                'customerDropdown',
                'customerDropdownText',
                'Select Customer'
            );
        });

        $(document).on('change', '.warehouse-checkbox', function() {
            updateDropdownText(
                '.warehouse-checkbox',
                'warehouseDropdown',
                'warehouseDropdownText',
                'Select Warehouse'
            );
        });

        // $(document).on('change', '.region-checkbox', function() {
        //     updateDropdownText(
        //         '.region-checkbox',
        //         'regionDropdown',
        //         'regionDropdownText',
        //         'Select Region'
        //     );
        // });

        $(document).on('change', '.payment-status-checkbox', function() {
            updateDropdownText(
                '.payment-status-checkbox',
                'paymentStatusDropdown',
                'paymentStatusDropdownText',
                'Select Status'
            );
        });

        $(document).on('change', '.customer-type-checkbox', function() {
            updateDropdownText(
                '.customer-type-checkbox',
                'customerTypeDropdown',
                'customerTypeDropdownText',
                'Select Type'
            );
        });

        $(document).on('change', '.invoice-no-checkbox', function() {
            updateDropdownText(
                '.invoice-no-checkbox',
                'invoiceNoDropdown',
                'invoiceNoDropdownText',
                'Select Invoice'
            );
        });

        $(document).on('change', '.po-no-checkbox', function() {
            updateDropdownText(
                '.po-no-checkbox',
                'poNoDropdown',
                'poNoDropdownText',
                'Select PO'
            );
        });

        $(document).on('change', '.appointment-date-checkbox', function() {
            updateDropdownText(
                '.appointment-date-checkbox',
                'appointmentDateDropdown',
                'appointmentDateDropdownText',
                'Select Date'
            );
        });

        $(document).on('change', '.sales-order-no-checkbox', function() {
            updateDropdownText(
                '.sales-order-no-checkbox',
                'salesOrderNoDropdown',
                'salesOrderNoDropdownText',
                'Select Sales Order No'
            );
        });

        /**
         * Reset Filter Button Click Handler
         */
        $(document).on('click', '#resetFilters', function(e) {
            e.preventDefault();

            // Clear all filter inputs
            $('#from_date').val('');
            $('#to_date').val('');
            $('#invoice_from_date').val('');
            $('#invoice_to_date').val('');
            $('#invoice_status').val('');
            $('.customer-checkbox').prop('checked', false);
            $('.warehouse-checkbox').prop('checked', false);
            // $('.region-checkbox').prop('checked', false);
            $('.payment-status-checkbox').prop('checked', false);
            $('.customer-type-checkbox').prop('checked', false);
            $('.invoice-no-checkbox').prop('checked', false);
            $('.po-no-checkbox').prop('checked', false);
            $('.appointment-date-checkbox').prop('checked', false);
            $('.sales-order-no-checkbox').prop('checked', false);

            // Redirect to base URL without filters
            window.location.href = '{{ route('customer-sales-sku') }}';
        });

        /**
         * Generate Excel Report Functionality
         */
        $('#generateExcelReport').on('click', function() {
            // Get current filter values
            var fromDate = $('#from_date').val();
            var toDate = $('#to_date').val();
            var invoiceFromDate = $('#invoice_from_date').val();
            var invoiceToDate = $('#invoice_to_date').val();
            var invoiceStatus = $('#invoice_status').val();
            var customerId = $('input[name="customer_id[]"]:checked').map(function() {
                return this.value;
            }).get();
            var warehouseId = $('input[name="warehouse_id[]"]:checked').map(function() {
                return this.value;
            }).get();
            // var region = $('input[name="region[]"]:checked').map(function() {
            //     return this.value;
            // }).get();
            var paymentStatus = $('input[name="payment_status[]"]:checked').map(function() {
                return this.value;
            }).get();
            var customerType = $('input[name="customer_type[]"]:checked').map(function() {
                return this.value;
            }).get();
            // var invoiceNo = $('input[name="invoice_no[]"]:checked').map(function() {
            //     return this.value;
            // }).get();
            var poNo = $('input[name="po_no[]"]:checked').map(function() {
                return this.value;
            }).get();
            var salesOrderNo = $('input[name="sales_order_no[]"]:checked').map(function() {
                return this.value;
            }).get();
            var appointmentDate = $('input[name="appointment_date[]"]:checked').map(function() {
                return this.value;
            }).get();

            // Build query parameters array
            var params = [];
            if (fromDate) params.push('from_date=' + encodeURIComponent(fromDate));
            if (toDate) params.push('to_date=' + encodeURIComponent(toDate));
            if (invoiceFromDate) params.push('invoice_from_date=' + encodeURIComponent(invoiceFromDate));
            if (invoiceToDate) params.push('invoice_to_date=' + encodeURIComponent(invoiceToDate));
            if (invoiceStatus) params.push('invoice_status[]=' + encodeURIComponent(invoiceStatus));
            if (customerId.length > 0) {
                customerId.forEach(function(val) {
                    params.push('customer_id[]=' + encodeURIComponent(val));
                });
            }
            if (warehouseId.length > 0) {
                warehouseId.forEach(function(val) {
                    params.push('warehouse_id[]=' + encodeURIComponent(val));
                });
            }
            // if (region.length > 0) {
            //     region.forEach(function(val) {
            //         params.push('region[]=' + encodeURIComponent(val));
            //     });
            // }
            if (paymentStatus.length > 0) {
                paymentStatus.forEach(function(val) {
                    params.push('payment_status[]=' + encodeURIComponent(val));
                });
            }
            if (customerType.length > 0) {
                customerType.forEach(function(val) {
                    params.push('customer_type[]=' + encodeURIComponent(val));
                });
            }
            // if (invoiceNo.length > 0) {
            //     invoiceNo.forEach(function(val) {
            //         params.push('invoice_no[]=' + encodeURIComponent(val));
            //     });
            // }
            if (poNo.length > 0) {
                poNo.forEach(function(val) {
                    params.push('po_no[]=' + encodeURIComponent(val));
                });
            }
            if (salesOrderNo.length > 0) {
                salesOrderNo.forEach(function(val) {
                    params.push('sales_order_no[]=' + encodeURIComponent(val));
                });
            }
            if (appointmentDate.length > 0) {
                appointmentDate.forEach(function(val) {
                    params.push('appointment_date[]=' + encodeURIComponent(val));
                });
            }

            // Construct download URL with filter parameters
            var queryString = params.length ? '?' + params.join('&') : '';
            var downloadUrl = '{{ route('customer.sales.history.excel1') }}' + queryString;

            // Show loading indicator
            var originalText = $(this).html();
            $(this).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Generating...');
            $(this).prop('disabled', true);

            // Trigger browser download
            window.location.href = downloadUrl;

            // Reset button after a short delay
            setTimeout(function() {
                $('#generateExcelReport').html(originalText);
                $('#generateExcelReport').prop('disabled', false);
            }, 2000);
        });

        /**
         * Generate PDF Report Functionality
         */
        $('#generatePdfReport').on('click', function() {
            // Get current filter values
            var fromDate = $('#from_date').val();
            var toDate = $('#to_date').val();
            var invoiceFromDate = $('#invoice_from_date').val();
            var invoiceToDate = $('#invoice_to_date').val();
            var customerId = $('input[name="customer_id[]"]:checked').map(function() {
                return this.value;
            }).get();
            // var region = $('input[name="region[]"]:checked').map(function() {
            //     return this.value;
            // }).get();
            var paymentStatus = $('input[name="payment_status[]"]:checked').map(function() {
                return this.value;
            }).get();
            var customerType = $('input[name="customer_type[]"]:checked').map(function() {
                return this.value;
            }).get();
            // var invoiceNo = $('input[name="invoice_no[]"]:checked').map(function() {
            //     return this.value;
            // }).get();
            var poNo = $('input[name="po_no[]"]:checked').map(function() {
                return this.value;
            }).get();
            var appointmentDate = $('input[name="appointment_date[]"]:checked').map(function() {
                return this.value;
            }).get();

            // Build query parameters array
            var params = [];
            if (fromDate) params.push('from_date=' + encodeURIComponent(fromDate));
            if (toDate) params.push('to_date=' + encodeURIComponent(toDate));
            if (invoiceFromDate) params.push('invoice_from_date=' + encodeURIComponent(invoiceFromDate));
            if (invoiceToDate) params.push('invoice_to_date=' + encodeURIComponent(invoiceToDate));
            if (customerId.length > 0) {
                customerId.forEach(function(val) {
                    params.push('customer_id[]=' + encodeURIComponent(val));
                });
            }
            // if (region.length > 0) {
            //     region.forEach(function(val) {
            //         params.push('region[]=' + encodeURIComponent(val));
            //     });
            // }
            if (paymentStatus.length > 0) {
                paymentStatus.forEach(function(val) {
                    params.push('payment_status[]=' + encodeURIComponent(val));
                });
            }
            if (customerType.length > 0) {
                customerType.forEach(function(val) {
                    params.push('customer_type[]=' + encodeURIComponent(val));
                });
            }
            // if (invoiceNo.length > 0) {
            //     invoiceNo.forEach(function(val) {
            //         params.push('invoice_no[]=' + encodeURIComponent(val));
            //     });
            // }
            if (poNo.length > 0) {
                poNo.forEach(function(val) {
                    params.push('po_no[]=' + encodeURIComponent(val));
                });
            }
            if (appointmentDate.length > 0) {
                appointmentDate.forEach(function(val) {
                    params.push('appointment_date[]=' + encodeURIComponent(val));
                });
            }

            // Construct download URL with filter parameters
            var queryString = params.length ? '?' + params.join('&') : '';
            var downloadUrl = '{{ route('customer.sales.history.pdf') }}' + queryString;

            // Show loading indicator
            var originalText = $(this).html();
            $(this).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Generating...');
            $(this).prop('disabled', true);

            // Trigger browser download
            window.location.href = downloadUrl;

            // Reset button after a short delay
            setTimeout(function() {
                $('#generatePdfReport').html(originalText);
                $('#generatePdfReport').prop('disabled', false);
            }, 2000);
        });

        /**
         * Initialize Bootstrap Tooltips
         */
        var tooltipTriggerList = [].slice.call(
            document.querySelectorAll('[data-bs-toggle="tooltip"]')
        );
        var tooltipList = tooltipTriggerList.map(function(tooltipTriggerEl) {
            return new bootstrap.Tooltip(tooltipTriggerEl);
        });
    });

    /**
     * View Customer Details Function
     */
    function viewCustomerDetails(customerId) {
        // Open customer detail page in new tab
        window.open(
            '{{ route('customer.detail', ':id') }}'.replace(':id', customerId),
            '_blank'
        );
    }
</script>
@endsection


