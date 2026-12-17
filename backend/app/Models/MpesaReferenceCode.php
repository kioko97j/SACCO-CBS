<?php

namespace App\Models;

class MpesaReferenceCode extends BaseModel
{
    protected $table = 'mpesa_reference_codes';

    protected static ?string $auditModule = 'M-Pesa';

    protected $casts = [
        'accept_mpesa' => 'boolean',
        'is_active' => 'boolean',
    ];
}
