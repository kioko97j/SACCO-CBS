<?php

namespace App\Models;

class Till extends BaseModel
{
    protected $table = 'tills';

    protected static ?string $auditModule = 'Teller';

    protected $casts = [
        'business_date' => 'date',
    ];

    public function branch()
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
