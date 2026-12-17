<?php

namespace App\Models;

class LoanCollateral extends BaseModel
{
    protected $table = 'loan_collaterals';

    protected static ?string $auditModule = 'Loans';

    public function loan()
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }
}
