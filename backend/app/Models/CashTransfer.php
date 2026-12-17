<?php

namespace App\Models;

class CashTransfer extends BaseModel
{
    protected $table = 'cash_transfers';

    protected static ?string $auditModule = 'Teller';

    protected $casts = [
        'denominations' => 'array',
    ];
}
