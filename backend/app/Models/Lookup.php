<?php

namespace App\Models;

class Lookup extends BaseModel
{
    protected $table = 'lookups';

    protected static ?string $auditModule = 'System Administration';

    protected $casts = [
        'meta' => 'array',
        'is_active' => 'boolean',
    ];
}
