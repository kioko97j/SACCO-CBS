<?php

namespace App\Models;

class SmsTemplate extends BaseModel
{
    protected $table = 'sms_templates';

    protected static ?string $auditModule = 'Notifications';

    protected $casts = [
        'is_transactional' => 'boolean',
        'is_active' => 'boolean',
    ];
}
