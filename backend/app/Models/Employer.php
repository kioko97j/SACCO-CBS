<?php

namespace App\Models;

class Employer extends BaseModel
{
    protected $table = 'employers';

    protected static ?string $auditModule = 'Check-off';

    protected $casts = [
        'schedule_format' => 'array',
        'deduction_codes' => 'array',
        'is_active' => 'boolean',
    ];

    public function members()
    {
        return $this->hasMany(Member::class, 'employer_id');
    }
}
