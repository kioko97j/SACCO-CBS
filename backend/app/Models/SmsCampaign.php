<?php

namespace App\Models;

class SmsCampaign extends BaseModel
{
    protected $table = 'sms_campaigns';

    protected static ?string $auditModule = 'Notifications';

    protected $casts = [
        'segment' => 'array',
        'scheduled_at' => 'datetime',
    ];
}
