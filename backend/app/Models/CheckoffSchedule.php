<?php

namespace App\Models;

class CheckoffSchedule extends BaseModel
{
    protected $table = 'checkoff_schedules';

    protected static ?string $auditModule = 'Check-off';

    public function employer()
    {
        return $this->belongsTo(Employer::class, 'employer_id');
    }

    public function lines()
    {
        return $this->hasMany(CheckoffLine::class, 'checkoff_schedule_id');
    }
}
