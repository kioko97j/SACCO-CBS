<?php

namespace App\Models;

class DepositProduct extends BaseModel
{
    protected $table = 'deposit_products';

    protected static ?string $auditModule = 'BOSA Deposits';

    protected $casts = [
        'track_arrears' => 'boolean',
        'allow_lump_sum' => 'boolean',
        'exit_offset_order' => 'array',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];
}
