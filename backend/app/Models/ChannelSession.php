<?php

namespace App\Models;

class ChannelSession extends BaseModel
{
    protected $table = 'channel_sessions';

    protected static ?string $auditModule = 'Digital Channels';

    protected $casts = [
        'data' => 'array',
    ];
}
