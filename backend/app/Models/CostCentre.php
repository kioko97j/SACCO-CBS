<?php

namespace App\Models;

class CostCentre extends BaseModel
{
    protected $table = 'cost_centres';

    protected static ?string $auditModule = 'System Administration';

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
