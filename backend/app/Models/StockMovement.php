<?php

namespace App\Models;

class StockMovement extends BaseModel
{
    protected $table = 'stock_movements';

    protected static ?string $auditModule = 'Stores';

    protected $casts = ['business_date' => 'date:Y-m-d'];

    public function item()
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }
}
