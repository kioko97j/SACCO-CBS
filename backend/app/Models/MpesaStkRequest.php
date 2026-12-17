<?php

namespace App\Models;

class MpesaStkRequest extends BaseModel
{
    protected $table = 'mpesa_stk_requests';

    protected static ?string $auditModule = 'M-Pesa';

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
