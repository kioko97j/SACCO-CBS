<?php

namespace App\Models;

class InventoryItem extends BaseModel
{
    protected $table = 'inventory_items';

    protected static ?string $auditModule = 'Stores';

    public function category()
    {
        return $this->belongsTo(InventoryCategory::class, 'inventory_category_id');
    }

    public function unit()
    {
        return $this->belongsTo(UnitOfMeasure::class, 'unit_id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }
}
