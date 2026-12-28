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
                            <li class="breadcrumb-item active" aria-current="page">E-Invoices List</li>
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
                        <h5 class="mb-0">E-Invoices List</h5>
                        <form id="bulkEInvoiceDownloadForm" action="{{ route('einvoices.bulkDownload') }}" method="POST">
                            @csrf
                            <div id="selectedEInvoiceIds"></div>
                            <button id="bulkEInvoiceDownload" type="submit" class="btn btn-primary btn-sm" disabled>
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
                                            <th style="width:40px;"><input class="form-check-input" type="checkbox" id="selectAllEInvoices" aria-label="Select all e-invoices" onclick="event.stopPropagation()"></th>
                                            <th>Sales&nbsp;Order&nbsp;ID</th>
                                            <th>Client&nbsp;Name</th>
                                            <th>Invoice&nbsp;No</th>
                                            <th>IRN&nbsp;No</th>
                                            <th>Invoice&nbsp;PDF</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                    @forelse ($eInvoice as $invoice)
                                        @php
                                            $invoiceNumber = $invoice->invoice->invoice_number ?? '';
                                            $invoiceNumberSort = (int) preg_replace('/\D+/', '', $invoiceNumber);
                                        @endphp
                                            <tr>
                                                <td>
                                                    @if ($invoice->einvoice_status === 'ACT')
                                                        <input class="form-check-input einvoice-select" type="checkbox"
                                                            value="{{ $invoice->id }}" aria-label="Select e-invoice {{ $invoice->invoice->invoice_number ?? $invoice->id }}">
                                                    @endif
                                                </td>
                                                <td>{{ $invoice->invoice->salesOrder->order_number ?? 'N/A' }}</td>
                                                <td>{{ $invoice->invoice->customer->client_name ?? 'N/A' }}</td>
                                                <td data-order="{{ $invoiceNumberSort }}">{{ $invoiceNumber ?: 'N/A' }}</td>
                                                <td>{{ $invoice->irn ?? 'N/A' }}</td>
                                                <td>
                                                    @if ($invoice->einvoice_status === 'ACT')
                                                        <a href="{{ route('invoice.downloadEInvoicePdf', $invoice->id) }}"
                                                            target="_blank"
                                                            class="btn btn-icon btn-sm bg-primary-subtle me-1">Download</a>
                                                    @else
                                                        <span class="badge bg-danger">Cancelled</span>
                                                    @endif
                                                </td>
                                                <td>
                                                    @if($invoice->einvoice_status)
                                                        <span class="badge {{ $invoice->einvoice_status == 'ACT' ? 'bg-success' : 'bg-danger' }}">
                                                            {{ ucfirst($invoice->einvoice_status) == 'ACT' ? 'Active' : 'Cancelled' }}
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
            var selectedEInvoiceIds = new Set();

            function getVisibleEInvoiceCheckboxes() {
                return $(table.rows({ page: 'current' }).nodes()).find('.einvoice-select');
            }

            function updateBulkDownloadButton() {
                $('#bulkEInvoiceDownload').prop('disabled', selectedEInvoiceIds.size === 0);
            }

            $('#selectAllEInvoices').on('change', function() {
                getVisibleEInvoiceCheckboxes().each(function() {
                    this.checked = $('#selectAllEInvoices').prop('checked');

                    if (this.checked) {
                        selectedEInvoiceIds.add(this.value);
                    } else {
                        selectedEInvoiceIds.delete(this.value);
                    }
                });

                updateBulkDownloadButton();
            });

            $('#example tbody').on('change', '.einvoice-select', function() {
                if (this.checked) {
                    selectedEInvoiceIds.add(this.value);
                } else {
                    selectedEInvoiceIds.delete(this.value);
                }

                var checkboxes = getVisibleEInvoiceCheckboxes();
                $('#selectAllEInvoices').prop('checked', checkboxes.length > 0 && checkboxes.filter(':checked').length === checkboxes.length);
                updateBulkDownloadButton();
            });

            table.on('draw', function() {
                $(table.rows().nodes()).find('.einvoice-select').each(function() {
                    this.checked = selectedEInvoiceIds.has(this.value);
                });

                var checkboxes = getVisibleEInvoiceCheckboxes();
                $('#selectAllEInvoices').prop('checked', checkboxes.length > 0 && checkboxes.filter(':checked').length === checkboxes.length);
                updateBulkDownloadButton();
            });

            $('#bulkEInvoiceDownloadForm').on('submit', async function(event) {
                event.preventDefault();

                var selectedIds = Array.from(selectedEInvoiceIds);
                var inputContainer = $('#selectedEInvoiceIds').empty();
                var button = $('#bulkEInvoiceDownload');
                var originalButtonHtml = button.html();

                $('<input>', {
                    type: 'hidden',
                    name: 'einvoice_ids',
                    value: JSON.stringify(selectedIds)
                }).appendTo(inputContainer);

                if (selectedIds.length === 0) {
                    return;
                }

                button.prop('disabled', true).html('<i class="bx bx-loader-alt bx-spin me-1"></i>Preparing ZIP...');

                try {
                    var response = await fetch(this.action, {
                        method: 'POST',
                        body: new FormData(this),
                        headers: { 'Accept': 'application/zip' }
                    });

                    if (!response.ok) {
                        throw new Error('The ZIP download could not be created.');
                    }

                    var blob = await response.blob();
                    var downloadUrl = URL.createObjectURL(blob);
                    var downloadLink = document.createElement('a');
                    var contentDisposition = response.headers.get('Content-Disposition') || '';
                    var fileNameMatch = contentDisposition.match(/filename="?([^";]+)"?/i);

                    downloadLink.href = downloadUrl;
                    downloadLink.download = fileNameMatch ? fileNameMatch[1] : 'E-Invoices.zip';
                    document.body.appendChild(downloadLink);
                    downloadLink.click();
                    downloadLink.remove();
                    URL.revokeObjectURL(downloadUrl);
                } catch (error) {
                    alert(error.message);
                } finally {
                    button.prop('disabled', false).html(originalButtonHtml);
                }
            });
        });
    </script>
@endsection
