<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Services\StoresService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Module 23 Operations: inventory catalogue, stock receipts and issues. */
class StoresController extends Controller
{
    public function __construct(protected StoresService $svc) {}

    public function items(Request $r)
    {
        $q = InventoryItem::with('category:id,name', 'unit:id,name', 'supplier:id,name')->orderBy('name')
            ->when($r->query('inventory_category_id'), fn ($q, $v) => $q->where('inventory_category_id', $v))
            ->when($r->boolean('reorder'), fn ($q) => $q->whereColumn('quantity_on_hand', '<=', 'reorder_point'));
        $page = $this->paginate($q, $r, ['code', 'name'], 50);
        $page->getCollection()->transform(fn ($i) => $i->setAttribute('stock_value', money($i->quantity_on_hand * $i->average_cost))->setAttribute('needs_reorder', (float) $i->quantity_on_hand <= (float) $i->reorder_point));

        return $page;
    }

    protected function validated(Request $r, ?InventoryItem $i = null): array
    {
        return $r->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('inventory_items', 'code')->ignore($i?->id)], 'name' => 'required|string|max:120',
            'inventory_category_id' => 'required|exists:inventory_categories,id', 'package_type_id' => 'nullable|exists:package_types,id', 'unit_id' => 'nullable|exists:units_of_measure,id',
            'supplier_id' => 'nullable|exists:suppliers,id', 'stock_gl_id' => 'nullable|exists:gl_accounts,id', 'expense_gl_id' => 'nullable|exists:gl_accounts,id',
            'reorder_point' => 'nullable|numeric|min:0', 'max_order' => 'nullable|numeric|min:0', 'economic_order' => 'nullable|numeric|min:0', 'units_per_pack' => 'nullable|integer|min:1',
            'lead_days' => 'nullable|integer|min:0', 'is_active' => 'boolean',
        ]);
    }

    public function storeItem(Request $r)
    {
        $i = InventoryItem::create($this->validated($r));

        return response()->json(['message' => "Item {$i->code} added to the catalogue", 'item' => $i], 201);
    }

    public function updateItem(Request $r, InventoryItem $item)
    {
        $item->update($this->validated($r, $item));

        return $this->ok('Item updated');
    }

    public function movements(Request $r)
    {
        $q = StockMovement::with('item:id,code,name')->latest('id')
            ->when($r->query('inventory_item_id'), fn ($q, $v) => $q->where('inventory_item_id', $v))
            ->when($r->query('type'), fn ($q, $v) => $q->where('type', $v));

        return $this->paginate($q, $r, ['movement_no', 'reference']);
    }

    public function storeMovement(Request $r)
    {
        $d = $r->validate(['type' => 'required|in:receipt,issue', 'inventory_item_id' => 'required|exists:inventory_items,id', 'quantity' => 'required|numeric|min:0.01',
            'unit_cost' => 'required_if:type,receipt|nullable|numeric|min:0', 'supplier_id' => 'nullable|exists:suppliers,id', 'payment' => 'nullable|in:credit,paid',
            'payment_gl_id' => 'nullable|required_if:payment,paid|exists:gl_accounts,id', 'department_id' => 'nullable|exists:departments,id',
            'cost_centre_id' => 'nullable|exists:cost_centres,id', 'reference' => 'nullable|string|max:100', 'remarks' => 'nullable|string|max:255']);
        $item = InventoryItem::findOrFail($d['inventory_item_id']);
        $m = $d['type'] === 'receipt' ? $this->svc->receive($item, $d) : $this->svc->issue($item, $d);

        return $this->ok(ucfirst($d['type'])." {$m->movement_no} posted. {$item->name} on hand: {$m->balance_after}");
    }
}
