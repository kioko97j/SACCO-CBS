<?php

namespace App\Models;

class Payslip extends BaseModel
{
    protected $table = 'payslips';

    protected static ?string $auditModule = 'Human Resources';

    public function lines()
    {
        return $this->hasMany(PayslipLine::class);
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class);
    }

    public function period()
    {
        return $this->belongsTo(SalaryPeriod::class, 'salary_period_id');
    }
}
