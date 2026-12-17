<?php

namespace App\Models;

class CheckoffLine extends BaseModel
{
    protected $table = 'checkoff_lines';

    protected static ?string $auditModule = 'Check-off';

    public function schedule()
    {
        return $this->belongsTo(CheckoffSchedule::class, 'checkoff_schedule_id');
    }

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
