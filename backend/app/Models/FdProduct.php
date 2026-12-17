<?php

namespace App\Models;

class FdProduct extends BaseModel
{
    protected $table = 'fd_products';

    protected static ?string $auditModule = 'Fixed Deposits';

    protected $casts = [
        'terms' => 'array',
        'rate_matrix' => 'array',
        'allow_premature' => 'boolean',
        'non_members_allowed' => 'boolean',
        'is_active' => 'boolean',
    ];
}
