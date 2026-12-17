<?php

namespace App\Models;

class InventoryCategory extends BaseModel
{
    protected $table = 'inventory_categories';

    protected static ?string $auditModule = 'Stores';
}
