<?php

namespace App\Models;

class FixedDeposit extends BaseModel
{
    protected $table = 'fixed_deposits';

    protected static ?string $auditModule = 'Fixed Deposits';

    protected $casts = [
        'start_date' => 'date',
        'maturity_date' => 'date',
        'rate_overridden' => 'boolean',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    public function product()
    {
        return $this->belongsTo(FdProduct::class, 'fd_product_id');
    }
}
