<?php

namespace App\Models;

class BankAccount extends BaseModel
{
    protected $table = 'bank_accounts';

    protected static ?string $auditModule = 'Bank';

    protected $hidden = ['secrets'];

    protected $casts = [
        'api_config' => 'array',
        'column_mapping' => 'array',
        'secrets' => 'encrypted:array',
        'is_active' => 'boolean',
    ];

    public function glAccount()
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }
}
