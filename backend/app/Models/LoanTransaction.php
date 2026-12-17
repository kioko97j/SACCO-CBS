<?php

namespace App\Models;

class LoanTransaction extends BaseModel
{
    protected $table = 'loan_transactions';

    protected static ?string $auditModule = 'Loans';

    protected $casts = [
        'transaction_date' => 'date',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }
}
