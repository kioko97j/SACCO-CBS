<?php

namespace App\Models;

class AccountHold extends BaseModel
{
    protected $table = 'account_holds';

    protected static ?string $auditModule = 'FOSA Savings';

    protected $casts = [
        'released_at' => 'datetime',
    ];

    public function account()
    {
        return $this->belongsTo(Account::class, 'account_id');
    }
}
