<?php

namespace App\Models;

class ExternalCheque extends BaseModel
{
    protected $table = 'external_cheques';

    protected static ?string $auditModule = 'Cheques';

    protected $casts = ['received_date' => 'date:Y-m-d', 'maturity_date' => 'date:Y-m-d', 'banked_at' => 'datetime', 'cleared_at' => 'datetime'];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function type()
    {
        return $this->belongsTo(ChequeType::class, 'cheque_type_id');
    }
}
