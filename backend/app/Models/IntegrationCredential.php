<?php

namespace App\Models;

class IntegrationCredential extends BaseModel
{
    protected $table = 'integration_credentials';

    protected static ?string $auditModule = 'System Administration';

    protected $hidden = ['secrets'];

    protected $casts = [
        'config' => 'array',
        'secrets' => 'encrypted:array',
        'expires_at' => 'date',
        'is_active' => 'boolean',
        'last_checked_at' => 'datetime',
    ];
}
