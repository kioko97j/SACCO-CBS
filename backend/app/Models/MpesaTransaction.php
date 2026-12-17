<?php

namespace App\Models;

class MpesaTransaction extends BaseModel
{
    protected $table = 'mpesa_transactions';

    protected static ?string $auditModule = 'M-Pesa';

    protected $casts = [
        'raw' => 'array',
        'trans_time' => 'datetime',
    ];

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }

    public function journal()
    {
        return $this->belongsTo(Journal::class, 'journal_id');
    }
}
