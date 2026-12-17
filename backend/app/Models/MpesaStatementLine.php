<?php

namespace App\Models;

class MpesaStatementLine extends BaseModel
{
    protected $table = 'mpesa_statement_lines';

    protected static ?string $auditModule = 'M-Pesa';

    protected $casts = [
        'statement_date' => 'date',
        'completion_time' => 'datetime',
    ];
}
