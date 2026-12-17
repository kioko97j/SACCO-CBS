<?php

namespace App\Models;

class Budget extends BaseModel
{
    protected $table = 'budgets';

    protected static ?string $auditModule = 'General Ledger';

    protected $casts = [
        'monthly_amounts' => 'array',
    ];

    public function glAccount()
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }
}
