<?php

namespace App\Models;

class TellerTransaction extends BaseModel
{
    protected $table = 'teller_transactions';

    protected static ?string $auditModule = 'Teller';

    protected $casts = [
        'denominations' => 'array',
        'large_cash_flag' => 'boolean',
        'business_date' => 'date',
    ];

    public function till()
    {
        return $this->belongsTo(Till::class, 'till_id');
    }

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
