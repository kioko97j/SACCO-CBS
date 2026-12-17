<?php

namespace App\Models;

class MpesaShortcode extends BaseModel
{
    protected $table = 'mpesa_shortcodes';

    protected static ?string $auditModule = 'M-Pesa';

    protected $hidden = ['secrets'];

    protected $casts = [
        'secrets' => 'encrypted:array',
        'validation_enabled' => 'boolean',
        'reject_unresolved' => 'boolean',
        'is_active' => 'boolean',
        'balance_checked_at' => 'datetime',
        'urls_registered_at' => 'datetime',
    ];
}
