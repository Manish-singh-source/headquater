<?php

namespace App\Http\Controllers;

use App\Models\{PurchaseReturn, Warehouse, WarehouseStock, WarehouseStockLog};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Unsellable (damaged / expired / defective) stock. It never counts as available stock.
 * Way in: sales return QC.
 * Way out: back to sellable.
 */
class UnsellableStockController extends Controller
{
    private const MOVEMENTS = [
        'sales_return_unsellable' => 'In: sales return QC',
        'sellable_to_unsellable' => 'In: marked damaged',
        'unsellable_to_sellable' => 'Out: moved to sellable',
        'unsellable_scrap' => 'Out: scrapped',
        'purchase_return_dispatch_unsellable' => 'Out: returned to vendor',
    ];

    public function index()
    {
        $stocks = WarehouseStock::with(['warehouse', 'product'])->where('unsellable_quantity', '>', 0)->orderBy('warehouse_id')->orderBy('sku')->get();
        foreach ($stocks as $stock) {
            $stock->held = PurchaseReturn::unsellableHeld((int) $stock->warehouse_id, $stock->sku);
        }

        return view('returns.unsellable', [
            'stocks' => $stocks,
            'warehouses' => Warehouse::orderBy('name')->get(),
            'logs' => WarehouseStockLog::whereIn('movement_type', array_keys(self::MOVEMENTS))->latest('id')->limit(100)->get(),
            'movements' => self::MOVEMENTS,
        ]);
    }

    public function move(Request $request)
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(['to_sellable'])],
            'warehouse_id' => 'required|integer|exists:warehouses,id',
            'sku' => 'required|string|max:255',
            'quantity' => 'required|numeric|min:0.01',
            'remark' => 'required|string|max:255',
        ]);
        $qty = (float) $data['quantity'];

        DB::transaction(function () use ($data, $qty) {
            $stock = WarehouseStock::where('warehouse_id', $data['warehouse_id'])->where('sku', trim($data['sku']))->lockForUpdate()->first();
            if (!$stock) $this->fail("SKU {$data['sku']} has no stock in the selected warehouse.");

            $held = PurchaseReturn::unsellableHeld((int) $stock->warehouse_id, $stock->sku);
            $free = max(0, (float) $stock->unsellable_quantity - $held);
            if ($qty > $free) $this->fail("Only {$free} unsellable units of {$stock->sku} are free".($held > 0 ? " ({$held} are waiting to go back to a vendor)." : '.'));
            $stock->unsellable_quantity -= $qty;
            $stock->available_quantity += $qty;
            $stock->original_quantity += $qty;
            $stock->save();

            WarehouseStockLog::create([
                'warehouse_id' => $stock->warehouse_id, 'sku' => $stock->sku, 'block_quantity' => 0, 'quantity' => $qty,
                'movement_type' => 'unsellable_to_sellable', 'reference_type' => 'unsellable_stock', 'reference_id' => $stock->id,
                'reason' => 'Moved back to sellable', 'remark' => $data['remark'],
            ]);
        });

        return back()->with('success', 'Stock updated.');
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['quantity' => $message]);
    }
}
