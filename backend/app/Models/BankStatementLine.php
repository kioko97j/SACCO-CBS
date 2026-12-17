<?php

namespace App\Models;

class BankStatementLine extends BaseModel
{
    protected $table = 'bank_statement_lines';

    protected static ?string $auditModule = 'Bank';

    protected $casts = [
        'transaction_date' => 'date',
    ];

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class, 'bank_account_id');
    }

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
