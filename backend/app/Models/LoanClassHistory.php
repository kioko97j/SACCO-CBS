<?php

namespace App\Models;

class LoanClassHistory extends BaseModel
{
    protected $table = 'loan_class_history';

    protected static ?string $auditModule = 'Collections';

    protected $casts = [
        'date' => 'date',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }
}
