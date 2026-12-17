<?php

namespace App\Services;

use App\Exceptions\BusinessException;
use App\Models\InventoryItem;
use App\Models\StockMovement;
use App\Models\Supplier;
use Illuminate\Support\Facades\DB;

/**
 * Module 23: stores. Receipts raise stock at cost (weighted average) against the supplier
 * (credit) or a paying GL; issues expense stock at average cost to a department / cost centre.
 */
class StoresService
{
    public function __construct(protected PostingService $posting, protected NumberingService $numbers) {}

    protected function stockGl(InventoryItem $i): int|string
    {
        return $i->stock_gl_id ?: ($i->category?->stock_gl_id ?: '@stores_stock');
    }

    protected function expenseGl(InventoryItem $i): int|string
    {
        return $i->expense_gl_id ?: ($i->category?->expense_gl_id ?: '@stores_expense');
    }

    public function receive(InventoryItem $item, array $d): StockMovement
    {
        return DB::transaction(function () use ($item, $d) {
            $item = InventoryItem::with('category')->lockForUpdate()->findOrFail($item->id);
            $qty = (float) $d['quantity'];
            $cost = (float) $d['unit_cost'];
            $total = money($qty * $cost);
            $supplier = ! empty($d['supplier_id']) ? Supplier::find($d['supplier_id']) : null;
            $credit = ($d['payment'] ?? 'credit') === 'credit'
                ? ($supplier?->gl_account_id ?: '@trade_payables')
                : ($d['payment_gl_id'] ?? throw new BusinessException('Choose the GL account the purchase was paid from.'));
            $no = $this->numbers->next('stock_movement');
            $j = $this->posting->post(['narration' => "Stock receipt {$no}: {$qty} x {$item->name}".($supplier ? " from {$supplier->name}" : ''), 'source' => 'stores', 'type' => 'STK-IN', 'reference' => $d['reference'] ?? $no, 'lines' => [
                ['gl' => $this->stockGl($item), 'debit' => $total],
                ['gl' => $credit, 'credit' => $total],
            ]]);
            $onHand = (float) $item->quantity_on_hand;
            $avg = ($onHand * (float) $item->average_cost + $total) / max(0.0001, $onHand + $qty);
            $item->update(['quantity_on_hand' => $onHand + $qty, 'average_cost' => round($avg, 4)]);

            return StockMovement::create(['movement_no' => $no, 'inventory_item_id' => $item->id, 'type' => 'receipt', 'quantity' => $qty, 'unit_cost' => $cost, 'total' => $total,
                'supplier_id' => $supplier?->id, 'payment' => $d['payment'] ?? 'credit', 'payment_gl_id' => $d['payment_gl_id'] ?? null, 'reference' => $d['reference'] ?? null,
                'remarks' => $d['remarks'] ?? null, 'balance_after' => $onHand + $qty, 'journal_id' => $j->id, 'user_id' => staff_id(), 'business_date' => business_date()]);
        });
    }

    public function issue(InventoryItem $item, array $d): StockMovement
    {
        return DB::transaction(function () use ($item, $d) {
            $item = InventoryItem::with('category')->lockForUpdate()->findOrFail($item->id);
            $qty = (float) $d['quantity'];
            if ($qty > (float) $item->quantity_on_hand) {
                throw new BusinessException("Only {$item->quantity_on_hand} of {$item->name} in stock.");
            }
            $total = money($qty * (float) $item->average_cost);
            $no = $this->numbers->next('stock_movement');
            $j = $total > 0 ? $this->posting->post(['narration' => "Stock issue {$no}: {$qty} x {$item->name}", 'source' => 'stores', 'type' => 'STK-OUT', 'reference' => $d['reference'] ?? $no, 'lines' => [
                ['gl' => $this->expenseGl($item), 'debit' => $total, 'cost_centre_id' => $d['cost_centre_id'] ?? null],
                ['gl' => $this->stockGl($item), 'credit' => $total],
            ]]) : null;
            $left = (float) $item->quantity_on_hand - $qty;
            $item->update(['quantity_on_hand' => $left]);

            return StockMovement::create(['movement_no' => $no, 'inventory_item_id' => $item->id, 'type' => 'issue', 'quantity' => -$qty, 'unit_cost' => $item->average_cost, 'total' => $total,
                'department_id' => $d['department_id'] ?? null, 'cost_centre_id' => $d['cost_centre_id'] ?? null, 'reference' => $d['reference'] ?? null, 'remarks' => $d['remarks'] ?? null,
                'balance_after' => $left, 'journal_id' => $j?->id, 'user_id' => staff_id(), 'business_date' => business_date()]);
        });
    }
}
