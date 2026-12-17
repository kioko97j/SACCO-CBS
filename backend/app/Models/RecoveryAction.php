<?php

namespace App\Models;

class RecoveryAction extends BaseModel
{
    protected $table = 'recovery_actions';

    protected static ?string $auditModule = 'Collections';

    protected $casts = [
        'promise_date' => 'date',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }

    public function officer()
    {
        return $this->belongsTo(User::class, 'officer_id');
    }
}
