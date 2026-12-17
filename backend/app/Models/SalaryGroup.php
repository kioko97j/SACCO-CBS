<?php

namespace App\Models;

class SalaryGroup extends BaseModel
{
    protected $table = 'salary_groups';

    protected static ?string $auditModule = 'Human Resources';

    public function lines()
    {
        return $this->hasMany(SalaryGroupLine::class);
    }
}
