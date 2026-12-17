<?php

namespace App\Models;

class ProvisioningClass extends BaseModel
{
    protected $table = 'provisioning_classes';

    protected static ?string $auditModule = 'Collections';

    protected $casts = [
        'notify_member' => 'boolean',
        'notify_guarantors' => 'boolean',
        'suspend_interest' => 'boolean',
        'effective_date' => 'date',
    ];
}
