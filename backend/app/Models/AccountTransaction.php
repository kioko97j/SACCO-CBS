<?php

namespace App\Models;

class AccountTransaction extends BaseModel
{
    protected $table = 'account_transactions';

    protected static ?string $auditModule = 'Accounts';

    protected $casts = [
        'transaction_date' => 'date',
    ];

    public function account()
    {
        return $this->belongsTo(Account::class, 'account_id');
    }
}
