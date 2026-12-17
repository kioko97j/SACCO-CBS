<?php

namespace App\Models;

class WithdrawalNotice extends BaseModel
{
    protected $table = 'withdrawal_notices';

    protected static ?string $auditModule = 'Teller';

    protected $casts = ['notice_date' => 'date:Y-m-d', 'available_on' => 'date:Y-m-d', 'authorized_at' => 'datetime'];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}
