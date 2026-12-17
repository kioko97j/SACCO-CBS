<?php

namespace App\Models;

class JournalTemplate extends BaseModel
{
    protected $table = 'journal_templates';

    protected static ?string $auditModule = 'General Ledger';

    protected $casts = [
        'lines' => 'array',
        'is_active' => 'boolean',
    ];
}
