<?php

namespace App\Models;

class SalaryHead extends BaseModel
{
    protected $table = 'salary_heads';

    protected static ?string $auditModule = 'Human Resources';

    protected $casts = ['is_taxable' => 'boolean', 'is_active' => 'boolean'];
}
