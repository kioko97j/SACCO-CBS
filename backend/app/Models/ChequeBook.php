<?php

namespace App\Models;

class ChequeBook extends BaseModel
{
    protected $table = 'cheque_books';

    protected static ?string $auditModule = 'Cheques';

    protected $casts = ['issued_on' => 'date:Y-m-d'];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }
}
