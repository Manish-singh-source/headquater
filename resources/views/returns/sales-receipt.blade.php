<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>Sales Return Receipt {{ $return->return_number }}</title>
<style>body{font-family:Arial,sans-serif;font-size:13px;margin:30px;color:#222}h2{margin:0 0 4px}table{width:100%;border-collapse:collapse;margin-top:14px}th,td{border:1px solid #444;padding:6px;text-align:left}.meta td{border:0;padding:3px 6px}.right{text-align:right}</style></head>
<body>
@php $logoPath = public_path('assets/images/logo-icon.png'); $logo = is_file($logoPath) ? 'data:image/png;base64,'.base64_encode(file_get_contents($logoPath)) : null; @endphp
<table class="brand" style="width:100%;border-collapse:collapse;margin:0 0 6px"><tr>
<td style="border:0;width:22%;padding:0">@if($logo)<img src="{{ $logo }}" alt="Inovizideas" style="height:80px;width:auto">@endif</td>
<td style="border:0;text-align:center;padding:0"><div style="font-size:18px;font-weight:bold">INOVIZIDEAS PVT. LTD.</div>
<div style="font-size:11px;line-height:1.5">BLDG.3 GALA.110 ARIHANT COMPLEX, KOPER BHIWANDI, THANE 421302, Maharashtra (MH-27), IN<br>Tel: +91 9004858507 &nbsp;|&nbsp; Email: accounts@inovizideas.com &nbsp;|&nbsp; GSTIN: 27AAGCI3319H1ZM</div></td>
<td style="border:0;width:22%;padding:0"></td></tr></table>
<hr style="border:0;border-top:2px solid #222;margin:0 0 8px">
@php $q = fn ($n) => rtrim(rtrim(number_format((float) $n, 2, '.', ''), '0'), '.'); @endphp
<h2>Sales Return Receipt / QC Note</h2>
<div>Return No: <strong>{{ $return->return_number }}</strong> @if($return->isManual())(Direct Manual)@endif &nbsp; Status: <strong>{{ ucwords(str_replace('_',' ',$return->status)) }}</strong></div>
<table class="meta"><tr>
<td style="width:50%"><strong>Customer</strong><br>{{ $return->customer?->client_name }}<br>{{ $return->customer?->billing_address }}<br>GST: {{ $return->customer?->gstin }}</td>
<td><strong>Receiving warehouse:</strong> {{ $return->warehouse?->name }}<br>
Invoice: {{ $return->invoice?->invoice_number ?? 'Not linked (Direct Manual)' }}<br>
Invoice number: {{ $return->external_reference ?: '—' }}<br>
Return date: {{ optional($return->return_date)->format('d M Y') }}<br>
Goods received: {{ optional($return->received_at)->format('d M Y H:i') }}<br>
@if($return->lr_number)LR number: <strong>{{ $return->lr_number }}</strong><br>@endif
@if($return->courier_reference)Courier: {{ $return->courier_reference }}<br>@endif
QC completed: {{ optional($return->qc_completed_at)->format('d M Y H:i') ?? '—' }}</td></tr>
<tr><td colspan="2">Main reason: {{ $return->main_reason }} &nbsp; | &nbsp; Settlement: <strong>{{ $return->settlement_type ?: 'No Settlement' }}</strong> @if($return->settlement_reference) &nbsp; Ref: <strong>{{ $return->settlement_reference }}</strong>@endif</td></tr></table>
<table><thead><tr><th>#</th><th>SKU</th><th>Product</th><th>Requested</th><th>Received</th><th class="right">Rate</th><th class="right">GST %</th><th class="right">Amount</th><th>Condition</th><th>Reason</th><th>QC result</th></tr></thead><tbody>
@foreach($return->items as $i => $item)<tr><td>{{ $i+1 }}</td><td>{{ $item->sku }}</td><td>{{ $item->product_name }}</td><td>{{ $q($item->requested_quantity) }}</td><td>{{ $q($item->received_quantity) }}</td><td class="right">{{ $item->rate !== null ? number_format($item->rate, 2) : '—' }}</td><td class="right">{{ $item->gst_percent !== null ? number_format($item->gst_percent, 2) : '—' }}</td><td class="right">{{ $item->line_amount !== null ? number_format($item->line_amount, 2) : '—' }}</td><td>{{ $item->condition }}</td><td>{{ $item->reason }}</td><td>@if(!$item->qc_result)Pending@elseif($item->qc_result === 'scrap')Scrap@else Sellable: {{ $q($item->sellable_quantity) }}<br>Unsellable: {{ $q($item->unsellable_quantity) }}@endif</td></tr>@endforeach
</tbody></table>
@if($return->total_amount !== null)<table class="meta" style="width:320px;margin-left:auto"><tr><td>Sub-total</td><td class="right">₹ {{ number_format($return->subtotal, 2) }}</td></tr><tr><td>GST</td><td class="right">₹ {{ number_format($return->tax_total, 2) }}</td></tr><tr><td><strong>Return value</strong></td><td class="right"><strong>₹ {{ number_format($return->total_amount, 2) }}</strong></td></tr></table>@endif
<br><br><table class="meta"><tr><td>Received by (sign)</td><td class="right">QC / Authorised by (sign)</td></tr></table>
</body></html>
