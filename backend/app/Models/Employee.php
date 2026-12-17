<?php

namespace App\Models;

class Employee extends BaseModel
{
    protected $table = 'employees';

    protected static ?string $auditModule = 'Human Resources';

    protected $casts = ['date_of_birth' => 'date:Y-m-d', 'employment_date' => 'date:Y-m-d', 'contract_end_date' => 'date:Y-m-d', 'termination_date' => 'date:Y-m-d', 'online_notifications' => 'boolean', 'is_locked' => 'boolean'];

    protected $appends = ['full_name'];

    public function getFullNameAttribute(): string
    {
        return implode(' ', array_filter([$this->first_name, $this->other_names, $this->last_name]));
    }

    public function member()
    {
        return $this->belongsTo(Member::class);
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    public function designation()
    {
        return $this->belongsTo(Designation::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function savingsAccount()
    {
        return $this->belongsTo(Account::class, 'savings_account_id');
    }

    public function salaryCard()
    {
        return $this->hasOne(SalaryCard::class);
    }
}
