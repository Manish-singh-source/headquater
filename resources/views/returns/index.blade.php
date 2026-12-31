@extends('layouts.master')
@section('main-content')
@php
    $only = $onlyModule ?? null;
    $badge = ['draft'=>'secondary','requested'=>'info','approved'=>'primary','dispatched'=>'warning','vendor_confirmed'=>'warning','received'=>'warning','qc_completed'=>'warning','completed'=>'success','cancelled'=>'danger'];
    $statusUrl = fn ($module, $id) => route('returns.status', ['module' => $module, 'id' => $id]);
    $cancelForm = fn ($module, $id) => '<form method="POST" action="'.route('returns.status', ['module' => $module, 'id' => $id]).'" class="d-inline" onsubmit="var r=prompt(\'Cancellation reason?\'); if(!r){return false;} this.cancel_reason.value=r; return true;">'.csrf_field().method_field('PATCH').'<input type="hidden" name="status" value="cancelled"><input type="hidden" name="cancel_reason"><button class="btn btn-sm btn-outline-danger">Cancel return</button></form>';
    $qty = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.');
@endphp
<main class="main-wrapper"><div class="main-content">
    <div class="d-flex justify-content-between align-items-center mb-3">
        <div>
            <h4 class="mb-1">{{ $only === 'purchase' ? 'Purchase Returns' : ($only === 'sales' ? 'Sales Returns' : 'Purchase / Sales Returns') }}</h4>
            <small class="text-muted">Stock moves only at dispatch (purchase) or QC (sales). Reference numbers can be added any time.</small>
        </div>
        <div class="d-flex gap-2">@if($only !== 'purchase')<a class="btn btn-outline-secondary" href="{{ route('unsellable.stock.index') }}">Unsellable Stock</a>@endif
        <a class="btn btn-primary" href="{{ $only === 'sales' ? route('sales.returns.create') : route('purchase.returns.create') }}"><i class="bi bi-plus-lg me-1"></i> New Return</a></div>
    </div>
    @if(session('success')) <div class="alert alert-success">{{ session('success') }}</div> @endif
    @if(session('error')) <div class="alert alert-danger">{{ session('error') }}</div> @endif
    @if($errors->any()) <div class="alert alert-danger mb-3"><ul class="mb-0 ps-3">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div> @endif

    <div class="card"><div class="card-body">
    <div class="mb-3"><input type="search" id="returnSearch" class="form-control" placeholder="Search return no., PO, vendor invoice no., sales invoice no., vendor / customer, warehouse…" autocomplete="off"></div>
    <ul class="nav nav-tabs" role="tablist">
        @if($only !== 'sales')<li class="nav-item"><button class="nav-link {{ $activeTab === 'purchase' ? 'active' : '' }}" data-bs-toggle="tab" data-bs-target="#purchaseReturns">Purchase Returns ({{ $purchaseReturns->count() }})</button></li>@endif
        @if($only !== 'purchase')<li class="nav-item"><button class="nav-link {{ $activeTab === 'sales' ? 'active' : '' }}" data-bs-toggle="tab" data-bs-target="#salesReturns">Sales Returns ({{ $salesReturns->count() }})</button></li>@endif
    </ul>
    <div class="tab-content pt-3">

    @if($only !== 'sales')
    <div class="tab-pane fade {{ $activeTab === 'purchase' ? 'show active' : '' }}" id="purchaseReturns"><div class="table-responsive">
    <table class="table align-middle"><thead><tr><th>Number</th><th>Flow / Reference</th><th>Vendor</th><th>Warehouse</th><th>Qty</th><th class="text-end">Value (₹)</th><th>Settlement</th><th>Status</th><th style="min-width:260px">Action</th></tr></thead><tbody>
    @forelse($purchaseReturns as $return)
        <tr>
            <td><a data-bs-toggle="collapse" href="#p{{ $return->id }}" role="button">{{ $return->return_number }}</a><br><small class="text-muted">{{ optional($return->return_date)->format('d M Y') }}</small></td>
            <td>@if($return->isManual())<span class="badge bg-dark">Direct Manual</span>@elseif($return->source_type === 'vendor_invoice')<span class="badge bg-info text-dark">Vendor Invoice</span> {{ $return->vendor_invoice_reference }}<br><small class="text-muted">PO {{ $return->purchaseOrder?->order_number ?? ('#'.$return->purchase_order_id) }}</small>@else <span class="badge bg-secondary">PO</span> {{ $return->purchaseOrder?->order_number ?? ('#'.$return->purchase_order_id) }}<br><small class="text-muted">{{ $return->vendor_invoice_reference }}</small>@endif</td>
            <td>{{ $return->vendor?->client_name ?? '—' }}</td>
            <td>{{ $return->warehouse?->name }}@if($return->isUnsellable())<br><span class="badge bg-danger">Unsellable stock</span>@endif</td>
            <td>{{ $qty($return->items->sum('quantity')) }}</td>
            <td class="text-end">{{ $return->total_amount !== null ? number_format($return->total_amount, 2) : '—' }}@if($return->tax_total)<br><small class="text-muted">incl. GST {{ number_format($return->tax_total, 2) }}</small>@endif</td>
            <td>{{ $return->settlement_type ?: 'No Settlement' }}@if($return->settlement_reference)<br><small class="text-muted">Ref: {{ $return->settlement_reference }}</small>@endif</td>
            <td><span class="badge bg-{{ $badge[$return->status] ?? 'secondary' }}">{{ ucwords(str_replace('_',' ',$return->status)) }}</span></td>
            <td>
            @if(in_array($return->status, ['draft','requested']))
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('purchase.returns.edit', $return->id) }}">Edit</a>
                <form method="POST" action="{{ $statusUrl('purchase',$return->id) }}" class="d-inline">@csrf @method('PATCH')<input type="hidden" name="status" value="approved"><button class="btn btn-sm btn-outline-primary">Submit</button></form>
                <form method="POST" action="{{ route('returns.destroy',['module'=>'purchase','id'=>$return->id]) }}" class="d-inline" onsubmit="return confirm('Delete this draft?')" @if($return->status !== 'draft') hidden @endif>@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger">Delete</button></form>
            @elseif($return->status === 'approved')
                <div class="mb-1"><a class="btn btn-sm btn-outline-secondary" href="{{ route('purchase.returns.edit', $return->id) }}">Edit</a> {!! $cancelForm('purchase',$return->id) !!}</div>
                <form method="POST" action="{{ $statusUrl('purchase',$return->id) }}" onsubmit="return confirm('Dispatch now? {{ $return->isUnsellable() ? 'Unsellable' : 'Warehouse' }} stock will be reduced.')">@csrf @method('PATCH')<input type="hidden" name="status" value="dispatched">
                    <button class="btn btn-sm btn-primary">Dispatch</button></form>
            @elseif($return->status === 'dispatched')
                <form method="POST" action="{{ $statusUrl('purchase',$return->id) }}" class="d-flex gap-1">@csrf @method('PATCH')<input type="hidden" name="status" value="vendor_confirmed"><button class="btn btn-sm btn-outline-success text-nowrap">Vendor confirmed</button></form>
            @elseif($return->status === 'vendor_confirmed')
                <form method="POST" action="{{ $statusUrl('purchase',$return->id) }}" class="d-flex gap-1">@csrf @method('PATCH')<input type="hidden" name="status" value="completed"><input type="hidden" name="settlement_reference" value="{{ $return->settlement_reference }}"><button class="btn btn-sm btn-success">Complete</button></form>
            @endif
            @if(!in_array($return->status, ['draft','requested','cancelled']))
                <a class="btn btn-sm btn-outline-secondary mt-1" target="_blank" href="{{ route('purchase.returns.challan',$return->id) }}">View / Print Challan</a>
                <button type="button" class="btn btn-sm btn-outline-secondary mt-1" data-bs-toggle="collapse" data-bs-target="#pd{{ $return->id }}">Add / edit details</button>
                <form method="POST" action="{{ route('returns.details', ['module' => 'purchase', 'id' => $return->id]) }}" class="collapse mt-2" id="pd{{ $return->id }}">@csrf @method('PATCH')
                    <div class="row g-1">
                        <div class="col-6"><input name="challan_reference" value="{{ $return->challan_reference }}" class="form-control form-control-sm" placeholder="Challan / transport ref"></div>
                        <div class="col-6"><input name="courier_reference" value="{{ $return->courier_reference }}" class="form-control form-control-sm" placeholder="Courier"></div>
                        @if($return->dispatched_at)<div class="col-6"><input type="date" name="dispatch_date" value="{{ $return->dispatch_date?->format('Y-m-d') }}" class="form-control form-control-sm" title="Dispatch date" required></div>@endif
                        <div class="col-6"><input name="vendor_confirmation_reference" value="{{ $return->vendor_confirmation_reference }}" class="form-control form-control-sm" placeholder="Vendor ref"></div>
                        <div class="col-6"><input name="settlement_reference" value="{{ $return->settlement_reference }}" class="form-control form-control-sm" placeholder="{{ $return->settlement_type ?: 'Settlement' }} reference"></div>
                        <div class="col-6"><button class="btn btn-sm btn-primary w-100">Save details</button></div>
                    </div></form>
            @endif
            </td>
        </tr>
        <tr class="collapse" id="p{{ $return->id }}"><td colspan="9" class="bg-light"><small><strong>Reason:</strong> {{ $return->main_reason }}@if($return->status === 'cancelled') &nbsp;|&nbsp; <span class="text-danger"><strong>Cancelled:</strong> {{ $return->cancel_reason }}</span>@endif @if($return->challan_reference) &nbsp;|&nbsp; <strong>Challan:</strong> {{ $return->challan_reference }} ({{ optional($return->dispatch_date)->format('d M Y') }})@endif</small>
            <table class="table table-sm mb-0 mt-2"><thead><tr><th>SKU</th><th>Product</th><th>Qty</th><th class="text-end">Rate</th><th class="text-end">GST %</th><th class="text-end">Value</th><th>Condition</th><th>Reason</th><th>Dispatched</th></tr></thead><tbody>
            @foreach($return->items as $item)<tr><td>{{ $item->sku }}</td><td>{{ $item->product_name }}</td><td>{{ $qty($item->quantity) }}</td><td class="text-end">{{ $item->rate !== null ? number_format($item->rate, 2) : '—' }}</td><td class="text-end">{{ $item->gst_percent !== null ? number_format($item->gst_percent, 2) : '—' }}</td><td class="text-end">{{ $item->total_amount !== null ? number_format($item->total_amount, 2) : '—' }}</td><td>{{ $item->condition }}</td><td>{{ $item->reason }}</td><td>{{ optional($item->dispatched_at)->format('d M Y H:i') ?? '—' }}</td></tr>@endforeach
            </tbody></table></td></tr>
    @empty
        <tr><td colspan="9" class="text-center text-muted">No purchase returns yet.</td></tr>
    @endforelse
    </tbody></table></div></div>
    @endif

    @if($only !== 'purchase')
    <div class="tab-pane fade {{ $activeTab === 'sales' ? 'show active' : '' }}" id="salesReturns"><div class="table-responsive">
    <table class="table align-middle"><thead><tr><th>Number</th><th>Flow / Reference</th><th>Customer</th><th>Warehouse</th><th>Qty</th><th class="text-end">Value (₹)</th><th>Settlement</th><th>Status</th><th style="min-width:300px">Action</th></tr></thead><tbody>
    @forelse($salesReturns as $return)
        <tr>
            <td><a data-bs-toggle="collapse" href="#s{{ $return->id }}" role="button">{{ $return->return_number }}</a><br><small class="text-muted">{{ optional($return->return_date)->format('d M Y') }}</small></td>
            <td>@if($return->isManual())<span class="badge bg-dark">Direct Manual</span>@else <span class="badge bg-secondary">Invoice</span> {{ $return->invoice?->invoice_number ?? ('#'.$return->invoice_id) }}@endif<br><small class="text-muted">{{ $return->external_reference }}</small></td>
            <td>{{ $return->customer?->client_name ?? '—' }}</td>
            <td>{{ $return->warehouse?->name }}</td>
            <td>{{ $qty($return->items->sum('requested_quantity')) }}@if($return->lr_number)<br><small class="text-muted">LR: {{ $return->lr_number }}</small>@endif @if($return->received_at)<br><small class="text-muted">Recv {{ $qty($return->items->sum('received_quantity')) }}</small>@endif</td>
            <td class="text-end">{{ $return->total_amount !== null ? number_format($return->total_amount, 2) : '—' }}@if($return->tax_total)<br><small class="text-muted">incl. GST {{ number_format($return->tax_total, 2) }}</small>@endif</td>
            <td>{{ $return->settlement_type ?: 'No Settlement' }}@if($return->settlement_reference)<br><small class="text-muted">Ref: {{ $return->settlement_reference }}</small>@endif</td>
            <td><span class="badge bg-{{ $badge[$return->status] ?? 'secondary' }}">{{ $return->status === 'received' ? 'QC Pending' : ucwords(str_replace('_',' ',$return->status)) }}</span></td>
            <td>
            @if(in_array($return->status, ['draft','requested']))
                <a class="btn btn-sm btn-outline-secondary" href="{{ route('sales.returns.edit', $return->id) }}">Edit</a>
                <form method="POST" action="{{ $statusUrl('sales',$return->id) }}" class="d-inline">@csrf @method('PATCH')<input type="hidden" name="status" value="approved"><button class="btn btn-sm btn-outline-primary">Submit</button></form>
                <form method="POST" action="{{ route('returns.destroy',['module'=>'sales','id'=>$return->id]) }}" class="d-inline" onsubmit="return confirm('Delete this draft?')" @if($return->status !== 'draft') hidden @endif>@csrf @method('DELETE')<button class="btn btn-sm btn-outline-danger">Delete</button></form>
            @elseif($return->status === 'received')
                <div class="mb-1"><a class="btn btn-sm btn-outline-secondary" href="{{ route('sales.returns.edit', $return->id) }}">Edit</a> {!! $cancelForm('sales',$return->id) !!}</div>
                <form method="POST" action="{{ $statusUrl('sales',$return->id) }}" onsubmit="return confirm('Save QC and complete this return? Stock will be updated.')">@csrf @method('PATCH')<input type="hidden" name="status" value="qc_completed">
                    <div class="d-flex gap-1 small text-muted mb-1"><span class="flex-grow-1">SKU</span><span style="width:90px">Sellable</span><span style="width:90px">Unsellable</span></div>
                    @foreach($return->items->where('received_quantity','>',0) as $item)<div class="d-flex gap-1 align-items-center mb-1 qc-row" data-received="{{ (float) $item->received_quantity }}"><span class="small flex-grow-1">{{ $item->sku }} <span class="text-muted">(recv {{ $qty($item->received_quantity) }})</span></span><input type="number" class="form-control form-control-sm qc-qty" style="width:90px" name="sellable[{{ $item->id }}]" value="{{ $qty($item->received_quantity) }}" min="0" max="{{ (float) $item->received_quantity }}" step="0.01" required><input type="number" class="form-control form-control-sm qc-qty" style="width:90px" name="unsellable[{{ $item->id }}]" value="0" min="0" max="{{ (float) $item->received_quantity }}" step="0.01" required></div>@endforeach
                    <button class="btn btn-sm btn-primary mt-1">Save QC &amp; Complete</button></form>
            @endif
            @if($return->received_at)<a class="btn btn-sm btn-outline-secondary mt-1" target="_blank" href="{{ route('sales.returns.receipt',$return->id) }}">View / Print Receipt</a>@endif
            @if(!in_array($return->status, ['draft','requested','cancelled']))
                <button type="button" class="btn btn-sm btn-outline-secondary mt-1" data-bs-toggle="collapse" data-bs-target="#sd{{ $return->id }}">Add / edit details</button>
                <form method="POST" action="{{ route('returns.details', ['module' => 'sales', 'id' => $return->id]) }}" class="collapse mt-2" id="sd{{ $return->id }}">@csrf @method('PATCH')
                    <div class="row g-1">
                        <div class="col-6"><input name="lr_number" value="{{ $return->lr_number }}" class="form-control form-control-sm" placeholder="LR number"></div>
                        <div class="col-6"><input name="courier_reference" value="{{ $return->courier_reference }}" class="form-control form-control-sm" placeholder="Courier"></div>
                        @if($return->received_at)<div class="col-6"><input type="date" name="received_date" value="{{ $return->received_date ? \Illuminate\Support\Carbon::parse($return->received_date)->format('Y-m-d') : $return->received_at->format('Y-m-d') }}" class="form-control form-control-sm" title="Received date" required></div>@endif
                        <div class="col-6"><input name="settlement_reference" value="{{ $return->settlement_reference }}" class="form-control form-control-sm" placeholder="{{ $return->settlement_type ?: 'Settlement' }} reference"></div>
                        <div class="col-6"><button class="btn btn-sm btn-primary w-100">Save details</button></div>
                    </div></form>
            @endif
            </td>
        </tr>
        <tr class="collapse" id="s{{ $return->id }}"><td colspan="9" class="bg-light"><small><strong>Reason:</strong> {{ $return->main_reason }}@if($return->status === 'cancelled') &nbsp;|&nbsp; <span class="text-danger"><strong>Cancelled:</strong> {{ $return->cancel_reason }}</span>@endif</small>
            <table class="table table-sm mb-0 mt-2"><thead><tr><th>SKU</th><th>Product</th><th>Requested</th><th>Received</th><th class="text-end">Rate</th><th class="text-end">GST %</th><th class="text-end">Value</th><th>Condition</th><th>Reason</th><th>Sellable</th><th>Unsellable</th></tr></thead><tbody>
            @foreach($return->items as $item)<tr><td>{{ $item->sku }}</td><td>{{ $item->product_name }}</td><td>{{ $qty($item->requested_quantity) }}</td><td>{{ $return->received_at ? $qty($item->received_quantity) : '—' }}</td><td class="text-end">{{ $item->rate !== null ? number_format($item->rate, 2) : '—' }}</td><td class="text-end">{{ $item->gst_percent !== null ? number_format($item->gst_percent, 2) : '—' }}</td><td class="text-end">{{ $item->total_amount !== null ? number_format($item->total_amount, 2) : '—' }}</td><td>{{ $item->condition }}</td><td>{{ $item->reason }}</td><td>{{ $item->qc_result ? $qty($item->sellable_quantity) : '—' }}</td><td>{{ $item->qc_result ? $qty($item->unsellable_quantity) : '—' }}@if($item->qc_result === 'scrap') <span class="text-muted">(scrapped)</span>@endif</td></tr>@endforeach
            </tbody></table></td></tr>
    @empty
        <tr><td colspan="9" class="text-center text-muted">No sales returns yet.</td></tr>
    @endforelse
    </tbody></table></div></div>
    @endif

    </div></div></div>
</div></main>
<script>
// QC: typing one side fills the other, so sellable + unsellable always equals received
document.addEventListener('input', e => {
    if (!e.target.classList.contains('qc-qty')) return;
    const row = e.target.closest('.qc-row'), other = [...row.querySelectorAll('.qc-qty')].find(i => i !== e.target);
    other.value = Math.max(0, Math.round((row.dataset.received - (parseFloat(e.target.value) || 0)) * 100) / 100);
});
document.getElementById('returnSearch').addEventListener('input', e => {
    const q = e.target.value.trim().toLowerCase();
    document.querySelectorAll('.tab-pane > .table-responsive > table > tbody > tr').forEach(tr => {
        if (tr.classList.contains('collapse')) return;            // detail rows follow their main row
        const hit = !q || tr.textContent.toLowerCase().includes(q) || (tr.nextElementSibling?.classList.contains('collapse') && tr.nextElementSibling.textContent.toLowerCase().includes(q));
        tr.style.display = hit ? '' : 'none';
        if (tr.nextElementSibling?.classList.contains('collapse') && !hit) tr.nextElementSibling.classList.remove('show');
    });
});
</script>
@endsection
