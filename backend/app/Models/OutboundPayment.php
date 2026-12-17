<?php

namespace App\Models;

class OutboundPayment extends BaseModel
{
    protected $table = 'outbound_payments';

    protected static ?string $auditModule = 'Bank';

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }
}
