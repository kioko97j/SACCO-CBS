<?php

namespace App\Models;

class BankReconciliation extends BaseModel
{
    protected $table = 'bank_reconciliations';

    protected static ?string $auditModule = 'Bank';

    protected $casts = [
        'statement_date' => 'date',
        'items' => 'array',
    ];

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }
}
