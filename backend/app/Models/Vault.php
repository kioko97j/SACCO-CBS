<?php

namespace App\Models;

class Vault extends BaseModel
{
    protected $table = 'vaults';

    protected static ?string $auditModule = 'Teller';

    protected $casts = [
        'custodians' => 'array',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }
}
