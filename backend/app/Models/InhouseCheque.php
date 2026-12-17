<?php

namespace App\Models;

class InhouseCheque extends BaseModel
{
    protected $table = 'inhouse_cheques';

    protected static ?string $auditModule = 'Cheques';

    protected $casts = ['printed_at' => 'datetime'];

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function account()
    {
        return $this->belongsTo(Account::class);
    }

    public function glAccount()
    {
        return $this->belongsTo(GlAccount::class);
    }

    public function bankAccount()
    {
        return $this->belongsTo(BankAccount::class);
    }
}
