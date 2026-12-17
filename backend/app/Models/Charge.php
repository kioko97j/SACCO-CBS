<?php

namespace App\Models;

class Charge extends BaseModel
{
    protected $table = 'charges';

    protected static ?string $auditModule = 'Fees & Charges';

    protected $casts = [
        'tiers' => 'array',
        'excise_applicable' => 'boolean',
        'is_active' => 'boolean',
    ];

    public function incomeGl()
    {
        return $this->belongsTo(GlAccount::class, 'income_gl_id');
    }
}
