<?php

namespace App\Models;

class LoanWriteoff extends BaseModel
{
    protected $table = 'loan_writeoffs';

    protected static ?string $auditModule = 'Collections';

    public function loan()
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }
}
