@extends('layouts.master')
@section('main-content')
@php $qty = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.'); @endphp
<main class="main-wrapper"><div class="main-content">
    <div class="mb-3">
        <h4 class="mb-1">Unsellable Stock</h4>
        <small class="text-muted">Damaged / expired / defective goods. This stock is never counted as available for sale.</small>
    </div>
    @if(session('success')) <div class="alert alert-success">{{ session('success') }}</div> @endif
    @if($errors->any()) <div class="alert alert-danger"><ul class="mb-0 ps-3">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div> @endif

    <div class="card mb-3"><div class="card-body"><div class="table-responsive">
        <table class="table align-middle mb-0"><thead><tr><th>Warehouse</th><th>SKU</th><th>Product</th><th class="text-end">Unsellable</th><th class="text-end">Sellable</th><th style="min-width:340px">Action</th></tr></thead><tbody>
        @forelse($stocks as $stock)
            <tr>
                <td>{{ $stock->warehouse?->name }}</td>
                <td>{{ $stock->sku }}</td>
                <td>{{ $stock->product?->brand_title ?? $stock->product?->product_name }}</td>
                <td class="text-end"><strong>{{ $qty($stock->unsellable_quantity) }}</strong></td>
                <td class="text-end">{{ $qty($stock->available_quantity) }}</td>
                <td>
                    <form method="POST" action="{{ route('unsellable.stock.move') }}" class="d-flex gap-1" onsubmit="return confirm('Update this stock?')">@csrf
                        <input type="hidden" name="warehouse_id" value="{{ $stock->warehouse_id }}"><input type="hidden" name="sku" value="{{ $stock->sku }}">
                        <input type="number" name="quantity" class="form-control form-control-sm" style="width:90px" min="0.01" max="{{ max(0, $stock->unsellable_quantity - $stock->held) }}" step="0.01" placeholder="Qty" required>
                        <input name="remark" class="form-control form-control-sm" placeholder="Remark" maxlength="255" required>
                        <button class="btn btn-sm btn-outline-success text-nowrap" name="action" value="to_sellable">Move to sellable</button>
                    </form>
                </td>
            </tr>
        @empty
            <tr><td colspan="6" class="text-center text-muted">No unsellable stock.</td></tr>
        @endforelse
        </tbody></table>
    </div>
    </div></div>

    <div class="card"><div class="card-header">History (last 100)</div><div class="card-body"><div class="table-responsive">
        <table class="table table-sm mb-0"><thead><tr><th>Date</th><th>Warehouse</th><th>SKU</th><th>Movement</th><th class="text-end">Qty</th><th>Remark</th></tr></thead><tbody>
        @forelse($logs as $log)
            <tr><td>{{ $log->created_at?->format('d M Y H:i') }}</td><td>{{ $warehouses->firstWhere('id', $log->warehouse_id)?->name }}</td><td>{{ $log->sku }}</td><td>{{ $movements[$log->movement_type] }}</td><td class="text-end">{{ $qty(abs($log->quantity)) }}</td><td>{{ $log->remark }}</td></tr>
        @empty
            <tr><td colspan="6" class="text-center text-muted">No movements yet.</td></tr>
        @endforelse
        </tbody></table>
    </div></div></div>
</div></main>
@endsection
