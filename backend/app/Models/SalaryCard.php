<?php

namespace App\Models;

class SalaryCard extends BaseModel
{
    protected $table = 'salary_cards';

    protected static ?string $auditModule = 'Human Resources';

    protected $casts = ['tax_exempt' => 'boolean', 'is_locked' => 'boolean'];

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function group()
    {
        return $this->belongsTo(SalaryGroup::class, 'salary_group_id');
    }
}
