<?php

namespace App\Models;

class SavingsProduct extends BaseModel
{
    protected $table = 'savings_products';

    protected static ?string $auditModule = 'FOSA Savings';

    protected $casts = [
        'eligible_member_types' => 'array',
        'interest_tiers' => 'array',
        'withdrawal_limits' => 'array',
        'withdrawals_locked' => 'boolean',
        'allow_overdraft' => 'boolean',
        'self_open' => 'boolean',
        'is_default' => 'boolean',
        'is_active' => 'boolean',
    ];
}
