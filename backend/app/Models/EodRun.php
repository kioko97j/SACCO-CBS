<?php

namespace App\Models;

class EodRun extends BaseModel
{
    protected $table = 'eod_runs';

    protected static ?string $auditModule = 'System Administration';

    protected $casts = [
        'business_date' => 'date',
        'jobs' => 'array',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    public function runner()
    {
        return $this->belongsTo(User::class, 'run_by');
    }
}
