<?php

namespace App\Models;

class TillSession extends BaseModel
{
    protected $table = 'till_sessions';

    protected static ?string $auditModule = 'Teller';

    protected $casts = [
        'business_date' => 'date',
        'opening_denominations' => 'array',
        'closing_denominations' => 'array',
    ];

    public function till()
    {
        return $this->belongsTo(Till::class, 'till_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
