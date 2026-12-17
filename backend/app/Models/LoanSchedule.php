<?php

namespace App\Models;

class LoanSchedule extends BaseModel
{
    protected $table = 'loan_schedules';

    protected static ?string $auditModule = 'Loans';

    protected $casts = [
        'due_date' => 'date',
        'paid_date' => 'date',
        'interest_charged' => 'boolean',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }
}
