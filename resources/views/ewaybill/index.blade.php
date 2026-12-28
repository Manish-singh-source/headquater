@extends('layouts.master')
@section('main-content')
    <main class="main-wrapper">
        <div class="main-content">
            <div class="page-breadcrumb d-none d-sm-flex align-items-center justify-content-between mb-3">
                <div class="">
                    <nav aria-label="breadcrumb">
                        <ol class="breadcrumb mb-0 p-0">
                            <li class="breadcrumb-item"><a href="{{ route('index') }}"><i class="bx bx-home-alt"></i></a>
                            </li>
                            <li class="breadcrumb-item active" aria-current="page">E-Way Bill List</li>
                        </ol>
                    </nav>
                </div>
            </div>

            @if(session('success'))
                <div class="alert alert-success alert-dismissible fade show" role="alert">
                    {{ session('success') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            @endif

            @if(session('error'))
                <div class="alert alert-danger alert-dismissible fade show" role="alert">
                    {{ session('error') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            @endif

            <div class="card mt-4">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h5 class="mb-0">E-Way Bill List</h5>
                        <form id="bulkEWayBillDownloadForm" action="{{ route('ewaybill.bulkDownload') }}" method="POST">
                            @csrf
                            <div id="selectedEWayBillIds"></div>
                            <button id="bulkEWayBillDownload" type="submit" class="btn btn-primary btn-sm" disabled>
                                <i class="bx bx-download me-1"></i>Download Selected in ZIP
                            </button>
                        </form>
                    </div>
                    <div class="tab-content">
                        <div class="tab-pane fade show active" id="sales-order" role="tabpanel" aria-labelledby="sales-order-tab">
                            <div class="table-responsive white-space-nowrap">
                                <table id="example" class="table table-striped table-hover">
                                    <thead class="table-light">
                                        <tr>
                                            <th style="width:40px;"><input class="form-check-input" type="checkbox" id="selectAllSales" aria-label="Select all e-way bills" onclick="event.stopPropagation()"></th>
                                            <th>Sales&nbsp;Order&nbsp;ID</th>
                                            <th>Client&nbsp;Name</th>
                                            <th>Invoice&nbsp;No</th>
                                            <th>E-Way&nbsp;Bill&nbsp;No</th>
                                            <th>Invoice&nbsp;PDF</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    @forelse ($eWayBill as $ewaybill)
                                        @php
                                            $invoiceNumber = $ewaybill->invoice->invoice_number ?? '';
                                            $invoiceNumberSort = (int) preg_replace('/\D+/', '', $invoiceNumber);
                                        @endphp
                                            <tr>
                                                <td>
                                                    @if ($ewaybill->ewaybill_status === 'ACT' && $ewaybill->ewaybill_pdf)
                                                        <input class="form-check-input ewaybill-select" type="checkbox"
                                                            value="{{ $ewaybill->id }}" aria-label="Select e-way bill {{ $ewaybill->ewb_no ?? $ewaybill->id }}">
                                                    @endif
                                                </td>
                                                <td>{{ $ewaybill->invoice->salesOrder->order_number ?? 'N/A' }}</td>
                                                <td>{{ $ewaybill->invoice->customer->client_name ?? 'N/A' }}</td>
                                                <td data-order="{{ $invoiceNumberSort }}">{{ $invoiceNumber ?: 'N/A' }}</td>
                                                <td>{{ $ewaybill->ewb_no ?? 'N/A' }}</td>
                                                <td>
                                                    @if ($ewaybill->ewaybill_status === 'ACT')
                                                        <a href="{{ route('invoice.downloadEWayBillPdf', $ewaybill->id) }}"
                                                            target="_blank"
                                                            class="btn btn-icon btn-sm bg-primary-subtle me-1">Download</a>
                                                    @else
                                                        <span class="badge bg-danger">Cancelled</span>
                                                    @endif
                                                </td>
                                                <td>
                                                    @if($ewaybill->ewaybill_status)
                                                        <span class="badge {{ $ewaybill->ewaybill_status == 'ACT' ? 'bg-success' : 'bg-danger' }}">
                                                            {{ ucfirst($ewaybill->ewaybill_status) == 'ACT' ? 'Active' : 'Cancelled' }}
                                                        </span>
                                                    @else
                                                        <span class="badge bg-secondary">N/A</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="7" class="text-center text-muted py-4">No sales order invoices found</td>
                                            </tr>
                                        @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>
@endsection

@section('script')
    <script>
        $(document).ready(function() {
            var table = $('#example').DataTable({
                order: [[3, 'desc']]
            });
            var selectedEWayBillIds = new Set();

            function getVisibleEWayBillCheckboxes() {
                return $(table.rows({ page: 'current' }).nodes()).find('.ewaybill-select');
            }

            function updateBulkDownloadButton() {
                $('#bulkEWayBillDownload').prop('disabled', selectedEWayBillIds.size === 0);
            }

            $('#selectAllSales').on('change', function() {
                getVisibleEWayBillCheckboxes().each(function() {
                    this.checked = $('#selectAllSales').prop('checked');

                    if (this.checked) {
                        selectedEWayBillIds.add(this.value);
                    } else {
                        selectedEWayBillIds.delete(this.value);
                    }
                });

                updateBulkDownloadButton();
            });

            $('#example tbody').on('change', '.ewaybill-select', function() {
                if (this.checked) {
                    selectedEWayBillIds.add(this.value);
                } else {
                    selectedEWayBillIds.delete(this.value);
                }

                var checkboxes = getVisibleEWayBillCheckboxes();
                $('#selectAllSales').prop('checked', checkboxes.length > 0 && checkboxes.filter(':checked').length === checkboxes.length);
                updateBulkDownloadButton();
            });

            table.on('draw', function() {
                $(table.rows().nodes()).find('.ewaybill-select').each(function() {
                    this.checked = selectedEWayBillIds.has(this.value);
                });

                var checkboxes = getVisibleEWayBillCheckboxes();
                $('#selectAllSales').prop('checked', checkboxes.length > 0 && checkboxes.filter(':checked').length === checkboxes.length);
                updateBulkDownloadButton();
            });

            $('#bulkEWayBillDownloadForm').on('submit', function() {
                var selectedIds = Array.from(selectedEWayBillIds);
                var inputContainer = $('#selectedEWayBillIds').empty();

                selectedIds.forEach(function(id) {
                    $('<input>', { type: 'hidden', name: 'ewaybill_ids[]', value: id }).appendTo(inputContainer);
                });

                return selectedIds.length > 0;
            });
        });
    </script>
@endsection
