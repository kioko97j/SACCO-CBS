<?php

namespace App\Models;

class StandingOrder extends BaseModel
{
    protected $table = 'standing_orders';

    protected static ?string $auditModule = 'FOSA Savings';

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'last_run_date' => 'date',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    public function fromAccount()
    {
        return $this->belongsTo(Account::class, 'from_account_id');
    }
}
