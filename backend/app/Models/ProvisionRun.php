<?php

namespace App\Models;

class ProvisionRun extends BaseModel
{
    protected $table = 'provision_runs';

    protected static ?string $auditModule = 'Collections';

    protected $casts = [
        'run_date' => 'date',
        'summary' => 'array',
    ];
}
