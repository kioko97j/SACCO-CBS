<?php

namespace App\Models;

class NumberSequence extends BaseModel
{
    protected $table = 'number_sequences';

    protected static ?string $auditModule = 'System Administration';

    protected $casts = [
        'include_branch' => 'boolean',
    ];
}
