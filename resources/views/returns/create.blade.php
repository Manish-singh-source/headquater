@extends('layouts.master')
@section('main-content')
@php
$module = $fixedModule ?? 'purchase'; $isPurchase = $module === 'purchase';
$edit = $editReturn ?? null;
$ev = fn ($key, $default = null) => old($key, $edit ? (($key === 'external_reference') ? ($isPurchase ? $edit->vendor_invoice_reference : $edit->external_reference) : ($edit->$key ?? $default)) : $default);
$editItems = $edit ? $edit->items->map(fn ($i) => ['sku' => $i->sku, 'quantity' => (float) ($isPurchase ? $i->quantity : $i->requested_quantity), 'condition' => $i->condition, 'reason' => $i->reason, 'rate' => $i->rate, 'gst_percent' => $i->gst_percent])->values() : collect();
$editRef = $edit ? ($isPurchase ? $edit->purchase_order_id : $edit->invoice_id) : null;
@endphp
<main class="main-wrapper"><div class="main-content">
<div class="d-flex justify-content-between mb-3">
    <h4>{{ $edit ? 'Edit '.$edit->return_number : 'New '.($isPurchase ? 'Purchase' : 'Sales').' Return' }}</h4>
    <a href="{{ $isPurchase ? route('purchase.returns.index') : route('sales.returns.index') }}" class="btn btn-light">Back</a>
</div>
@if($errors->any()) <div class="alert alert-danger"><ul class="mb-0 ps-3">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul></div> @endif
@if(session('error')) <div class="alert alert-danger">{{ session('error') }}</div> @endif

<form method="POST" action="{{ $edit ? route('returns.update', ['module' => $module, 'id' => $edit->id]) : route('returns.store') }}" id="returnForm">@csrf @if($edit) @method('PUT') @endif
<input type="hidden" name="module" id="module" value="{{ $module }}">
<div class="card mb-3"><div class="card-body"><div class="row g-3">
    <div class="col-md-3"><label class="form-label">Flow</label>
        <select name="source_type" id="sourceType" class="form-select">
            @php $srcSel = $ev('source_type'); @endphp
            @if(!$edit || $srcSel !== 'manual')@if($isPurchase)<option value="purchase_order" @selected($srcSel==='purchase_order')>Against Purchase Order</option><option value="vendor_invoice" @selected($srcSel==='vendor_invoice')>Against Vendor Invoice</option>@else<option value="invoice" @selected($srcSel==='invoice')>Against Sales Invoice</option>@endif @endif
            @if(!$edit || $srcSel === 'manual')<option value="manual" @selected($srcSel==='manual')>Direct Manual</option>@endif
        </select></div>

    <div class="col-md-5" id="referenceWrap"><label class="form-label">{{ $isPurchase ? 'Purchase Order' : 'Sales Invoice' }}</label>
        <select name="reference_id" id="reference" class="form-select"><option value="">Select</option>
        @if($isPurchase)@foreach($purchaseOrders as $po)@if(!$edit || $editRef == $po->id)<option value="{{ $po->id }}" @selected(old('reference_id', $editRef)==$po->id)>{{ $po->order_number ?? ('PO #'.$po->id) }} — {{ $po->vendor?->client_name }}</option>@endif @endforeach
        @else @foreach($invoices as $inv)@if(!$edit || $editRef == $inv->id)<option value="{{ $inv->id }}" @selected(old('reference_id', $editRef)==$inv->id)>{{ $inv->invoice_number }} — {{ $inv->customer?->client_name }}</option>@endif @endforeach @endif
        </select></div>

    @if($isPurchase)
    <div class="col-md-5" id="vinvWrap" style="display:none"><label class="form-label">Vendor Invoice No.</label>
        <select name="vendor_invoice_key" id="vinv" class="form-select" disabled><option value="">Select</option>
        @php $vinvSel = old('vendor_invoice_key', ($edit && $edit->source_type === 'vendor_invoice') ? $edit->purchase_order_id.'|'.$edit->vendor_invoice_reference : null); @endphp
        @foreach($vendorInvoices as $vi)@if(!$edit || $vinvSel === $vi['key'])<option value="{{ $vi['key'] }}" @selected($vinvSel === $vi['key'])>{{ $vi['text'] }}</option>@endif @endforeach
        </select></div>
    <div class="col-md-4" id="partyWrap"><label class="form-label">Vendor</label>
        <select name="vendor_id" id="party" class="form-select"><option value="">Select vendor</option>@foreach($vendors as $v)<option value="{{ $v->id }}" @selected($ev('vendor_id')==$v->id)>{{ $v->client_name }}</option>@endforeach</select></div>
    @else
    <div class="col-md-4" id="partyWrap"><label class="form-label">Customer</label>
        <select name="customer_id" id="party" class="form-select"><option value="">Select customer</option>@foreach($customers as $c)<option value="{{ $c->id }}" @selected($ev('customer_id')==$c->id)>{{ $c->client_name }}</option>@endforeach</select></div>
    @endif

    <div class="col-12" id="docInfo" style="display:none"><div class="alert alert-secondary mb-0 py-2" id="docInfoText"></div></div>

    <div class="col-md-3"><label class="form-label">{{ $isPurchase ? 'Source warehouse' : 'Receiving warehouse' }}</label>
        <select name="warehouse_id" id="warehouse" class="form-select" required><option value="">Select warehouse</option>@foreach($warehouses as $w)<option value="{{ $w->id }}" @selected($ev('warehouse_id')==$w->id)>{{ $w->name }}</option>@endforeach</select></div>
    <div class="col-md-3"><label class="form-label">Return date</label><input type="date" name="return_date" value="{{ old('return_date', $edit ? $edit->return_date?->format('Y-m-d') : date('Y-m-d')) }}" class="form-control" required></div>
    <div class="col-md-3"><label class="form-label"><span id="extRefLabel">{{ $isPurchase ? 'Vendor Invoice Number' : 'Sales Invoice Number' }}</span></label><input name="external_reference" id="extRef" placeholder="{{ $isPurchase ? 'Type vendor invoice number' : 'Type invoice number' }}" maxlength="255" value="{{ $ev('external_reference') }}" class="form-control"></div>
    <div class="col-md-3"><label class="form-label">Expected settlement</label>
        <select name="settlement_type" class="form-select">@foreach(['Credit Note','Replacement','Refund','No Settlement'] as $s)<option @selected($ev('settlement_type','No Settlement')===$s)>{{ $s }}</option>@endforeach</select></div>
    <div class="col-12"><label class="form-label">Main return reason</label><input name="main_reason" value="{{ $ev('main_reason') }}" class="form-control" required maxlength="255"></div>
</div></div></div>

{{-- Linked document lines --}}
<div class="card mb-3" id="linkedCard" style="display:none"><div class="card-header">Select items to return</div><div class="card-body">
    <div class="table-responsive"><table class="table table-sm align-middle" id="linkedTable"><thead><tr><th><input type="checkbox" id="pickAll" title="Select all"></th><th>SKU</th><th>Product</th><th class="text-end">{{ $isPurchase ? 'Received' : 'Invoiced' }}</th><th class="text-end">Already returned</th><th class="text-end">Remaining</th>@if($isPurchase)<th class="text-end">Warehouse stock</th>@endif<th style="width:110px">Return qty</th><th style="width:110px">Rate (₹)</th><th style="width:80px">GST %</th><th class="text-end">Amount (₹)</th><th style="width:130px">Condition</th><th>Line reason</th></tr></thead><tbody></tbody></table></div>
    <div class="text-end small mb-1" id="linkedTotals"></div>
    <small class="text-muted">Rate is taken from the {{ $isPurchase ? 'vendor PI / PO' : 'sales invoice' }} and can be changed. Tick a line to include it. Return quantity cannot exceed the remaining quantity{{ $isPurchase ? ' or the warehouse stock' : '' }}.</small>
</div></div>

{{-- Direct manual lines --}}
<div class="card mb-3" id="manualCard" style="display:none"><div class="card-header d-flex justify-content-between align-items-center flex-wrap gap-2">
    <span>Return items (Direct Manual)</span>
    <span class="d-flex gap-2 flex-wrap">
        <a class="btn btn-sm btn-outline-secondary" href="{{ $isPurchase ? route('purchase.returns.template') : route('sales.returns.template') }}">Sample Excel</a>
        <label class="btn btn-sm btn-outline-primary mb-0">Upload Excel / CSV<input type="file" id="excelInput" accept=".xlsx,.xls,.csv" hidden></label>
        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="collapse" data-bs-target="#pasteBox">Paste from Excel</button>
        <button type="button" id="addRow" class="btn btn-sm btn-primary">Add SKU</button>
    </span></div>
<div class="card-body">
    <div class="collapse mb-3" id="pasteBox"><textarea id="pasteArea" class="form-control" rows="4" placeholder="Paste rows copied from Excel: SKU [tab] Return Quantity [tab] Condition [tab] Line Reason [tab] Rate [tab] GST %"></textarea><button type="button" id="pasteApply" class="btn btn-sm btn-secondary mt-2">Add pasted rows</button></div>
    <div class="table-responsive"><table class="table table-sm align-middle" id="manualTable"><thead><tr><th>SKU</th><th>Product</th><th style="width:110px">Return qty</th><th style="width:110px">Rate (₹)</th><th style="width:80px">GST %</th><th class="text-end">Amount (₹)</th><th style="width:130px">Condition</th><th>Line reason</th>@if($isPurchase)<th class="text-end">Warehouse stock</th><th class="text-end">Reserved</th><th class="text-end">Available</th>@endif<th>Validation</th><th></th></tr></thead><tbody></tbody></table></div>
    <div class="text-end small mb-1" id="manualTotals"></div>
    <div id="manualSummary" class="small"></div>
</div></div>

@if(!$isPurchase)<div class="alert alert-info py-2">Submit means the goods have reached the warehouse: enter the quantity actually received. Stock changes after QC.</div>@endif
<div class="d-flex justify-content-end gap-2 mb-4"><button name="submit" value="draft" class="btn btn-outline-secondary">{{ $edit ? 'Save as Draft' : 'Save Draft' }}</button><button name="submit" value="approval" class="btn btn-primary">{{ $edit ? 'Save & Submit' : 'Submit' }}</button></div>
</form></div></main>

<style>.combo-wrap{position:relative}.combo-input{padding-right:2rem}.combo-arrow{position:absolute;right:.8rem;top:50%;transform:translateY(-50%);cursor:pointer;color:#495057;font-size:14px;line-height:1}.combo-menu{display:none;position:absolute;top:100%;left:0;right:0;z-index:1050;max-height:260px;overflow-y:auto;background:#fff;border:1px solid #86b7fe;border-top:0;border-radius:0 0 .375rem .375rem;box-shadow:0 6px 16px rgba(0,0,0,.15)}.combo-item{padding:.45rem .75rem;cursor:pointer;font-size:14px;border-bottom:1px solid #f1f3f5}.combo-item:hover,.combo-item.act{background:#e7f1ff}.combo-item.sel{font-weight:600}.combo-empty{padding:.6rem .75rem;color:#6c757d;font-size:14px}</style>
<script>
const EDIT_ID = {{ $edit ? $edit->id : 'null' }}, EDIT_ITEMS = @json($editItems), OLD_ITEMS = @json(old('items')), IS_PURCHASE = {{ $isPurchase ? 'true' : 'false' }}, CSRF = '{{ csrf_token() }}';
const URLS = {lines: IS_PURCHASE ? `{{ url('/returns/purchase-orders') }}/ID/lines` : `{{ url('/returns/invoices') }}/ID/lines`, vinvLines: IS_PURCHASE ? '{{ route('returns.vendor.invoice.lines') }}' : '', validate: `{{ route('returns.validate.rows') }}`, excel: `{{ route('returns.parse.excel') }}`};
const CONDITIONS = ['Good','Damaged','Expired','Defective'];
const $ = s => document.querySelector(s);
const vinv = $('#vinv'), source = $('#sourceType'), reference = $('#reference'), warehouse = $('#warehouse'), party = $('#party');
const linkedBody = $('#linkedTable tbody'), manualBody = $('#manualTable tbody'), submitBtns = document.querySelectorAll('button[name=submit]');
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const condSelect = (name, sel) => `<select name="${name}" class="form-select form-select-sm">${CONDITIONS.map(c => `<option ${c===sel?'selected':''}>${c}</option>`).join('')}</select>`;
let idx = 0, timer = null, linkedLoaded = false;
const money = n => (Math.round((+n || 0) * 100) / 100).toLocaleString('en-IN', {minimumFractionDigits: 2, maximumFractionDigits: 2});
const rateInputs = (i, rate, gst) => `<td><input type="number" name="items[${i}][rate]" class="form-control form-control-sm rate" min="0" step="0.01" value="${rate ?? ''}"></td><td><input type="number" name="items[${i}][gst_percent]" class="form-control form-control-sm gst" min="0" max="100" step="0.01" value="${gst ?? ''}"></td><td class="text-end amt">0.00</td>`;
function calcRows(body, onlyPicked) {
    let sub = 0, tax = 0;
    [...body.rows].forEach(tr => {
        const q = parseFloat(tr.querySelector('input[name$="[quantity]"]')?.value) || 0, r = parseFloat(tr.querySelector('.rate')?.value) || 0, g = parseFloat(tr.querySelector('.gst')?.value) || 0;
        const a = Math.round(q * r * 100) / 100;
        tr.querySelector('.amt').textContent = money(a);
        if (!onlyPicked || tr.querySelector('.pick')?.checked) { sub += a; tax += Math.round(a * g) / 100; }
    });
    return `Sub-total: <strong>₹${money(sub)}</strong> &nbsp; GST: <strong>₹${money(tax)}</strong> &nbsp; Return value: <strong>₹${money(sub + tax)}</strong>`;
}
function recalc() { $('#linkedTotals').innerHTML = calcRows(linkedBody, true); $('#manualTotals').innerHTML = calcRows(manualBody, false); }
document.addEventListener('input', e => { if (e.target.matches('.rate,.gst,input[name$="[quantity]"]')) { if (e.target.matches('.rate,.gst')) e.target.dataset.auto = ''; recalc(); } });
const isManual = () => source.value === 'manual';
const isVinv = () => IS_PURCHASE && source.value === 'vendor_invoice';
const activeRef = () => isVinv() ? vinv : reference;
const extRef = $('#extRef');
function lockExtRef(no) { if (no) { extRef.value = no; extRef.readOnly = true; } else if (extRef.readOnly) { extRef.value = ''; extRef.readOnly = false; } }

function applyMode() {
    const manual = isManual();
    $('#referenceWrap').style.display = (manual || isVinv()) ? 'none' : '';
    reference.disabled = manual || isVinv();
    if (IS_PURCHASE) { $('#vinvWrap').style.display = isVinv() ? '' : 'none'; vinv.disabled = !isVinv(); }
    if (!isVinv()) lockExtRef(null);
    // party is chosen by the user only for Direct Manual; linked flows take it from the document
    $('#partyWrap').style.display = manual ? '' : 'none';
    party.disabled = !manual;
    $('#manualCard').style.display = manual ? '' : 'none';
    $('#linkedCard').style.display = (!manual && linkedLoaded) ? '' : 'none';
    $('#docInfo').style.display = (!manual && linkedLoaded) ? '' : 'none';
    // inputs of the hidden section must not be submitted
    manualBody.querySelectorAll('input,select').forEach(e => e.disabled = !manual);
    linkedBody.querySelectorAll('tr').forEach(syncLinkedRow);
    if (manual && !manualBody.rows.length) addManual();
    if (manual) scheduleValidate(); else submitBtns.forEach(b => b.disabled = false);
}

/* ---------- linked document ---------- */
let loadSeq = 0;
async function loadLines(keepWarehouse) {
    const chosenWarehouse = keepWarehouse === true ? warehouse.value : '';
    const seq = ++loadSeq;
    linkedBody.innerHTML = ''; linkedLoaded = false;
    const ref = activeRef();
    if (!ref.value || isManual()) return applyMode();
    let url = URLS.lines.replace('ID', ref.value);
    if (isVinv()) { const [po, no] = ref.value.split('|'); url = URLS.vinvLines + '?po=' + encodeURIComponent(po) + '&invoice_no=' + encodeURIComponent(no) + (EDIT_ID ? '&exclude=' + EDIT_ID : ''); }
    else if (EDIT_ID) url += '?exclude=' + EDIT_ID;
    if (IS_PURCHASE && chosenWarehouse) url += (url.includes('?') ? '&' : '?') + 'warehouse_id=' + chosenWarehouse;
    const res = await fetch(url, {headers: {'Accept': 'application/json'}});
    if (!res.ok) { alert('Could not load document lines.'); return applyMode(); }
    const d = await res.json(); if (seq !== loadSeq) return; linkedLoaded = true;
    if (d.warehouse_id) warehouse.value = d.warehouse_id;
    if (isVinv()) lockExtRef(d.invoice_no);
    $('#docInfoText').innerHTML = isVinv() ? '<strong>Vendor:</strong> ' + esc(d.vendor) + ' &nbsp; <strong>Vendor invoice:</strong> ' + esc(d.invoice_no) + ' &nbsp; <strong>PO:</strong> ' + esc(d.po) + ' &nbsp; (only goods received on this invoice are listed)' : IS_PURCHASE ? 'Items below are loaded from the PO (received quantities).' : `<strong>Customer:</strong> ${esc(d.customer)} &nbsp; <strong>Sales Order:</strong> ${esc(d.sales_order || '—')} &nbsp; <strong>Warehouse:</strong> ${esc(d.warehouse || 'select below')}`;
    d.lines.forEach((l, i) => {
        // purchase: never more than what is left on the document AND physically free in the warehouse
        const max = l.available == null ? l.max : Math.min(l.max, l.available);
        linkedBody.insertAdjacentHTML('beforeend', `<tr data-max="${max}" class="${max < l.max ? 'table-warning' : ''}"><td><input type="checkbox" class="pick" ${max <= 0 ? 'disabled' : ''}></td>
        <td>${esc(l.sku)}<input type="hidden" name="items[${i}][sku]" value="${esc(l.sku)}"></td><td>${esc(l.name)}</td>
        <td class="text-end">${l.received}</td><td class="text-end">${l.returned}</td><td class="text-end">${l.max}</td>${IS_PURCHASE ? `<td class="text-end ${max < l.max ? 'text-danger fw-bold' : ''}">${l.available ?? '—'}</td>` : ''}
        <td><input type="number" name="items[${i}][quantity]" class="form-control form-control-sm" min="0.01" max="${max}" step="0.01" value="${max}" required></td>
        ${rateInputs(i, l.rate, l.gst)}
        <td>${condSelect(`items[${i}][condition]`, 'Good')}</td><td><input name="items[${i}][reason]" class="form-control form-control-sm" maxlength="255"></td></tr>`);
    });
    // edit mode / failed submit: tick the lines that were on the return and restore their values
    const prefill = OLD_ITEMS ? Object.values(OLD_ITEMS) : EDIT_ITEMS;
    if (prefill.length) linkedBody.querySelectorAll('tr').forEach(tr => {
        const sku = tr.querySelector('input[type=hidden]').value.toLowerCase(), m = prefill.find(p => String(p.sku).toLowerCase() === sku);
        if (!m) return;
        const pick = tr.querySelector('.pick'); if (pick.disabled) return; pick.checked = true;
        tr.querySelector('input[type=number]').value = m.quantity;
        if (m.rate != null && m.rate !== '') tr.querySelector('.rate').value = m.rate;
        if (m.gst_percent != null && m.gst_percent !== '') tr.querySelector('.gst').value = m.gst_percent;
        const c = tr.querySelector('select'); if (m.condition) c.value = m.condition;
        tr.querySelector('input[name$="[reason]"]').value = m.reason || '';
    });
    linkedBody.querySelectorAll('tr').forEach(syncLinkedRow);
    syncPickAll();
    applyMode();
    recalc();
}
function syncLinkedRow(tr) { const on = tr.querySelector('.pick').checked && !isManual(); tr.querySelectorAll('input:not(.pick),select').forEach(e => e.disabled = !on); tr.classList.toggle('table-active', on); }
const pickAll = document.getElementById('pickAll');
function syncPickAll() {
    const picks = [...linkedBody.querySelectorAll('.pick:not(:disabled)')];
    pickAll.disabled = picks.length === 0;
    pickAll.title = picks.length === 0 ? 'Nothing left to return on this document' : 'Select all';
    pickAll.checked = picks.length > 0 && picks.every(p => p.checked);
    pickAll.indeterminate = !pickAll.checked && picks.some(p => p.checked);
}
pickAll.addEventListener('change', () => {
    linkedBody.querySelectorAll('.pick:not(:disabled)').forEach(p => { p.checked = pickAll.checked; syncLinkedRow(p.closest('tr')); });
    syncPickAll(); recalc();
});
linkedBody.addEventListener('change', e => { if (e.target.classList.contains('pick')) { syncLinkedRow(e.target.closest('tr')); syncPickAll(); recalc(); } });

/* ---------- direct manual ---------- */
function addManual(item = {}) {
    const i = idx++;
    manualBody.insertAdjacentHTML('beforeend', `<tr><td><input name="items[${i}][sku]" class="form-control form-control-sm sku" value="${esc(item.sku)}" required></td><td class="pname text-muted small">—</td>
    <td><input type="number" name="items[${i}][quantity]" class="form-control form-control-sm" min="0.01" step="0.01" value="${esc(item.quantity)}" required></td>
    ${rateInputs(i, esc(item.rate), esc(item.gst_percent))}
    <td>${condSelect(`items[${i}][condition]`, CONDITIONS.find(c => c.toLowerCase() === String(item.condition || 'Good').toLowerCase()) || 'Good')}</td>
    <td><input name="items[${i}][reason]" class="form-control form-control-sm" maxlength="255" value="${esc(item.reason)}"></td>
    ${IS_PURCHASE ? '<td class="text-end cur">—</td><td class="text-end res">—</td><td class="text-end av">—</td>' : ''}
    <td class="vstat small">—</td><td><button type="button" class="btn btn-sm btn-outline-danger rm">×</button></td></tr>`);
}
$('#addRow').onclick = () => { addManual(); scheduleValidate(); };
manualBody.addEventListener('click', e => { if (e.target.classList.contains('rm')) { e.target.closest('tr').remove(); scheduleValidate(); recalc(); } });
manualBody.addEventListener('input', scheduleValidate);
manualBody.addEventListener('change', scheduleValidate);
warehouse.addEventListener('change', scheduleValidate);
party.addEventListener('change', () => { manualBody.querySelectorAll('.rate,.gst').forEach(e => { if (e.dataset.auto === '1') e.value = ''; }); scheduleValidate(); });

function scheduleValidate() { clearTimeout(timer); timer = setTimeout(validateManual, 350); }
async function validateManual() {
    if (!isManual()) return;
    const rows = [...manualBody.rows], items = rows.map(tr => ({sku: tr.querySelector('.sku').value, quantity: tr.querySelector('input[type=number]').value}));
    if (!items.length) { submitBtns.forEach(b => b.disabled = true); return; }
    const res = await fetch(URLS.validate, {method: 'POST', headers: {'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF}, body: JSON.stringify({module: '{{ $module }}', warehouse_id: warehouse.value || null, party_id: party.value || null, items})});
    if (!res.ok) return;
    const {rows: result} = await res.json(); let bad = 0;
    result.forEach((r, k) => {
        const tr = rows[k]; if (!tr) return;
        tr.querySelector('.pname').textContent = r.name || '—';
        // suggested rate / GST: filled only while the user has not typed their own value
        [['.rate', r.rate], ['.gst', r.gst]].forEach(([sel, v]) => { const el = tr.querySelector(sel); if (v != null && (el.value === '' || el.dataset.auto === '1')) { el.value = v; el.dataset.auto = '1'; } });
        if (IS_PURCHASE) { tr.querySelector('.cur').textContent = r.current ?? '—'; tr.querySelector('.res').textContent = r.reserved ?? '—'; tr.querySelector('.av').textContent = r.available ?? '—'; }
        tr.querySelector('.vstat').innerHTML = r.errors.length ? `<span class="text-danger">${r.errors.map(esc).join('<br>')}</span>` : '<span class="text-success">OK</span>';
        tr.classList.toggle('table-danger', r.errors.length > 0); bad += r.errors.length ? 1 : 0;
    });
    $('#manualSummary').innerHTML = bad ? `<span class="text-danger">${bad} row(s) need correction before the return can be saved.</span>` : '<span class="text-success">All rows valid.</span>';
    submitBtns.forEach(b => b.disabled = bad > 0);
    recalc();
}
$('#pasteApply').onclick = () => {
    const rows = $('#pasteArea').value.split(/\r?\n/).map(l => l.split('\t')).filter(c => c[0] && c[0].trim());
    if (manualBody.rows.length === 1 && !manualBody.querySelector('.sku').value) manualBody.innerHTML = '';
    rows.forEach(c => { if (/^sku/i.test(c[0].trim()) && isNaN(parseFloat(c[1]))) return; addManual({sku: c[0].trim(), quantity: (c[1] || '').trim(), condition: (c[2] || '').trim(), reason: (c[3] || '').trim(), rate: (c[4] || '').trim(), gst_percent: (c[5] || '').trim()}); });
    $('#pasteArea').value = ''; validateManual();
};
$('#excelInput').onchange = async e => {
    const f = e.target.files[0]; if (!f) return; const fd = new FormData(); fd.append('excel_file', f);
    const res = await fetch(URLS.excel, {method: 'POST', headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': CSRF}, body: fd}); const d = await res.json();
    e.target.value = ''; if (!res.ok) return alert(d.message || (d.errors && Object.values(d.errors)[0][0]) || 'Could not read the file.');
    if (manualBody.rows.length === 1 && !manualBody.querySelector('.sku').value) manualBody.innerHTML = '';
    d.items.forEach(addManual); validateManual();
};

// searchable dropdowns (type to filter, click to select)
// combobox: type to search AND open the full list with the arrow; the hidden <select> still carries the value
function makeSearchable(sel, hint) {
    const all = [...sel.options].filter(o => o.value !== '').map(o => ({value: o.value, text: o.text}));
    const wrap = document.createElement('div'), box = document.createElement('input'), menu = document.createElement('div'), arrow = document.createElement('span');
    wrap.className = 'combo-wrap'; box.type = 'text'; box.className = 'form-control combo-input'; box.placeholder = hint; box.autocomplete = 'off';
    menu.className = 'combo-menu'; arrow.className = 'combo-arrow'; arrow.innerHTML = '&#9662;';
    wrap.append(box, arrow, menu);
    sel.style.display = 'none'; sel.parentNode.insertBefore(wrap, sel);
    let active = -1, shown = [];
    const chosen = () => sel.options[sel.selectedIndex];
    const setText = () => { const c = chosen(); box.value = c && c.value !== '' ? c.text : ''; };
    const render = (filter) => {
        const q = (filter || '').trim().toLowerCase();
        shown = all.filter(o => !q || o.text.toLowerCase().includes(q));
        active = shown.findIndex(o => o.value === sel.value);
        menu.innerHTML = shown.length ? shown.map((o, i) => '<div class="combo-item' + (o.value === sel.value ? ' sel' : '') + (i === active ? ' act' : '') + '" data-i="' + i + '">' + esc(o.text) + '</div>').join('') : '<div class="combo-empty">No match found</div>';
    };
    const open = (filter) => { render(filter); menu.style.display = 'block'; const a = menu.querySelector('.act'); if (a) a.scrollIntoView({block: 'nearest'}); };
    const close = () => { menu.style.display = 'none'; setText(); };
    const choose = (o) => { if (sel.value !== o.value) { sel.value = o.value; sel.dispatchEvent(new Event('change')); } box.value = o.text; menu.style.display = 'none'; };
    const move = (d) => { if (!shown.length) return; active = (active + d + shown.length) % shown.length; menu.querySelectorAll('.combo-item').forEach((e, i) => e.classList.toggle('act', i === active)); menu.querySelector('.act')?.scrollIntoView({block: 'nearest'}); };
    box.addEventListener('focus', () => { box.select(); open(''); });
    box.addEventListener('click', () => { if (menu.style.display !== 'block') open(''); });
    box.addEventListener('input', () => { open(box.value); if (box.value === '' && sel.value !== '') { sel.value = ''; sel.dispatchEvent(new Event('change')); } });
    box.addEventListener('keydown', e => {
        if (e.key === 'ArrowDown') { e.preventDefault(); if (menu.style.display !== 'block') open(''); else move(1); }
        else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
        else if (e.key === 'Enter') { e.preventDefault(); const o = shown[active >= 0 ? active : 0]; if (menu.style.display === 'block' && o) choose(o); }
        else if (e.key === 'Escape') close();
    });
    arrow.addEventListener('mousedown', e => { e.preventDefault(); if (menu.style.display === 'block') close(); else { box.focus(); open(''); } });
    menu.addEventListener('mousedown', e => { const it = e.target.closest('.combo-item'); if (!it) return; e.preventDefault(); choose(shown[+it.dataset.i]); });
    box.addEventListener('blur', close);
    setText();
}
makeSearchable(reference, '{{ $isPurchase ? 'Search PO number or vendor…' : 'Search invoice number or customer…' }}');
if (vinv) makeSearchable(vinv, 'Type vendor invoice number or vendor…');
makeSearchable(party, '{{ $isPurchase ? 'Search vendor…' : 'Search customer…' }}');
source.onchange = () => { applyMode(); if (!isManual()) loadLines(); };
reference.onchange = () => loadLines();
if (vinv) vinv.onchange = () => loadLines();
if (IS_PURCHASE) warehouse.addEventListener('change', () => { if (!isManual() && activeRef().value) loadLines(true); });
applyMode();
const pre = OLD_ITEMS ? Object.values(OLD_ITEMS) : EDIT_ITEMS;
if (isManual() && pre.length) { manualBody.innerHTML = ''; pre.forEach(i => addManual(i)); }
if (isManual() && (EDIT_ITEMS.length || OLD_ITEMS)) { applyMode(); validateManual(); }
if (activeRef().value && !isManual()) loadLines();
$('#returnForm').addEventListener('submit', e => { if (!isManual() && !linkedBody.querySelector('.pick:checked')) { e.preventDefault(); alert('Select at least one item to return.'); } });
</script>
@endsection
