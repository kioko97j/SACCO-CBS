<?php

namespace App\Models;

class SalaryGroupLine extends BaseModel
{
    protected $table = 'salary_group_lines';

    protected static ?string $auditModule = 'Human Resources';

    public function head()
    {
        return $this->belongsTo(SalaryHead::class, 'salary_head_id');
    }
}
