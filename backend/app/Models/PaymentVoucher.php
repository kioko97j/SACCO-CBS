<?php

namespace App\Models;

class PaymentVoucher extends BaseModel
{
    protected $table = 'payment_vouchers';

    protected static ?string $auditModule = 'General Ledger';

    protected $casts = [
        'voucher_date' => 'date',
    ];
}
