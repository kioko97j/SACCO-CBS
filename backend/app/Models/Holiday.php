<?php

namespace App\Models;

class Holiday extends BaseModel
{
    protected $table = 'holidays';

    protected static ?string $auditModule = 'System Administration';

    protected $casts = [
        'date' => 'date',
        'recurring' => 'boolean',
    ];
}
