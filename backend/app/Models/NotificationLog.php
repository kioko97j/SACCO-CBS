<?php

namespace App\Models;

class NotificationLog extends BaseModel
{
    protected $table = 'notifications_log';

    protected static ?string $auditModule = 'Notifications';

    public function member()
    {
        return $this->belongsTo(Member::class, 'member_id');
    }
}
