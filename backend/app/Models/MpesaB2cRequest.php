<?php

namespace App\Models;

class MpesaB2cRequest extends BaseModel
{
    protected $table = 'mpesa_b2c_requests';

    protected static ?string $auditModule = 'M-Pesa';

    protected $casts = [
        'result_raw' => 'array',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
