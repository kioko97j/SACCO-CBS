<?php

namespace App\Models;

class FinancialPeriod extends BaseModel
{
    protected $table = 'financial_periods';

    protected static ?string $auditModule = 'General Ledger';

    protected $casts = [
        'start_date' => 'date',
        'end_date' => 'date',
        'closed_at' => 'datetime',
    ];
}
