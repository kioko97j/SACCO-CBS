<?php

namespace App\Models;

class TransactionType extends BaseModel
{
    protected $table = 'transaction_types';

    protected static ?string $auditModule = 'General Ledger';

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
