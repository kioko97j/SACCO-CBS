<?php

namespace App\Models;

class LoanGuarantor extends BaseModel
{
    protected $table = 'loan_guarantors';

    protected static ?string $auditModule = 'Loans';

    protected $casts = [
        'responded_at' => 'datetime',
    ];

    public function loan()
    {
        return $this->belongsTo(Loan::class, 'loan_id');
    }

    public function guarantor()
    {
        return $this->belongsTo(Member::class, 'guarantor_member_id');
    }
}
