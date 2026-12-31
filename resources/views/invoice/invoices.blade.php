@extends('layouts.master')
@section('main-content')
    <!--start main wrapper-->
    <main class="main-wrapper">
        <div class="main-content">
            <!--breadcrumb-->
            <div class="page-breadcrumb d-none d-sm-flex align-items-center justify-content-between mb-3">
                <div class="">
                    <nav aria-label="breadcrumb">
                        <ol class="breadcrumb mb-0 p-0">
                            <li class="breadcrumb-item"><a href="{{ route('invoices') }}"><i class="bx bx-home-alt"></i></a>
                            </li>
                            <li class="breadcrumb-item active" aria-current="page">Sales Order Invoices</li>
                        </ol>
                    </nav>
                </div>
            </div>

            @if (session('success'))
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    {{ session('success') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            @endif

            @if (session('error'))
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    {{ session('error') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            @endif

            <div class="card mt-4">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <div class="d-flex align-items-center gap-2">
                            <h5 class="mb-0">Invoice List</h5>
                            @if (request()->filled('invoice_no'))
                                <span class="badge bg-primary">
                                    Filter: {{ request('invoice_no') }}
                                </span>
                            @endif
                        </div>

                        <div class="d-flex align-items-center gap-2">
                            <button type="button" id="bulkInvoiceCancelBtn" class="btn btn-outline-danger btn-sm" disabled
                                data-bs-toggle="modal" data-bs-target="#bulkCancelInvoiceModal">
                                <i class="bx bx-x-circle me-1"></i>Cancel Selected <span id="bulkCancelCount"></span>
                            </button>
                            <button type="button" id="bulkInvoiceDeleteBtn" class="btn btn-outline-danger btn-sm" disabled
                                data-bs-toggle="modal" data-bs-target="#bulkDeleteInvoiceModal">
                                <i class="bx bx-trash me-1"></i>Delete Selected <span id="bulkDeleteCount"></span>
                            </button>
                            <form id="bulkInvoiceDownloadForm" action="{{ route('invoice.bulkDownload', request()->route('id')) }}" method="POST">
                                @csrf
                                <div id="selectedInvoiceIds"></div>
                                <button id="bulkInvoiceDownload" type="submit" class="btn btn-primary btn-sm" disabled>
                                    <i class="bx bx-download me-1"></i>Bulk Invoice Download
                                </button>
                            </form>
                            @if (request()->filled('invoice_no'))
                                <a href="{{ route('invoices.view', ['id' => request()->route('id')]) }}"
                                    class="btn btn-outline-secondary btn-sm">
                                    Clear
                                </a>
                            @endif
                        </div>

                    </div>
                    {{-- 
                    <div class="d-flex justify-content-end mb-3">
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            <a href="{{ route('invoice.bulk.template') }}" class="btn btn-sm btn-outline-primary d-inline-flex align-items-center gap-2">
                                <i class="bx bx-download"></i>
                                Download Template
                            </a>
                            <form action="{{ route('invoice.bulk.import') }}" method="POST" enctype="multipart/form-data" class="d-flex align-items-center gap-2">
                                @csrf
                                <input type="file" name="invoice_excel" accept=".xlsx,.xls,.csv" class="form-control form-control-sm" style="max-width: 260px;" required>
                                <button type="submit" class="btn btn-sm btn-primary d-inline-flex align-items-center gap-2">
                                    <i class="bx bx-upload"></i>
                                    Bulk Upload Excel
                                </button>
                            </form>
                        </div>
                    </div> 
                    --}}
                    <div class="customer-table">
                        <div class="table-responsive white-space-nowrap">
                            <table id="invoicesList" class="table table-striped table-hover">
                                <thead class="table-light">
                                    <tr>
                                        <th style="width:40px;"><input class="form-check-input" type="checkbox"
                                                id="selectAll"></th>
                                        <th>Sales&nbsp;Order&nbsp;ID</th>
                                        <th>Invoice&nbsp;No</th>
                                        <th>PO&nbsp;No</th>
                                        <th>Customer&nbsp;Name</th>
                                        <th>Warehouse</th>
                                        <th>Due&nbsp;Date</th>
                                        <th>Taxable&nbsp;Amount</th>
                                        <th>Tax&nbsp;Amount</th>
                                        <th>Total&nbsp;Amount</th>
                                        <th>Paid&nbsp;Amount</th>
                                        <th>Due&nbsp;Amount</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse ($invoices as $invoice)
                                        {{-- @php
                                        $taxAmount = 0;
                                        $totalAmount = 0;
                                        foreach ($invoice->details as $detail) {
                                            $taxAmount += (($detail->unit_price * $detail->quantity) * ($detail->tax / 100));
                                        }

                                        $totalAmount += ($invoice->total_amount + $taxAmount);
                                        
                                    @endphp --}}
                                        <tr>
                                                <td>
                                                    @if (! $invoice->isCancelled())
                                                        <input class="form-check-input invoice-select" type="checkbox"
                                                            value="{{ $invoice->id }}" aria-label="Select invoice {{ $invoice->invoice_number }}">
                                                    @endif
                                                </td>
                                            <td>{{ $invoice->salesOrder->order_number }}</td>
                                            <td>{{ $invoice->invoice_number }}
                                                @if ($invoice->isCancelled())
                                                    <span class="badge bg-danger">Cancelled</span>
                                                @endif
                                            </td>
                                            <td>{{ $invoice->po_number ?? 'N/A' }}</td>
                                            <td>{{ $invoice->customer->client_name ?? 'N/A' }}</td>
                                            <td>{{ $invoice->warehouse->name ?? 'All Warehouses' }}</td>
                                            <td>{{ $invoice->appointment?->appointment_date ?? 'N/A' }}</td>
                                            <td>₹{{ number_format($invoice->taxable_amount, 2) }}</td>
                                            <td>₹{{ number_format($invoice->tax_amount, 2) }}</td>
                                            <td>₹{{ number_format($invoice->total_amount, 2) }}</td>

                                            <td>₹{{ number_format($invoice->payments->sum('amount'), 2) }}</td>
                                            <td>₹{{ number_format($invoice->total_amount - $invoice->payments->sum('amount'), 2) }}
                                            </td>
                                            <td style="min-width: 180px;">
                                                <div class="btn-group" role="group" aria-label="Actions">
                                                    <a aria-label="anchor"
                                                        href="{{ route('invoices-details', $invoice->id) }}"
                                                        class="btn btn-icon btn-sm bg-primary-subtle me-1"
                                                        data-bs-toggle="tooltip" data-bs-original-title="View"
                                                        title="View Invoice Details">
                                                        <svg xmlns="http://www.w3.org/2000/svg" width="13"
                                                            height="13" viewBox="0 0 24 24" fill="none"
                                                            stroke="currentColor" stroke-width="2" stroke-linecap="round"
                                                            stroke-linejoin="round"
                                                            class="feather feather-eye text-primary">
                                                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path>
                                                            <circle cx="12" cy="12" r="3"></circle>
                                                        </svg>
                                                    </a>
                                                    @if (! $invoice->isCancelled())
                                                    <a aria-label="anchor"
                                                        href="{{ route('invoice.edit', $invoice->id) }}"
                                                        class="btn btn-icon btn-sm bg-warning-subtle me-1"
                                                        data-bs-toggle="tooltip" data-bs-original-title="Edit">
                                                        <svg xmlns="http://www.w3.org/2000/svg" width="13"
                                                            height="13" viewBox="0 0 24 24" fill="none"
                                                            stroke="currentColor" stroke-width="2" stroke-linecap="round"
                                                            stroke-linejoin="round"
                                                            class="feather feather-edit text-warning">
                                                            <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7">
                                                            </path>
                                                            <path
                                                                d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z">
                                                            </path>
                                                        </svg>
                                                    </a>
                                                    <button type="button"
                                                        class="btn btn-icon btn-sm bg-danger-subtle me-1 delete-invoice-btn"
                                                        data-bs-toggle="modal" data-bs-target="#deleteInvoiceModal"
                                                        data-action="{{ route('invoice.delete', $invoice->id) }}"
                                                        data-number="{{ $invoice->invoice_number }}"
                                                        data-blocked="{{ $invoice->einvoices->isNotEmpty() || $invoice->ewaybills->isNotEmpty() ? 'edoc' : ($invoice->payments->isNotEmpty() ? 'payment' : '') }}"
                                                        title="Delete">
                                                        <svg xmlns="http://www.w3.org/2000/svg" width="13" height="13"
                                                            viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                                            stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
                                                            class="feather feather-trash-2 text-danger">
                                                            <polyline points="3 6 5 6 21 6"></polyline>
                                                            <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6m3 0V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2"></path>
                                                            <line x1="10" y1="11" x2="10" y2="17"></line>
                                                            <line x1="14" y1="11" x2="14" y2="17"></line>
                                                        </svg>
                                                    </button>
                                                    @if (
                                                        !$invoice->appointment ||
                                                            !$invoice->appointment->appointment_date ||
                                                            !$invoice->appointment->pod ||
                                                            !$invoice->appointment->grn)
                                                        <a type="button" class="btn btn-icon btn-sm bg-success-subtle me-1"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#appointmentView-{{ $invoice->id }}"
                                                            title="Update Appointment / POD / GRN">
                                                            <img width="15" height="15"
                                                                src="https://img.icons8.com/ios/50/calendar--v1.png"
                                                                alt="calendar" />
                                                        </a>
                                                    @endif
                                                    @if (!$invoice->dns)
                                                        <a type="button" class="btn btn-icon btn-sm bg-success-subtle me-1"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#dnView-{{ $invoice->id }}"
                                                            title="Update Delivery Note">
                                                            <img width="15" height="15"
                                                                src="https://img.icons8.com/ios/50/document--v1.png"
                                                                alt="document" />
                                                        </a>
                                                    @endif
                                                    @if ($invoice->payments->sum('amount') < $invoice->total_amount)
                                                        <a type="button" class="btn btn-icon btn-sm bg-success-subtle me-1"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#paymentView-{{ $invoice->id }}"
                                                            title="Update Payment Details">
                                                            <img width="15" height="15"
                                                                src="https://img.icons8.com/ios/50/bank-card-back-side--v1.png"
                                                                alt="payment" />
                                                        </a>
                                                    @endif
                                                    @include('invoice.partials.modals', [
                                                        'invoice' => $invoice,
                                                    ])
                                                    @endif
                                                </div>    
                                            </td>

                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="11" class="text-center text-muted py-4">No invoices found for
                                                this sales order</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>
    <!--end main wrapper-->
    {{-- Bulk cancel invoices --}}
    <div class="modal fade" id="bulkCancelInvoiceModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form id="bulkCancelInvoiceForm" action="{{ route('invoice.bulkCancel') }}" method="POST"
                    data-double-confirm="All selected invoices will be cancelled.">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">Cancel <span id="bulkCancelModalCount">0</span> selected invoice(s)</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div id="bulkCancelIds"></div>
                        <div class="alert alert-warning py-2">
                            Invoices are not deleted. They stay with a "Cancelled" status. An invoice with an active
                            E-Way Bill / E-Invoice or a payment is skipped, and the rest are still cancelled.
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Reason <span class="text-danger">*</span></label>
                            <select name="cancel_reason" class="form-select" required>
                                <option value="">Select reason</option>
                                @foreach (['Wrong entry / data entry mistake', 'Wrong quantity or rate', 'Wrong customer / GSTIN', 'Duplicate invoice', 'Order cancelled by customer', 'Other'] as $reason)
                                    <option value="{{ $reason }}">{{ $reason }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Remarks</label>
                            <textarea name="cancel_remarks" class="form-control" rows="2" maxlength="1000"></textarea>
                        </div>
                        <div class="mb-2">
                            <label class="form-label d-block">Stock</label>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="stock_action" id="bulkStockReturn" value="return" checked>
                                <label class="form-check-label" for="bulkStockReturn">Return stock to warehouse</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="stock_action" id="bulkStockKeep" value="keep">
                                <label class="form-check-label" for="bulkStockKeep">Keep as dispatched (goods already with customer)</label>
                            </div>
                        </div>
                        <div class="mb-3" id="bulkCancelWarehouseBox">
                            <label class="form-label">Return stock to</label>
                            <select name="warehouse_id" class="form-select">
                                <option value="">Same warehouse it was dispatched from</option>
                                @foreach ($cancelWarehouses as $warehouse)
                                    <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-danger" id="bulkCancelSubmit">Cancel Invoices</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    {{-- Delete invoice --}}
    <div class="modal fade" id="deleteInvoiceModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form id="deleteInvoiceForm" method="POST" action=""
                    data-double-confirm="This invoice will be permanently deleted.">
                    @csrf
                    @method('DELETE')
                    <div class="modal-header">
                        <h5 class="modal-title">Delete invoice <span id="deleteInvoiceNumber"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="alert alert-danger py-2" id="deleteBlockedEdoc" style="display:none;">
                            An E-Invoice / E-Way Bill record exists for this invoice, so it cannot be deleted.
                            Cancel the E-Way Bill, then the E-Invoice, then use <b>Cancel Invoice</b>.
                        </div>
                        <div class="alert alert-danger py-2" id="deleteBlockedPayment" style="display:none;">
                            A payment is recorded on this invoice. Remove the payment before deleting.
                        </div>
                        <div class="alert alert-warning py-2">
                            The invoice, its lines, appointment and DN are removed for good. Stock is released as
                            chosen below. If this is the latest invoice, its number is used again by the next invoice.
                        </div>
                        <div id="deleteFormFields">
                            <div class="mb-3">
                                <label class="form-label">Reason <span class="text-danger">*</span></label>
                                <select name="delete_reason" class="form-select" required>
                                    <option value="">Select reason</option>
                                    @foreach (['Created by mistake', 'Wrong quantity or rate', 'Wrong customer / GSTIN', 'Duplicate invoice', 'Order cancelled by customer', 'Other'] as $reason)
                                        <option value="{{ $reason }}">{{ $reason }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="mb-3">
                                <label class="form-label">Remarks</label>
                                <textarea name="delete_remarks" class="form-control" rows="2" maxlength="1000"></textarea>
                            </div>
                            <div class="mb-2">
                                <label class="form-label d-block">Stock</label>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="stock_action" id="delStockReturn" value="return" checked>
                                    <label class="form-check-label" for="delStockReturn">Return stock to warehouse</label>
                                </div>
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="stock_action" id="delStockKeep" value="keep">
                                    <label class="form-check-label" for="delStockKeep">Keep as dispatched (goods already with customer)</label>
                                </div>
                            </div>
                            <div class="mb-3" id="deleteWarehouseBox">
                                <label class="form-label">Return stock to</label>
                                <select name="warehouse_id" class="form-select">
                                    <option value="">Same warehouse it was dispatched from</option>
                                    @foreach ($cancelWarehouses as $warehouse)
                                        <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-danger" id="deleteInvoiceSubmit">Delete Invoice</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    {{-- Bulk delete invoices --}}
    <div class="modal fade" id="bulkDeleteInvoiceModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form id="bulkDeleteInvoiceForm" action="{{ route('invoice.bulkDelete') }}" method="POST"
                    data-double-confirm="All selected invoices will be permanently deleted.">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">Delete <span id="bulkDeleteModalCount">0</span> selected invoice(s)</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div id="bulkDeleteIds"></div>
                        <div class="alert alert-danger py-2">
                            Selected invoices, their lines, appointment and DN are removed for good. An invoice with an
                            E-Invoice / E-Way Bill record or a payment is skipped, and the rest are still deleted.
                            They are deleted newest first, so the freed invoice numbers can be used again.
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Reason <span class="text-danger">*</span></label>
                            <select name="delete_reason" class="form-select" required>
                                <option value="">Select reason</option>
                                @foreach (['Created by mistake', 'Wrong quantity or rate', 'Wrong customer / GSTIN', 'Duplicate invoice', 'Order cancelled by customer', 'Other'] as $reason)
                                    <option value="{{ $reason }}">{{ $reason }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label">Remarks</label>
                            <textarea name="delete_remarks" class="form-control" rows="2" maxlength="1000"></textarea>
                        </div>
                        <div class="mb-2">
                            <label class="form-label d-block">Stock</label>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="stock_action" id="bulkDelStockReturn" value="return" checked>
                                <label class="form-check-label" for="bulkDelStockReturn">Return stock to warehouse</label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="stock_action" id="bulkDelStockKeep" value="keep">
                                <label class="form-check-label" for="bulkDelStockKeep">Keep as dispatched (goods already with customer)</label>
                            </div>
                        </div>
                        <div class="mb-3" id="bulkDeleteWarehouseBox">
                            <label class="form-label">Return stock to</label>
                            <select name="warehouse_id" class="form-select">
                                <option value="">Same warehouse it was dispatched from</option>
                                @foreach ($cancelWarehouses as $warehouse)
                                    <option value="{{ $warehouse->id }}">{{ $warehouse->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                        <button type="submit" class="btn btn-danger" id="bulkDeleteSubmit">Delete Invoices</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
@endsection

@section('script')
    <script>
        $(document).ready(function() {
            // DataTable is already initialized in master.blade.php for #example table
            // This script adds additional functionality
            var invoiceNo = @json(trim((string) request('invoice_no', '')));
            var table = $('#invoicesList').DataTable({
                stateSave: true,
            }).order([]);

            if (invoiceNo) {
                table.column(2).search(invoiceNo).draw();
            } else {
                table.draw();
            }

            // Export to Excel functionality
            $('#exportInvoices').on('click', function() {
                // Trigger the hidden Excel export button from DataTable
                table.button('.buttons-excel').trigger();
            });

            $('#deleteInvoiceModal').on('show.bs.modal', function(event) {
                var btn = $(event.relatedTarget);
                var blocked = btn.data('blocked');
                $('#deleteInvoiceForm').attr('action', btn.data('action'));
                $('#deleteInvoiceNumber').text(btn.data('number'));
                $('#deleteBlockedEdoc').toggle(blocked === 'edoc');
                $('#deleteBlockedPayment').toggle(blocked === 'payment');
                $('#deleteFormFields').toggle(!blocked);
                $('#deleteInvoiceSubmit').prop('disabled', !!blocked).text('Delete Invoice');
            });

            $('#deleteInvoiceForm input[name="stock_action"]').on('change', function() {
                $('#deleteWarehouseBox').toggle($('#delStockReturn').is(':checked'));
            });

            $('#deleteInvoiceForm').on('submit', function() {
                $('#deleteInvoiceSubmit').prop('disabled', true).text('Deleting...');
            });
            function updateBulkDownloadButton() {
                var selectedCount = $('#invoicesList tbody .invoice-select:checked').length;
                $('#bulkInvoiceDownload').prop('disabled', selectedCount === 0);
                $('#bulkInvoiceCancelBtn').prop('disabled', selectedCount === 0);
                $('#bulkInvoiceDeleteBtn').prop('disabled', selectedCount === 0);
                $('#bulkDeleteCount').text(selectedCount ? '(' + selectedCount + ')' : '');
                $('#bulkCancelCount').text(selectedCount ? '(' + selectedCount + ')' : '');
            }

            $('#bulkDeleteInvoiceModal').on('show.bs.modal', function() {
                var ids = $('#invoicesList tbody .invoice-select:checked').map(function() {
                    return this.value;
                }).get();
                var box = $('#bulkDeleteIds').empty();
                ids.forEach(function(id) {
                    $('<input>', { type: 'hidden', name: 'invoice_ids[]', value: id }).appendTo(box);
                });
                $('#bulkDeleteModalCount').text(ids.length);
            });

            $('#bulkDeleteInvoiceForm input[name="stock_action"]').on('change', function() {
                $('#bulkDeleteWarehouseBox').toggle($('#bulkDelStockReturn').is(':checked'));
            });

            $('#bulkDeleteInvoiceForm').on('submit', function(e) {
                if ($('#bulkDeleteIds input').length === 0) {
                    e.preventDefault();
                    return;
                }
                $('#bulkDeleteSubmit').prop('disabled', true).text('Deleting...');
            });
            $('#bulkCancelInvoiceModal').on('show.bs.modal', function() {
                var ids = $('#invoicesList tbody .invoice-select:checked').map(function() {
                    return this.value;
                }).get();
                var box = $('#bulkCancelIds').empty();
                ids.forEach(function(id) {
                    $('<input>', { type: 'hidden', name: 'invoice_ids[]', value: id }).appendTo(box);
                });
                $('#bulkCancelModalCount').text(ids.length);
            });

            $('input[name="stock_action"]', '#bulkCancelInvoiceForm').on('change', function() {
                $('#bulkCancelWarehouseBox').toggle($('#bulkStockReturn').is(':checked'));
            });

            $('#bulkCancelInvoiceForm').on('submit', function(e) {
                if ($('#bulkCancelIds input').length === 0) {
                    e.preventDefault();
                    return;
                }
                $('#bulkCancelSubmit').prop('disabled', true).text('Cancelling...');
            });

            $('#selectAll').on('change', function() {
                var isChecked = $(this).prop('checked');
                $('#invoicesList tbody .invoice-select').prop('checked', isChecked);
                updateBulkDownloadButton();
            });

            $('#invoicesList tbody').on('change', '.invoice-select', function() {
                var totalCheckboxes = $('#invoicesList tbody .invoice-select').length;
                var checkedCheckboxes = $('#invoicesList tbody .invoice-select:checked').length;
                $('#selectAll').prop('checked', totalCheckboxes > 0 && totalCheckboxes === checkedCheckboxes);
                updateBulkDownloadButton();
            });

            $('#bulkInvoiceDownloadForm').on('submit', function() {
                var selectedIds = $('#invoicesList tbody .invoice-select:checked').map(function() {
                    return this.value;
                }).get();
                var inputContainer = $('#selectedInvoiceIds').empty();

                selectedIds.forEach(function(id) {
                    $('<input>', { type: 'hidden', name: 'invoice_ids[]', value: id }).appendTo(inputContainer);
                });

                if (selectedIds.length === 0) {
                    return false;
                }
            });
        });
    </script>
@endsection






